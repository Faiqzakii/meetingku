# MeetingKu

MeetingKu adalah aplikasi manajemen rapat berbasis CodeIgniter 4 untuk menjadwalkan rapat, mengelola pegawai/ruangan, menyimpan tautan Zoom/manual, serta mengirim notifikasi WhatsApp grup melalui worker dan layanan GOWA eksternal.

## Fitur Utama

- Kalender dan daftar rapat mendatang/semua rapat.
- CRUD pegawai dan ruangan, termasuk impor pegawai dari spreadsheet.
- Tautan Zoom/manual meeting dan pengiriman ulang tautan.
- WhatsApp admin page untuk status perangkat GOWA, tautan dashboard GOWA, dan riwayat antrean pesan.
- Worker WhatsApp dengan retry/backoff, rekonsiliasi hasil kirim yang tidak pasti, dan ringkasan agenda besok mulai pukul 15:00 WITA.
- Docker Compose untuk PHP-FPM, Nginx reverse proxy, worker, dan scheduler; GOWA dikelola terpisah.

## Stack

- PHP `^8.2`, CodeIgniter 4, Composer.
- PHPUnit 10 untuk test.
- MySQL/MariaDB lokal; PostgreSQL didukung untuk deploy container via env.
- UI server-rendered PHP dengan Bootstrap dan Font Awesome. FullCalendar, Moment, dan utility Tailwind hanya dimuat di kalender.
- GOWA eksternal di `https://gowa.kaltarastats.id`, device ID `Meetingku`, untuk pengiriman WhatsApp.

## Struktur Penting

- `app/Controllers`, `app/Models`, `app/Views` — kode aplikasi utama.
- `app/Commands` — worker dan scheduler WhatsApp, sinkronisasi dan penautan Menara.
- `app/Database/Migrations` — migrasi skema dan data aplikasi.
- `docker/`, `Dockerfile`, `docker-compose.yml` — deploy container.
- `writable/` — runtime logs/cache/session/uploads; tidak untuk commit.

## Setup Lokal

1. Install dependency PHP:

   ```bash
   composer install
   ```

2. Buat konfigurasi lokal:

   ```bash
   cp env .env
   ```

3. Atur minimal `.env`:

   ```ini
   CI_ENVIRONMENT = development
   app.baseURL = 'http://localhost:8080/'

   database.defaultGroup = default
   database.default.hostname = localhost
   database.default.database = meetingku
   database.default.username = root
   database.default.password =
   database.default.DBDriver = MySQLi
   database.default.port = 3306
   ```

4. Jalankan migrasi (backup database terlebih dahulu untuk upgrade instalasi lama; lihat catatan breaking change di bawah):

   ```bash
   php spark migrate
   ```

5. Jalankan server lokal:

   ```bash
   php spark serve
   ```

   Buka `http://localhost:8080`.

### Membuat dan mengedit rapat

Jika penyimpanan gagal, perbaiki isian pada formulir yang sama. Saat beberapa tab terbuka, isian edit tidak berpindah ke rapat lain atau ke **Buat meeting**. Jika rapat sudah berubah, periksa data terbaru sebelum mengedit lagi.

Setelah mengubah status, Anda kembali ke kalender atau daftar dengan tanggal, filter dan halaman yang tadi dibuka. Saat admin menyetujui rapat **Online** atau **Hybrid**, pilihan **Kirim Zoom** dan **Tautan manual** tetap muncul meski rapat sudah keluar dari daftar **Menunggu**. Jika pengalihan gagal, periksa pesan di halaman edit rapat yang sama, bukan di tab lain.

Jika pilihan fasilitas tidak valid, pilih kembali fasilitas dan isi **Lainnya** dengan teks. Rapat tidak disimpan dan notifikasi WhatsApp tidak dikirim sampai isian valid. Pada rapat lama, daftar hanya menampilkan fasilitas yang berupa teks.

### Agenda Ruangan

Di Kalender, memilih ruangan langsung memperbarui filter. Untuk mendapatkan tautan agenda, buka **Ruangan → Agenda** saat login. Tautan `/ruangan/{id}/meetings` bisa dibagikan dan dibuka tanpa login; jika tidak menyertakan `?date=YYYY-MM-DD`, agenda menampilkan tanggal hari ini.

Pengunjung hanya melihat rapat yang disetujui, tanpa nama pemohon. Pegawai yang sudah login melihat semua status. Tambah, edit, dan hapus ruangan tetap khusus admin.

## Accounts SSO dan Menara

**Daftar pengguna tetap milik MeetingKu.** Login tidak membuat atau menautkan akun. Secara bawaan, admin memilih pegawai satu per satu di **Manajemen Pengguna → Tambah dari Menara**. Hanya jika admin mengaktifkan [otomatisasi unit 6500](#otomatisasi-unit-6500), MeetingKu dapat menautkan atau menambah pegawai saat konfirmasi dan sinkronisasi. Akun lama tetap ada, termasuk akun yang pernah dibuat otomatis.

Pada instalasi baru, SSO dan pembaruan identitas otomatis nonaktif. Accounts memeriksa identitas melalui Google. **Peran selalu ditetapkan di MeetingKu**, tidak pernah diimpor dari Accounts atau Menara. Kata sandi, kontak WhatsApp, preferensi dan blokir manual tetap dikelola di MeetingKu.

Saat SSO aktif, hanya admin darurat yang bisa masuk dengan kata sandi MeetingKu. Saat SSO nonaktif, akun lokal dapat memakai kata sandi, tetapi akun khusus SSO tidak bisa masuk. Perubahan metode login dapat mengakhiri sesi.

Akun yang sudah ditautkan harus aktif di MeetingKu dan berstatus `AKTIF` atau `CUTI` tanpa tanda terhapus di Menara, **termasuk saat SSO dimatikan**. Akun lokal yang dinonaktifkan admin tetap nonaktif. Periksa dampaknya sebelum menautkan akun.

### Persiapan dan migrasi

1. Uji pemulihan cadangan di lingkungan terpisah. Gunakan PHP 8.2 atau lebih baru dengan cURL, OpenSSL, mbstring dan CA tepercaya. Pastikan tabel `pegawai` memakai InnoDB di MySQL/MariaDB. Periksa `php spark migrate:status` dan panduan di bawah untuk migrasi lama yang tertunda.
2. Tutup akses, hentikan semua penulis termasuk aplikasi, worker, kedua scheduler dan proses CLI, lalu cadangkan seluruh skema dan data. Bangun image baru. **Selesaikan migrasi sebelum menyalakan kembali layanan**, termasuk jika SSO tidak digunakan. Setelah `AddAccountsSso`, `AutomateMenara` dan `AddMeetingOwnershipHistory` (pemilik saat migrasi menjadi pembuat awal), `DisableMenaraAutoCreation` mematikan pembuatan otomatis dan menghapus pilihan unit lama. `2027-01-02-000001_AddMenaraUnitPolicy.php` menambahkan dua pilihan baru yang nonaktif dan penanda asal akun. Migrasi ini tidak mengubah tautan, peran, akses atau pilihan pembaruan identitas. Jangan jalankan aplikasi atau penjadwal lama bersama versi baru. Jika migrasi gagal, jangan lanjutkan ke `up`.

   ```bash
   docker compose build
   docker compose run --rm --no-deps meetingku-app php spark migrate
   docker compose up -d --force-recreate reverse-proxy meetingku-app meetingku-worker meetingku-scheduler
   ```

3. Uji login, kalender, CRUD, Zoom, WhatsApp dan `/healthz`. Jika tidak memakai Menara, cukup jalankan keempat service utama. Jika sudah memakai Menara, buat ulang juga `meetingku-menara` dari image baru setelah migrasi, meskipun SSO dimatikan. Jangan menyalin rahasia layanan ke profil lain atau membagikan keluaran konfigurasi Compose yang sudah berisi nilainya.
4. Sebelum menautkan akun atau mengaktifkan otomatisasi, siapkan satu admin lokal aktif tanpa tautan. Gunakan kata sandi yang kuat dan simpan di pengelola kata sandi. Di **Pengaturan SSO** (`/admin/sso`), tetapkan admin darurat dan konfirmasi kata sandi akun itu. Uji login darurat, periksa catatan setiap penggunaannya, dan ulangi pengujian **setiap tiga bulan**. Tetapkan pengganti sebelum mengubah akun yang dilindungi.

### Pendaftaran dan rahasia server

Gunakan satu domain HTTPS di root, tanpa subfolder. Saat siap diuji, kirim nama **MeetingKu**, client ID tetap (contoh `meetingku`), halaman login `https://meeting.kaltarastats.id/login` dan callback `https://meeting.kaltarastats.id/sso/callback` kepada admin Accounts. Ganti host pada kedua URL sesuai deployment. Protokol, domain dan path callback harus persis sama, tanpa garis miring tambahan. Pastikan URL kembali setelah logout adalah `https://meeting.kaltarastats.id/login?logged_out=1`.

```ini
APP_BASE_URL=https://meeting.kaltarastats.id
ACCOUNTS_URL=https://accounts.kaltarastats.id
ACCOUNTS_CLIENT_ID=meetingku
MENARA_URL=https://menara.kaltarastats.id
```

Untuk instalasi tanpa Compose, gunakan `app.baseURL` sebagai pengganti `APP_BASE_URL`. Simpan `ACCOUNTS_CLIENT_SECRET` yang hanya tampil sekali melalui kanal aman di runtime web. Minta `MENARA_API_KEY` dengan izin `pegawai:read` ke admin Menara dan pasang hanya pada runtime sinkronisasi. Gunakan secret platform, bukan argumen command, Git, email, chat, kode browser atau build image. Jika bocor, minta secret/kunci baru dan cabut yang lama. Recreate service terkait setelah konfigurasi berubah.

Pastikan cookie sesi `Secure`, `HttpOnly`, `SameSite=Lax`, jam server akurat dan HTTPS diteruskan oleh proxy tepercaya. Matikan debug di deployment. Atur juga proxy luar, termasuk Traefik/Coolify, APM dan log agar tidak menyimpan query callback, header `Referer`, `Authorization`, cookie, token, URL logout berisi token atau data pribadi. Batasi akses dan masa simpan salinan direktori, log dan backup.

### Memuat data dan menautkan akun

`menara:sync` hanya menerima tiga bentuk: tanpa opsi, `--snapshot` atau `--snapshot --skip-history`. Tulis opsi tanpa nilai. Argumen tambahan seperti `--snapshot false` dan `--snapshot 0` ditolak. Untuk sinkronisasi biasa, hilangkan `--snapshot`.

Jalankan dari host tepercaya dengan konfigurasi deployment. Subcommand setelah `php spark` juga bisa dijalankan langsung tanpa Docker.

```bash
docker compose --profile menara run --rm --no-deps meetingku-menara php spark menara:sync --snapshot
docker compose --profile menara run --rm --no-deps meetingku-menara php spark menara:link
```

`menara:link` hanya menghitung calon tautan setelah snapshot dan memberi peringatan bila penautan belum aman. **Opsional:** gunakan `--apply` sekali, tanpa nilai atau argumen lain, untuk menautkan semua pasangan yang sudah ditinjau. `--apply false` dan `--apply 0` ditolak, bukan simulasi. Perintah ini tidak membuat pengguna. **Penautan massal `menara:link --apply` ditolak selama salah satu pilihan otomatisasi unit aktif.** Lewati baris pertama di bawah jika ingin memilih satu per satu atau mengelola tautan melalui otomatisasi unit 6500. Siapkan cadangan dan admin darurat, lalu aktifkan penjadwal:

```bash
docker compose --profile menara run --rm --no-deps meetingku-menara php spark menara:link --apply
docker compose --profile menara up -d --build meetingku-menara
```

**Sebelum mengaktifkan SSO, menambah atau menautkan akun (termasuk `--apply`), atau mengganti ID**, pastikan admin darurat aktif tanpa tautan, cursor valid, snapshot lengkap berusia maksimal 36 jam dan sinkronisasi terakhir tercatat berhasil dalam 30 menit terakhir. Jika proses masih berjalan, gagal, hanya selesai sebagian atau permintaan tertunda lebih dari 10 menit, tindakan tersebut ditolak. Periksa riwayat di **Pengaturan SSO**, atasi kegagalan dan pilih **Minta sinkronisasi** bila perlu. Admin darurat tetap bisa masuk dan menonaktifkan SSO saat sinkronisasi bermasalah.

Hanya akun aktif selain admin darurat dan pegawai Menara `AKTIF` atau `CUTI` yang belum tertaut dan tidak terhapus yang bisa dipasangkan. NIP harus **persis sama, terdiri dari 18 digit (0–9), dan unik di kedua sistem**. Jika data tidak cocok, perbaiki di sumbernya. Saat login, hanya `menara_id` yang dicocokkan, peka huruf besar/kecil. `sub` dapat berubah.

Di **Pengaturan SSO → Tautan dan akses pegawai → Periksa tautan**, cocokkan nama, ID, username, NIP, peran dan penangguhan admin. Pilih **Hubungkan akun** dari halaman pengaturan terakhir dalam 10 menit. Jika identitas, hak akses, pengaturan atau sinkronisasi berubah, atau Anda membuka halaman pengaturan lain, muat ulang dan periksa kembali sebelum mengonfirmasi.

### Memilih pegawai dari Menara

1. Pencarian memakai salinan lokal, bukan permintaan langsung ke Menara. Periksa [syarat sinkronisasi dan penautan](#memuat-data-dan-menautkan-akun) sebelum memilih pegawai.
2. Di **Manajemen Pengguna → Tambah dari Menara**, masukkan bagian nama atau NIP (3–100 karakter). Huruf besar dan kecil pada nama dianggap sama. Jika hasil melebihi 20, perinci pencarian. Cocokkan nama, empat digit terakhir NIP, unit, status dan ID Menara sebelum mengonfirmasi.
3. Untuk pegawai baru, pilih **Pilih untuk menambah → Tambah pegawai**. Pegawai harus berstatus `AKTIF` atau `CUTI`, tidak terhapus, memiliki nama serta NIP unik 18 digit tanpa konflik. Akun tertaut khusus SSO memakai NIP sebagai username dan peran **Pegawai**. Akun dapat disiapkan saat SSO nonaktif, tetapi baru bisa masuk setelah SSO aktif.
4. Bila NIP cocok dengan akun lokal, pilih **Pilih untuk menautkan**, periksa nama, username dan peran, lalu **Tautkan akun**. Tautan mempertahankan akun dan perannya, termasuk hak admin. Jika ragu, pilih **Batal**. Jika data berubah, ulangi pencarian. Untuk konflik atau penggantian ID, gunakan **Pengaturan SSO → Konflik data** atau **Tautan dan akses pegawai**.

### Otomatisasi unit 6500

Kedua pilihan di **Pengaturan SSO → Otomatisasi unit 6500** nonaktif secara bawaan. Kode unit tetap: `unitKerja.code` harus persis `6500`. MeetingKu hanya memproses pegawai `AKTIF` atau `CUTI` yang tidak terhapus dan tidak memiliki konflik terbuka. NIP harus tepat 18 digit dan unik di seluruh Menara, bukan hanya di unit 6500. Duplikasi di MeetingKu juga menghalangi pemrosesan.

1. Periksa [admin darurat dan kesehatan sinkronisasi](#memuat-data-dan-menautkan-akun). Centang satu atau kedua pilihan:
   - **Tautkan otomatis** memasangkan akun lokal aktif berperan Pegawai yang belum tertaut dengan NIP yang sama. Akun, peran dan riwayatnya dipertahankan. Admin harus ditautkan secara manual satu per satu. Admin darurat tidak boleh ditautkan. Akun yang tautannya dilepas manual dikecualikan dari penautan otomatis.
   - **Tambahkan otomatis** membuat akun tertaut khusus SSO berperan Pegawai jika belum ada akun yang cocok. Akun baru hanya bisa masuk saat SSO aktif. Memilih penambahan saja tidak membuat akun kedua untuk menggantikan akun yang belum ditautkan.
2. Pilih **Simulasikan unit 6500**. Periksa jumlah, identitas, pasangan akun dan alasan di setiap kelompok dan halaman. Simulasi tidak mengubah akun. Konfirmasi dari halaman simulasi terbaru dalam 10 menit. Jika pilihan atau data berubah, ulangi simulasi.
3. Pilih **Terapkan pilihan unit 6500** untuk memproses semua kandidat yang memenuhi syarat dari salinan lokal saat itu. Selanjutnya, penjadwal memprosesnya setelah seluruh sinkronisasi berhasil. Pembaruan nama dan NIP tetap diatur terpisah.
4. Periksa sumber dan akses di **Manajemen Pengguna** atau **Pengaturan SSO → Tautan dan akses pegawai**. Untuk menghentikan pemrosesan baru tanpa simulasi, pilih **Hentikan penautan dan penambahan otomatis**. Tindakan ini tidak menghapus akun, melepas tautan atau membatalkan aturan akses unit.

**Batas unit hanya berlaku untuk akun yang ditautkan atau dibuat oleh kedua pilihan ini**, termasuk setelah keduanya dimatikan. Tautan manual dan tautan yang sudah ada sebelum migrasi tetap mengikuti aturan status Menara tanpa batas unit, termasuk di luar 6500. Jika akun yang dikelola otomatis keluar dari 6500 atau kode unitnya tidak diketahui, akses ditangguhkan, sesi berakhir dan pesan pribadi yang masih menunggu dibatalkan. Setelah pegawai kembali memenuhi syarat di unit 6500, akses tetap ditangguhkan sampai seluruh sinkronisasi berhasil. Hanya akses Pegawai yang dapat pulih. Blokir manual tetap berlaku dan hak admin memerlukan persetujuan ulang di **Manajemen Pengguna → Edit**. Pemilik dan riwayat rapat tidak berubah. Lihat [prosedur pengalihan rapat](#pegawai-keluar-dan-kembali).

### Pembaruan identitas opsional

Di **Pengaturan SSO → Pembaruan identitas otomatis**, centang pembaruan nama dan NIP untuk seluruh akun tertaut, lalu pilih **Simulasikan perubahan**. Periksa jumlah dan konflik sebelum memilih **Terapkan pilihan simulasi**. Jika data berubah, ulangi simulasi. Aktivasi meminta sinkronisasi berikutnya. Periksa riwayat dan daftar pengguna. **Matikan pembaruan identitas** tidak membatalkan perubahan terdahulu atau menghentikan pemeriksaan status.

### Jadwal dan pemulihan data

Di Coolify, aktifkan profil Compose `menara` (`COMPOSE_PROFILES=menara` pada proses Compose) untuk deployment berikutnya. Jalankan satu `meetingku-menara` selain empat service utama. Tanpa Compose, jalankan `php spark menara:scheduler` dengan pengawas proses terpisah. Jangan mengganti scheduler WhatsApp. Verifikasi service berjalan dan waktu sinkronisasi terus maju. `/healthz` tidak memeriksa Accounts atau Menara.

- Tanpa cursor, `menara:sync` memuat snapshot penuh. Scheduler mengambil perubahan setiap 10 menit dan memuat snapshot harian mulai pukul 02:35 WITA, termasuk jika proses baru hidup setelah jadwal. Perubahan status di sumber baru berlaku di MeetingKu setelah tersalin. Kegagalan sinkronisasi bisa memperpanjang jeda. Bila mendesak, nonaktifkan akun di MeetingKu segera.
- Setiap halaman perubahan tersimpan bersama cursor. Saat snapshot harian, penjadwal membaca riwayat sejak cursor sebelumnya untuk mendeteksi pegawai yang keluar lalu kembali. Sebelum memperbarui akun tertaut, sinkronisasi melengkapi status, NIP, nama dan kode unit yang tidak dikirim dalam snapshot dengan nilai terakhir masing-masing di riwayat. Jika keduanya tidak mengirim suatu kolom, nilai lama tetap berlaku. Nilai `null` mengosongkan kolom. Pada pemuatan awal direktori kosong, pegawai tanpa status belum mendapat akses.
- Menara harus mengirim `data` berupa daftar. Jika Menara mengirim objek, termasuk `{}`, sinkronisasi gagal dan cursor tetap di halaman terakhir yang berhasil disimpan. Daftar kosong `[]` sah untuk halaman perubahan.
- Jika gagal, periksa kunci, izin, jaringan dan TLS, lalu jalankan kembali `php spark menara:sync`. Snapshot kosong, tidak lengkap, berulang, atau kehilangan lebih dari separuh pegawai yang belum terhapus ditolak. Hubungi admin Menara, jangan kosongkan tabel. Pegawai yang hilang dari snapshot valid ditandai terhapus, bukan dihapus permanen.
- Jalankan `php spark menara:sync --snapshot` dari runtime Menara untuk memuat ulang direktori. Snapshot manual memerlukan riwayat dari cursor lama jika ada ID lokal yang tidak muncul atau ada kolom yang tidak dikirim. **Meski snapshot lengkap, riwayat tetap diperiksa jika salah satu pilihan unit aktif atau masih ada akun yang dikelola otomatis.** Pemeriksaan ini mendeteksi pegawai yang sempat keluar lalu kembali. Perubahan pada pegawai yang hilang atau terhapus tetap disimpan tanpa mengaktifkannya kembali.
- Sinkronisasi menyimpan cursor snapshot. Jika riwayat yang melengkapi data berakhir di cursor berbeda, MeetingKu membaca ulang seluruh perubahan sejak snapshot sebelum memperbarui akun tertaut. Dalam hal ini, snapshot dan perubahan lanjutan disimpan bersama cursor terakhir perubahan tersebut. Jika rekonsiliasi gagal, direktori dan cursor tidak berubah.
- **Jika cursor tidak valid**, jangan kosongkan cursor. Tutup akses dan hentikan penjadwal. Minta snapshot lengkap (`status`, `nip`, `namaLengkap`, `unitKerja.code`), dengan `null` eksplisit untuk nilai kosong (`unitKerja: null` juga diterima). Status `null` menolak akses. Jika semua ID lokal tercantum, kedua pilihan unit nonaktif dan tidak ada akun yang dikelola otomatis, `--snapshot` manual dengan data lengkap melewati riwayat.
- Jika riwayat diperlukan tetapi tidak dapat dipulihkan, matikan pembaruan identitas otomatis (`sync_identity`) dan kedua pilihan otomatisasi unit lalu jalankan `php spark menara:sync --snapshot --skip-history`. Setiap baris tetap harus lengkap. ID yang hilang ditandai terhapus, tetapi status, NIP, nama dan unit lama tetap tersimpan dan bisa kedaluwarsa. Cocokkan keempatnya dengan admin Menara sebelum menautkan akun, mengaktifkan otomatisasi atau memproses kepulangan pegawai dengan data parsial. Setiap kali melewati riwayat, tinjau pegawai yang sempat keluar lalu kembali, cabut sesi dan hak admin yang tidak lagi sah, lalu periksa antrean pribadi dan kepemilikan rapat sebelum membuka akses.

### Pegawai keluar dan kembali

Saat sinkronisasi mencatat pegawai keluar dari status yang diizinkan atau terhapus, akses akun tertaut dicabut, sesi lama tidak berlaku lagi dan pesan pribadi `pending` untuk pegawai itu dibatalkan. Jika pegawai kembali memenuhi syarat, blokir manual tetap berlaku. Hak admin yang ditangguhkan tidak pulih otomatis. Setelah memeriksa kewenangan pegawai, admin MeetingKu harus mengonfirmasi ulang hak tersebut di **Manajemen Pengguna → Edit**.

Jika pegawai kembali dengan **ID Menara berbeda**, sinkronisasi dan CLI tidak mengganti tautan lama. Setelah sinkronisasi, pastikan admin darurat masih aktif dan belum tertaut. Di **Pengaturan SSO → Tautan dan akses pegawai → Ganti ID Menara**, periksa akun lokal serta kedua ID, lalu ketik ulang NIP. NIP 18 digit harus sama pada ketiganya dan unik di MeetingKu. ID lama harus terhapus atau berstatus `PENSIUN`, `PINDAH` atau `NON_AKTIF`, dan hanya boleh ada satu ID aktif pengganti yang belum tertaut. Jika status tidak jelas, periksa dengan admin Menara.

Penggantian mempertahankan akun, blokir manual dan riwayat rapat. Sesi lama berakhir dan pesan pribadi yang masih menunggu dibatalkan. Konfirmasi ulang hak admin secara terpisah jika masih diperlukan. Di **Konflik data**, periksa catatan terkait dan pilih **Tandai selesai**. Jangan melepas tautan untuk mengganti ID. Selama riwayat ID lama masih memakai NIP yang sama, tautan yang sengaja dilepas tidak dapat dipasang lagi lewat **Hubungkan akun** atau CLI.

MeetingKu memeriksa ulang sesi dan kewenangan saat menyimpan perubahan rapat atau ruangan. Setelah hak admin dicabut, permintaan lama ditolak. Pemilik yang masih aktif tetap dapat mengelola rapatnya dengan sesi baru. Daftar pengalihan memakai aturan status yang sama dengan login: hanya `AKTIF` dan `CUTI` dengan ejaan dan huruf besar yang persis sama.

Rapat tidak otomatis dihapus atau dialihkan. Untuk rapat mendatang yang pemiliknya tidak bisa mengakses MeetingKu, buka **Semua kegiatan → Tinjau rapat yang perlu dialihkan** (`/meeting/all?handover=1`), pilih **Alihkan**, pilih pegawai yang bisa mengakses aplikasi selain admin darurat, lalu klik **Alihkan meeting**. Periksa pembuat dan riwayat pengalihan di halaman edit.

Pengalihan mengganti token host yang sudah ada, termasuk untuk tautan Zoom manual. Pengumuman perubahan yang masih sesuai tetap mengantre di grup dengan jadwal percobaan yang sama. Jika WhatsApp aktif dan nomor penerima tersedia, pemberitahuan pribadi mengarahkan penanggung jawab baru ke jadwal dan tautan terbaru di MeetingKu. Worker memeriksa kembali pemilik, status rapat, riwayat pengalihan serta nomor penerima dan memakai nama kegiatan terkini saat mengirim.

### Uji sebelum mengaktifkan SSO

Siapkan HTTPS dan konfigurasi Accounts, penuhi [syarat sinkronisasi dan admin darurat](#memuat-data-dan-menautkan-akun), dan pastikan minimal satu akun tertaut memenuhi syarat. Periksa seluruh akun yang memerlukan akses. Aktifkan sakelar **Pengaturan SSO** di lingkungan uji terlebih dahulu.

- Uji dengan penyedia asli dan akun uji berizin. Pastikan **ID token terverifikasi benar-benar memuat `menara_id`** meskipun klaim itu tidak tercantum di discovery. Jangan salin token ke layanan lain atau log. Tautan Google pertama dengan NIP dan kode WhatsApp dilakukan di Accounts.
- Uji login melalui `/login`, peran lokal, penolakan login yang dibatalkan, akun tidak tertaut atau nonaktif tanpa akun baru, dan penghapusan di Menara. Pastikan perubahan dan snapshot terjadwal berhasil.
- Nonaktifkan akun yang sedang login. Pastikan akses berakhir paling lambat satu menit setelah status lokal berubah dan sesi SSO berakhir maksimal 12 jam sejak login meski terus digunakan. Logout harus kembali ke `/login?logged_out=1` tanpa login ulang otomatis.
- Matikan SSO tanpa rilis, uji admin darurat dan login lokal, lalu periksa log untuk memastikan rahasia tidak tercatat. Aktifkan di deployment tujuan hanya setelah seluruh uji lulus.

**Pemulihan:** jika Accounts bermasalah, masuk sebagai admin darurat dan nonaktifkan SSO. Pertahankan sinkronisasi untuk akun tertaut. Jika nama atau NIP berubah keliru, pilih **Matikan pembaruan identitas** dan tinjau akun yang sudah berubah.

**Rollback versi:** nonaktifkan profil Menara dan ikuti [pemulihan database](#pemulihan-database) dari langkah pertama, termasuk rotasi token host **sebelum membuka akses**. Membalik `DisableMenaraAutoCreation` tidak mengaktifkan kembali pembuatan akun, tetapi cadangan lama bisa memuat pengaturan aktif. Bila kolomnya ada, pastikan `auto_create=0` dan `provision_unit=NULL` sebelum menjalankan aplikasi atau sinkronisasi versi lama. Jangan hapus volume.

`AddMenaraUnitPolicy` menolak rollback jika salah satu pilihan unit aktif atau masih ada akun yang dikelola otomatis. Menghentikan otomatisasi tidak menghapus penanda asal akun. Jangan menghapus penanda atau memulai kode lama pada data ini: versi lama tidak memeriksa batas unit. Gunakan cadangan lengkap sebelum migrasi yang sesuai dengan versi tujuan. Tinjau kembali perubahan akun, pelepasan tautan, akses, pesan dan pengalihan rapat sejak cadangan dibuat sebelum membuka akses.

Jangan hanya membalik migrasi. Jika perlu menurunkan skema, selesaikan semua penangguhan admin di versi baru **sebelum memulai rollback**. Di **Manajemen Pengguna → Edit**, pilih **Pegawai** untuk melepas hak, atau konfirmasi ulang hanya untuk pegawai aktif yang masih berwenang. Jangan sekadar menghapus tanda penangguhan. `AutomateMenara` menolak dibalik selama hak admin masih ditangguhkan karena versi lama akan mengaktifkannya kembali.

- Pembalikan `AddMeetingOwnershipHistory` menghapus pembuat dan riwayat tanpa mengembalikan pemilik lama. Migrasi ini dapat terlanjur dibalik sebelum `AutomateMenara` menolak rollback.
- Pembalikan `AutomateMenara` menghapus riwayat sinkronisasi, pengaturan otomatisasi, penanda khusus SSO, versi akses dan penangguhan admin, tetapi tidak membatalkan pembuatan akun, perubahan identitas atau pembatalan pesan.
- Pembalikan `AddAccountsSso` juga menghapus tautan, status aktif, direktori, pengaturan, konflik dan catatan autentikasi.

## Pemulihan database

Cadangan sebelum pengalihan rapat dapat menghidupkan kembali tautan host pemilik lama. Siapa pun yang menyimpan tautan itu bisa memakainya tanpa sesi jika syarat rapat terpenuhi. **Mencabut sesi atau menjalankan ulang migrasi saja tidak cukup.** Ikuti langkah ini setiap kali memulihkan data rapat, termasuk saat rollback dan impor.

1. Tutup akses termasuk `/zoom/start/`. Hentikan semua penulis, cron, penjadwal, sinkronisasi Menara, worker dan pengiriman ke penyedia di semua replika. Cegah restart otomatis. Simpan cadangan terakhir beserta riwayat pengalihan, operasi Zoom dan bukti kirim. Pulihkan data di lingkungan tertutup. Jangan jalankan layanan versi lama dulu.
2. Dari host tepercaya, jalankan **hanya Spark** dari image pemulihan yang memuat perintah di bawah, dengan PHP ≥8.2, dependensi terkunci dan driver yang sesuai (`pgsql` untuk PostgreSQL, `mysqli` untuk MySQL/MariaDB). Image Docker bawaan memakai PostgreSQL. Gunakan grup database aktif yang sama untuk **semua perintah**, tanpa failover. Periksa database, prefix dan skema PostgreSQL secara eksplisit. Matikan debug dan pencatatan parameter SQL. Jangan berikan kredensial penyedia atau simpan keluaran sensitif.
3. Tahan pesan sebelum menyalakan layanan apa pun. Pada skema dengan `HardenWaQueue`, jalankan `php spark wa:queue-hold`. Ini memindahkan `pending` dan `processing` ke `needs_review`. Pastikan tidak ada baris aktif tersisa. Jika skema lama belum mendukungnya, pertahankan karantina dengan memblokir worker dan pengiriman. Jangan memaksakan migrasi pada target rollback. Gunakan alat yang cocok dengan skema untuk rekonsiliasi manual atau lakukan upgrade terpisah sebelum memulai worker.
4. Setelah pemuatan data dan migrasi target terakhir, jalankan simulasi. Rotasi hanya memerlukan `meeting.id` dan `meeting.start_token` (64 karakter, InnoDB pada MySQL/MariaDB), tanpa tabel SSO atau antrean. Untuk rollback, gunakan image pemulihan ini **sebelum** beralih ke kode lama yang cocok dengan skema. Jika versi mendahului `AddStartTokenToMeeting`, pastikan tidak ada rute host berbasis token sebelum melewati langkah ini.

   ```bash
   php spark zoom:rotate-host-tokens
   php spark zoom:rotate-host-tokens --apply
   ```

   Cocokkan jumlah simulasi dengan data sumber sebelum menjalankan baris kedua. `--apply` tanpa nilai mengganti semua token dalam satu transaksi, termasuk nilai berisi spasi, Zoom manual, rapat batal dan rapat lampau. `NULL` dan string kosong tetap seperti semula. Jika gagal atau jumlah berbeda, tetap tutup akses. Setiap penerapan membatalkan tautan MeetingKu `/zoom/start/` sebelumnya, **bukan URL langsung dari Zoom**. Perintah tidak menghubungi penyedia, mengubah antrean atau mengirim pesan.
5. Cabut sesi lama. Di akses admin terbatas, cocokkan identitas, hak admin, status pegawai, pemilik dan perubahan rapat sejak cadangan. Terapkan kembali pengalihan yang hilang sebelum membuka akses pengguna. Cocokkan operasi dan cabut akses langsung yang tidak sah di Zoom secara terpisah.
6. Pada skema antrean yang sesuai, jalankan `php spark wa:queue-reconcile list` lalu `list --after ID` untuk halaman berikutnya. Cocokkan setiap kiriman dengan bukti WhatsApp/GOWA, termasuk kiriman setelah cadangan. Gunakan `php spark wa:queue-reconcile confirm-sent ID` bila sudah terkirim. Biarkan hasil yang tidak pasti di `needs_review`. Bila terbukti belum terkirim dan sudah usang, gunakan `php spark wa:queue-reconcile confirm-unsent-and-cancel ID`. Pertahankan riwayat dan penanda ringkasan. Jangan hapus atau antrekan ulang pesan bertoken lama, salah penerima atau dengan revisi kedaluwarsa. Rotasi mengubah revisi notifikasi Zoom pribadi, dan worker lama belum tentu memeriksanya.
7. Periksa nomor serta penerima saat ini. Buat ulang hanya pemberitahuan yang masih diperlukan setelah memastikan hasil kirim sebelumnya. Di menu **Meeting**, buka **Meeting terjadwal** (`/upcoming`). Untuk rapat aktif yang memiliki tautan host, pilih **Detail → Salin tautan host** dan bagikan tautan terbaru hanya kepada host yang berwenang. Buka akses dengan kode yang cocok dan aman setelah pemeriksaan. Aktifkan kembali worker dan penjadwal terakhir, hanya jika antrean aman dan pesan meragukan tetap terisolasi. Jangan jalankan worker lama yang bisa mengirim ulang baris karantina.

## WhatsApp Gateway

MeetingKu memakai GOWA eksternal di `https://gowa.kaltarastats.id` dengan device ID **`Meetingku`** (peka huruf besar/kecil). Pengelolaan perangkat dan pairing dilakukan melalui [dashboard GOWA](https://gowa.kaltarastats.id/).

Env backend (lokal di `.env`, deployment di secret/env platform):

```ini
GOWA_BASE_URL=https://gowa.kaltarastats.id
GOWA_USERNAME=replace-with-gowa-basic-auth-username
GOWA_PASSWORD=replace-with-gowa-basic-auth-password
GOWA_DEVICE_ID=Meetingku
WA_DAILY_SUMMARY_GROUP_ID=120363425375670792@g.us
```

`GOWA_USERNAME` dan `GOWA_PASSWORD` wajib diisi dengan kredensial **HTTP Basic Auth GOWA**. Keduanya dikirim backend melalui autentikasi HTTP, bukan token WAHA atau API key MeetingKu. Jangan menaruh kredensial di UI, URL, log, atau request publik MeetingKu. `GOWA_BASE_URL` dan `GOWA_DEVICE_ID` memiliki default seperti contoh; konfigurasi `WAHA_*` tidak lagi digunakan. URL harus HTTPS tanpa username/password, query, atau fragment; jika server memakai base path, sertakan pada `GOWA_BASE_URL`.

Sebelum menjalankan worker, pastikan perangkat `Meetingku` sudah login dan terhubung di dashboard GOWA. MeetingKu membaca `GET /app/status` dan mengirim teks melalui `POST /send/message` dengan payload `phone` dan `message`; kedua request selalu memakai header **`X-Device-Id: Meetingku`** (atau nilai `GOWA_DEVICE_ID`). Pemilihan perangkat di browser GOWA tidak mengatur perangkat untuk worker. Status siap kirim memerlukan `is_connected=true` dan `is_logged_in=true`. ID dari `results.message_id` disimpan sebagai ID provider dalam antrean. Nomor personal menggunakan `@s.whatsapp.net` (tujuan lama `@c.us` dikonversi), sedangkan ID grup `@g.us` dipertahankan. Lihat [kontrak API resmi GOWA](https://github.com/aldinokemal/go-whatsapp-web-multidevice/blob/main/docs/openapi.yaml).

MeetingKu hanya membaca status dan mengirim teks; pengelolaan perangkat tetap di dashboard eksternal. Tautan dashboard menggunakan `<GOWA_BASE_URL>/`. Pastikan app dan worker dapat menjangkau GOWA melalui HTTPS dengan sertifikat TLS valid, dan batasi akses API/dashboard pada jaringan tepercaya/VPN atau allowlist sumber deployment.

Halaman WhatsApp menampilkan **Jadwal kirim** (`scheduled_at`, termasuk jadwal ulang setelah gagal) dan **Waktu terkirim** (`sent_at`, diisi setelah GOWA mengonfirmasi pengiriman). Tanda `–` berarti waktu belum tercatat.

Command aplikasi:

```bash
php spark wa:worker --sleep 3 --limit 20
php spark wa:daily-summary
php spark wa:daily-summary-scheduler --time 15:00 --sleep 60
```

Scheduler mengejar jadwal jika hidup kembali setelah jam mulai pada hari yang sama. Enqueue otomatis hanya sekali per tanggal kirim. `wa:daily-summary --force` menambahkan satu pesan ekstra; setelah itu run tanpa `--force` tetap tidak menggandakan ringkasan.

Gunakan `MEETING_NOTIFICATION_GROUP_ID` untuk pengumuman booking. App dan worker harus memakai nilai yang sama; scheduler dan worker juga harus memakai `WA_DAILY_SUMMARY_GROUP_ID` yang sama. Jika grup dipindah, pesan otomatis lama untuk grup sebelumnya dibatalkan. Ringkasan dari jadwal otomatis tidak dikirim setelah tanggal agendanya lewat. `--group`, `--date`, dan `--force` adalah override manual yang disengaja.

Ringkasan menyimpan tanggal agenda yang dipilih (`--date` atau besok). Worker membaca ulang agenda untuk tanggal itu sebelum setiap percobaan kirim. Rapat yang sudah dihapus, ditolak, atau dibatalkan tidak muncul di ringkasan.

Menghapus meeting membatalkan notifikasi terkait yang masih `pending`. Baris antrean tetap tercatat sebagai `cancelled`; riwayat kirim dan item `needs_review` tidak dihapus. Worker mengecek keberadaan meeting sebelum mengirim notifikasi terkait, tetapi penghapusan setelah pengecekan itu tidak menjamin pesan batal. Notifikasi pribadi lama yang tidak memiliki ID meeting tidak bisa dicocokkan otomatis.

Edit booking memperbarui pengumuman awal yang belum dikirim dan jadwal H-2-nya. Worker mengecek status dan versi booking; perubahan yang lebih baru menggantikan pemberitahuan lama. Notifikasi pribadi memakai nomor pegawai yang terdaftar saat antre dan dicek lagi sebelum kirim. Nomor yang berubah atau tidak lagi terdaftar tidak menerima tautan; pesan lama tanpa identitas yang dapat diverifikasi perlu ditinjau.

Persetujuan memperbarui status pada pengumuman H-2 yang masih antre dan mengantrekan konfirmasi pribadi jika pemohon memenuhi syarat dan memiliki nomor WhatsApp. Pencabutan akses membatalkan pesan pribadi `pending` yang terkait dengan akun tersebut, bukan pesan grup. Pesan yang sudah dikirim tidak bisa ditarik kembali. Grup tidak menerima pesan edit hanya karena persetujuan. Perubahan jadwal, ruangan, tautan Zoom, dan pembatalan tetap diumumkan jika booking sudah diumumkan. Pesan grup mengarahkan peserta ke detail meeting tanpa menyertakan tautan Zoom.

Pesan `processing` yang klaimnya kedaluwarsa (lima menit), atau yang hasil kirimnya tidak pasti, masuk `needs_review`. Worker tidak mengirimnya ulang sendiri. Dari host yang tepercaya:

```bash
php spark wa:queue-reconcile list
php spark wa:queue-reconcile show ID
php spark wa:queue-reconcile confirm-sent ID --provider-id PROVIDER_ID
php spark wa:queue-reconcile confirm-unsent-and-requeue ID
php spark wa:queue-reconcile confirm-unsent-and-cancel ID
```

Gunakan `list --after ID` untuk halaman berikutnya. Cocokkan pesan dengan riwayat WhatsApp/GOWA sebelum konfirmasi. `--provider-id` opsional; `confirm-sent` mencatat waktu rekonsiliasi, bukan waktu pengiriman yang tidak diketahui. Hentikan semua worker sebelum `confirm-unsent-and-requeue` dan jalankan hanya setelah dipastikan pesan memang belum terkirim. Biarkan item dalam `needs_review` jika hasilnya masih tidak jelas.

## Docker / Coolify

Compose memakai external network `coolify` dan env wajib dari platform deploy.

Env minimal:

```ini
APP_PROXY_FQDN=domain.example
APP_BASE_URL=https://domain.example
DB_HOST=postgres-host
DB_DATABASE=meetingku
DB_USERNAME=meetingku
DB_PASSWORD=secret
DB_DRIVER=Postgre
DB_PORT=5432
DB_SCHEMA=public
GOWA_BASE_URL=https://gowa.kaltarastats.id
GOWA_USERNAME=replace-with-gowa-basic-auth-username
GOWA_PASSWORD=replace-with-gowa-basic-auth-password
GOWA_DEVICE_ID=Meetingku
WA_DAILY_SUMMARY_GROUP_ID=120363425375670792@g.us
```

Setelah migrasi selesai (lihat [persiapan dan migrasi](#persiapan-dan-migrasi)), jalankan:

```bash
docker compose up -d --build
```

Service utama:

- `reverse-proxy` — Nginx exposed port 80.
- `meetingku-app` — PHP-FPM app.
- `meetingku-worker` — proses antrean WhatsApp.
- `meetingku-scheduler` — ringkasan harian.

Keempat service tersebut masih diperlukan dan tetap aktif setelah penghapusan API inbound. Tidak ada container tambahan yang perlu dihapus untuk perubahan ini; pertahankan volume `writable_data` dan volume/direktori auth lama.

### Upgrade perbaikan audit

1. Pastikan semua runtime memakai PHP 8.2 atau lebih baru. Siapkan backup database yang sudah diuji pulih. Batasi akses aplikasi dan hentikan worker serta scheduler lama sebelum migrasi. Jika deployment lama masih memuat `public.zip`, blokir `/public.zip` dan `/writable/` di proxy sekarang, bukan setelah build selesai. Tinjau log akses, image lama, dan riwayat Git untuk paparan; cabut sesi atau rotasi kredensial yang diduga terdampak.
2. Build image baru, jalankan migrasi dari service app, lalu recreate keempat service. Jangan jalankan penulis lama bersamaan, dan jangan menghapus volume:

   ```bash
   docker compose build
   docker compose run --rm --no-deps meetingku-app php spark migrate
   docker compose up -d --force-recreate
   ```

3. Migrasi merotasi token host untuk meeting yang belum berakhir. Pesan yang belum tuntas di antrean memakai link baru; tautan lama yang sudah dikirim tidak berlaku. Pemilik atau admin dapat membuka **Meeting terjadwal** (`/upcoming`) dari menu **Meeting**. Untuk rapat aktif yang memiliki tautan host, pilih **Detail → Salin tautan host** dan bagikan tautan baru hanya kepada host yang dituju.
4. Migrasi antrean mempertahankan riwayat dan penanda ringkasan lama. Pada MySQL, konversi tabel antrean ke InnoDB bila perlu dapat membangun ulang tabel. Periksa `/healthz`, login HTTPS, akses kalender, dan `wa:queue-reconcile list` sebelum membuka kembali akses.

**Rollback:** hentikan penulisan, worker, dan scheduler. Periksa `php spark migrate:status`, lalu kembalikan skema antrean dan indeks ke batch tepat sebelum upgrade audit. Rekonsiliasi `needs_review` sebelum berpindah karena worker lama tidak memproses status itu. Tanggal ringkasan terakhir dikembalikan ke penanda lama. Rotasi token sengaja tidak dibalik. Jangan membuka kembali versi yang menampilkan token di kalender publik atau image yang menyajikan arsip sesi. Bila memakai backup, ikuti [pemulihan database](#pemulihan-database) termasuk rotasi ulang sebelum membuka akses.

Kalender mengambil rentang hari, minggu, atau bulan yang dibuka. Daftar meeting menampilkan 20 baris per halaman; laporan CSV dan cetak mengambil seluruh hasil filter, dengan periode maksimal 366 hari. Impor pegawai menerima XLSX maksimal 2 MiB, lembar pertama, kolom A–F, dan 250 baris data. Isi NIP dan nomor HP sebagai teks.

### Upgrade pembatalan notifikasi meeting

Cadangkan database. Hentikan penulisan aplikasi, `meetingku-worker`, dan `meetingku-scheduler`. Build image baru dan jalankan `php spark migrate` dari `meetingku-app` seperti pada prosedur di atas. Migrasi membatalkan notifikasi `pending` yang ID meeting-nya sudah tidak ada dan mengisi tanggal agenda dari ringkasan lama yang belum tuntas. Jika migrasi melaporkan tanggal yang tidak valid, periksa baris antrean dengan ID yang disebutkan sebelum mencoba lagi. Nyalakan layanan dari image baru hanya setelah migrasi berhasil.

**Rollback:** hentikan penulisan aplikasi, worker, dan scheduler lagi. Kembalikan hanya migrasi `KeepWaNotificationsCurrent` dan gunakan kode versi sebelumnya. Status `cancelled` tetap dipertahankan. Worker lama mengirim teks ringkasan yang tersimpan tanpa menyusun ulang agenda; tinjau pesan yang masih antre dan rekonsiliasi `needs_review` sebelum menyalakannya lagi.

### Upgrade konsistensi booking, Zoom, dan antrean

Cadangkan database, hentikan penulisan app, worker, dan scheduler, lalu jalankan `php spark migrate` dari image baru sebelum membuat ulang keempat service. Migrasi menambah metadata penerima dan versi booking pada antrean serta tabel operasi Zoom yang belum selesai. Pengguna dengan sesi dari versi lama harus login ulang. Halaman edit yang lama perlu dimuat ulang.

Pada meeting Online atau Hybrid yang sudah disetujui dan belum berakhir, admin bisa memilih **Kirim Zoom** jika belum ada ID meeting Zoom. Jika sudah ada tautan manual tanpa ID (misalnya `https://zoom.us/my/nama-ruangan`), pilih **Buat dan kirim** untuk menggantinya dengan tautan sesi baru atau **Batal** untuk mempertahankannya.

Jika Zoom belum selesai dibuat, disinkronkan, atau dihapus, lihat operasi yang tertunda dari host tepercaya:

```bash
php spark zoom:reconcile list
php spark zoom:reconcile retry ID
php spark zoom:reconcile confirm-not-created ID
php spark zoom:reconcile confirm-created ID ZOOM_ID
```

Jika akses dicabut saat Zoom membuat sesi, MeetingKu tidak menyimpan tautannya. Periksa operasi lewat `php spark zoom:reconcile list` sebelum mencoba lagi.

`retry` memakai jadwal terbaru atau menuntaskan penghapusan jika tidak ada booking yang memakai sesi itu. Command tidak mengulangi pembuatan Zoom yang belum jelas hasilnya. Cocokkan penanda agenda pada dashboard Zoom sebelum memilih hasil pembuatan. Link tersimpan atau notifikasi masuk antrean belum berarti WhatsApp dikirim; konfirmasi pengiriman terlihat di antrean.

**Rollback:** hentikan penulis dan layanan belakang layar. Selesaikan operasi Zoom yang tertunda sebelum menghapus tabelnya; menyimpan backup saja tidak menyelesaikan efek di Zoom. Tahan dan tinjau pesan WhatsApp sebelum menyalakan worker versi sebelumnya karena worker itu tidak memiliki pengecekan penerima dan versi booking. Bila menggunakan backup, ikuti [pemulihan database](#pemulihan-database).

### Penghapusan API inbound dan API key MeetingKu

**Breaking change:** seluruh API inbound meeting, ruangan, dan pesan/antrean WhatsApp beserta pengelolaan key MeetingKu telah dihapus. Endpoint lama tidak dijadikan publik tanpa autentikasi dan tidak memiliki pengganti publik. Hentikan integrasi pemanggil API lama sebelum upgrade. UI CRUD meeting/ruangan, Zoom, notifikasi internal, status/dashboard GOWA, antrean/riwayat, worker, scheduler, dan `/healthz` tetap tersedia.

1. Jadwalkan maintenance dan hentikan penulisan melalui UI serta proses worker/scheduler sementara. Backup database lengkap (schema dan data) sebelum migrasi; simpan backup secara aman di luar repository. Pastikan backup dapat dipulihkan, termasuk tabel `wa_api_keys` dan relasi antrean lama. Jangan commit dump atau kredensial.
2. Deploy kode/image baru tanpa menjalankan kode lama bersamaan saat schema berubah. Jalankan migrasi menggunakan konfigurasi database target:

   ```bash
   php spark migrate
   ```

   Untuk Compose, setelah image baru dibangun, jalankan migrasi dari service app dengan environment deployment:

   ```bash
   docker compose build
   docker compose run --rm --no-deps meetingku-app php spark migrate
   docker compose up -d --force-recreate
   ```

3. Migrasi baru `2026-10-23-000001_RemoveWhatsappApiKeys.php` menghapus foreign key `wa_message_queue.api_key_id`, kolom tersebut, lalu tabel `wa_api_keys`. Baris antrean/riwayat, status retry, dan `wa_settings` dipertahankan. Kredensial key dan asosiasi key ke antrean yang dihapus **tidak dapat dipulihkan tanpa backup pra-migrasi**. Simpan `GOWA_USERNAME` dan `GOWA_PASSWORD` di secret/env platform untuk pengiriman outbound dan pembacaan status GOWA.
4. Aktifkan kembali akses UI dan keempat service. Periksa login/CRUD, halaman WhatsApp, pemrosesan antrean, scheduler, dan `/healthz` setelah deployment. Penghapusan API tidak memerlukan penghapusan container atau volume.

**Rollback:** `down()` migrasi hanya membuat ulang schema key kosong dan kolom/FK antrean yang nullable; tidak mengembalikan key maupun asosiasi sebelumnya. Rollback schema saja juga tidak mengembalikan route API yang dihapus. Untuk pemulihan penuh, ikuti [pemulihan database](#pemulihan-database) dengan backup pra-upgrade dan kode yang cocok. Simpan volume auth/session; jangan gunakan `down -v` atau volume pruning.

### Migrasi dari WAHA ke GOWA

1. Pastikan device ID `Meetingku` sudah login dan terhubung di dashboard GOWA. Sesi/auth WAHA tidak dipindahkan oleh aplikasi.
2. Hentikan worker sementara dan tunggu pengiriman aktif selesai. Ganti `WAHA_*` dengan `GOWA_BASE_URL`, `GOWA_USERNAME`, `GOWA_PASSWORD`, dan `GOWA_DEVICE_ID` di secret/env platform. Terapkan nilai yang sama pada app dan worker. Pergantian provider sendiri tidak memerlukan migrasi database; jika penghapusan API/key belum diterapkan, migrasi terpisah di atas **tetap wajib**. Antrean, riwayat, dan retry/backoff tetap dipakai. Jangan menjalankan worker WAHA dan GOWA bersamaan pada antrean yang sama.
3. Rebuild/recreate app dan worker agar kode dan environment baru dimuat. Worker merupakan proses panjang; restart/recreate wajib setelah perubahan konfigurasi (restart saja tidak menerapkan environment Compose yang berubah):

   ```bash
   docker compose up -d --build --force-recreate meetingku-app meetingku-worker
   ```

   Tidak perlu menghapus container gateway eksternal atau volume. Pertahankan keempat service Compose. Jika orphan `wa-sender` dari cutover Baileys terdahulu masih ada, tinjau daftar orphan sebelum menghentikan/menghapus hanya orphan tersebut dan simpan volume/direktori auth lama. Jangan gunakan `down -v` atau volume pruning.
4. Pastikan halaman WhatsApp menampilkan `CONNECTED` untuk device ID `Meetingku`, kemudian periksa pemrosesan antrean dan scheduler. Pengiriman nyata harus diverifikasi pada lingkungan deployment dengan kredensial GOWA. Untuk rollback provider, hentikan worker GOWA, kembalikan kode/konfigurasi WAHA yang sesuai, dan rekonsiliasi pesan yang sudah terkirim sebelum memulai antrean kembali.


### Healthcheck Coolify

Compose mendeklarasikan healthcheck untuk `reverse-proxy` dan `meetingku-app`:

- `GET /healthz` pada port `80` mengembalikan HTTP `200` dengan body `ok` setelah request melewati Nginx, PHP-FPM, dan bootstrap CodeIgniter. Endpoint publik ini tidak memerlukan login dan tidak memeriksa database atau koneksi WhatsApp.
- `reverse-proxy` memanggil endpoint tersebut setiap 30 detik, dengan timeout 5 detik, masa startup 30 detik, dan 3 kegagalan sebelum `unhealthy`.
- `meetingku-app` memeriksa listener PHP-FPM di port `9000`; reverse proxy menunggu status `healthy` sebelum mulai. Pemeriksaan HTTP pada reverse proxy tetap menjadi bukti bahwa aplikasi dapat melayani request.
- Worker dan scheduler menonaktifkan healthcheck PHP-FPM bawaan image karena keduanya menjalankan proses CLI, bukan FPM. Statusnya tetap berbasis proses; healthcheck ini tidak mengklaim kesehatan pemrosesan antrean.

Setelah perubahan, rebuild dan recreate service di Coolify agar konfigurasi healthcheck diterapkan. Jika menggunakan pengaturan HTTP healthcheck Coolify, pilih method `GET`, path `/healthz`, port `80`, dan expected status `200` pada service `reverse-proxy`. Jangan arahkan probe HTTP ke port FastCGI `9000`.

Verifikasi di server deployment:

```bash
docker compose config --quiet
docker compose up -d --build --force-recreate
docker compose ps
docker compose exec reverse-proxy wget -q -O - http://127.0.0.1/healthz
```

Output probe yang diharapkan: `ok`. `unhealthy` tidak otomatis me-restart container; restart policy `unless-stopped` berlaku saat proses container berhenti.

### Menara restart sebelum sinkronisasi

Jika log `meetingku-menara` hanya berisi `""` tanpa header CodeIgniter, periksa apakah Spark bisa mulai. Pada image lama, `writable/cache` bisa tidak ada atau tidak bisa ditulis. Menara memakai direktori lokal container, bukan volume `writable_data` yang berisi sesi dan unggahan aplikasi. Pemeriksaan berikut tidak menjalankan sinkronisasi:

```bash
docker compose --profile menara run --rm --no-deps --user www-data meetingku-menara php spark list --simple
```

Setelah memperbarui Dockerfile, **build ulang image dan buat ulang container** di Coolify. Restart image lama saja tidak cukup. Jika memakai Compose langsung, dari direktori deployment dengan konfigurasi yang sama:

```bash
docker compose --profile menara up -d --build --no-deps --force-recreate meetingku-menara
docker compose --profile menara ps meetingku-menara
docker compose --profile menara logs --tail=30 meetingku-menara
```

Pastikan `menara:scheduler` muncul saat menjalankan pemeriksaan Spark, status container tetap `running`, dan waktu sinkronisasi terakhir di **Pengaturan SSO** bertambah. Jika header muncul disertai pesan gagal sinkronisasi, periksa migrasi, koneksi database, dan izin `pegawai:read` tanpa mencetak kunci atau mengaktifkan mode debug produksi.

## Import Data MySQL ke PostgreSQL

Gunakan saat aplikasi lama masih memakai MySQL dan deployment baru memakai PostgreSQL. Jalankan migrasi PostgreSQL dulu agar schema target tersedia, lalu import data dari dump MySQL.

Untuk dump yang dibuat sebelum upgrade audit, impor dengan skema/kode sumber yang sesuai terlebih dahulu, lalu jalankan migrasi audit pada data hasil impor sebelum membuka akses atau memulai worker/scheduler. Ini memastikan token lama dirotasi dan penanda ringkasan lama terbawa.

1. Buat dump data dari server MySQL lama:

   ```bash
   mysqldump --no-create-info --complete-insert --skip-triggers --single-transaction \
     -u USER -p DATABASE_NAME > mysql-data.sql
   ```

2. Jalankan migrasi di PostgreSQL target:

   ```bash
   php spark migrate
   ```

3. Pastikan `.env` target PostgreSQL sudah benar. Command memakai konfigurasi database CodeIgniter dari `.env`:

   ```ini
   database.defaultGroup = default
   database.default.hostname = HOST
   database.default.database = meetingku
   database.default.username = meetingku_user
   database.default.password = PASSWORD
   database.default.DBDriver = Postgre
   database.default.port = 5432
   database.default.schema = public
   ```

4. Cek isi dump tanpa menulis ke DB:

   ```bash
   php spark db:import-mysql-dump \
     --file mysql-data.sql \
     --dry-run
   ```

5. Import ke PostgreSQL sesuai `.env`:

   ```bash
   php spark db:import-mysql-dump \
     --file mysql-data.sql \
     --tables pegawai,ruangan,meeting,wa_settings,wa_message_queue,wa_daily_summary_runs \
     --truncate
   ```

   Jika ingin memakai group selain default:

   ```bash
   php spark db:import-mysql-dump --file mysql-data.sql --group production \
     --tables pegawai,ruangan,meeting,wa_settings,wa_message_queue,wa_daily_summary_runs --truncate
   ```

Catatan:

- Tabel lama `wa_api_keys` tidak diimpor dan `wa_message_queue.api_key_id` diabaikan. Backup lama tetap sensitif.
- `--truncate` membutuhkan daftar tabel pengganti yang eksplisit. Hentikan app, worker, dan scheduler lebih dulu. Gunakan `--empty-tables` hanya untuk tabel yang dipastikan kosong di snapshot. Untuk dump sebelum tabel penanda ringkasan tersedia, gunakan `--legacy-summary-runs` dengan `wa_settings`, `wa_message_queue`, dan `wa_daily_summary_runs` dalam daftar.
- Untuk `--truncate` pada `pegawai`, gunakan target yang baru dimigrasi, tanpa penetapan admin darurat, dengan SSO, pembaruan identitas dan kedua pilihan otomatisasi unit nonaktif. Pastikan migrasi `AddMenaraUnitPolicy` sudah diterapkan. Tanpa `--truncate`, impor `pegawai` juga ditolak jika ID admin darurat tidak menunjuk ke akun yang ada. Pembatasan ini tidak berlaku untuk `--dry-run` atau impor tabel lain saja.
- Setelah pemulihan, cabut sesi lama, verifikasi identitas, tetapkan dan uji admin darurat, lalu periksa kembali tautan, status akses, penanda khusus SSO dan hak admin sebelum mengaktifkan kembali SSO atau otomatisasi.
- Jika `INSERT` rapat lama tidak menyertakan kolom `created_by` dan target sudah memilikinya, impor memakai `pegawai_id` sebagai pembuat awal. Nilai `created_by` yang disertakan (termasuk `NULL`) tetap berlaku. Tidak ada migrasi tambahan untuk mengubah rapat yang sudah tersimpan.
- ID lama dipertahankan. Baris `pending` atau `processing` dari dump masuk `needs_review`. Impor tidak menyalakan worker atau scheduler. Ikuti [pemulihan database](#pemulihan-database) dan rotasi token setiap kali memulihkan rapat, sekalipun target sudah dimigrasi. Pastikan grup aktif Spark sama dengan target impor `--group`.
- Target database dan schema mengikuti grup CodeIgniter; tidak perlu menulis password di command.
- Jangan commit file dump SQL; simpan sementara di server lalu hapus setelah import.

## Testing

```bash
composer test
```

Atau:

```bash
vendor/bin/phpunit -c phpunit.xml.dist
```

## API Inbound Dihapus

API meeting, ruangan, dan pesan WhatsApp serta penerbitan/pengelolaan API key MeetingKu telah dihapus sepenuhnya, bukan dibuka tanpa autentikasi. Gunakan UI yang memerlukan login untuk pengelolaan aplikasi. [API.md](API.md) kini hanya berisi pemberitahuan penghentian; lihat [prosedur upgrade dan rollback](#penghapusan-api-inbound-dan-api-key-meetingku) sebelum deployment. Integrasi outbound GOWA memakai HTTP Basic Auth backend.

## Catatan Keamanan

- Jangan commit `.env`, session, log, cache, zip build, atau kredensial deploy.
- Public webroot harus `public/`, bukan root project.
- `GOWA_USERNAME` dan `GOWA_PASSWORD` adalah kredensial outbound backend; rotasi jika terekspos dan jangan tampilkan di browser, URL, atau log.
- Pastikan `writable/` bisa ditulis runtime tetapi tidak dipublikasikan langsung.
