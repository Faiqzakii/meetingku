<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover, interactive-widget=resizes-content">
    <meta name="color-scheme" content="light">
    <meta name="theme-color" content="#ffffff">
    <meta name="referrer" content="strict-origin-when-cross-origin">
    <title>Masuk ke MeetingKu</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&amp;family=Manrope:wght@700;800&amp;display=swap" rel="stylesheet">
    <link href="<?= esc(base_url('css/buttons.css'), 'attr') ?>" rel="stylesheet">
    <style>
        * { box-sizing: border-box; }
        body {
            --ink: #152337;
            --button-primary: #c2410c;
            --button-primary-hover: #a6360a;
            --button-primary-active: #8c2e08;
            --display: Manrope, Inter, system-ui, sans-serif;
            margin: 0;
            display: grid;
            grid-template-columns: 45.7% minmax(0, 1fr);
            min-height: 100vh;
            min-height: 100dvh;
            background: white;
            color: var(--ink);
            font: .9375rem/1.4 Inter, system-ui, sans-serif;
        }
        .identity {
            overflow: hidden;
            position: relative;
            padding: clamp(40px, 8.3vh, 78px) 5.3vw;
            color: white;
            background: var(--ink);
        }
        .identity strong { font: 800 2rem/1.4 var(--display); }
        .identity p {
            margin: clamp(34px, 8.4vh, 79px) 0 clamp(24px, 5.7vh, 54px);
            font: 800 clamp(2.5rem, 4.52vw, 4.0625rem)/1.2 var(--display);
            letter-spacing: -.55px;
        }
        .identity span { font-size: 1.25rem; color: #dfe3e6; }
        .rings { position: absolute; bottom: 0; right: 0; width: min(63%, 44.1vh, 414px); }
        main {
            place-self: center;
            width: min(100%, 464px);
            padding: 36px 24px clamp(36px, 13vh, 122px);
            overflow-wrap: anywhere;
        }
        main:has(details[open]) { padding-bottom: clamp(36px, 16vh, 152px); }
        .brand { display: flex; align-items: center; gap: 12px; font: 800 1.5rem/1.3 var(--display); }
        svg { fill: none; stroke: currentColor; stroke-width: 2; stroke-linecap: round; stroke-linejoin: round; }
        .brand svg { background: var(--button-primary); color: white; padding: 9px; border-radius: 12px; }
        h1 { font: 800 2rem/1.4 var(--display); letter-spacing: -.55px; margin: 32px 0 14px; }
        .intro { margin: 0 0 31px; color: #506077; }
        .intro strong { display: block; margin-top: 4px; color: var(--ink); }
        .alert { border-radius: 10px; padding: 14px 16px; margin-bottom: 20px; }
        [role="alert"] { background: #fef2f2; color: #991b1b; }
        [role="status"] { background: #ecfdf5; color: #166534; }
        .login-submit { width: 100%; min-height: 52px; font-size: inherit; border-radius: 12px; }
        details { border-top: 1px solid #dfe3e6; margin-top: 32px; padding-top: 15px; }
        summary { display: flex; align-items: center; gap: 16px; padding: 8px; min-height: 52px; cursor: pointer; font-weight: 600; }
        summary::-webkit-details-marker { display: none; }
        summary:hover { color: var(--button-primary); }
        summary::after { content: ''; margin: 0 4px 4px auto; width: 9px; height: 9px; border: solid currentColor; border-width: 0 2px 2px 0; transform: rotate(45deg); }
        details[open] summary::after { transform: rotate(225deg); margin-block: 4px 0; }
        form {
            --button-primary: var(--ink);
            --button-primary-hover: #263d59;
            --button-primary-active: #0c1726;
            margin-top: 7px;
        }
        .field { position: relative; margin-bottom: 20px; }
        label { display: block; margin-bottom: 6px; font-weight: 600; font-size: .875rem; }
        input { color: inherit; width: 100%; border: 1px solid #a7b2bf; border-radius: 10px; font: inherit; font-size: 1rem; padding: 0 14px; min-height: 48px; }
        input::placeholder { color: #657386; }
        :focus-visible { outline: 2px solid #c2410c; outline-offset: 2px; }
        #password { padding-right: 54px; }
        .password-toggle { position: absolute; right: 3px; bottom: 2px; padding: 0; width: 44px; height: 44px; color: #506077; }
        .password-toggle[aria-pressed="false"] path { display: none; }
        #capsHint { display: block; color: #92400e; margin-bottom: 12px; }
        #capsHint:empty { display: none; }
        @media (max-width: 880px) {
            body { grid-template-columns: minmax(0, 1fr); }
            .identity { display: none; }
            h1 { font-size: 1.6875rem; margin-bottom: 21px; }
            main:has(details:not([open])) { padding-bottom: clamp(36px, 26vh, 222px); }
            main:has(details[open]) { padding-bottom: 42px; }
        }
    </style>
</head>
<body>
<div class="identity" aria-hidden="true">
    <strong>MeetingKu</strong>
    <p>Jadwal<br>pertemuan</p>
    <span>Ruangan dan agenda rapat</span>
    <svg class="rings" viewBox="0 0 414 404">
        <g stroke="#485971">
            <?php for ($radius = 211; $radius <= 403; $radius += 32): ?>
                <circle cx="406" cy="404" r="<?= $radius ?>"/>
            <?php endfor; ?>
        </g>
        <circle cx="182" cy="206" r="14" fill="#ff5b18" stroke="none"/>
    </svg>
</div>
<main>
    <div class="brand">
        <svg width="44" height="44" viewBox="0 0 24 24" aria-hidden="true">
            <rect x="3" y="5" width="18" height="16" rx="3"/>
            <path d="M8 3v4m8-4v4M3 10h18m-12 5 2 2 4-4"/>
        </svg>
        MeetingKu
    </div>
    <h1>Masuk ke MeetingKu</h1>
    <?php if ($ssoEnabled): ?>
        <p class="intro">Gunakan akun pegawai melalui SSO di <strong>accounts.kaltarastats.id</strong></p>
    <?php endif; ?>
    <?php if ($error = $ssoError ?? session()->getFlashdata('error')): ?>
        <div class="alert" role="alert">
            <?php foreach ((array) $error as $message): ?>
                <div><?= esc($message) ?></div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
    <?php if ($loggedOut || session()->getFlashdata('success')): ?>
        <div class="alert" role="status"><?= $loggedOut ? 'Anda sudah keluar dari MeetingKu.' : esc(session()->getFlashdata('success')) ?></div>
    <?php endif; ?>
    <?php if ($ssoEnabled): ?>
        <a class="btn btn-primary login-submit" href="<?= site_url('sso/start') ?>">Masuk dengan Accounts</a>
        <details <?= session()->getFlashdata('local_attempt') ? 'open' : '' ?>>
            <summary>
                <svg width="16" height="20" viewBox="0 0 16 20" aria-hidden="true">
                    <rect x="1" y="8" width="14" height="11" rx="2"/><path d="M4 8V5a4 4 0 0 1 8 0v3m-4 5v2"/>
                </svg>
                Login sebagai admin
            </summary>
    <?php endif; ?>
    <form action="<?= site_url('auth/login') ?>" method="post" id="loginForm">
        <?= csrf_field() ?>
        <div class="field">
            <label for="username">Username</label>
            <input id="username" name="username" type="text" required minlength="3" maxlength="50"
                   placeholder="Masukkan username" value="<?= esc(session()->getFlashdata('login_username') ?? '', 'attr') ?>"
                   autocomplete="username" autocapitalize="none" autocorrect="off" enterkeyhint="next">
        </div>
        <div class="field">
            <label for="password">Kata sandi</label>
            <input id="password" name="password" type="password" required minlength="3" maxlength="100"
                   placeholder="Masukkan kata sandi" autocomplete="current-password" enterkeyhint="go">
            <button type="button" class="btn btn-ghost password-toggle" id="togglePassword" aria-label="Tampilkan kata sandi" aria-pressed="false">
                <svg width="22" height="22" viewBox="0 0 24 24" aria-hidden="true">
                    <ellipse cx="12" cy="12" rx="10" ry="7"/><circle cx="12" cy="12" r="3"/><path d="M3 3l18 18"/>
                </svg>
            </button>
        </div>
        <small id="capsHint" aria-live="polite"></small>
        <button type="submit" class="btn btn-primary login-submit"><?= $ssoEnabled ? 'Masuk sebagai admin' : 'Masuk' ?></button>
    </form>
    <?php if ($ssoEnabled): ?></details><?php endif; ?>
</main>
<script>
    const password = document.getElementById('password');
    const toggle = document.getElementById('togglePassword');
    const hint = document.getElementById('capsHint');
    toggle.addEventListener('click', () => {
        const show = password.type === 'password';
        password.type = show ? 'text' : 'password';
        toggle.setAttribute('aria-pressed', String(show));
    });
    function updateCaps(event) {
        hint.textContent = event.getModifierState('CapsLock') ? 'Caps Lock aktif' : '';
    }
    password.addEventListener('keydown', updateCaps);
    password.addEventListener('keyup', updateCaps);
    password.addEventListener('blur', () => { hint.textContent = ''; });
</script>
</body>
</html>
