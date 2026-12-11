<?php
/**
 * Login — clean, fokus, aksen oranye.
 */
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover, interactive-widget=resizes-content">
    <meta name="color-scheme" content="light">
    <meta name="theme-color" content="#fffefb">
    <meta name="referrer" content="strict-origin-when-cross-origin">
    <title>Login — MeetingKU</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=Plus+Jakarta+Sans:wght@500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet" integrity="sha384-t1nt8BQoYMLFN5p42tRAtuAAFQaCQODekUVeKKZrEnEyp4H2R0RHFz0KWpmj7i8g" crossorigin="anonymous" referrerpolicy="no-referrer">
    <link href="<?= esc(base_url('css/buttons.css'), 'attr') ?>" rel="stylesheet">

    <style>
        @font-face {
            font-family: 'Inter Fallback';
            src: local('Arial');
            size-adjust: 107%;
            ascent-override: 90%;
            descent-override: 22%;
            line-gap-override: 0%;
        }
        @font-face {
            font-family: 'Plus Jakarta Sans Fallback';
            src: local('Arial');
            size-adjust: 105%;
            ascent-override: 93%;
            descent-override: 24%;
            line-gap-override: 0%;
        }
        :root {
            --canvas: #fffefb;
            --canvas-soft: #f8f4f0;
            --surface: #ffffff;
            --ink: #0f172a;
            --body: #475569;
            --mute: #94a3b8;
            --border: #e2e8f0;
            --border-strong: #cbd5e1;
            --primary: #ff4f00;
            --primary-soft: #fff1ea;
            --primary-ring: rgba(255, 79, 0, .35);
            --danger: #dc2626;
            --danger-soft: #fee2e2;
            --success: #16a34a;
            --success-soft: #dcfce7;
            --radius-md: 12px;
            --radius-lg: 16px;
            --shadow-1: 0 1px 2px rgba(15, 23, 42, .04);
            --shadow-3: 0 14px 30px rgba(15, 23, 42, .08), 0 4px 10px rgba(15, 23, 42, .04);
            --shadow-focus: 0 0 0 3px var(--primary-ring);
            --font-display: 'Plus Jakarta Sans', 'Plus Jakarta Sans Fallback', 'Inter', 'Inter Fallback', system-ui, sans-serif;
            --font-body: 'Inter', 'Inter Fallback', system-ui, -apple-system, sans-serif;
        }

        *, *::before, *::after { box-sizing: border-box; }
        html, body { margin: 0; padding: 0; }
        html {
            scrollbar-gutter: stable;
            -webkit-tap-highlight-color: transparent;
            -webkit-text-size-adjust: 100%;
            overscroll-behavior-x: none;
        }
        :is(.fas, .far, .fab, .fa-solid, .fa-regular, .fa-brands) {
            display: inline-block;
            min-width: 1em;
            text-align: center;
        }
        body {
            font-family: var(--font-body);
            color: var(--ink);
            background:
                radial-gradient(circle at 18% 12%, rgba(255, 79, 0, .12), transparent 32rem),
                radial-gradient(circle at 82% 88%, rgba(255, 79, 0, .08), transparent 28rem),
                linear-gradient(180deg, var(--canvas) 0%, var(--canvas-soft) 100%);
            min-height: 100dvh;
            overscroll-behavior-x: none;
            display: grid;
            place-items: center;
            padding:
                calc(24px + env(safe-area-inset-top, 0px))
                calc(24px + env(safe-area-inset-right, 0px))
                calc(24px + env(safe-area-inset-bottom, 0px))
                calc(24px + env(safe-area-inset-left, 0px));
            -webkit-font-smoothing: antialiased;
        }
        button, a, [role="button"] { touch-action: manipulation; }
        @media (pointer: coarse) {
            input, textarea, select { font-size: 16px; }
        }

        .login-shell { width: 100%; max-width: 420px; }

        .login-brand {
            display: inline-flex; align-items: center; gap: 10px;
            margin-bottom: 24px;
            opacity: 1;
            transform: translateY(0);
            transition: opacity 260ms var(--ease-out), transform 260ms var(--ease-out);
        }
        @starting-style {
            .login-brand { opacity: 0; transform: translateY(6px); }
        }
        .login-brand-mark {
            width: 38px; height: 38px;
            background: var(--primary);
            color: #fff;
            border-radius: 10px;
            display: inline-flex; align-items: center; justify-content: center;
            font-size: 1rem;
        }
        .login-brand-name {
            font-family: var(--font-display);
            font-weight: 800; font-size: 1.05rem; color: var(--ink);
            letter-spacing: -.01em;
        }

        .login-card {
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: var(--radius-lg);
            box-shadow: var(--shadow-3);
            padding: 32px;
            opacity: 1;
            transform: translateY(0) scale(1);
            transition: opacity 280ms var(--ease-out) 45ms, transform 280ms var(--ease-out) 45ms;
        }
        @starting-style {
            .login-card { opacity: 0; transform: translateY(10px) scale(.985); }
        }
        .login-title {
            font-family: var(--font-display);
            font-size: 1.5rem; font-weight: 700;
            color: var(--ink); margin: 0 0 4px;
            letter-spacing: -.01em;
        }
        .login-subtitle {
            font-size: .9rem; color: var(--body); margin: 0 0 24px;
        }

        .alert {
            display: flex; align-items: flex-start; gap: 10px;
            padding: 12px 14px;
            border-radius: var(--radius-md);
            border: 1px solid var(--border);
            font-size: .85rem;
            margin-bottom: 18px;
        }
        .alert i { margin-top: 2px; }
        .alert-error  { background: var(--danger-soft);  border-color: #fecaca; color: #7f1d1d; }
        .alert-error i { color: var(--danger); }
        .alert-success { background: var(--success-soft); border-color: #bbf7d0; color: #14532d; }
        .alert-success i { color: var(--success); }
        .alert ul { margin: 0; padding-left: 18px; }

        .field { display: flex; flex-direction: column; gap: 6px; margin-bottom: 14px; }
        .field-label {
            font-size: .8125rem; font-weight: 600; color: var(--ink);
        }
        .field-control { position: relative; }
        .field-control i.lead {
            position: absolute; top: 50%; left: 14px; transform: translateY(-50%);
            color: var(--mute); font-size: .9rem; pointer-events: none;
        }
        .field-control input {
            width: 100%;
            padding: 12px 14px 12px 40px;
            min-height: 44px;
            background: var(--surface);
            color: var(--ink);
            border: 1px solid var(--border-strong);
            border-radius: var(--radius-md);
            font: inherit; font-size: .9rem;
        }
        .field-control input:focus {
            outline: none;
            border-color: var(--primary);
            box-shadow: var(--shadow-focus);
        }
        .field-control input.has-toggle {
            padding-inline-end: calc(max(36px, var(--control-target)) + 12px);
        }
        .password-toggle {
            position: absolute; top: 50%; inset-inline-end: 6px; translate: 0 -50%;
        }

        .caps-hint {
            display: inline-flex; align-items: center; gap: 6px;
            min-height: 1.25rem;
            margin-top: 2px;
            font-size: .75rem; color: var(--warning, #d97706);
            visibility: hidden;
            opacity: 0;
            transform: translateY(-4px);
            transition: opacity 120ms var(--ease-out), transform 120ms var(--ease-out), visibility 0s linear 120ms;
        }
        .caps-hint.is-on {
            visibility: visible;
            opacity: 1;
            transform: translateY(0);
            transition: opacity 160ms var(--ease-out), transform 160ms var(--ease-out), visibility 0s linear 0s;
        }

        .login-submit { width: 100%; min-block-size: 46px; }

        .login-footer {
            margin-top: 24px;
            text-align: center;
            font-size: .75rem; color: var(--mute);
        }

        /* Center alert (form validation) */
        .center-alert-backdrop {
            position: fixed; inset: 0; z-index: 10000;
            background: rgba(15, 23, 42, .55);
            display: flex; align-items: center; justify-content: center;
            padding: 1rem;
            opacity: 1;
            transition: opacity 150ms var(--ease-out);
        }
        @starting-style {
            .center-alert-backdrop { opacity: 0; }
        }
        .center-alert-backdrop.is-hiding { opacity: 0; pointer-events: none; }
        .center-alert {
            background: var(--surface);
            border-radius: var(--radius-md);
            box-shadow: var(--shadow-3);
            border: 1px solid var(--border);
            border-top: 4px solid #d97706;
            max-width: 420px; width: 100%;
            padding: 22px 24px 18px;
            opacity: 1;
            transform: translateY(0) scale(1);
            transition: opacity 180ms var(--ease-out), transform 180ms var(--ease-out);
        }
        @starting-style {
            .center-alert { opacity: 0; transform: translateY(6px) scale(.97); }
        }
        .center-alert-backdrop.is-hiding .center-alert {
            opacity: 0;
            transform: translateY(6px) scale(.97);
            transition-duration: 140ms;
        }
        .center-alert.is-error { border-top-color: var(--danger); }
        .center-alert h5 {
            display: flex; align-items: center; gap: 10px;
            font-size: 1rem; font-weight: 700; color: var(--ink);
            margin: 0 0 8px;
        }
        .center-alert h5 i { color: #d97706; font-size: 1.15rem; }
        .center-alert.is-error h5 i { color: var(--danger); }
        .center-alert p { color: var(--body); font-size: .875rem; line-height: 1.5; margin: 0 0 16px; }
        .center-alert ul { margin: 6px 0 14px; padding-left: 18px; color: var(--body); font-size: .85rem; line-height: 1.55; }
        .center-alert ul li { margin-bottom: 2px; }
        .center-alert .actions { display:flex; justify-content:flex-end; gap:8px; }

        @media (prefers-reduced-motion: reduce) {
            .login-brand,
            .login-card,
            .caps-hint,
            .caps-hint.is-on,
            .center-alert,
            .center-alert-backdrop.is-hiding .center-alert {
                transform: none;
                transition: opacity 120ms ease;
            }
            .caps-hint {
                transition: opacity 120ms ease, visibility 0s linear 120ms;
            }
            .caps-hint.is-on {
                transition: opacity 120ms ease, visibility 0s linear 0s;
            }
            @starting-style {
                .login-brand,
                .login-card,
                .center-alert { transform: none; }
            }
            .center-alert-backdrop { transition: opacity 120ms ease; }
        }
        .sr-only { position: absolute; width: 1px; height: 1px; padding: 0; margin: -1px; overflow: hidden; clip: rect(0,0,0,0); white-space: nowrap; border: 0; }
    </style>
</head>
<body>
<main class="login-shell" role="main">
    <div class="login-brand" aria-label="MeetingKU">
        <span class="login-brand-mark"><i class="fas fa-calendar-check" aria-hidden="true"></i></span>
        <span class="login-brand-name">MeetingKU</span>
    </div>

    <section class="login-card" aria-labelledby="loginHeading">
        <h1 id="loginHeading" class="login-title">Selamat datang kembali</h1>
        <p class="login-subtitle">Masuk untuk mengelola agenda dan ruangan.</p>

        <?php if (session()->getFlashdata('error')): ?>
            <div class="alert alert-error" role="alert">
                <i class="fas fa-circle-exclamation" aria-hidden="true"></i>
                <div>
                    <?php
                        $error = session()->getFlashdata('error');
                        if (is_string($error)) {
                            echo esc($error);
                        } elseif (is_array($error)) {
                            echo '<ul>';
                            foreach ($error as $err) {
                                echo '<li>' . esc($err) . '</li>';
                            }
                            echo '</ul>';
                        }
                    ?>
                </div>
            </div>
        <?php endif; ?>

        <?php if (session()->getFlashdata('success')): ?>
            <div class="alert alert-success" role="status">
                <i class="fas fa-circle-check" aria-hidden="true"></i>
                <div><?= esc(session()->getFlashdata('success')) ?></div>
            </div>
        <?php endif; ?>

        <form action="<?= base_url('auth/login') ?>" method="POST" id="loginForm" novalidate>
            <?= csrf_field() ?>

            <div class="field">
                <label for="username" class="field-label">Username</label>
                <div class="field-control">
                    <i class="fas fa-user lead" aria-hidden="true"></i>
                    <input id="username" name="username" type="text" required
                           placeholder="Masukkan username"
                           minlength="3" maxlength="50"
                           data-rule-label="Username"
                           data-rule-min="3" data-rule-max="50"
                           value="<?= esc(old('username'), 'attr') ?>"
                           autocomplete="username" autocapitalize="none" autocorrect="off" enterkeyhint="next">
                </div>
            </div>

            <div class="field">
                <label for="password" class="field-label">Password</label>
                <div class="field-control">
                    <i class="fas fa-lock lead" aria-hidden="true"></i>
                    <input id="password" name="password" type="password" required
                           class="has-toggle"
                           minlength="3" maxlength="100"
                           data-rule-label="Password"
                           data-rule-min="3" data-rule-max="100"
                           placeholder="Masukkan password"
                           autocomplete="current-password" enterkeyhint="go">
                    <button type="button" class="btn btn-ghost btn-icon password-toggle" id="togglePassword"
                            aria-label="Tampilkan password" aria-pressed="false">
                        <i class="fas fa-eye" aria-hidden="true"></i>
                    </button>
                </div>
                <small id="capsHint" class="caps-hint" aria-live="polite">
                    <i class="fas fa-arrow-up" aria-hidden="true"></i> Caps Lock aktif
                </small>
            </div>

            <button type="submit" class="btn btn-primary login-submit">
                <span>Masuk</span>
                <i class="fas fa-arrow-right" aria-hidden="true"></i>
            </button>
        </form>
    </section>

    <p class="login-footer">&copy; <?= date('Y') ?> MeetingKU — Sistem Manajemen Meeting</p>
</main>

<script>
(function() {
    'use strict';
    var toggleBtn = document.getElementById('togglePassword');
    var passwordInput = document.getElementById('password');
    if (toggleBtn && passwordInput) {
        toggleBtn.addEventListener('click', function() {
            var isPassword = passwordInput.type === 'password';
            passwordInput.type = isPassword ? 'text' : 'password';
            toggleBtn.setAttribute('aria-pressed', isPassword ? 'true' : 'false');
            toggleBtn.setAttribute('aria-label', isPassword ? 'Sembunyikan password' : 'Tampilkan password');
            var icon = toggleBtn.querySelector('i');
            if (icon) {
                icon.classList.toggle('fa-eye');
                icon.classList.toggle('fa-eye-slash');
            }
        });
    }

    // Caps lock indicator
    var capsHint = document.getElementById('capsHint');
    function updateCaps(e) {
        if (!capsHint || typeof e.getModifierState !== 'function') return;
        if (e.getModifierState('CapsLock')) {
            capsHint.classList.add('is-on');
        } else {
            capsHint.classList.remove('is-on');
        }
    }
    if (passwordInput) {
        passwordInput.addEventListener('keydown', updateCaps);
        passwordInput.addEventListener('keyup', updateCaps);
        passwordInput.addEventListener('blur', function() {
            capsHint && capsHint.classList.remove('is-on');
        });
    }

    // ===== Center alert + form guard (login) =====
    function showCenterAlert(opts) {
        opts = opts || {};
        var existing = document.querySelector('.center-alert-backdrop');
        if (existing) existing.remove();

        var backdrop = document.createElement('div');
        backdrop.className = 'center-alert-backdrop';
        backdrop.setAttribute('role', 'alertdialog');
        backdrop.setAttribute('aria-modal', 'true');

        var alert = document.createElement('div');
        alert.className = 'center-alert' + (opts.type === 'error' ? ' is-error' : '');

        var icon = opts.type === 'error' ? 'circle-exclamation' : 'triangle-exclamation';
        var title = document.createElement('h5');
        title.innerHTML = '<i class="fas fa-' + icon + '" aria-hidden="true"></i><span></span>';
        title.querySelector('span').textContent = opts.title || 'Periksa kembali isian';
        alert.appendChild(title);

        if (opts.body) {
            var p = document.createElement('p');
            p.textContent = opts.body;
            alert.appendChild(p);
        }
        if (Array.isArray(opts.items) && opts.items.length) {
            var ul = document.createElement('ul');
            opts.items.forEach(function(it) {
                var li = document.createElement('li');
                li.textContent = it;
                ul.appendChild(li);
            });
            alert.appendChild(ul);
        }

        var actions = document.createElement('div');
        actions.className = 'actions';
        var btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'btn btn-primary';
        btn.textContent = opts.confirmText || 'Mengerti';
        actions.appendChild(btn);
        alert.appendChild(actions);
        backdrop.appendChild(alert);
        document.body.appendChild(backdrop);

        function dismiss() {
            if (backdrop.classList.contains('is-hiding')) return;
            backdrop.classList.add('is-hiding');
            document.removeEventListener('keydown', onKey);
            var anims = typeof backdrop.getAnimations === 'function' ? backdrop.getAnimations({ subtree: true }) : [];
            if (anims.length) {
                Promise.race([
                    Promise.allSettled(anims.map(function(a) { return a.finished; })),
                    new Promise(function(r) { setTimeout(r, 250); })
                ]).then(function() { backdrop.remove(); });
            } else {
                backdrop.remove();
            }
        }
        function onKey(e) {
            if (e.key === 'Escape' || e.key === 'Enter') { e.preventDefault(); dismiss(); }
        }
        btn.addEventListener('click', dismiss);
        backdrop.addEventListener('click', function(e) { if (e.target === backdrop) dismiss(); });
        document.addEventListener('keydown', onKey);
        setTimeout(function() { btn.focus(); }, 50);
    }

    function fieldLabel(input) {
        var l = input.getAttribute('data-rule-label');
        if (l) return l;
        if (input.id) {
            var byFor = document.querySelector('label[for="' + input.id + '"]');
            if (byFor) return byFor.textContent.trim();
        }
        return input.name || 'Input';
    }

    function validateLoginInput(input) {
        var value = (input.value == null ? '' : String(input.value)).trim();
        var label = fieldLabel(input);
        if ((input.required || input.getAttribute('data-rule-required') === '1') && value === '') {
            return label + ' wajib diisi.';
        }
        if (value === '') return null;
        var min = input.getAttribute('data-rule-min');
        var max = input.getAttribute('data-rule-max');
        if (min !== null && value.length < Number(min)) return label + ' minimal ' + min + ' karakter (saat ini ' + value.length + ').';
        if (max !== null && value.length > Number(max)) return label + ' maksimal ' + max + ' karakter (saat ini ' + value.length + ').';
        return null;
    }

    var loginForm = document.getElementById('loginForm');
    if (loginForm) {
        loginForm.addEventListener('submit', function(e) {
            var errors = [];
            var firstInvalid = null;
            loginForm.querySelectorAll('input').forEach(function(input) {
                if (input.type === 'hidden') return;
                var msg = validateLoginInput(input);
                if (msg) {
                    errors.push(msg);
                    if (!firstInvalid) firstInvalid = input;
                }
            });
            if (errors.length) {
                e.preventDefault();
                showCenterAlert({
                    title: 'Periksa kembali isian',
                    body: 'Lengkapi data login sebelum dikirim:',
                    items: errors,
                    type: 'warning'
                });
                if (firstInvalid) firstInvalid.focus();
            }
        });
    }
})();
</script>
</body>
</html>
