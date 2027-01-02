export function renderCalendar(calendar, events, labels) {
    const days = new Map();
    const dayLabel = new Intl.DateTimeFormat('id-ID', { weekday: 'long', month: 'long', day: 'numeric', timeZone: 'UTC' });
    const at = value => value.slice(11, 16).replace(':', '.');
    const timeline = calendar.querySelector('.timeline');
    const agenda = calendar.querySelector('.agenda-body');
    const filter = document.getElementById('roomFilter');
    const dayMs = 86400000;
    const rangeStart = Date.parse(calendar.dataset.start);
    const rangeEnd = rangeStart + Number(calendar.dataset.days) * dayMs;
    const midnight = time => new Date(time).toISOString().slice(0, 10);

    function text(tag, content, className = '') {
        const node = document.createElement(tag);
        node.textContent = content;
        node.className = className;
        return node;
    }

    events.forEach((event, index) => {
        const start = Date.parse(event.start + 'Z');
        const end = Date.parse(event.end + 'Z');
        const firstDay = Math.max(Date.parse(event.start.slice(0, 10)), rangeStart);
        for (let day = firstDay; day < Math.min(end, rangeEnd); day += dayMs) {
            const date = midnight(day);
            if (!days.has(date)) days.set(date, []);
            days.get(date).push({
                index,
                from: Math.max(0, (start - day) / 60000),
                until: Math.min(1440, (end - day) / 60000),
                start: day > start ? '00.00' : at(event.start),
                end: day + dayMs <= end ? '24.00' : at(event.end),
            });
        }
    });

    function eventButton(item, compact) {
        const event = events[item.index];
        const props = event.extendedProps;
        const button = document.createElement('button');
        button.type = 'button';
        button.dataset.detail = item.index;
        button.setAttribute('aria-haspopup', 'dialog');
        const summary = `${item.start} – ${item.end}, ${event.title}, ${props.ruangan}, ${labels[props.status]}`;
        button.setAttribute('aria-label', summary);
        if (compact) {
            button.className = `day-event status-mark badge-${props.status}`;
            button.title = summary;
            button.append(text('span', `${item.start}${timeline ? ' – ' + item.end : ''} ${event.title}`));
        } else {
            button.className = 'agenda-row';
            const time = document.createElement('span');
            time.append(text('strong', item.start), text('small', item.end));
            const detail = document.createElement('span');
            detail.append(text('strong', event.title), text('span', props.ruangan),
                text('span', labels[props.status], `badge-status status-mark badge-${props.status}`));
            button.append(time, detail);
        }
        return button;
    }

    function selectDay(date) {
        const items = days.get(date) ?? [];
        calendar.querySelector('[data-date][aria-pressed="true"]').setAttribute('aria-pressed', 'false');
        calendar.querySelector(`[data-date="${date}"]`).setAttribute('aria-pressed', 'true');
        calendar.dataset.selected = filter.elements.date.value = date;
        document.getElementById('agendaHeading').textContent = dayLabel.format(new Date(date));
        document.getElementById('agendaCount').textContent = `${items.length} meeting · `;
        agenda.replaceChildren();
        if (!items.length) agenda.append(text('p', 'Tidak ada meeting pada tanggal ini.', 'empty-state'));
        for (const item of items) agenda.append(eventButton(item, false));
        agenda.scrollTop = 0;
    }

    // Overlapping meetings occupy separate lanes until their entire group ends.
    function drawTimeline(container, items) {
        const lanes = [];
        let groupEnd = 0;
        let group;
        for (const item of items) {
            if (!group || item.from >= groupEnd) {
                group = document.createElement('div');
                container.append(group);
                lanes.length = 0;
            }
            let lane = lanes.findIndex(end => end <= item.from);
            if (lane === -1) lane = lanes.length;
            lanes[lane] = item.until;
            groupEnd = Math.max(groupEnd, item.until);
            group.style.setProperty('--lanes', lanes.length);
            const button = eventButton(item, true);
            button.style.setProperty('--lane', lane);
            button.style.top = `${item.from / 14.4}%`;
            button.style.height = `${(item.until - item.from) / 14.4}%`;
            group.append(button);
        }
    }

    calendar.querySelectorAll('[data-date]').forEach(button => {
        const date = button.dataset.date;
        const items = days.get(date) ?? [];
        const container = button.nextElementSibling;
        button.setAttribute('aria-label', `${button.getAttribute('aria-label')}, ${items.length} meeting`);
        button.onclick = () => selectDay(date);
        if (timeline) {
            drawTimeline(container, items);
            return;
        }
        const dots = text('span', '', 'day-dots');
        dots.setAttribute('aria-hidden', 'true');
        items.slice(0, 3).forEach(item => {
            container.append(eventButton(item, true));
            dots.append(text('span', '', `badge-${events[item.index].extendedProps.status}`));
        });
        button.append(dots);
        if (items.length > 3) {
            const more = text('button', `+${items.length - 2} lagi`, 'day-more');
            more.type = 'button';
            more.onclick = () => selectDay(date);
            container.lastChild.replaceWith(more);
        }
    });
    if (timeline) timeline.scrollTop = timeline.querySelector('.time-scale span:last-child').offsetHeight * 7;
    calendar.addEventListener('click', event => {
        const trigger = event.target.closest('.day-events [data-detail]');
        if (trigger) selectDay(trigger.closest('.day-events').previousElementSibling.dataset.date);
    });
    selectDay(calendar.dataset.selected);
}
