import { renderCalendar } from './calendar.js';

function initMeetings() {
    const byId = id => document.getElementById(id);
    const data = byId('meetingData');
    const url = new URL(location.href);
    const requested = url.searchParams.get('action') === 'create';
    if (requested || url.searchParams.has('meeting_receipt')) {
        url.searchParams.delete('meeting_receipt');
        if (requested) url.searchParams.delete('action');
        history.replaceState(null, '', url);
    }
    const booking = document.querySelector('.booking-form');
    const meetingPayload = data ? JSON.parse(data.textContent) : null;
    const formatDate = new Intl.DateTimeFormat('id-ID', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric', timeZone: 'UTC' });
    const formatTime = date => date.toISOString().slice(11, 16).replace(':', '.');

    function updateConflictWarning(roomId, online, start, end) {
        const box = byId('bookingConflictWarning');
        if (!box) return;
        const events = meetingPayload?.events ?? [];
        if (online || !roomId || !events.length) {
            box.hidden = true;
            box.replaceChildren();
            return;
        }
        const editMatch = location.pathname.match(/\/meeting\/edit\/(\d+)/);
        const editingId = editMatch ? editMatch[1] : null;
        const startMs = start.getTime();
        const endMs = end.getTime();
        const conflicts = events.filter(ev => {
            const props = ev.extendedProps ?? {};
            if (editingId && String(ev.id) === editingId) return false;
            if (props.status === 'rejected' || props.status === 'cancelled') return false;
            if (String(props.ruangan_id) !== String(roomId)) return false;
            const evStart = new Date(ev.start + 'Z').getTime();
            const evEnd = new Date(ev.end + 'Z').getTime();
            return evStart < endMs && evEnd > startMs;
        });
        if (!conflicts.length) {
            box.hidden = true;
            box.replaceChildren();
            return;
        }
        const first = conflicts[0];
        const firstStart = formatTime(new Date(first.start + 'Z'));
        const firstEnd = formatTime(new Date(first.end + 'Z'));
        const icon = document.createElement('i');
        icon.className = 'fas fa-triangle-exclamation';
        icon.setAttribute('aria-hidden', 'true');
        const body = document.createElement('div');
        const strong = document.createElement('strong');
        strong.textContent = 'Peringatan jadwal berbenturan';
        const text = document.createTextNode(
            ` — Ruangan sudah dipesan untuk "${first.title}" (${firstStart} – ${firstEnd} WITA)`
            + (conflicts.length > 1 ? ` dan ${conflicts.length - 1} meeting lain` : '')
            + '. Anda tetap dapat menyimpan pengajuan ini untuk ditinjau admin.'
        );
        body.append(strong, text);
        box.replaceChildren(icon, body);
        box.hidden = false;
    }

    function refreshBooking() {
        const fields = booking.elements;
        const online = fields.ruangan_id.selectedOptions[0]?.dataset.tipe === 'Online';
        byId('participants_container').hidden = online;
        fields.jumlah_peserta.required = !online;
        fields.jumlah_peserta.disabled = online;
        const facilities = byId('fasilitas_container');
        facilities.hidden = facilities.disabled = online;
        const other = !online && facilities.querySelector('[value="Lainnya"]').checked;
        fields.fasilitas_lainnya.hidden = fields.fasilitas_lainnya.disabled = !other;
        fields.fasilitas_lainnya.required = other;
        fields.nama_keg.setCustomValidity(fields.nama_keg.value.trim().length < 3 ? 'Masukkan minimal 3 karakter.' : '');

        // Use UTC arithmetic for wall-clock fields so the visitor's time zone never shifts WITA.
        const startValue = fields.waktu_mulai?.value ?? `${fields.tanggal_mulai.value}T${fields.jam_mulai.value}`;
        const start = new Date(startValue + 'Z');
        const summary = byId('bookingSummary');
        fields.durasi.setCustomValidity('');
        if (Number.isNaN(start.getTime())) {
            summary.textContent = 'Pilih tanggal dan jam mulai.';
            updateConflictWarning(null, online, start, start);
            return;
        }
        const end = new Date(start);
        if (fields.durasi.value === 'Penuh') {
            const day = start.getUTCDay();
            end.setUTCHours(17, day === 0 || day >= 5 ? 30 : 0, 0, 0);
        } else {
            end.setUTCMinutes(end.getUTCMinutes() + Number(fields.durasi.value));
        }
        const invalid = start >= end;
        const error = 'Jam mulai harus sebelum akhir jam kerja. Ubah jam mulai atau durasi.';
        fields.durasi.setCustomValidity(invalid ? error : '');
        summary.classList.toggle('booking-error', invalid);
        const nextDay = start.getUTCDate() === end.getUTCDate() ? '' : formatDate.format(end) + ' ';
        summary.textContent = invalid ? error : `${formatDate.format(start)} · ${formatTime(start)} – ${nextDay}${formatTime(end)} WITA`;
        updateConflictWarning(invalid ? null : fields.ruangan_id.value, online, start, end);
    }

    if (booking) {
        booking.addEventListener('input', refreshBooking);
        refreshBooking();
    }
    document.querySelectorAll('.toast-notification').forEach(toast => {
        toast.querySelector('button').onclick = () => window.dismissToast(toast);
        if (toast.getAttribute('role') !== 'alert') window.attachToastTimer(toast, 8000);
    });
    document.querySelectorAll('.meeting-dialog [data-dismiss]').forEach(button => {
        button.onclick = () => button.closest('dialog').close();
    });
    document.querySelectorAll('.booking-form, #meetingAction').forEach(form => {
        form.addEventListener('submit', () => {
            const submit = form.querySelector('[type="submit"]');
            submit.disabled = true;
            submit.textContent = 'Memproses…';
        });
    });
    window.addEventListener('pageshow', event => {
        if (event.persisted) location.reload();
    });
    if (!data) return;

    const { events, approvedMeeting, admin, base, retryCreate } = meetingPayload;
    const calendar = document.querySelector('[data-calendar]');
    const labels = { approved: 'Disetujui', pending: 'Menunggu', rejected: 'Ditolak', cancelled: 'Dibatalkan' };
    if (calendar) renderCalendar(calendar, events, labels);
    const result = byId('meetingResult');
    result?.showModal();
    const roomFilter = byId('roomFilter');
    document.querySelectorAll('#ruanganFilter, [form="roomFilter"]').forEach(select => {
        select.addEventListener('change', () => roomFilter.requestSubmit());
    });
    const create = byId('createMeetingModal');
    if (create) {
        create.addEventListener('close', () => {
            // Form reset would restore the server-rendered retry, not a fresh booking.
            const fields = booking.elements;
            fields.nama_keg.value = fields.jumlah_peserta.value = fields.fasilitas_lainnya.value = '';
            fields.ruangan_id.value = roomFilter.elements.room.value;
            fields.tanggal_mulai.value = calendar?.dataset.selected ?? create.dataset.today;
            fields.jam_mulai.selectedIndex = fields.durasi.selectedIndex = 0;
            booking.querySelectorAll('input[type="checkbox"]').forEach(input => input.checked = false);
            booking.querySelector('[role="alert"]')?.remove();
            refreshBooking();
        });
        const openCreate = () => {
            if (calendar) booking.elements.tanggal_mulai.value = calendar.dataset.selected;
            refreshBooking();
            create.showModal();
        };
        document.querySelector('[data-create]').onclick = openCreate;
        if (retryCreate) create.showModal();
        else if (requested && !result && !approvedMeeting && !document.querySelector('.toast-success')) openCreate();
    }

    const dialog = byId('eventDetailsModal');
    const heading = byId('detailHeading');
    const detail = byId('meetingDetail');
    const action = byId('meetingAction');
    const manual = byId('manualZoomUrl');
    let current;
    let lastAction;

    function showDetail(event, approved = false) {
        current = event;
        const props = event.extendedProps;
        const end = new Date(event.end + 'Z');
        const start = new Date(event.start + 'Z');
        const nextDay = event.start.slice(0, 10) === event.end.slice(0, 10) ? '' : formatDate.format(end) + ' ';
        heading.textContent = approved ? 'Meeting disetujui' : 'Detail meeting';
        dialog.querySelector('.meeting-summary h3').textContent = event.title;
        dialog.querySelector('.meeting-summary p').textContent = `${formatDate.format(start)} · ${formatTime(start)} – ${nextDay}${formatTime(end)} WITA`;
        dialog.querySelector('.meeting-summary strong').textContent = `${props.ruangan} · ${props.tipe}`;
        const badge = document.createElement('span');
        badge.className = `badge-status status-mark badge-${props.status}`;
        badge.textContent = labels[props.status] ?? props.status;
        byId('eventStatus').replaceChildren(badge);
        for (const [id, value] of Object.entries({
            eventPegawai: props.pegawai,
            eventPeserta: props.jumlah_peserta ? `${props.jumlah_peserta} orang` : '',
            eventFasilitas: props.fasilitas,
        })) {
            const field = byId(id);
            field.textContent = value || 'Tidak tersedia';
            field.hidden = field.previousElementSibling.hidden = !calendar && !approved && !value;
        }
        const audit = byId('eventAudit');
        if (audit) {
            const list = audit.querySelector('ul');
            list.replaceChildren();
            for (const [label, person, date] of [
                ['Dibuat', props.created_by_name, props.created_at],
                ['Diedit', props.last_edited_by_name, props.last_edited_at],
                ['Status diubah', props.status_changed_by_name, props.status_changed_at],
            ]) {
                if (!person || !date) continue;
                const row = document.createElement('li');
                row.textContent = `${label} oleh ${person} pada ${date} WITA`;
                list.append(row);
            }
            audit.open = false;
            audit.hidden = !list.childElementCount;
        }
        detail.hidden = false;
        if (action) {
            action.hidden = true;
            detail.querySelector('footer').hidden = !props.canManage;
            byId('editMeetingLink').href = `${base}edit/${event.id}`;
            const online = ['Online', 'Hybrid'].includes(props.tipe);
            const active = Date.now() < props.waktu_selesai_ts * 1000;
            const zoom = props.canManage && online && props.status === 'approved';
            const canSetZoom = admin && zoom && active;
            const canApprove = admin && props.status === 'pending';
            if (admin) {
                detail.querySelector('[data-action="approved"]').hidden = !canApprove || !active;
                detail.querySelector('[data-action="rejected"]').hidden = !canApprove;
                detail.querySelector('[data-action="manual"]').hidden = !canSetZoom;
                detail.querySelector('[data-action="send"]').hidden = !canSetZoom || props.hasZoomMeeting;
            }
            const hasUrl = /^https?:\/\//i.test(props.zoom_join_url);
            byId('eventZoom').hidden = !zoom || (!hasUrl && !canSetZoom);
            byId('noZoom').hidden = hasUrl;
            byId('zoomJoinLink').hidden = byId('zoomCopy').hidden = !hasUrl;
            byId('zoomJoinLink').href = hasUrl ? props.zoom_join_url : '';
            byId('zoomCopy').dataset.copy = hasUrl ? props.zoom_join_url : '';
            const canHost = active && Date.now() >= props.waktu_mulai_ts * 1000 - 3600000;
            byId('hostWait').hidden = !props.zoomHostUrl || !active || canHost;
            byId('zoomHostLink').hidden = !props.zoomHostUrl || !canHost;
            byId('zoomHostLink').href = props.zoomHostUrl || '';
            byId('hostCopy').hidden = !props.zoomHostUrl || (!canHost && !!calendar);
            byId('hostCopy').dataset.copy = props.zoomHostUrl || '';
            byId('copyStatus').textContent = '';
        }
        dialog.showModal();
        heading.focus();
    }

    document.addEventListener('click', async event => {
        const trigger = event.target.closest('[data-detail]');
        if (trigger) showDetail(events[trigger.dataset.detail]);
        const copy = event.target.closest('[data-copy]');
        if (!copy) return;
        try {
            await navigator.clipboard.writeText(copy.dataset.copy);
            if (dialog.open) byId('copyStatus').textContent = 'Tautan disalin.';
            else window.flashCopyFeedback(copy, 'Tersalin');
        } catch {
            if (dialog.open) byId('copyStatus').textContent = 'Tidak dapat menyalin tautan. Periksa izin peramban.';
            else window.showToast('Tidak dapat menyalin tautan. Periksa izin peramban.', 'error');
        }
    });

    if (!action) return;
    function backToDetail() {
        action.hidden = true;
        detail.hidden = false;
        heading.textContent = 'Detail meeting';
        lastAction.focus();
    }
    byId('cancelAction').onclick = backToDetail;
    dialog.addEventListener('cancel', event => {
        if (!action.hidden) {
            event.preventDefault();
            backToDetail();
        }
    });
    detail.querySelectorAll('[data-action]').forEach(button => {
        button.onclick = () => {
            const props = current.extendedProps;
            const type = button.dataset.action;
            const zoom = ['Online', 'Hybrid'].includes(props.tipe);
            const replaceLink = type === 'send' && props.zoom_join_url;
            const actions = {
                approved: ['status', 'Setujui meeting?', 'Setujui', 'Ruangan akan dipesan.' + (zoom ? ' Setelah disetujui, Anda bisa membuat sesi Zoom atau memasukkan tautan sendiri.' : '')],
                rejected: ['status', 'Tolak meeting?', 'Tolak', 'Permintaan meeting akan ditolak. Ruangan tidak akan dipesan.'],
                delete: ['delete', 'Hapus meeting?', 'Hapus meeting', 'Meeting akan dihapus dari jadwal. Tindakan ini tidak dapat dibatalkan.'],
                send: ['send-zoom', replaceLink ? 'Ganti tautan Zoom manual?' : 'Kirim Zoom?', 'Buat dan kirim', 'MeetingKu akan membuat sesi Zoom dan mengantrekan tautan untuk dikirim melalui WhatsApp jika notifikasi aktif dan nomor pemohon tersedia.'],
                manual: ['manual-zoom', 'Tautan Zoom manual', 'Simpan tautan', 'Gunakan tautan peserta dari zoom.us, bukan tautan host. Perubahan tautan dapat memicu notifikasi WhatsApp.'],
            };
            const [path, title, label, message] = actions[type];
            lastAction = button;
            action.action = `${base}${path}/${current.id}`;
            action.elements.booking_version.value = props.bookingVersion;
            if (calendar) action.elements.calendar_day.value = calendar.dataset.selected;
            action.elements.status.disabled = path !== 'status';
            action.elements.status.value = type;
            if (manual) {
                byId('manualZoom').hidden = manual.disabled = type !== 'manual';
                manual.value = props.zoom_join_url || '';
                manual.setCustomValidity('');
                byId('zoomError').textContent = '';
            }
            const submit = action.querySelector('[type="submit"]');
            submit.textContent = label;
            submit.classList.toggle('destructive', ['delete', 'rejected'].includes(type));
            heading.textContent = title;
            byId('actionText').textContent = replaceLink ? `Tautan manual akan diganti dengan tautan sesi baru. ${message}` : message;
            detail.hidden = true;
            action.hidden = false;
            dialog.scrollTop = 0;
            if (type === 'manual') manual.focus();
            else byId('cancelAction').focus();
        };
    });
    manual?.addEventListener('input', () => {
        let valid = false;
        try {
            const url = new URL(manual.value);
            valid = ['http:', 'https:'].includes(url.protocol) && /(^|\.)zoom\.us$/i.test(url.hostname);
        } catch { /* Incomplete URLs are invalid until the user finishes typing. */ }
        manual.setCustomValidity(valid ? '' : 'Gunakan tautan peserta dari domain zoom.us.');
        byId('zoomError').textContent = '';
    });
    manual?.addEventListener('invalid', () => { byId('zoomError').textContent = manual.validationMessage; });
    if (approvedMeeting) showDetail(approvedMeeting, true);
}

initMeetings();
