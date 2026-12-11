<?php
/**
 * MeetingKU — base layout (Topbar B + warm canvas + orange primary).
 * Single source of truth untuk design tokens.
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
    <title><?= isset($pageTitle) ? esc($pageTitle) . ' — MeetingKU' : 'MeetingKU' ?></title>
    <meta name="description" content="Sistem manajemen meeting dan ruangan yang ringan dan rapi.">

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=Plus+Jakarta+Sans:wght@500;600;700;800&display=swap" rel="stylesheet">

    <?= $this->renderSection('pageStylesheets') ?>
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css" rel="stylesheet" integrity="sha384-t1nt8BQoYMLFN5p42tRAtuAAFQaCQODekUVeKKZrEnEyp4H2R0RHFz0KWpmj7i8g" crossorigin="anonymous" referrerpolicy="no-referrer">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-1BmE4kWBq78iYhFldvKuhfTAU6auU8tT94WrHftjDbrCEXSU1oBoqyl2QvZ6jIW3" crossorigin="anonymous" referrerpolicy="no-referrer">
    <link href="<?= esc(base_url('css/buttons.css'), 'attr') ?>" rel="stylesheet">

    <style>
        /* ================= FONT FALLBACK METRICS ================= */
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

        /* ================= DESIGN TOKENS ================= */
        :root {
            --canvas: #fffefb;
            --canvas-soft: #f8f4f0;
            --surface: #ffffff;
            --ink: #0f172a;
            --ink-soft: #1e293b;
            --body: #475569;
            --mute: #94a3b8;
            --border: #e2e8f0;
            --border-strong: #cbd5e1;

            --primary: #ff4f00;
            --primary-soft: #fff1ea;
            --primary-dark: #c2410c;
            --primary-ring: rgba(255, 79, 0, .35);

            --success: #16a34a;
            --success-soft: #dcfce7;
            --success-ink: #166534;
            --warning: #d97706;
            --warning-soft: #fef3c7;
            --warning-ink: #92400e;
            --danger: #dc2626;
            --danger-soft: #fee2e2;
            --danger-ink: #991b1b;
            --info: #0284c7;
            --info-soft: #e0f2fe;
            --info-ink: #075985;

            --radius-sm: 8px;
            --radius-md: 12px;
            --radius-lg: 16px;
            --radius-pill: 9999px;

            --shadow-1: 0 1px 2px rgba(15, 23, 42, .04), 0 1px 1px rgba(15, 23, 42, .03);
            --shadow-2: 0 4px 12px rgba(15, 23, 42, .06), 0 2px 4px rgba(15, 23, 42, .04);
            --shadow-3: 0 14px 30px rgba(15, 23, 42, .08), 0 4px 10px rgba(15, 23, 42, .04);
            --shadow-focus: 0 0 0 3px var(--primary-ring);

            --font-display: 'Plus Jakarta Sans', 'Plus Jakarta Sans Fallback', 'Inter', 'Inter Fallback', system-ui, sans-serif;
            --font-body: 'Inter', 'Inter Fallback', system-ui, -apple-system, sans-serif;

            --topbar-h: 64px;
            --content-max: 1200px;
        }

        /* ================= RESET / BASE ================= */
        *, *::before, *::after { box-sizing: border-box; }
        html, body { margin: 0; padding: 0; }
        html {
            background: var(--canvas);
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
                radial-gradient(circle at top right, rgba(255, 79, 0, .05), transparent 30rem),
                linear-gradient(180deg, var(--canvas) 0%, var(--canvas-soft) 100%);
            min-height: 100svh;
            overscroll-behavior-x: none;
            -webkit-font-smoothing: antialiased;
            font-size: 14.5px;
            line-height: 1.55;
        }
        a { color: inherit; text-decoration: none; }
        @media (hover: hover) and (pointer: fine) {
            a:hover { color: var(--primary-dark); }
        }
        button, a, [role="button"], label.check-pill {
            touch-action: manipulation;
        }
        button, [role="button"], .chip, .nav-link, .drawer-link, .check-pill {
            user-select: none;
            -webkit-user-select: none;
            -webkit-touch-callout: none;
        }
        @media (pointer: coarse) {
            input, textarea, select, .input, .form-control, .form-select {
                font-size: 16px;
            }
        }
        h1, h2, h3, h4, h5, h6 {
            font-family: var(--font-display);
            color: var(--ink);
            margin: 0;
            line-height: 1.2;
            letter-spacing: -.01em;
        }
        ::selection { background: var(--primary-soft); color: var(--ink); }
        :focus-visible { outline: none; box-shadow: var(--shadow-focus); border-radius: var(--radius-sm); }

        /* ================= TOPBAR ================= */
        .topbar {
            position: sticky; top: 0; z-index: 50;
            height: calc(var(--topbar-h) + env(safe-area-inset-top, 0px));
            padding-top: env(safe-area-inset-top, 0px);
            background: rgba(255, 254, 251, .92);
            backdrop-filter: saturate(180%) blur(14px);
            -webkit-backdrop-filter: saturate(180%) blur(14px);
            border-bottom: 1px solid var(--border);
        }
        .topbar-inner {
            max-width: var(--content-max);
            margin: 0 auto;
            height: 100%;
            display: flex;
            align-items: center;
            gap: 18px;
            padding-inline: max(20px, env(safe-area-inset-left, 0px)) max(20px, env(safe-area-inset-right, 0px));
        }
        .brand {
            display: inline-flex; align-items: center; gap: 10px;
            font-family: var(--font-display);
            font-weight: 800; font-size: 1.05rem;
            color: var(--ink);
        }
        .brand-mark {
            width: 32px; height: 32px;
            flex-shrink: 0;
            border-radius: 9px;
            background: var(--primary);
            color: #fff;
            display: inline-flex; align-items: center; justify-content: center;
            font-size: .95rem;
        }
        .nav-list { display: none; gap: 4px; align-items: center; flex-wrap: nowrap; white-space: nowrap; }
        @media (min-width: 960px) { .nav-list { display: inline-flex; } }
        .nav-link {
            display: inline-flex; align-items: center; gap: 6px;
            padding: 8px 14px;
            border-radius: var(--radius-pill);
            font-size: .875rem; font-weight: 600;
            color: var(--body);
            white-space: nowrap;
        }
        .nav-link i { font-size: .8em; opacity: .8; }
        @media (hover: hover) and (pointer: fine) {
            .nav-link:hover { background: var(--canvas-soft); color: var(--ink); }
        }
        .nav-link:active { background: var(--button-neutral-active); color: var(--ink); }
        .nav-link.is-active {
            background: var(--primary-soft); color: var(--primary-dark);
        }

        .topbar-actions { display: inline-flex; align-items: center; gap: 8px; margin-left: auto; }

        :where(.chip, .kebab-btn, .burger, .user-trigger, .toast-close, .btn-close,
            :is(.kebab-menu, .user-dropdown) :is(a, button)) {
            min-inline-size: var(--control-target);
            min-block-size: var(--control-target);
        }
        :where(.chip, .kebab-btn, .burger, .user-trigger, .toast-close,
            :is(.kebab-menu, .user-dropdown) :is(a, button)):focus-visible {
            outline: 2px solid var(--button-primary);
            outline-offset: 2px;
            box-shadow: none;
        }

        @media (max-width: 400px) {
            .topbar-inner { gap: 8px; padding-inline: 12px; }
            .topbar-actions { gap: 6px; }
            #ctaCreateMeeting { width: 44px; min-height: 44px; padding: 0; }
            #ctaCreateMeeting span { display: none; }
        }

        /* User menu */
        .user-menu { position: relative; }
        .user-trigger {
            display: inline-flex; align-items: center; gap: 8px;
            padding: 4px 10px 4px 4px;
            border-radius: var(--radius-pill);
            border: 1px solid var(--border);
            background: var(--surface);
            cursor: pointer;
            transition: transform 160ms var(--ease-out);
        }
        .user-trigger:active { transform: scale(.97); }
        .user-trigger.user-trigger-icon {
            justify-content: center;
            padding: 0;
            border: 0;
            background: transparent;
            border-radius: 50%;
        }
        @media (hover: hover) and (pointer: fine) {
            .user-trigger:hover { border-color: var(--primary); }
            .user-trigger.user-trigger-icon:hover { border-color: transparent; }
            .user-trigger.user-trigger-icon:hover .user-avatar { box-shadow: 0 0 0 2px var(--primary-soft); }
        }
        .user-avatar {
            width: 36px; height: 36px; border-radius: 50%;
            flex-shrink: 0;
            background: var(--primary); color: #fff;
            display: inline-flex; align-items: center; justify-content: center;
            font-size: .8rem; font-weight: 800; letter-spacing: .02em;
        }
        .user-trigger:not(.user-trigger-icon) .user-avatar { width: 32px; height: 32px; font-size: .75rem; }
        .user-name { font-size: .8125rem; font-weight: 600; color: var(--ink); }
        .user-dropdown {
            position: absolute; right: 0; top: calc(100% + 8px);
            min-width: 220px;
            max-width: min(280px, calc(100vw - 24px));
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: var(--radius-md);
            box-shadow: var(--shadow-3);
            padding: 6px;
            transform-origin: top right;
            opacity: 0; visibility: hidden; pointer-events: none; transform: translateY(-4px) scale(.96);
            transition: opacity 120ms var(--ease-out), transform 120ms var(--ease-out), visibility 0s linear 120ms;
            z-index: 60;
        }
        .user-menu.is-open .user-dropdown {
            opacity: 1; visibility: visible; pointer-events: auto; transform: translateY(0) scale(1);
            transition: opacity 160ms var(--ease-out), transform 160ms var(--ease-out), visibility 0s linear 0s;
        }
        .user-dropdown-header {
            padding: 10px 12px; border-bottom: 1px solid var(--border); margin-bottom: 6px;
        }
        .user-dropdown-header strong { display: block; font-size: .875rem; color: var(--ink); overflow-wrap: anywhere; }
        .user-dropdown-header span { font-size: .75rem; color: var(--mute); }
        .user-dropdown a, .user-dropdown button {
            display: flex; align-items: center; gap: 10px;
            width: 100%; padding: 10px 12px;
            border: 0; background: transparent;
            font: inherit; color: var(--ink);
            border-radius: var(--radius-sm);
            cursor: pointer; text-align: left;
        }
        .user-dropdown .danger { color: var(--danger); }
        @media (hover: hover) and (pointer: fine) {
            .user-dropdown a:hover, .user-dropdown button:hover { background: var(--button-neutral-hover); }
            .user-dropdown .danger:hover { background: var(--danger-soft); }
        }
        .user-dropdown a:active, .user-dropdown button:active { background: var(--button-neutral-active); }
        .user-dropdown .danger:active { background: var(--danger-soft); }

        /* Burger / mobile drawer */
        .burger {
            display: inline-flex; align-items: center; justify-content: center;
            width: 40px; height: 40px;
            background: transparent; border: 1px solid var(--border);
            border-radius: var(--radius-md);
            color: var(--ink); cursor: pointer;
            transition: background-color .15s, transform 160ms var(--ease-out);
        }
        @media (hover: hover) and (pointer: fine) {
            .burger:hover { background: var(--button-neutral-hover); }
        }
        .burger:active { background: var(--button-neutral-active); transform: scale(.97); }
        @media (min-width: 960px) { .burger { display: none; } }
        .drawer {
            position: fixed; inset: 0;
            visibility: hidden; pointer-events: none;
            transition: visibility 0s linear 240ms;
            z-index: 70;
        }
        .drawer.is-open {
            visibility: visible; pointer-events: auto;
            transition: visibility 0s linear 0s;
        }
        .drawer-backdrop {
            position: absolute; inset: 0;
            background: rgba(15, 23, 42, .35);
            opacity: 0;
            transition: opacity 200ms var(--ease-drawer);
        }
        .drawer.is-open .drawer-backdrop {
            opacity: 1;
            transition: opacity 260ms var(--ease-drawer);
        }
        .drawer-panel {
            position: absolute; right: 0; top: 0; bottom: 0;
            width: min(320px, 86vw);
            background: var(--surface);
            display: flex; flex-direction: column;
            border-left: 1px solid var(--border);
            padding-top: env(safe-area-inset-top, 0px);
            padding-right: env(safe-area-inset-right, 0px);
            padding-bottom: env(safe-area-inset-bottom, 0px);
            transform: translateX(100%);
            transition: transform 240ms var(--ease-drawer);
            touch-action: pan-y;
        }
        .drawer.is-open .drawer-panel {
            transform: translateX(0);
            transition: transform 300ms var(--ease-drawer);
        }
        .drawer[data-swiping] .drawer-backdrop,
        .drawer[data-swiping] .drawer-panel {
            transition: none;
        }
        .drawer-header {
            display: flex; align-items: center; justify-content: space-between;
            padding: 16px 20px; border-bottom: 1px solid var(--border);
        }
        .drawer-nav { padding: 8px; display: flex; flex-direction: column; gap: 2px; overflow-y: auto; overscroll-behavior: contain; }
        .drawer-link {
            display: flex; align-items: center; gap: 12px;
            padding: 12px 14px;
            border-radius: var(--radius-sm);
            color: var(--ink); font-weight: 600; font-size: .9rem;
        }
        @media (hover: hover) and (pointer: fine) {
            .drawer-link:hover { background: var(--canvas-soft); }
        }
        .drawer-link:active { background: var(--button-neutral-active); }
        .drawer-link.is-active { background: var(--primary-soft); color: var(--primary-dark); }
        .drawer-divider { height: 1px; background: var(--border); margin: 8px 4px; }

        /* ================= LAYOUT ================= */
        .page {
            max-width: var(--content-max);
            margin: 0 auto;
            padding: 28px 20px 64px;
        }
        .page-header {
            display: flex; flex-wrap: wrap; align-items: end; justify-content: space-between;
            gap: 16px; margin-bottom: 24px;
        }
        .page-header > div { min-width: 0; }
        .page-title {
            display: inline-flex; align-items: center; gap: 10px;
            font-size: clamp(1.25rem, 1.7vw, 1.5rem); font-weight: 700;
            line-height: 1.25; letter-spacing: -.01em;
            overflow-wrap: anywhere;
        }
        .page-title i { color: var(--primary); font-size: .8em; flex-shrink: 0; }
        .page-subtitle { color: var(--body); margin-top: 4px; font-size: .8125rem; line-height: 1.5; overflow-wrap: anywhere; }
        .page-actions { display: inline-flex; gap: 8px; flex-wrap: wrap; align-items: center; max-width: 100%; min-width: 0; }
        .page-actions search { max-width: 100%; min-width: 0; }
        .page-actions .row-actions { max-width: 100%; min-width: 0; }
        .page-actions select.input { max-width: 100%; min-width: 0; text-overflow: ellipsis; }

        /* ================= CARD / SURFACE ================= */
        .card {
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: var(--radius-lg);
            box-shadow: var(--shadow-1);
        }
        .card + .card { margin-top: 16px; }
        .card-section { padding: 20px; }
        .card-divider { height: 1px; background: var(--border); }

        /* ================= FORMS ================= */
        .field { display: flex; flex-direction: column; gap: 6px; min-width: 0; }
        .field-label { font-size: .8125rem; font-weight: 600; color: var(--ink-soft); }
        .input, .form-control, .form-select {
            width: 100%;
            min-height: 42px;
            padding: 10px 12px;
            background: var(--surface);
            color: var(--ink);
            border: 1px solid var(--border-strong);
            border-radius: var(--radius-md);
            font: inherit; font-size: .9rem;
        }
        .input:focus, .form-control:focus, .form-select:focus {
            outline: none; border-color: var(--primary); box-shadow: var(--shadow-focus);
        }
        .field-help { font-size: .75rem; color: var(--mute); }

        .zoom-link-row {
            display: grid;
            grid-template-columns: minmax(0, 1fr) auto;
            gap: 8px;
        }
        .zoom-link-row .input {
            min-width: 0; min-height: 36px; padding: 6px 10px;
            border-color: #8a8a8a;
        }
        .zoom-link-row .input:focus-visible {
            outline: 2px solid var(--button-primary);
            outline-offset: 2px;
            box-shadow: none;
        }
        .zoom-link-row .btn { white-space: nowrap; }
        .zoom-link-row + .field-help { color: var(--body); }
        @media (pointer: coarse) {
            .zoom-link-row .input, .zoom-link-row .btn { min-height: 48px; }
            .zoom-link-row .input { font-size: 1rem; }
        }
        select.input { appearance: none; -webkit-appearance: none; padding-right: 36px;
            background-image: url("data:image/svg+xml;utf8,<svg xmlns='http://www.w3.org/2000/svg' width='14' height='14' viewBox='0 0 24 24' fill='none' stroke='%2364748b' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'><polyline points='6 9 12 15 18 9'/></svg>");
            background-repeat: no-repeat; background-position: right 12px center;
        }

        /* Form grid layout (modal & forms) */
        .form-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 14px 16px;
        }
        .form-grid .col-span-2 { grid-column: 1 / -1; }
        @media (max-width: 640px) { .form-grid { grid-template-columns: 1fr; } .form-grid .col-span-2 { grid-column: 1 / -1; } }

        /* Checkbox pill grid */
        .check-grid {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 10px;
        }
        .check-grid .check-pill-wide { grid-column: 1 / -1; }
        @media (max-width: 640px) { .check-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
        .check-pill {
            display: inline-flex; align-items: center; gap: 10px;
            padding: 10px 12px;
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: var(--radius-md);
            font-size: .8125rem; font-weight: 600;
            color: var(--ink-soft);
            cursor: pointer;
            transition: border-color .15s, background-color .15s;
            user-select: none;
        }
        @media (hover: hover) and (pointer: fine) {
            .check-pill:hover { border-color: var(--primary); background: var(--primary-soft); color: var(--primary-dark); }
        }
        .check-pill input[type="checkbox"] {
            width: 16px; height: 16px;
            accent-color: var(--primary);
            cursor: pointer;
            flex-shrink: 0;
        }
        .check-pill input[type="checkbox"]:checked + i + span,
        .check-pill input[type="checkbox"]:checked ~ span { color: var(--primary-dark); }
        .check-pill:has(input[type="checkbox"]:checked) {
            border-color: var(--primary);
            background: var(--primary-soft);
            color: var(--primary-dark);
        }
        .check-pill i { color: var(--mute); font-size: .85em; flex-shrink: 0; }
        .check-pill:has(input[type="checkbox"]:checked) i { color: var(--primary); }
        .check-pill span {
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
            min-width: 0;
        }
        .hidden { display: none !important; }

        /* Conditional form field reveal (enabled after initial render via data-reveal-ready) */
        [data-reveal-ready] .reveal-field {
            opacity: 1;
            transform: translateY(0);
            transition: opacity 200ms var(--ease-out), transform 200ms var(--ease-out);
        }
        @starting-style {
            [data-reveal-ready] .reveal-field {
                opacity: 0;
                transform: translateY(-6px);
            }
        }

        /* Widest-label button stack (prevents width shift on label swap) */
        .btn-label-stack {
            display: inline-grid;
            place-items: center;
        }
        .btn-label-stack > * {
            grid-area: 1 / 1;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
        }
        .btn-label-stack > [data-hidden] {
            visibility: hidden;
            pointer-events: none;
        }

        /* Inline copy confirmation feedback */
        [data-copy] { min-width: 96px; }
        .btn.is-copied { color: var(--success-ink); }
        .copy-pop {
            display: inline-flex;
            align-items: center;
            opacity: 1;
            transform: scale(1);
            filter: blur(0);
            transition: opacity 150ms var(--ease-out), transform 150ms var(--ease-out), filter 150ms var(--ease-out);
        }
        @starting-style {
            .copy-pop {
                opacity: 0;
                transform: scale(.92);
                filter: blur(2px);
            }
        }

        /* ================= TABLE ================= */
        .table-scroll { overflow-x: auto; overscroll-behavior-x: contain; scroll-margin-block-start: calc(var(--topbar-h) + env(safe-area-inset-top, 0px)); }
        .table-scroll:focus-visible {
            outline: 2px solid var(--button-primary);
            outline-offset: -2px;
            box-shadow: none;
            border-radius: 0;
        }
        .table-modern { width: 100%; border-collapse: separate; border-spacing: 0; table-layout: auto; }
        .table-modern thead th {
            background: var(--canvas-soft);
            color: var(--ink-soft);
            font-size: .7rem; font-weight: 700;
            text-transform: uppercase; letter-spacing: .04em;
            padding: 10px 14px;
            border-bottom: 1px solid var(--border);
            text-align: left;
            white-space: nowrap;
        }
        .table-modern tbody :is(th, td) {
            padding: 12px 14px;
            font-size: .85rem;
            color: var(--ink);
            border-bottom: 1px solid var(--border);
            vertical-align: middle;
            line-height: 1.45;
        }
        .table-modern tbody td.cell-truncate {
            max-width: 0;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }
        @media (hover: hover) and (pointer: fine) {
            .table-modern tbody tr:hover { background: var(--canvas-soft); }
        }
        .table-modern tbody tr:last-child > :is(th, td) { border-bottom: 0; }

        /* ================= BADGES ================= */
        .badge-status {
            display: inline-flex; align-items: center; gap: 6px;
            flex-shrink: 0;
            white-space: nowrap;
            padding: 4px 10px;
            border-radius: var(--radius-pill);
            font-size: .72rem; font-weight: 700;
            letter-spacing: .02em;
            font-variant-numeric: tabular-nums;
            background: var(--canvas-soft); color: var(--ink-soft);
        }
        .badge-status::before { content: ''; width: 6px; height: 6px; flex-shrink: 0; border-radius: 50%; background: currentColor; }
        .badge-pending  { background: var(--warning-soft); color: var(--warning-ink); }
        .badge-approved { background: var(--success-soft); color: var(--success-ink); }
        .badge-rejected { background: var(--danger-soft);  color: var(--danger-ink);  }
        .badge-info     { background: var(--info-soft);    color: var(--info-ink);    }
        .badge-primary  { background: var(--primary-soft); color: var(--primary-dark); }

        /* ================= FILTER CHIPS ================= */
        .chip-row { display: inline-flex; flex-wrap: wrap; gap: 6px; }
        .chip {
            display: inline-flex; align-items: center; justify-content: center; gap: 6px;
            padding: 7px 14px;
            border-radius: var(--radius-pill);
            background: var(--surface);
            border: 1px solid var(--border-strong);
            font-size: .8125rem; font-weight: 600; color: var(--body);
            cursor: pointer;
            transition: background-color .15s, border-color .15s, color .15s, transform 160ms var(--ease-out);
        }
        .chip.is-active {
            background: var(--button-primary); color: #fff; border-color: transparent;
        }
        @media (hover: hover) and (pointer: fine) {
            .chip:hover { background: var(--button-neutral-hover); color: var(--ink); }
            .chip.is-active:hover { background: var(--button-primary-hover); }
        }
        .chip:active { background: var(--button-neutral-active); color: var(--ink); transform: scale(.97); }
        .chip.is-active:active { background: var(--button-primary-active); transform: scale(.97); }

        /* ================= KEBAB MENU ================= */
        .kebab { position: relative; display: inline-block; }
        .kebab-btn {
            width: 32px; height: 32px;
            display: inline-flex; align-items: center; justify-content: center;
            background: transparent; border: 1px solid transparent;
            border-radius: var(--radius-sm);
            color: var(--body); cursor: pointer;
            transition: background-color .15s, border-color .15s, transform 160ms var(--ease-out);
        }
        @media (hover: hover) and (pointer: fine) {
            .kebab-btn:hover { background: var(--button-neutral-hover); border-color: var(--border); }
        }
        .kebab-btn:active { background: var(--button-neutral-active); transform: scale(.97); }
        .kebab-menu {
            display: none;
            position: absolute; right: 0; top: calc(100% + 4px);
            min-width: 180px;
            background: var(--surface); border: 1px solid var(--border);
            border-radius: var(--radius-md); box-shadow: var(--shadow-2);
            padding: 4px;
            transform-origin: top right;
            opacity: 0; transform: translateY(-4px) scale(.96);
            transition: opacity 115ms var(--ease-out), transform 115ms var(--ease-out), display 115ms;
            transition-behavior: allow-discrete;
            z-index: 30;
        }
        .kebab.is-open .kebab-menu {
            display: block; opacity: 1; transform: translateY(0) scale(1);
            transition: opacity 160ms var(--ease-out), transform 160ms var(--ease-out), display 160ms;
            transition-behavior: allow-discrete;
        }
        @starting-style {
            .kebab.is-open .kebab-menu { opacity: 0; transform: translateY(-4px) scale(.96); }
        }
        .kebab-menu[data-closing] {
            display: block; opacity: 0; transform: translateY(-4px) scale(.96); pointer-events: none;
        }
        .kebab-menu.is-floating {
            position: fixed;
            right: auto;
        }
        .kebab-menu a, .kebab-menu button {
            display: flex; align-items: center; gap: 10px;
            width: 100%; padding: 8px 10px;
            border: 0; background: transparent;
            font: inherit; font-size: .85rem; color: var(--ink);
            border-radius: var(--radius-sm); text-align: left;
            cursor: pointer;
        }
        @media (hover: hover) and (pointer: fine) {
            .kebab-menu :is(a, button):where(:not(:disabled)):hover { background: var(--button-neutral-hover); }
            .kebab-menu .danger:hover { background: var(--danger-soft); }
        }
        .kebab-menu :is(a, button):where(:not(:disabled)):active { background: var(--button-neutral-active); }
        .kebab-menu .danger { color: var(--danger-ink); }
        .kebab-menu button:disabled { opacity: .55; cursor: not-allowed; }

        /* ================= MODAL ================= */
        .modal.fade,
        .modal-backdrop.fade {
            transition: opacity 200ms var(--ease-out);
        }
        .modal.fade .modal-dialog {
            transform: translateY(8px) scale(.97);
            transition: transform 220ms var(--ease-out);
        }
        .modal.show .modal-dialog {
            transform: none;
        }
        .modal-content {
            border: 1px solid var(--border) !important;
            border-radius: var(--radius-lg) !important;
            box-shadow: var(--shadow-3) !important;
            overflow: hidden;
        }
        .modal-header {
            background: var(--surface) !important;
            color: var(--ink) !important;
            border-bottom: 1px solid var(--border) !important;
            padding: 16px 20px !important;
        }
        .modal-header .modal-title { font-family: var(--font-display); font-weight: 700; color: var(--ink) !important; font-size: 1rem; }
        .modal-header .btn-close {
            box-sizing: border-box;
            border: 0;
            width: 32px; height: 32px;
            border-radius: var(--radius-sm);
            opacity: .65;
            transition: opacity .15s, background-color .15s;
        }
        @media (hover: hover) and (pointer: fine) {
            .modal-header .btn-close:hover { opacity: 1; background-color: var(--button-neutral-hover); }
        }
        .modal-header .btn-close:focus-visible {
            outline: 2px solid var(--button-primary);
            outline-offset: 2px;
            box-shadow: none;
        }
        .modal-footer {
            background: var(--surface) !important;
            border-top: 1px solid var(--border) !important;
            padding: 14px 20px !important;
            gap: 8px !important;
            justify-content: flex-end !important;
        }
        .modal-footer > * { margin: 0 !important; }
        .modal-body { padding: 20px !important; overscroll-behavior: contain; }

        /* ================= TOASTS ================= */
        .toast-container { position: fixed; bottom: calc(1.25rem + env(safe-area-inset-bottom, 0px)); right: calc(1.25rem + env(safe-area-inset-right, 0px)); z-index: 9999; display: flex; flex-direction: column; gap: 8px; max-width: calc(100vw - 2rem); }
        .toast-notification {
            position: relative;
            display: flex; align-items: center; gap: 10px;
            padding: 12px 14px;
            background: var(--surface);
            border: 1px solid var(--border);
            border-left: 4px solid var(--primary);
            border-radius: var(--radius-md);
            box-shadow: var(--shadow-3);
            font-size: .875rem; color: var(--ink);
            min-width: min(280px, calc(100vw - 2rem));
            max-width: min(420px, calc(100vw - 2rem));
            opacity: 1;
            transform: translateY(0);
            transition: opacity 220ms var(--ease-out), transform 220ms var(--ease-out);
        }
        /* Invisible hover bridge across the 8px gap between stacked toasts */
        .toast-notification:not(:last-child)::after {
            content: '';
            position: absolute;
            left: 0;
            right: 0;
            top: 100%;
            height: 8px;
        }
        .toast-notification > span { min-width: 0; overflow-wrap: anywhere; }
        @starting-style {
            .toast-notification { opacity: 0; transform: translateY(100%); }
        }
        .toast-notification.toast-success { border-left-color: var(--success); }
        .toast-notification.toast-error { border-left-color: var(--danger); }
        .toast-notification.toast-warning { border-left-color: var(--warning); }
        .toast-icon {
            width: 28px; height: 28px;
            flex-shrink: 0;
            border-radius: 50%;
            display: inline-flex; align-items: center; justify-content: center;
            background: var(--canvas-soft);
            color: var(--ink);
        }
        .toast-success .toast-icon { background: var(--success-soft); color: var(--success); }
        .toast-error .toast-icon { background: var(--danger-soft); color: var(--danger); }
        .toast-warning .toast-icon { background: var(--warning-soft); color: var(--warning); }
        .toast-close {
            background: transparent; border: 0; color: var(--body); cursor: pointer;
            margin-left: auto; padding: 4px; border-radius: var(--radius-sm); flex-shrink: 0;
        }
        @media (hover: hover) and (pointer: fine) {
            .toast-close:hover { background: var(--button-neutral-hover); color: var(--ink); }
        }
        .toast-close:active { background: var(--button-neutral-active); color: var(--ink); }
        .toast-report { max-width: min(36rem, calc(100vw - 2.5rem)); max-height: 60vh; overflow: auto; overscroll-behavior: contain; }
        .toast-notification.toast-hiding {
            opacity: 0;
            transform: translateY(100%);
            transition-duration: 180ms;
            pointer-events: none;
        }

        /* ================= CENTER ALERT (form validation) ================= */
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
            border-top: 4px solid var(--warning);
            max-width: 440px; width: 100%;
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
        .center-alert-title {
            display: flex; align-items: center; gap: 10px;
            font-size: 1rem; font-weight: 700; color: var(--ink);
            margin: 0 0 8px;
        }
        .center-alert.is-error .center-alert-title i { color: var(--danger); }
        .center-alert-title i { color: var(--warning); font-size: 1.15rem; }
        .center-alert-body {
            color: var(--body); font-size: .875rem; line-height: 1.5;
            margin: 0 0 16px;
            overflow-wrap: anywhere;
        }
        .center-alert-list {
            margin: 6px 0 0; padding-left: 18px;
            color: var(--body); font-size: .85rem; line-height: 1.55;
            overflow-wrap: anywhere;
        }
        .center-alert-list li { margin-bottom: 2px; }
        .center-alert-actions {
            display: flex; justify-content: flex-end; gap: 8px;
        }

        /* ================= UTILITIES ================= */
        .stack-sm > * + * { margin-top: 8px; }
        .stack > * + * { margin-top: 16px; }
        .row-actions { display: inline-flex; gap: 6px; align-items: center; }
        .tabular-nums { font-variant-numeric: tabular-nums; }

        /* Text truncation */
        .truncate { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; max-width: 100%; }
        .clamp-1, .clamp-2, .clamp-3 {
            display: -webkit-box;
            -webkit-box-orient: vertical;
            overflow: hidden;
            overflow-wrap: anywhere;
        }
        .clamp-1 { -webkit-line-clamp: 1; line-clamp: 1; }
        .clamp-2 { -webkit-line-clamp: 2; line-clamp: 2; }
        .clamp-3 { -webkit-line-clamp: 3; line-clamp: 3; }

        .empty-state {
            padding: 40px 20px;
            text-align: center;
            color: var(--body);
        }
        .empty-state-icon {
            width: 48px; height: 48px;
            flex-shrink: 0;
            margin: 0 auto 10px;
            background: var(--canvas-soft);
            border-radius: 50%;
            display: inline-flex; align-items: center; justify-content: center;
            color: var(--mute);
        }
        .empty-state-icon i { font-size: 1.6rem; }
        .empty-state-title { font-weight: 700; color: var(--ink); margin: 0 0 4px; font-size: .95rem; }
        .empty-state-desc { color: var(--body); font-size: .85rem; margin: 0; }
        .page-navigation { display: flex; align-items: center; gap: 12px; flex-wrap: wrap; }
        .footer {
            border-top: 1px solid var(--border);
            background: var(--canvas);
            padding: 24px 0 calc(24px + env(safe-area-inset-bottom, 0px));
            margin-top: 40px;
        }
        .footer-text { text-align: center; color: var(--mute); font-size: .8125rem; }
        .footer-brand { color: var(--primary-dark); font-weight: 700; }

        /* Reduce motion respect: keep subtle opacity/color feedback, drop spatial movement */
        @media (prefers-reduced-motion: reduce) {
            .user-dropdown,
            .kebab-menu,
            .kebab.is-open .kebab-menu,
            .kebab-menu[data-closing],
            .drawer:not([data-swiping]) .drawer-panel,
            .drawer.is-open:not([data-swiping]) .drawer-panel,
            .modal.fade .modal-dialog,
            .toast-notification,
            .toast-notification.toast-hiding,
            .center-alert,
            .center-alert-backdrop.is-hiding .center-alert,
            [data-reveal-ready] .reveal-field,
            .copy-pop,
            .chip:active,
            .burger:active,
            .kebab-btn:active,
            .user-trigger:active {
                transform: none !important;
                filter: none !important;
            }
            @starting-style {
                .kebab.is-open .kebab-menu,
                .toast-notification,
                .center-alert,
                [data-reveal-ready] .reveal-field,
                .copy-pop {
                    transform: none;
                    filter: none;
                }
            }
            .user-dropdown,
            .user-menu.is-open .user-dropdown,
            .drawer-backdrop,
            .drawer.is-open .drawer-backdrop,
            .modal.fade,
            .modal-backdrop.fade,
            .toast-notification,
            .center-alert-backdrop,
            .center-alert,
            [data-reveal-ready] .reveal-field,
            .copy-pop {
                transition-duration: 120ms;
                transition-timing-function: ease;
            }
            .drawer { transition: visibility 0s linear 120ms; }
            .drawer.is-open { transition: visibility 0s linear 0s; }
            .drawer:not([data-swiping]) .drawer-panel {
                opacity: 0;
                transition: opacity 120ms ease;
            }
            .drawer.is-open:not([data-swiping]) .drawer-panel {
                opacity: 1;
            }
            .kebab-menu {
                transition: opacity 120ms ease, display 120ms;
                transition-behavior: allow-discrete;
            }
            .fa-spin { animation: none !important; }
        }
    </style>
    <?= $this->renderSection('styles') ?>
</head>
<body>

<?php
    $loggedIn = (bool) session()->get('logged_in');
    $isAdmin  = (bool) session()->get('is_admin');
    $userName = session()->get('nama') ?: 'Tamu';
    $base     = base_url();
    $current  = current_url();
    $is = static fn(string $p) => $current === base_url($p);
?>

<header class="topbar" id="topbar">
    <div class="topbar-inner">
        <a href="<?= $base ?>" class="brand" aria-label="MeetingKU home">
            <span class="brand-mark"><i class="fas fa-calendar-check" aria-hidden="true"></i></span>
            <span>MeetingKU</span>
        </a>

        <?php if ($loggedIn): ?>
        <nav class="nav-list" aria-label="Navigasi utama">
            <a href="<?= base_url('/') ?>" class="nav-link <?= $is('/') ? 'is-active' : '' ?>">
                <i class="fas fa-calendar-alt" aria-hidden="true"></i> Calendar
            </a>
            <a href="<?= base_url('/upcoming') ?>" class="nav-link <?= $is('/upcoming') ? 'is-active' : '' ?>">
                <i class="fas fa-clock" aria-hidden="true"></i> Meeting
            </a>
            <?php if ($isAdmin): ?>
                <a href="<?= base_url('meeting/all') ?>" class="nav-link <?= $is('meeting/all') ? 'is-active' : '' ?>">
                    <i class="fas fa-list" aria-hidden="true"></i> Semua Kegiatan
                </a>
                <a href="<?= base_url('pegawai') ?>" class="nav-link <?= $is('pegawai') ? 'is-active' : '' ?>">
                    <i class="fas fa-users" aria-hidden="true"></i> Pegawai
                </a>
                <a href="<?= base_url('ruangan') ?>" class="nav-link <?= $is('ruangan') ? 'is-active' : '' ?>">
                    <i class="fas fa-door-open" aria-hidden="true"></i> Ruangan
                </a>
                <a href="<?= base_url('whatsapp') ?>" class="nav-link <?= $is('whatsapp') ? 'is-active' : '' ?>">
                    <i class="fab fa-whatsapp" aria-hidden="true"></i> WhatsApp
                </a>
            <?php endif; ?>
        </nav>
        <?php endif; ?>

        <div class="topbar-actions">
            <?php if ($loggedIn): ?>
                <a href="<?= base_url('/') ?>?action=create" class="btn btn-primary" id="ctaCreateMeeting"
                   data-bs-toggle="modal" data-bs-target="#createMeetingModal" aria-label="Buat Meeting">
                    <i class="fas fa-plus" aria-hidden="true"></i>
                    <span>Meeting</span>
                </a>

                <div class="user-menu" id="userMenu">
                    <button type="button" class="user-trigger user-trigger-icon" aria-haspopup="menu" aria-expanded="false" id="userTrigger" aria-label="Menu pengguna <?= esc($userName, 'attr') ?>">
                        <span class="user-avatar"><?= esc(user_initials($userName)) ?></span>
                    </button>
                    <div class="user-dropdown" role="menu" aria-labelledby="userTrigger">
                        <div class="user-dropdown-header">
                            <strong><?= esc($userName) ?></strong>
                            <span><?= $isAdmin ? 'Admin' : 'Pengguna' ?></span>
                        </div>
                        <a href="<?= base_url('/upcoming') ?>" role="menuitem">
                            <i class="fas fa-clock" aria-hidden="true"></i> Meeting saya
                        </a>
                        <?php if ($isAdmin): ?>
                            <a href="<?= base_url('pegawai') ?>" role="menuitem">
                                <i class="fas fa-users-cog" aria-hidden="true"></i> Kelola pegawai
                            </a>
                            <a href="<?= base_url('whatsapp') ?>" role="menuitem">
                                <i class="fab fa-whatsapp" aria-hidden="true"></i> WhatsApp Gateway
                            </a>
                        <?php endif; ?>
                        <a href="<?= base_url('auth/logout') ?>" role="menuitem" class="danger">
                            <i class="fas fa-sign-out-alt" aria-hidden="true"></i> Logout
                        </a>
                    </div>
                </div>

                <button type="button" class="burger" id="burger" aria-controls="drawer" aria-expanded="false" aria-label="Buka menu">
                    <i class="fas fa-bars" aria-hidden="true"></i>
                </button>
            <?php else: ?>
                <a href="<?= base_url('auth/login') ?>" class="btn btn-primary btn-sm">
                    <i class="fas fa-sign-in-alt" aria-hidden="true"></i> Login
                </a>
            <?php endif; ?>
        </div>
    </div>
</header>

<?php if ($loggedIn): ?>
<div class="drawer" id="drawer" aria-hidden="true">
    <div class="drawer-backdrop" id="drawerBackdrop" aria-hidden="true"></div>
    <div class="drawer-panel" role="dialog" aria-modal="true" aria-label="Menu navigasi">
        <div class="drawer-header">
            <strong style="font-family:var(--font-display);">Menu</strong>
            <button type="button" class="btn btn-icon btn-ghost" id="drawerClose" aria-label="Tutup menu">
                <i class="fas fa-times" aria-hidden="true"></i>
            </button>
        </div>
        <nav class="drawer-nav" aria-label="Navigasi mobile">
            <a href="<?= base_url('/') ?>" class="drawer-link <?= $is('/') ? 'is-active' : '' ?>">
                <i class="fas fa-calendar-alt" aria-hidden="true"></i> Calendar
            </a>
            <a href="<?= base_url('/upcoming') ?>" class="drawer-link <?= $is('/upcoming') ? 'is-active' : '' ?>">
                <i class="fas fa-clock" aria-hidden="true"></i> Meeting
            </a>
            <?php if ($isAdmin): ?>
                <a href="<?= base_url('meeting/all') ?>" class="drawer-link <?= $is('meeting/all') ? 'is-active' : '' ?>">
                    <i class="fas fa-list" aria-hidden="true"></i> Semua Kegiatan
                </a>
                <a href="<?= base_url('pegawai') ?>" class="drawer-link <?= $is('pegawai') ? 'is-active' : '' ?>">
                    <i class="fas fa-users" aria-hidden="true"></i> Pegawai
                </a>
                <a href="<?= base_url('ruangan') ?>" class="drawer-link <?= $is('ruangan') ? 'is-active' : '' ?>">
                    <i class="fas fa-door-open" aria-hidden="true"></i> Ruangan
                </a>
                <a href="<?= base_url('whatsapp') ?>" class="drawer-link <?= $is('whatsapp') ? 'is-active' : '' ?>">
                    <i class="fab fa-whatsapp" aria-hidden="true"></i> WhatsApp
                </a>
            <?php endif; ?>
        </nav>
    </div>
</div>
<?php endif; ?>

<main class="page" id="main">
    <?= $this->renderSection('content') ?>
</main>

<footer class="footer">
    <p class="footer-text">
        &copy; <?= date('Y') ?> <span class="footer-brand">MeetingKU</span> — Sistem Manajemen Meeting
    </p>
</footer>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.1.3/dist/js/bootstrap.bundle.min.js" defer integrity="sha384-ka7Sk0Gln4gmtz2MlQnikT1wXgYsOg+OMhuP+IlRH9sENBO0LRn5q+8nbTov4+1p" crossorigin="anonymous" referrerpolicy="no-referrer"></script>
<script>
(function() {
    'use strict';

    document.addEventListener('DOMContentLoaded', function() {
        // ===== User dropdown =====
        var userMenu = document.getElementById('userMenu');
        var userTrigger = document.getElementById('userTrigger');
        if (userMenu && userTrigger) {
            userTrigger.addEventListener('click', function(e) {
                e.stopPropagation();
                var open = userMenu.classList.toggle('is-open');
                userTrigger.setAttribute('aria-expanded', open ? 'true' : 'false');
            });
            document.addEventListener('click', function(e) {
                if (!userMenu.contains(e.target)) {
                    userMenu.classList.remove('is-open');
                    userTrigger.setAttribute('aria-expanded', 'false');
                }
            });
            document.addEventListener('keydown', function(e) {
                if (e.key === 'Escape' && userMenu.classList.contains('is-open')) {
                    userMenu.classList.remove('is-open');
                    userTrigger.setAttribute('aria-expanded', 'false');
                    userTrigger.focus();
                }
            });
        }

        // ===== Mobile drawer =====
        var burger = document.getElementById('burger');
        var drawer = document.getElementById('drawer');
        var drawerBackdrop = document.getElementById('drawerBackdrop');
        var drawerPanel = drawer ? drawer.querySelector('.drawer-panel') : null;
        var drawerClose = document.getElementById('drawerClose');
        function openDrawer() {
            if (!drawer) return;
            drawer.classList.add('is-open');
            drawer.setAttribute('aria-hidden', 'false');
            burger && burger.setAttribute('aria-expanded', 'true');
            document.body.style.overflow = 'hidden';
            if (drawerClose) {
                try { drawerClose.focus({ preventScroll: true }); } catch (_) { drawerClose.focus(); }
            }
        }
        function closeDrawer(restoreFocus) {
            if (!drawer || !drawer.classList.contains('is-open')) return;
            drawer.classList.remove('is-open');
            drawer.setAttribute('aria-hidden', 'true');
            burger && burger.setAttribute('aria-expanded', 'false');
            document.body.style.removeProperty('overflow');
            if (restoreFocus && burger) {
                try { burger.focus({ preventScroll: true }); } catch (_) { burger.focus(); }
            }
        }
        burger && burger.addEventListener('click', openDrawer);
        drawerClose && drawerClose.addEventListener('click', function() { closeDrawer(true); });
        drawerBackdrop && drawerBackdrop.addEventListener('click', function() { closeDrawer(false); });
        document.addEventListener('keydown', function(e) {
            if (e.key === 'Escape') closeDrawer(true);
        });

        // Mobile drawer swipe-to-dismiss (1:1 direct transform + rAF coalescing + velocity dismiss + mid-close catch)
        if (drawer && drawerPanel && drawerBackdrop) {
            var swipeState = null;
            var swipeRafId = 0;
            var pendingVisualOffset = 0;
            var pendingProgress = 1;
            var suppressClickUntil = 0;

            function flushSwipeFrame() {
                swipeRafId = 0;
                if (!swipeState) return;
                drawerPanel.style.transform = 'translateX(' + pendingVisualOffset.toFixed(1) + 'px)';
                drawerBackdrop.style.opacity = pendingProgress.toFixed(3);
            }

            function readPanelTranslateX() {
                var raw = getComputedStyle(drawerPanel).transform;
                if (!raw || raw === 'none') return 0;
                try {
                    return new DOMMatrix(raw).m41;
                } catch (_) {
                    return 0;
                }
            }

            drawerPanel.addEventListener('pointerdown', function(e) {
                if (swipeState || e.pointerType === 'mouse' || e.button !== 0) return;
                if (!drawer.classList.contains('is-open') && getComputedStyle(drawer).visibility !== 'visible') return;
                var startOffset = readPanelTranslateX();
                var panelWidth = drawerPanel.offsetWidth || 320;
                swipeState = {
                    pointerId: e.pointerId,
                    startX: e.clientX,
                    startY: e.clientY,
                    startOffset: Math.max(0, startOffset),
                    panelWidth: panelWidth,
                    locked: null,
                    lastX: e.clientX,
                    lastTime: performance.now(),
                    velocity: 0
                };
            });

            drawerPanel.addEventListener('pointermove', function(e) {
                if (!swipeState || e.pointerId !== swipeState.pointerId) return;
                var dx = e.clientX - swipeState.startX;
                var dy = e.clientY - swipeState.startY;

                if (swipeState.locked === null) {
                    if (Math.abs(dx) < 8 && Math.abs(dy) < 8) return;
                    if (Math.abs(dy) > Math.abs(dx)) {
                        swipeState = null;
                        return;
                    }
                    swipeState.locked = 'x';
                    drawer.classList.add('is-open');
                    drawer.setAttribute('data-swiping', '');
                    try { drawerPanel.setPointerCapture(e.pointerId); } catch (_) {}
                }

                var now = performance.now();
                var dt = now - swipeState.lastTime;
                if (dt > 0) {
                    swipeState.velocity = (e.clientX - swipeState.lastX) / dt;
                    swipeState.lastX = e.clientX;
                    swipeState.lastTime = now;
                }

                var rawOffset = swipeState.startOffset + dx;
                pendingVisualOffset = rawOffset < 0
                    ? Math.max(-28, rawOffset * 0.18)
                    : Math.min(swipeState.panelWidth, rawOffset);
                pendingProgress = Math.max(0, Math.min(1, 1 - (Math.max(0, pendingVisualOffset) / swipeState.panelWidth)));

                if (!swipeRafId) {
                    swipeRafId = requestAnimationFrame(flushSwipeFrame);
                }
            });

            function finishSwipe(e, cancelled) {
                if (!swipeState || e.pointerId !== swipeState.pointerId) return;
                var state = swipeState;
                swipeState = null;
                if (swipeRafId) {
                    cancelAnimationFrame(swipeRafId);
                    swipeRafId = 0;
                }
                if (state.locked !== 'x') return;

                suppressClickUntil = performance.now() + 250;
                var finalOffset = state.startOffset + (e.clientX - state.startX);
                var shouldClose = !cancelled && (
                    finalOffset > state.panelWidth * 0.35 ||
                    (state.velocity > 0.11 && finalOffset > 20)
                );

                drawer.removeAttribute('data-swiping');
                drawerPanel.style.removeProperty('transform');
                drawerBackdrop.style.removeProperty('opacity');

                if (shouldClose) {
                    closeDrawer();
                } else {
                    openDrawer();
                }
            }

            drawerPanel.addEventListener('pointerup', function(e) { finishSwipe(e, false); });
            drawerPanel.addEventListener('pointercancel', function(e) { finishSwipe(e, true); });
            drawerPanel.addEventListener('click', function(e) {
                if (performance.now() < suppressClickUntil) {
                    e.preventDefault();
                    e.stopPropagation();
                }
            }, true);
        }

        // ===== Generic kebab menus =====
        var activeKebab = null;
        var kebabPositionRafId = 0;
        var supportsDisplayTransition;
        function canTransitionDisplay() {
            if (supportsDisplayTransition !== undefined) return supportsDisplayTransition;
            if (!window.CSS || typeof window.CSS.supports !== 'function' || !window.CSS.supports('transition-behavior', 'allow-discrete') || !document.body) {
                supportsDisplayTransition = false;
                return false;
            }
            var probe = document.createElement('div');
            probe.style.cssText = 'transition: display 1s allow-discrete !important; display: block;';
            document.body.appendChild(probe);
            getComputedStyle(probe).display;
            probe.style.display = 'none';
            supportsDisplayTransition = getComputedStyle(probe).display === 'block';
            probe.remove();
            return supportsDisplayTransition;
        }

        function waitForFinish(el, fallbackMs, subtree) {
            var anims = typeof el.getAnimations === 'function' ? el.getAnimations({ subtree: !!subtree }) : [];
            if (!anims.length) return Promise.resolve();
            return Promise.race([
                Promise.allSettled(anims.map(function(a) { return a.finished; })),
                new Promise(function(r) { setTimeout(r, fallbackMs); })
            ]);
        }

        function closeKebab(kebab) {
            if (!kebab || !kebab.classList.contains('is-open')) return;
            kebab.classList.remove('is-open');
            if (activeKebab === kebab) {
                activeKebab = null;
            }
            var b = kebab.querySelector('.kebab-btn');
            var menu = kebab.querySelector('.kebab-menu');
            b && b.setAttribute('aria-expanded', 'false');
            if (!menu) return;

            var useClosingAttr = !canTransitionDisplay();
            if (useClosingAttr) {
                menu.setAttribute('data-closing', '');
            }
            waitForFinish(menu, 220, false).then(function() {
                if (kebab.classList.contains('is-open')) return;
                menu.removeAttribute('data-closing');
                menu.classList.remove('is-floating');
                menu.style.removeProperty('top');
                menu.style.removeProperty('left');
                menu.style.removeProperty('transform-origin');
            });
        }

        function positionKebab(kebab) {
            var btn = kebab.querySelector('.kebab-btn');
            var menu = kebab.querySelector('.kebab-menu');
            if (!btn || !menu) return;

            menu.removeAttribute('data-closing');
            menu.classList.add('is-floating');
            var btnRect = btn.getBoundingClientRect();
            var menuW = menu.offsetWidth;
            var menuH = menu.offsetHeight;
            var gap = 6;
            var viewportGap = 8;
            var left = btnRect.right - menuW;
            var top = btnRect.bottom + gap;
            var flippedAbove = false;

            left = Math.max(viewportGap, Math.min(left, window.innerWidth - menuW - viewportGap));
            if (top + menuH > window.innerHeight - viewportGap) {
                top = Math.max(viewportGap, btnRect.top - menuH - gap);
                flippedAbove = true;
            }

            var originX = Math.max(8, Math.min(menuW - 8, (btnRect.left + btnRect.width / 2) - left));
            menu.style.transformOrigin = Math.round(originX) + 'px ' + (flippedAbove ? 'bottom' : 'top');
            menu.style.left = Math.round(left) + 'px';
            menu.style.top = Math.round(top) + 'px';
        }

        function scheduleKebabReposition() {
            if (!activeKebab || kebabPositionRafId) return;
            kebabPositionRafId = requestAnimationFrame(function() {
                kebabPositionRafId = 0;
                if (activeKebab && activeKebab.classList.contains('is-open')) {
                    positionKebab(activeKebab);
                }
            });
        }

        document.querySelectorAll('[data-kebab]').forEach(function(kebab) {
            var btn = kebab.querySelector('.kebab-btn');
            if (!btn) return;
            btn.addEventListener('click', function(e) {
                e.stopPropagation();
                var willOpen = !kebab.classList.contains('is-open');
                if (activeKebab && activeKebab !== kebab) {
                    closeKebab(activeKebab);
                }
                if (willOpen) {
                    kebab.classList.add('is-open');
                    btn.setAttribute('aria-expanded', 'true');
                    activeKebab = kebab;
                    positionKebab(kebab);
                } else {
                    closeKebab(kebab);
                }
            });
        });
        document.addEventListener('click', function() {
            if (activeKebab) closeKebab(activeKebab);
        });
        document.addEventListener('keydown', function(e) {
            if (e.key === 'Escape' && activeKebab) {
                var btnToFocus = activeKebab.querySelector('.kebab-btn');
                closeKebab(activeKebab);
                btnToFocus && btnToFocus.focus();
            }
        });
        window.addEventListener('resize', scheduleKebabReposition, { passive: true });
        window.addEventListener('scroll', scheduleKebabReposition, { capture: true, passive: true });

        // ===== CTA fallback (if modal target absent on this page, jump to All) =====
        var cta = document.getElementById('ctaCreateMeeting');
        if (cta) {
            cta.addEventListener('click', function(e) {
                var modalEl = document.getElementById('createMeetingModal');
                if (!modalEl) {
                    e.preventDefault();
                    window.location.href = '<?= base_url('/') ?>?action=create';
                }
            });
        }
    });

    // ===== Copy confirmation helper (global) =====
    window.flashCopyFeedback = function(btn, copiedText) {
        if (!btn) return;
        if (!btn.dataset.copyOrigHtml) {
            btn.dataset.copyOrigHtml = btn.innerHTML;
            btn.dataset.copyOrigMinWidth = btn.style.minWidth || '';
            var lockedW = Math.ceil(btn.getBoundingClientRect().width);
            if (lockedW > 0) {
                btn.style.minWidth = lockedW + 'px';
            }
        }
        if (btn._copyTimer) {
            clearTimeout(btn._copyTimer);
        }
        var label = copiedText || 'Tersalin';
        btn.classList.add('is-copied');
        btn.innerHTML = '<span class="copy-pop"><i class="fas fa-check" aria-hidden="true"></i></span> <span>' + label + '</span>';
        var nextW = Math.ceil(btn.getBoundingClientRect().width);
        var prevW = parseFloat(btn.style.minWidth) || 0;
        if (nextW > prevW) {
            btn.style.minWidth = nextW + 'px';
        }
        btn._copyTimer = setTimeout(function() {
            btn.classList.remove('is-copied');
            btn.innerHTML = btn.dataset.copyOrigHtml;
            if (btn.dataset.copyOrigMinWidth) {
                btn.style.minWidth = btn.dataset.copyOrigMinWidth;
            } else {
                btn.style.removeProperty('min-width');
            }
            delete btn.dataset.copyOrigHtml;
            delete btn.dataset.copyOrigMinWidth;
            delete btn._copyTimer;
        }, 1800);
    };

    // ===== Toast helper (global) =====
    window.dismissToast = function(el) {
        if (!el || el.classList.contains('toast-hiding')) return;
        if (typeof el._toastCleanup === 'function') {
            el._toastCleanup();
        }
        el.classList.add('toast-hiding');
        var anims = typeof el.getAnimations === 'function' ? el.getAnimations() : [];
        if (anims.length) {
            Promise.race([
                Promise.allSettled(anims.map(function(a) { return a.finished; })),
                new Promise(function(r) { setTimeout(r, 250); })
            ]).then(function() { el.remove(); });
        } else {
            el.remove();
        }
    };

    // Pause toast countdown on hover, focus-within, or hidden tab (Sonner pattern)
    window.attachToastTimer = function(el, durationMs) {
        if (!el || el.hasAttribute('data-persistent')) return;
        var remaining = durationMs || 4000;
        var timerId = 0;
        var startedAt = 0;
        var hovered = false;
        var focused = false;

        function pause() {
            if (!timerId) return;
            clearTimeout(timerId);
            timerId = 0;
            remaining = Math.max(0, remaining - (Date.now() - startedAt));
        }

        function resume() {
            if (timerId || hovered || focused || document.hidden || !el.isConnected || el.classList.contains('toast-hiding')) return;
            if (remaining <= 0) {
                window.dismissToast(el);
                return;
            }
            startedAt = Date.now();
            timerId = setTimeout(function() {
                timerId = 0;
                window.dismissToast(el);
            }, remaining);
        }

        function onEnter() { hovered = true; pause(); }
        function onLeave() { hovered = false; resume(); }
        function onFocusIn() { focused = true; pause(); }
        function onFocusOut() { focused = false; resume(); }
        function onVisibility() { if (document.hidden) pause(); else resume(); }

        el.addEventListener('pointerenter', onEnter);
        el.addEventListener('pointerleave', onLeave);
        el.addEventListener('focusin', onFocusIn);
        el.addEventListener('focusout', onFocusOut);
        document.addEventListener('visibilitychange', onVisibility);

        el._toastCleanup = function() {
            pause();
            el.removeEventListener('pointerenter', onEnter);
            el.removeEventListener('pointerleave', onLeave);
            el.removeEventListener('focusin', onFocusIn);
            el.removeEventListener('focusout', onFocusOut);
            document.removeEventListener('visibilitychange', onVisibility);
        };

        resume();
    };

    window.showToast = function(message, type) {
        type = type || 'success';
        var container = document.querySelector('.toast-container');
        if (!container) {
            container = document.createElement('div');
            container.className = 'toast-container';
            document.body.appendChild(container);
        }
        var icon = type === 'success' ? 'check-circle'
                 : type === 'error'   ? 'times-circle'
                 : type === 'warning' ? 'exclamation-circle'
                 : 'info-circle';
        var el = document.createElement('div');
        el.className = 'toast-notification toast-' + type;
        el.setAttribute('role', type === 'error' ? 'alert' : 'status');
        var iconEl = document.createElement('i');
        iconEl.className = 'fas fa-' + icon;
        iconEl.setAttribute('aria-hidden', 'true');
        var msgEl = document.createElement('span');
        msgEl.textContent = String(message == null ? '' : message);
        var closeBtn = document.createElement('button');
        closeBtn.type = 'button';
        closeBtn.className = 'toast-close';
        closeBtn.setAttribute('aria-label', 'Tutup notifikasi');
        closeBtn.innerHTML = '<i class="fas fa-times" aria-hidden="true"></i>';
        closeBtn.addEventListener('click', function() { window.dismissToast(el); });
        el.appendChild(iconEl);
        el.appendChild(msgEl);
        el.appendChild(closeBtn);
        container.appendChild(el);
        window.attachToastTimer(el, 3500);
    };

    // ===== Center alert helper (global) =====
    // Usage: showCenterAlert({ title, body, items, type, confirmText })
    // Returns the backdrop element (so caller can dismiss programmatically).
    window.showCenterAlert = function(opts) {
        opts = opts || {};
        var type = opts.type === 'error' ? 'error' : 'warning';
        var title = opts.title || (type === 'error' ? 'Terjadi kesalahan' : 'Periksa kembali isian');
        var body = opts.body || '';
        var items = Array.isArray(opts.items) ? opts.items : null;
        var confirmText = opts.confirmText || 'Mengerti';

        var existing = document.querySelector('.center-alert-backdrop');
        if (existing) existing.remove();

        var backdrop = document.createElement('div');
        backdrop.className = 'center-alert-backdrop';
        backdrop.setAttribute('role', 'alertdialog');
        backdrop.setAttribute('aria-modal', 'true');
        backdrop.setAttribute('aria-labelledby', 'centerAlertTitle');

        var alert = document.createElement('div');
        alert.className = 'center-alert' + (type === 'error' ? ' is-error' : '');

        var icon = type === 'error' ? 'circle-exclamation' : 'triangle-exclamation';
        var listHtml = '';
        if (items && items.length) {
            listHtml = '<ul class="center-alert-list">';
            for (var i = 0; i < items.length; i++) {
                var li = document.createElement('li');
                li.textContent = items[i];
                listHtml += li.outerHTML;
            }
            listHtml += '</ul>';
        }

        // body is plain text; escape it via textContent then read innerHTML
        var bodyEl = document.createElement('p');
        bodyEl.className = 'center-alert-body';
        bodyEl.textContent = body;

        var titleEl = document.createElement('h5');
        titleEl.className = 'center-alert-title';
        titleEl.id = 'centerAlertTitle';
        titleEl.innerHTML = '<i class="fas fa-' + icon + '" aria-hidden="true"></i><span></span>';
        titleEl.querySelector('span').textContent = title;

        alert.appendChild(titleEl);
        if (body) alert.appendChild(bodyEl);
        if (listHtml) {
            var listWrap = document.createElement('div');
            listWrap.innerHTML = listHtml;
            alert.appendChild(listWrap.firstChild);
        }

        var actions = document.createElement('div');
        actions.className = 'center-alert-actions';
        var btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'btn btn-primary';
        btn.textContent = confirmText;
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
        return backdrop;
    };

    // ===== Form guard: client-side rule enforcement (global) =====
    // Inputs declare rules via data-* attributes; mirror server-side rules so
    // request never reaches server when user can fix the issue locally.
    //   data-rule-label="Nama kegiatan"   (label dipakai di pesan)
    //   data-rule-required="1"
    //   data-rule-min="3"                  (min length / min value)
    //   data-rule-max="100"                (max length / max value)
    //   data-rule-pattern="^\\d{18}$"      (regex)
    //   data-rule-pattern-message="..."    (custom message bila pattern gagal)
    //   data-rule-type="number"            (treat min/max as numeric)
    // Forms harus punya class .js-validated agar guard aktif otomatis.
    (function setupFormGuard() {
        function fieldLabel(input) {
            var lbl = input.getAttribute('data-rule-label');
            if (lbl) return lbl;
            if (input.id) {
                var byFor = document.querySelector('label[for="' + input.id + '"]');
                if (byFor) return byFor.textContent.trim();
            }
            return input.getAttribute('name') || 'Input';
        }

        function validateInput(input) {
            // Skip elemen yang tersembunyi atau dinonaktifkan: tidak akan dikirim.
            if (input.disabled) return null;
            // hidden via display:none container? Cek offsetParent kecuali type=hidden yang sah.
            if (input.type !== 'hidden' && input.offsetParent === null && !input.required) return null;

            var label = fieldLabel(input);
            var raw = input.value == null ? '' : String(input.value);
            var value = raw.trim();
            var ruleType = input.getAttribute('data-rule-type') || '';
            var isRequired = input.hasAttribute('required') || input.getAttribute('data-rule-required') === '1';

            if (isRequired && value === '') {
                return label + ' wajib diisi.';
            }
            if (value === '') return null; // optional & empty

            var min = input.getAttribute('data-rule-min');
            var max = input.getAttribute('data-rule-max');

            if (ruleType === 'number') {
                var num = Number(value);
                if (!Number.isFinite(num)) return label + ' harus berupa angka.';
                if (min !== null && num < Number(min)) return label + ' minimal ' + min + '.';
                if (max !== null && num > Number(max)) return label + ' maksimal ' + max + '.';
            } else {
                if (min !== null && value.length < Number(min)) {
                    return label + ' minimal ' + min + ' karakter (saat ini ' + value.length + ').';
                }
                if (max !== null && value.length > Number(max)) {
                    return label + ' maksimal ' + max + ' karakter (saat ini ' + value.length + ').';
                }
            }

            var pattern = input.getAttribute('data-rule-pattern');
            if (pattern) {
                try {
                    var re = new RegExp(pattern);
                    if (!re.test(value)) {
                        return input.getAttribute('data-rule-pattern-message') || (label + ' format tidak valid.');
                    }
                } catch (_) { /* ignore bad regex */ }
            }
            return null;
        }

        function collectErrors(form) {
            var errors = [];
            var firstInvalid = null;
            var inputs = form.querySelectorAll('input, select, textarea');
            for (var i = 0; i < inputs.length; i++) {
                var input = inputs[i];
                // Skip elemen yang berada di container .hidden / display:none.
                var hidden = input.closest('.hidden');
                if (hidden && input.type !== 'hidden') continue;
                var msg = validateInput(input);
                if (msg) {
                    errors.push(msg);
                    if (!firstInvalid) firstInvalid = input;
                }
            }
            return { errors: errors, firstInvalid: firstInvalid };
        }

        function reEnableSubmit(form) {
            // Beberapa form punya tombol yang langsung di-disable di handler submit
            // setelah event listener kita jalan. Pastikan tidak terkunci ketika invalid.
            form.querySelectorAll('button[type="submit"], input[type="submit"]').forEach(function(b) {
                b.disabled = false;
            });
        }

        document.addEventListener('submit', function(e) {
            var form = e.target;
            if (!form || !(form instanceof HTMLFormElement)) return;
            if (!form.classList.contains('js-validated')) return;

            var result = collectErrors(form);
            if (result.errors.length === 0) return;

            e.preventDefault();
            e.stopPropagation();
            reEnableSubmit(form);
            window.showCenterAlert({
                title: 'Periksa kembali isian',
                body: 'Beberapa data belum sesuai aturan. Perbaiki dulu sebelum disimpan:',
                items: result.errors,
                type: 'warning'
            });
            if (result.firstInvalid && typeof result.firstInvalid.focus === 'function') {
                try { result.firstInvalid.focus({ preventScroll: false }); } catch (_) { result.firstInvalid.focus(); }
            }
        }, true); // capture phase: jalan sebelum handler form yang men-disable submit
    })();
})();
</script>
<?= $this->renderSection('scripts') ?>
</body>
</html>
