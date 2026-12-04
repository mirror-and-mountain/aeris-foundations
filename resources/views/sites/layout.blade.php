<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    @yield('head')
    <title>@yield('title', $branding->portal_name)</title>
    @livewireStyles
    <style>
        :root { --background: #f3f5f7; --text: #202b28; --header: #1f3530; --link: #145a48; --button: #186c53; --border: #d5ded8; --muted: #52645d; --notice: #e6f3eb; }
        .theme-ocean { --background: #f2f6fa; --text: #1e2d3e; --header: #193550; --link: #164c79; --button: #205d8b; --border: #d2dfea; --muted: #526779; --notice: #e3f0fa; }
        .theme-plum { --background: #f8f4f7; --text: #31232e; --header: #452b40; --link: #71385e; --button: #783f67; --border: #e4d7e0; --muted: #725d6d; --notice: #f2e7ef; }
        .theme-slate { --background: #f4f5f6; --text: #242a30; --header: #29333d; --link: #3a526a; --button: #405b74; --border: #d8dfe4; --muted: #596873; --notice: #e7eef3; }
        * { box-sizing: border-box; }
        body { --header-height: 64px; margin: 0; background: var(--background); color: var(--text); font: 14px/1.5 system-ui, sans-serif; }
        [x-cloak] { display: none !important; }
        header { position: sticky; top: 0; z-index: 20; min-height: 64px; display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: .75rem 1.5rem; background: white; border-bottom: 1px solid var(--border); padding: .8rem 1.5rem; }
        .header-brand { display: flex; align-items: center; flex: 1 1 0; min-width: 0; gap: .75rem; }
        header a { color: var(--text); }
        .brand { display: inline-flex; align-items: center; min-width: 0; gap: .75rem; color: inherit; text-decoration: none; font-weight: 700; }
        .brand img { display: block; flex-shrink: 0; max-width: 140px; max-height: 40px; object-fit: contain; border-radius: 4px; }
        .brand span { overflow-wrap: anywhere; }
        .account-nav { position: relative; flex: 0 0 auto; }
        .account-toggle { display: flex; align-items: center; justify-content: center; width: 42px; height: 42px; border: 1px solid var(--border); border-radius: 50%; color: var(--text); list-style: none; }
        .account-toggle::-webkit-details-marker { display: none; }
        .account-toggle:hover, .account-nav[open] .account-toggle { background: var(--notice); }
        .account-menu { position: absolute; z-index: 20; top: calc(100% + .5rem); right: 0; width: 230px; max-width: calc(100vw - 2rem); padding: .5rem; border: 1px solid var(--border); border-radius: 10px; background: white; box-shadow: 0 10px 24px rgba(25,40,35,.15); }
        .account-menu-name { display: block; padding: .55rem .7rem; color: var(--muted); font-weight: 600; overflow-wrap: anywhere; }
        .account-menu a, .account-menu button { display: block; width: 100%; margin: 0; padding: .6rem .7rem; border: 0; border-radius: 6px; background: transparent; color: var(--text); font: inherit; text-align: left; text-decoration: none; cursor: pointer; }
        .account-menu a:hover, .account-menu button:hover { background: var(--notice); }
        .shell { display: grid; grid-template-columns: minmax(0, 1fr); min-height: calc(100vh - 64px); }
        .shell.with-navigation { grid-template-columns: 232px minmax(0, 1fr); }
        .shell.with-navigation.is-collapsed { grid-template-columns: 68px minmax(0, 1fr); }
        .sidebar { position: sticky; top: var(--header-height); z-index: 10; align-self: start; height: calc(100vh - var(--header-height)); overflow-y: auto; background: var(--header); padding: 1.15rem .65rem; min-width: 0; }
        .sidebar nav { display: flex; flex-direction: column; gap: .3rem; }
        .sidebar a, .sidebar-toggle { display: flex; align-items: center; gap: .8rem; min-height: 42px; color: #fff; border-radius: 8px; padding: .65rem .8rem; text-decoration: none; }
        .sidebar a:hover, .sidebar a[aria-current="page"], .sidebar-toggle:hover { background: rgba(255,255,255,.16); }
        .sidebar a[aria-current="page"] { font-weight: 650; }
        .nav-icon { width: 19px; height: 19px; flex: 0 0 19px; fill: none; stroke: currentColor; stroke-width: 1.7; stroke-linecap: round; stroke-linejoin: round; }
        .is-collapsed .sidebar .nav-text { position: absolute; width: 1px; height: 1px; padding: 0; margin: -1px; overflow: hidden; clip: rect(0, 0, 0, 0); white-space: nowrap; border: 0; }
        .sidebar-toggle { justify-content: flex-start; width: 100%; margin: 1.25rem 0 0; background: transparent; border: 1px solid rgba(255,255,255,.18); font-weight: 500; }
        .mobile-menu-toggle { display: none; }
        main { width: 100%; max-width: 1440px; min-width: 0; padding: 2.25rem; margin: 0 auto; }
        h1 { line-height: 1.15; margin-top: 0; letter-spacing: -.025em; font-size: clamp(1.7rem, 3vw, 2.15rem); }
        main nav[aria-label="{{ \MM\Aeris\Support\Copy::text('sites.layout.aria-label-breadcrumb') }}"] { margin-bottom: 1.25rem; overflow-wrap: anywhere; }
        .section-nav { display: flex; flex-wrap: wrap; gap: .5rem; margin: 1.25rem 0; }
        .section-nav a { display: inline-flex; align-items: center; gap: .4rem; border: 1px solid var(--border); border-radius: 8px; padding: .55rem .75rem; background: white; text-decoration: none; }
        .section-nav a[aria-current="page"], .section-nav a[aria-current="step"] { background: var(--notice); font-weight: 650; }
        h2, h3 { letter-spacing: -.015em; }
        h1, h2, h3 { overflow-wrap: anywhere; }
        .card { background: white; border: 1px solid var(--border); border-radius: 12px; padding: 1.25rem; margin: 1rem 0; box-shadow: 0 2px 8px rgba(25,40,35,.035); }
        :is(h1, h2, h3):has(> .guide-trigger) { display: flex; align-items: center; gap: .45rem; }
        .guide-trigger { display: inline-flex; align-items: center; justify-content: center; flex: 0 0 28px; vertical-align: middle; width: 28px; height: 28px; padding: .25rem; margin: 0; border: 0; border-radius: 50%; background: transparent; color: var(--link); }
        .guide-trigger:hover { background: var(--notice); }
        .field-heading { display: flex; align-items: center; margin-top: 1rem; }
        .field-heading label { margin-top: 0; }
        .guide-trigger svg { display: block; width: 20px; height: 20px; fill: none; stroke: currentColor; stroke-width: 1.8; stroke-linecap: round; stroke-linejoin: round; }
        .guide-drawer { position: fixed; inset: 0 0 0 auto; width: min(100%, 520px); max-width: 100%; height: 100dvh; max-height: 100dvh; padding: 0; margin: 0; border: 0; border-left: 1px solid var(--border); background: white; color: var(--text); box-shadow: -8px 0 28px rgba(25,40,35,.18); }
        .guide-drawer[open] { display: flex; flex-direction: column; animation: guide-enter .18s ease-out; }
        .guide-drawer::backdrop { background: rgba(15,25,22,.35); }
        .guide-drawer-header { display: flex; align-items: center; justify-content: space-between; gap: 1rem; padding: 1.25rem; border-bottom: 1px solid var(--border); }
        .guide-drawer-header h2 { margin: 0; font-size: 1.3rem; overflow-wrap: anywhere; }
        .guide-close { display: inline-flex; align-items: center; justify-content: center; flex-shrink: 0; width: 36px; height: 36px; margin: 0; padding: .5rem; border: 0; background: transparent; color: var(--muted); }
        .guide-close:hover { background: var(--notice); }
        .guide-drawer-content { overflow-y: auto; overscroll-behavior: contain; padding: 1.25rem; font-size: .9375rem; line-height: 1.6; }
        .guide-drawer-content :is(p, li, small, .muted, .notice) { font-size: inherit; line-height: inherit; }
        .guide-drawer-content small { margin: 1em 0; }
        .guide-drawer-content > :first-child { margin-top: 0; }
        .guide-drawer-content li + li { margin-top: .5rem; }
        @keyframes guide-enter { from { transform: translateX(100%); } to { transform: translateX(0); } }
        @media (prefers-reduced-motion: reduce) { .guide-drawer[open] { animation: none; } }
        .dashboard-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 240px), 1fr)); gap: 1rem; margin-top: 1.5rem; }
        .dashboard-grid .card { margin: 0; }
        .dashboard-stat { display: flex; align-items: flex-start; justify-content: space-between; gap: .75rem; }
        .dashboard-stat h2 { margin: 0 0 .4rem; font-size: 1rem; }
        .dashboard-stat p { margin: 0 0 .65rem; }
        .dashboard-stat .nav-icon { color: var(--link); }
        .table-scroll { overflow-x: auto; }
        .directory-filters { display: flex; flex-wrap: wrap; align-items: end; gap: .75rem; }
        .directory-filters > div { flex: 1 1 14rem; }
        .directory-filters label { margin-top: 0; }
        .directory-filters button { margin-top: 0; }
        summary { cursor: pointer; font-weight: 600; }
        .section-summary { display: inline-flex; align-items: center; gap: .45rem; vertical-align: middle; }
        table { width: 100%; border-collapse: collapse; }
        th, td { padding: .75rem; border-bottom: 1px solid var(--border); text-align: left; vertical-align: top; }
        th { color: var(--muted); font-size: .8rem; font-weight: 600; }
        tbody tr:last-child td { border-bottom: 0; }
        tbody tr:hover { background: rgba(30,60,45,.025); }
        td button { margin-top: .5rem; }
        .site-table { min-width: 720px; }
        .site-table .site-name { font-weight: 650; }
        .site-table .site-meta { display: block; color: var(--muted); font-size: .85rem; }
        .site-table .site-actions { width: 244px; min-width: 244px; }
        .site-table button:not(:where(.portal-dialog *)) { padding: .45rem .7rem; font-size: .85rem; }
        .site-action-bar { display: flex; align-items: flex-start; gap: .15rem; }
        .site-action-bar form { margin: 0; }
        .card > .site-action-bar { flex-wrap: wrap; gap: .5rem; }
        fieldset { border: 0; padding: 0; margin: 0; min-width: 0; }
        .site-action-bar .icon-action { display: inline-flex; align-items: center; justify-content: center; width: 40px; margin: 0; padding: 0; border: 0; border-radius: 7px; background: transparent; color: var(--link); text-decoration: none; cursor: pointer; list-style: none; }
        .site-action-bar .icon-action::-webkit-details-marker { display: none; }
        .site-action-bar .icon-action:hover { background: var(--notice); }
        .site-action-bar .icon-action.danger { color: #b13638; }
        .site-action-bar .icon-action.danger:hover { background: #fff0ec; }
        .site-action-bar .icon-action:disabled { opacity: .5; }
        .site-action-icon { width: 20px; height: 20px; fill: none; stroke: currentColor; stroke-width: 1.8; stroke-linecap: round; stroke-linejoin: round; }
        .site-action-spinner { width: 18px; height: 18px; border: 2px solid currentColor; border-right-color: transparent; border-radius: 50%; animation: spin .7s linear infinite; }
        .site-action-bar .site-action-dropdown { flex: 0 0 40px; width: 40px; margin: 0; }
        .site-action-menu { width: 220px; margin: .35rem 0 0; padding: .35rem; border: 1px solid var(--border); border-radius: 9px; background: white; box-shadow: 0 5px 16px rgba(25,40,35,.1); }
        .site-action-bar > :first-child + .site-action-dropdown > .site-action-menu { margin-left: calc(-40px - .15rem); }
        .site-action-bar > :nth-child(2) + .site-action-dropdown > .site-action-menu { margin-left: calc(-80px - .3rem); }
        .site-action-menu > a, .site-action-menu > button, .site-action-menu > form > button, .site-action-menu > details > summary { display: flex; align-items: center; justify-content: flex-start; width: 100%; gap: .6rem; margin: 0; padding: .55rem; border: 0; border-radius: 6px; background: transparent; color: var(--text); font: inherit; text-align: left; text-decoration: none; cursor: pointer; list-style: none; }
        .site-action-menu > a:hover, .site-action-menu > button:hover, .site-action-menu > form > button:hover, .site-action-menu > details > summary:hover { background: var(--notice); }
        .site-action-menu .danger { color: #b13638; }
        .site-action-menu .site-action-icon, .site-action-menu .site-action-spinner { flex: 0 0 auto; }
        .site-action-menu > form { margin: 0; }
        .site-action-menu > details { margin: 0; }
        .site-action-menu > details > summary::-webkit-details-marker { display: none; }
        .site-action-menu > details > form { padding: .4rem; }
        .site-record-header { display: flex; flex-wrap: wrap; align-items: flex-start; gap: .75rem 1rem; }
        .site-record-header h1 { flex: 1 1 12rem; margin-bottom: 0; overflow-wrap: anywhere; }
        .environments-heading { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: .75rem 1rem; margin-top: 1.5rem; }
        .environments-heading h2 { margin: 0; }
        .environment-card > .site-record-header { margin-bottom: 1rem; }
        .environment-title h3 { margin: 0 0 .5rem; }
        .site-record-actions { flex: 1 1 16rem; min-width: 0; max-width: 100%; margin-left: auto; }
        .site-record-actions .site-action-bar { justify-content: flex-end; }
        .site-record-actions .environment-actions { position: relative; flex-wrap: nowrap; gap: .25rem; }
        .environment-actions > * { flex: 0 0 40px; }
        .environment-actions .icon-action { min-height: 40px; }
        .environment-action-label { display: none; }
        .environment-action-overflow { position: relative; }
        .environment-overflow-menu { position: absolute; z-index: 30; right: 0; top: 100%; width: min(240px, calc(100vw - 4rem)); }
        .environment-actions .environment-overflow-menu .icon-action { width: 100%; gap: .6rem; padding: .55rem; justify-content: flex-start; text-align: left; }
        .environment-overflow-menu .icon-action:not(.danger) { color: var(--text); }
        .environment-overflow-menu .environment-action-label { display: inline; }
        .environment-actions form { display: flex; }
        .environment-card > details { margin-top: 1rem; }
        .environment-card > details > form + form, .environment-card > details > form + .button { margin-top: .75rem; }
        .site-record-actions .site-action-bar .site-action-dropdown > .site-action-menu { margin-left: -180px; }
        .sr-only { position: absolute; width: 1px; height: 1px; padding: 0; margin: -1px; overflow: hidden; clip: rect(0, 0, 0, 0); white-space: nowrap; border: 0; }
        .site-table .notice { margin: .5rem 0; }
        .site-table details { margin-top: .6rem; }
        .site-table details form { margin-top: .75rem; }
        .site-table details p { margin: .5rem 0; }
        .status::before { content: ''; display: inline-block; width: .55rem; height: .55rem; margin-right: .4rem; border-radius: 50%; background: #899a93; vertical-align: .05rem; }
        .status-ready::before { background: #13a384; }
        .status-provisioning::before, .status-operating::before, .status-purging::before { background: #c98513; }
        .status-failed::before, .status-purge_failed::before, .status-missing::before { background: #c4473e; }
        .notice { padding: .8rem 1rem; background: var(--notice); border-radius: 6px; }
        .error { background: #fff0ec; color: #752c22; }
        a { color: var(--link); }
        code { overflow-wrap: anywhere; }
        pre { max-width: 100%; overflow-x: auto; }
        button, .button { display: inline-flex; align-items: center; justify-content: center; gap: .4rem; border: 1px solid transparent; border-radius: 8px; background: var(--button); color: white; padding: .65rem 1rem; font: inherit; font-weight: 600; line-height: 1.3; text-decoration: none; cursor: pointer; }
        button:hover:not(:disabled), .button:hover { filter: brightness(.92); }
        button:disabled { opacity: .6; cursor: wait; }
        .button-secondary { background: var(--notice); border-color: var(--border); color: var(--link); }
        .button-danger { background: #a23c32; color: white; }
        .nav-button { margin: 0; padding: 0; background: none; border: 0; color: var(--link); font: inherit; text-decoration: underline; }
        .spinner::before { content: ''; display: inline-block; width: .8em; height: .8em; margin-right: .4em; border: 2px solid currentColor; border-right-color: transparent; border-radius: 50%; animation: spin .7s linear infinite; }
        .progress-track { height: 4px; overflow: hidden; border-radius: 999px; background: var(--border); margin-top: .75rem; }
        .progress-track::after { content: ''; display: block; width: 35%; height: 100%; background: var(--button); animation: progress 1.4s ease-in-out infinite; }
        @keyframes progress { from { transform: translateX(-100%); } to { transform: translateX(300%); } }
        @keyframes spin { to { transform: rotate(360deg); } }
        @media (prefers-reduced-motion: reduce) { .spinner::before, .site-action-spinner, .progress-track::after { animation: none; } }
        label { display: block; font-weight: 600; margin-top: 1rem; }
        input:not([type=radio]):not([type=checkbox]), select, textarea:not([hidden]) { display: block; width: 100%; max-width: 36rem; padding: .65rem .75rem; margin-top: .3rem; border: 1px solid #aebdb4; border-radius: 7px; background: white; color: var(--text); font: inherit; }
        select { appearance: none; padding-right: 2.5rem; background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='%2352645d' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpath d='m6 9 6 6 6-6'/%3E%3C/svg%3E"); background-repeat: no-repeat; background-position: right .75rem center; background-size: 1rem; }
        @media (forced-colors: active) { select { appearance: auto; background-image: none; } }
        :focus-visible { outline: 3px solid #2886ca; outline-offset: 2px; }
        button { margin: 0; }
        form > button, form > fieldset > button { margin-top: 1.25rem; }
        .site-action-bar form > button { margin: 0; }
        td form > button { margin-top: .5rem; }
        .form-actions { display: flex; align-items: center; flex-wrap: wrap; gap: .65rem; margin-top: 1.25rem; }
        .form-actions button { margin: 0; }
        .form-actions form { margin: 0; }
        .cloudflare-integration .worker-routing-actions { gap: .5rem; }
        .cloudflare-integration .worker-routing-actions .icon-action { min-height: 40px; padding: 0; }
        [hidden] { display: none !important; }
        .page-notices:has(> :not([hidden]):is(.notice)) { margin-bottom: 1.5rem; }
        .page-notice { display: flex; align-items: center; justify-content: space-between; gap: .75rem 1rem; flex-wrap: wrap; }
        .page-notice > :first-child { flex: 1 1 18rem; min-width: 0; }
        .page-notice p { margin: .25rem 0 0; overflow-wrap: anywhere; }
        .page-notice-actions { display: flex; align-items: center; flex-wrap: wrap; gap: .65rem; }
        .page-notice-actions button { margin: 0; }
        .notice.success { background: #e9f6ed; border-color: #b7d9c2; color: #1b5635; }
        .notice.warning { background: #fff7df; border-color: #e3cb87; color: #634b0d; }
        .notice-details { padding-left: 1.25rem; overflow-wrap: anywhere; }
        .notice-details li + li { margin-top: .6rem; }
        .field-error { margin: .35rem 0 0; color: #983b37; }
        .site-jobs h2 { margin: 0; font-size: 1.05rem; }
        .site-jobs-header { display: flex; align-items: center; justify-content: space-between; gap: 1rem; }
        .site-jobs ul { list-style: none; margin: .75rem 0 0; padding: 0; }
        .site-jobs li { display: flex; align-items: baseline; justify-content: space-between; flex-wrap: wrap; gap: .25rem 1rem; padding: .4rem 0; }
        small, .muted { color: var(--muted); }
        small { display: block; }
        input + small, select + small, textarea + small { max-width: 36rem; margin-top: .3rem; overflow-wrap: anywhere; }
        .site-record-details { display: grid; grid-template-columns: minmax(0, 10.5rem) minmax(0, 1fr); gap: .65rem 1rem; margin: 0; }
        .site-record-details dt { color: var(--muted); font-weight: 600; }
        .site-record-details dd { min-width: 0; margin: 0; overflow-wrap: anywhere; }
        .policy-dialog { width: min(900px, calc(100% - 2rem)); max-width: none; max-height: calc(100dvh - 2rem); padding: 1.5rem; border: 1px solid var(--border); border-radius: 12px; background: white; color: var(--text); box-shadow: 0 12px 40px rgba(25,40,35,.25); overscroll-behavior: contain; }
        .portal-dialog { width: min(640px, calc(100% - 2rem)); overflow-wrap: anywhere; }
        .policy-dialog::backdrop { background: rgba(15, 30, 25, .6); }
        .confirmation-dialog { width: min(480px, calc(100% - 2rem)); }
        .policy-dialog-header, .policy-dialog-actions { display: flex; align-items: center; justify-content: space-between; gap: .75rem; }
        .policy-dialog-header :is(h2, h3) { margin: 0; font-size: 1.2rem; }
        .policy-close { margin: 0; padding: .25rem .55rem; background: transparent; color: var(--muted); font-size: 1.7rem; }
        .policy-dialog-actions { justify-content: flex-end; flex-wrap: wrap; margin-top: 1rem; }
        .policy-dialog-actions button { margin: 0; }
        .sync-dialog { width: min(760px, calc(100% - 2rem)); }
        .sync-endpoints { display: grid; grid-template-columns: minmax(0, 1fr) auto minmax(0, 1fr); align-items: end; gap: 1rem; }
        .sync-endpoints label { min-width: 0; }
        .sync-endpoints > span { display: flex; align-items: center; justify-content: center; height: 44px; }
        .domain-setup-dialog .status { white-space: normal; }
        .domain-setup-address { font-weight: 600; }
        .domain-setup-dialog .site-table { min-width: 0; }
        .domain-setup-dialog :is(td, th) { overflow-wrap: anywhere; }
        .sync-choices { display: flex; gap: 1.5rem; flex-wrap: wrap; }
        .sync-table-list { max-height: 220px; overflow-y: auto; padding: .5rem; border: 1px solid var(--border); border-radius: 6px; }
        .status { font-size: .85rem; text-transform: uppercase; font-weight: 700; white-space: nowrap; }
        article[id^="domain-"] .status { white-space: normal; }
        fieldset { border: 0; padding: 0; margin: 1.5rem 0 0; }
        fieldset.address-controls { margin: 0; min-width: 0; }
        legend { font-weight: 600; }
        .palette-options { display: flex; flex-wrap: wrap; gap: .5rem 1.25rem; }
        .palette-options label, .checkbox-label { display: flex; align-items: center; gap: .45rem; }
        .swatch { display: inline-block; width: 1.2rem; height: 1.2rem; border-radius: 50%; border: 1px solid #888; }
        .swatch-forest { background: #1f3530; }
        .swatch-ocean { background: #193550; }
        .swatch-plum { background: #452b40; }
        .swatch-slate { background: #29333d; }
        @media (max-width: 480px) {
            .site-record-details { grid-template-columns: minmax(0, 1fr); gap: .2rem; }
            .site-record-details dd:not(:last-child) { margin-bottom: .65rem; }
            .sync-endpoints { grid-template-columns: minmax(0, 1fr); gap: .5rem; }
            .sync-endpoints label { margin-top: 0; }
            .sync-endpoints > span { justify-self: center; width: 24px; height: 24px; transform: rotate(90deg); }
        }
        @media (max-width: 700px) {
            .environment-card .site-record-actions { flex: 0 0 40px; }
            .environment-list-heading { flex-direction: column; align-items: flex-start; }
            header { padding: .75rem 1rem; }
            .mobile-menu-toggle { display: inline-flex; margin: 0; padding: .45rem; color: var(--text); background: transparent; border-color: var(--border); }
            .shell.with-navigation, .shell.with-navigation.is-collapsed { display: block; }
            .sidebar { height: auto; max-height: calc(100vh - var(--header-height)); padding: .6rem 1rem; }
            .sidebar.mobile-closed { display: none; }
            .sidebar nav { gap: .2rem; }
            .sidebar-toggle { display: none; }
            .is-collapsed .sidebar .nav-text { position: static; width: auto; height: auto; margin: 0; overflow: visible; clip: auto; white-space: normal; }
            main { padding: 1.25rem 1rem; }
            .card { padding: 1rem; }
            th, td { padding: .65rem; }
        }
    </style>
</head>
<body class="theme-{{ $branding->palette }}" x-data="{
    collapsed: false,
    mobileOpen: false,
    init() {
        try { this.collapsed = localStorage.getItem('aeris-sidebar-collapsed') === 'true' }
        catch (error) { console.warn('Could not read the sidebar preference.', error) }
        const header = this.$el.querySelector('header')
        const updateHeaderHeight = () => this.$el.style.setProperty('--header-height', `${header.getBoundingClientRect().height}px`)
        updateHeaderHeight()
        const observer = new ResizeObserver(updateHeaderHeight)
        observer.observe(header)
        this.stopHeaderObservation = () => observer.disconnect()
    },
    destroy() {
        this.stopHeaderObservation()
    },
    toggleSidebar() {
        this.collapsed = !this.collapsed
        try { localStorage.setItem('aeris-sidebar-collapsed', String(this.collapsed)) }
        catch (error) { console.warn('Could not save the sidebar preference.', error) }
    }
}">
    @php
        $userArea = request()->routeIs('user.*');
        $userSignedIn = $userArea && auth('web')->check();
        $managementSignedIn = ! $userArea && auth('management')->check();
        $managementEnrollmentRequired = $managementSignedIn && config('aeris.management_require_mfa') && ! auth('management')->user()->hasEnabledTwoFactorAuthentication();
        $showNavigation = $userSignedIn || ($managementSignedIn && ! $managementEnrollmentRequired);
    @endphp
    <svg aria-hidden="true" focusable="false" style="position:absolute;width:0;height:0;overflow:hidden">
        <symbol id="icon-menu" viewBox="0 0 24 24"><path d="M4 6h16M4 12h16M4 18h16"/></symbol>
        <symbol id="icon-dashboard" viewBox="0 0 24 24"><rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/></symbol>
        <symbol id="icon-organizations" viewBox="0 0 24 24"><path d="M3 21h18M5 21V5l7-3v19M12 8h7v13M8 7v1M8 11v1M8 15v1M15 12v1M18 12v1M15 16v1M18 16v1"/></symbol>
        <symbol id="icon-users" viewBox="0 0 24 24"><circle cx="9" cy="8" r="3"/><path d="M3 20v-1a6 6 0 0 1 12 0v1M16 5a3 3 0 0 1 0 6M18 14a5 5 0 0 1 3 5v1"/></symbol>
        <symbol id="icon-account" viewBox="0 0 24 24"><circle cx="12" cy="8" r="3.5"/><path d="M5 20v-1a7 7 0 0 1 14 0v1"/></symbol>
        <symbol id="icon-sites" viewBox="0 0 24 24"><rect x="3" y="4" width="18" height="16" rx="2"/><path d="M3 9h18M7 6.5h.01M10 6.5h.01"/></symbol>
        <symbol id="icon-portal-users" viewBox="0 0 24 24"><path d="M12 3 4 6v5c0 5 3 8 8 10 5-2 8-5 8-10V6l-8-3Z"/><circle cx="12" cy="10" r="2"/><path d="M8.5 16a3.5 3.5 0 0 1 7 0"/></symbol>
        <symbol id="icon-workers" viewBox="0 0 24 24"><rect x="3" y="3" width="18" height="7" rx="2"/><rect x="3" y="14" width="18" height="7" rx="2"/><path d="M7 6.5h.01M7 17.5h.01M11 6.5h6M11 17.5h6"/></symbol>
        <symbol id="icon-backup" viewBox="0 0 24 24"><path d="M4 5h16v14H4zM4 9h16M9 13h6M12 11v6"/></symbol>
        <symbol id="icon-restore" viewBox="0 0 24 24"><path d="M4 10V4m0 6h6M4 10a8 8 0 1 1 0 6M12 8v5l3 2"/></symbol>
        <symbol id="icon-clone" viewBox="0 0 24 24"><rect x="8" y="8" width="13" height="13" rx="2"/><path d="M16 8V3H3v13h5"/></symbol>
        <symbol id="icon-settings" viewBox="0 0 24 24"><circle cx="12" cy="12" r="3"/><path d="M19 13.5v-3l-2-.5a6 6 0 0 0-.6-1.4l1-1.8-2.2-2.2-1.8 1a6 6 0 0 0-1.4-.6l-.5-2h-3l-.5 2a6 6 0 0 0-1.4.6l-1.8-1-2.2 2.2 1 1.8a6 6 0 0 0-.6 1.4l-2 .5v3l2 .5a6 6 0 0 0 .6 1.4l-1 1.8 2.2 2.2 1.8-1a6 6 0 0 0 1.4.6l.5 2h3l.5-2a6 6 0 0 0 1.4-.6l1.8 1 2.2-2.2-1-1.8a6 6 0 0 0 .6-1.4l2-.5Z" transform="translate(2 0)"/></symbol>
        <symbol id="icon-collapse" viewBox="0 0 24 24"><rect x="3" y="4" width="18" height="16" rx="2"/><path d="M9 4v16M16 9l-3 3 3 3"/></symbol>
        <symbol id="icon-open-site" viewBox="0 0 24 24"><path d="M13 5h6v6M19 5l-9 9"/><path d="M19 14v4a1 1 0 0 1-1 1H6a1 1 0 0 1-1-1V6a1 1 0 0 1 1-1h4"/></symbol>
        <symbol id="icon-start" viewBox="0 0 24 24"><path d="M8 5v14l11-7z"/></symbol>
        <symbol id="icon-stop" viewBox="0 0 24 24"><rect x="6" y="6" width="12" height="12" rx="2"/></symbol>
        <symbol id="icon-remove-containers" viewBox="0 0 24 24"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="M7 9h10M7 14h10"/></symbol>
        <symbol id="icon-refresh" viewBox="0 0 24 24"><path d="M20 7v5h-5M4 17v-5h5"/><path d="M5.5 9a7 7 0 0 1 12-2L20 12M4 12l2.5 5a7 7 0 0 0 12-2"/></symbol>
        <symbol id="icon-information" viewBox="0 0 24 24"><path d="M5 4h14v16H5zM8 8h8M8 12h8M8 16h5"/></symbol>
        <symbol id="icon-edit" viewBox="0 0 24 24"><path d="M4 20l4-.8L19 8l-3-3L5 16l-1 4ZM14.5 6.5l3 3"/></symbol>
        <symbol id="icon-key" viewBox="0 0 24 24"><circle cx="8" cy="15" r="4"/><path d="M11 12l8-8 2 2-2 2 1 1-2 2-1-1-3 3"/></symbol>
        <symbol id="icon-delete" viewBox="0 0 24 24"><path d="M4 7h16M9 7V4h6v3M6 7l1 13h10l1-13M10 10v7M14 10v7"/></symbol>
        <symbol id="icon-more" viewBox="0 0 24 24"><circle cx="12" cy="5" r="1"/><circle cx="12" cy="12" r="1"/><circle cx="12" cy="19" r="1"/></symbol>
        <symbol id="icon-code" viewBox="0 0 24 24"><path d="m8 7-5 5 5 5m8-10 5 5-5 5m-3-15-2 20"/></symbol>
    </svg>
    <header>
        <div class="header-brand">
            @if ($showNavigation)
                <button class="mobile-menu-toggle" type="button" x-cloak x-on:click="mobileOpen = !mobileOpen" :aria-expanded="mobileOpen.toString()" aria-controls="portal-sidebar" :aria-label="mobileOpen ? @js(\MM\Aeris\Support\Copy::text('sites.layout.action-close-navigation')) : @js(\MM\Aeris\Support\Copy::text('sites.layout.action-open-navigation'))"><svg class="nav-icon" aria-hidden="true"><use href="#icon-menu"></use></svg></button>
            @endif
            <a class="brand" href="{{ $userArea ? route('user.home') : route($managementEnrollmentRequired ? 'management.security' : 'sites.index') }}" wire:navigate>
                @if ($branding->logo_path)
                    <img src="{{ route('branding.logo') }}" alt="">
                @endif
                <span>{{ $branding->portal_name }}</span>
            </a>
        </div>
        @if ($userSignedIn || $managementSignedIn)
            <nav aria-label="{{ $userSignedIn ? \MM\Aeris\Support\Copy::text('sites.layout.text-user-account') : \MM\Aeris\Support\Copy::text('sites.layout.text-portal-user-account') }}">
                <details class="account-nav" x-data x-on:click.outside="$el.removeAttribute('open')" x-on:keydown.escape.stop="$el.removeAttribute('open'); $refs.accountToggle.focus()">
                    <summary class="account-toggle" aria-label="{{ \MM\Aeris\Support\Copy::text('sites.layout.aria-label-account-menu') }}" x-ref="accountToggle">
                        <svg class="nav-icon" aria-hidden="true"><use href="#icon-account"></use></svg>
                    </summary>
                    <div class="account-menu">
                        <span class="account-menu-name">{{ $userSignedIn ? auth('web')->user()->name : auth('management')->user()->name }}</span>
                        <a href="{{ $userSignedIn ? route('user.security') : route('management.security') }}">@copy('sites.layout.a-manage-account')</a>
                        <form method="post" action="{{ $userSignedIn ? route('user.logout') : route('logout') }}">
                            @csrf
                            <button type="submit">@copy('sites.layout.button-sign-out')</button>
                        </form>
                    </div>
                </details>
            </nav>
        @endif
    </header>
    <div class="shell @if ($showNavigation) with-navigation @endif" :class="{ 'is-collapsed': collapsed }">
        @if ($userSignedIn)
            <aside id="portal-sidebar" class="sidebar" :class="{ 'mobile-closed': !mobileOpen }">
                <nav aria-label="{{ \MM\Aeris\Support\Copy::text('sites.layout.aria-label-user-navigation') }}">
                    @include('aeris::sites.navigation-link', ['href' => route('user.home'), 'current' => request()->routeIs('user.home', 'user.organizations.*'), 'icon' => 'organizations', 'label' => \MM\Aeris\Support\Copy::text('sites.layout.text-your-organizations'), 'navigate' => true])
                </nav>
                <button type="button" class="sidebar-toggle" x-cloak x-on:click="toggleSidebar()" :aria-label="collapsed ? @js(\MM\Aeris\Support\Copy::text('sites.layout.action-expand-sidebar')) : @js(\MM\Aeris\Support\Copy::text('sites.layout.action-collapse-sidebar'))" :aria-expanded="(!collapsed).toString()"><svg class="nav-icon" aria-hidden="true"><use href="#icon-collapse"></use></svg><span class="nav-text">@copy('sites.layout.action-collapse-sidebar')</span></button>
            </aside>
        @elseif ($managementSignedIn && ! $managementEnrollmentRequired)
            <aside id="portal-sidebar" class="sidebar" :class="{ 'mobile-closed': !mobileOpen }">
                <nav aria-label="{{ \MM\Aeris\Support\Copy::text('sites.layout.aria-label-portal-navigation') }}">
                    @php($superAdmin = auth('management')->user()->role === \MM\Aeris\Enums\PortalRole::SuperAdmin)
                    @if ($branding->organizationsEnabled())
                        @if ($superAdmin) @include('aeris::sites.navigation-link', ['href' => route('sites.index'), 'current' => request()->routeIs('sites.index'), 'icon' => 'dashboard', 'label' => \MM\Aeris\Support\Copy::text('sites.layout.text-dashboard'), 'navigate' => true]) @endif
                        @include('aeris::sites.navigation-link', ['href' => route('organizations.index'), 'current' => request()->routeIs('organizations.*'), 'icon' => 'organizations', 'label' => \MM\Aeris\Support\Copy::text('sites.layout.text-organizations'), 'navigate' => true])
                        @if ($branding->usersEnabled())
                            @include('aeris::sites.navigation-link', ['href' => route('management.users.index'), 'current' => request()->routeIs('management.users.*'), 'icon' => 'users', 'label' => \MM\Aeris\Support\Copy::text('sites.layout.text-users'), 'navigate' => false])
                        @endif
                        @if ($superAdmin && $branding->localSitesVisible()) @include('aeris::sites.navigation-link', ['href' => route('sites.local'), 'current' => request()->routeIs('sites.local', 'sites.create', 'sites.show', 'sites.delete'), 'icon' => 'sites', 'label' => \MM\Aeris\Support\Copy::text('sites.layout.text-local-sites'), 'navigate' => true]) @endif
                    @elseif ($superAdmin && $branding->localSitesVisible())
                        @include('aeris::sites.navigation-link', ['href' => route('sites.index'), 'current' => request()->routeIs('sites.*'), 'icon' => 'sites', 'label' => \MM\Aeris\Support\Copy::text('sites.layout.text-sites'), 'navigate' => true])
                    @endif
                    @include('aeris::sites.navigation-link', ['href' => route('backups.index'), 'current' => request()->routeIs('backups.*'), 'icon' => 'backup', 'label' => \MM\Aeris\Support\Copy::text('sites.layout.text-backups'), 'navigate' => true])
                    @if ($superAdmin)
                    @include('aeris::sites.navigation-link', ['href' => route('management.portal-users.index'), 'current' => request()->routeIs('management.portal-users.*'), 'icon' => 'portal-users', 'label' => \MM\Aeris\Support\Copy::text('sites.layout.text-portal-users'), 'navigate' => false])
                    @include('aeris::sites.navigation-link', ['href' => route('workers.index'), 'current' => request()->routeIs('workers.*'), 'icon' => 'workers', 'label' => \MM\Aeris\Support\Copy::text('sites.layout.text-workers'), 'navigate' => true])
                    @include('aeris::sites.navigation-link', ['href' => route('settings.edit'), 'current' => request()->routeIs('settings.*', 'integrations.*'), 'icon' => 'settings', 'label' => \MM\Aeris\Support\Copy::text('sites.layout.text-settings'), 'navigate' => true])
                    @endif
                </nav>
                <button type="button" class="sidebar-toggle" x-cloak x-on:click="toggleSidebar()" :aria-label="collapsed ? @js(\MM\Aeris\Support\Copy::text('sites.layout.action-expand-sidebar')) : @js(\MM\Aeris\Support\Copy::text('sites.layout.action-collapse-sidebar'))" :aria-expanded="(!collapsed).toString()"><svg class="nav-icon" aria-hidden="true"><use href="#icon-collapse"></use></svg><span class="nav-text">@copy('sites.layout.action-collapse-sidebar')</span></button>
            </aside>
        @endif
        <main>
            @php($pageNotices = $__env->yieldPushContent('page-notices'))
            @if ($pageNotices !== '')
                {!! $pageNotices !!}
            @else
                @include('aeris::components.page-notices')
            @endif
            @yield('content')
        </main>
    </div>
    @include('aeris::guides.drawer')
    <script defer data-navigate-once src="{{ asset('vendor/aeris/js/environment-sync.js') }}"></script>
    @livewireScripts
</body>
</html>
