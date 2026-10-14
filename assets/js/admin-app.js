/**
 * PushRow — Admin App
 *
 * Single-page interface for connecting Google Sheets, building sync jobs,
 * and monitoring runs. This file is the free plugin's app. PushRow Pro adds
 * its screens and options from pro/assets/js/admin-pro.js through wp.hooks
 * filters named pushrow.* (see "Extension API" below): each Pro slot shows an
 * upgrade prompt here until Pro fills it.
 *
 * Rendering: each page is a template string swapped into the app root. All
 * interaction runs through two delegated listeners attached once at startup
 * (see wireDelegation) rather than re-binding every node on every render —
 * the previous approach also attached a fresh document-level click listener
 * per render, which accumulated for the life of the page.
 */
(function () {
    'use strict';

    const { restUrl, nonce, version, authQuery, edition, upgradeUrl } = window.pushRowProData || {};
    const IS_PRO = edition === 'pro';

    const ROOT_ID = 'pushrow-pro-admin-app';

    /* ═══════════════════════════ API ═══════════════════════════ */

    async function api(endpoint, opts = {}) {
        const cfg = {
            credentials: 'same-origin',
            headers: { 'X-WP-Nonce': nonce, 'Content-Type': 'application/json' },
            ...opts,
        };
        if (cfg.body && typeof cfg.body === 'object') cfg.body = JSON.stringify(cfg.body);
        try {
            const r = await fetch(restUrl + endpoint, cfg);
            return await r.json();
        } catch (e) {
            console.error('PushRow API error:', e);
            return { success: false, message: e.message };
        }
    }

    /** Coerce an API result to an array — endpoints return {message} on error. */
    const asList = (v) => (Array.isArray(v) ? v : []);

    /* ═══════════════════════════ State ═══════════════════════════ */

    let S = {
        page: location.hash.replace('#', '') || '/dashboard',
        auth: null, providers: [], targets: [], jobs: [], logs: [],
        intervals: [], loading: true, editJobId: null,
        wiz: {},
        spreadsheets: [], tabs: [], sheetHeaders: [], providerFields: [],
        providerFilters: [], providerTriggers: [],
        targetFields: [], targetUniqueKeys: [], targetSettingsDef: [],
        accountEmail: null,
        logFilters: { job_id: '', status: '', type: '' },
        automationTriggers: {},
        jobsPage: 1, logsPage: 1,
    };

    function blankWizard() {
        return {
            step: 1, name: '', direction: '', provider_id: '', target_id: '', target_settings: {},
            spreadsheet_id: '', spreadsheet_name: '', sheet_tab_name: 'Sheet1', sheet_tab_id: 0,
            field_mapping: [], unique_key: '', sync_behavior: 'create_update',
            schedule_interval: 'none', chunk_size: 100,
            realtime_enabled: false, realtime_triggers: [], filters: {}, clear_before_sync: false,
        };
    }
    S.wiz = blankWizard();

    function resetWizard() {
        S.wiz = blankWizard();
        S.wiz.name = 'Sync job ' + (S.jobs.length + 1);
        S.spreadsheets = []; S.tabs = []; S.sheetHeaders = [];
        S.providerFields = []; S.providerFilters = []; S.providerTriggers = [];
        S.targetFields = []; S.targetUniqueKeys = []; S.targetSettingsDef = [];
    }

    /* ═══════════════════════════ Helpers ═══════════════════════════ */

    const ESC_MAP = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' };
    /** Escape for HTML text and attribute contexts. */
    function esc(s) {
        if (s === null || s === undefined) return '';
        return String(s).replace(/[&<>"']/g, (c) => ESC_MAP[c]);
    }

    /** Sheet column letter for a 0-based index: A, B … Z, AA, AB … */
    function colLetter(index) {
        let letter = '';
        while (index >= 0) {
            letter = String.fromCharCode((index % 26) + 65) + letter;
            index = Math.floor(index / 26) - 1;
        }
        return letter;
    }

    function timeAgo(dateStr) {
        if (!dateStr) return '';
        const now = Date.now(), then = new Date(dateStr.replace(' ', 'T')).getTime();
        if (isNaN(then)) return dateStr;
        const secs = Math.floor(Math.abs(now - then) / 1000);
        const future = then > now;
        if (secs < 60) return future ? 'in a moment' : 'just now';
        const mins = Math.floor(secs / 60);
        if (mins < 60) return future ? `in ${mins}m` : `${mins}m ago`;
        const hrs = Math.floor(mins / 60);
        if (hrs < 24) return future ? `in ${hrs}h ${mins % 60}m` : `${hrs}h ${mins % 60}m ago`;
        const days = Math.floor(hrs / 24);
        if (days < 30) return future ? `in ${days}d` : `${days}d ago`;
        const months = Math.floor(days / 30);
        return future ? `in ${months}mo` : `${months}mo ago`;
    }

    const $ = (id) => document.getElementById(id);
    const val = (id) => ($(id)?.value ?? '').trim();
    const root = () => $(ROOT_ID);

    /** Readable cadence for a schedule interval key. */
    function cadenceLabel(interval) {
        if (!interval || interval === 'none') return '';
        const known = {
            every_5_minutes: 'Every 5 minutes',
            every_15_minutes: 'Every 15 minutes',
            every_30_minutes: 'Every 30 minutes',
            hourly: 'Hourly',
            every_6_hours: 'Every 6 hours',
            every_12_hours: 'Every 12 hours',
            daily: 'Daily',
            weekly: 'Weekly',
        };
        if (known[interval]) return known[interval];
        // Unknown keys (e.g. added by a filter) still read sensibly.
        const words = interval.replace(/_/g, ' ');
        return words.charAt(0).toUpperCase() + words.slice(1);
    }

    /** Human label for a job's data type, resolving post-type specificity. */
    function dataTypeLabel(job) {
        if (job.direction === 'sheet_to_wp' && job.target_id) {
            const tgt = S.targets.find((t) => t.id === job.target_id);
            const pt = tgt?.post_types?.find((p) => p.value === job.target_settings?.default_post_type);
            return pt ? pt.label : (tgt?.label || job.target_id);
        }
        const prov = S.providers.find((p) => p.id === job.provider_id);
        const pt = prov?.post_types?.find((p) => p.value === job.filters?.post_type);
        return pt ? pt.label : (prov?.label || job.provider_id);
    }

    /** Whether a job runs on a schedule. */
    const isScheduled = (j) => !!j.schedule_interval && j.schedule_interval !== 'none';
    /** Whether a job runs on its own: on a schedule or in real time. */
    const isAutomated = (j) => isScheduled(j) || !!j.realtime_enabled;

    /* ═══════════════════════════ Extension API ═══════════════════════════ */

    /**
     * Extensions (PushRow Pro, add-ons) hook in with wp.hooks filters named
     * pushrow.<slot>. Each slot passes the core default and uses what comes
     * back, so the free plugin shows an upgrade prompt where Pro shows the
     * feature. Async slots pass a promise and await the one returned.
     * window.PushRowAdmin (end of file) exposes the helpers extensions need.
     */
    const hooks = window.wp && window.wp.hooks;
    const filter = (slot, value, ...args) => (hooks ? hooks.applyFilters('pushrow.' + slot, value, ...args) : value);
    const emit = (slot, ...args) => { if (hooks) hooks.doAction('pushrow.' + slot, ...args); };

    /** Delegated click handlers from extensions: [selector, fn(el, event)]. */
    const extClicks = [];
    /** Change handlers from extensions: fn(target, event), true when handled. */
    const extChanges = [];

    /* ═══════════════════════════ Toasts ═══════════════════════════ */

    let toastHost = null;
    function toast(msg, type = 'success') {
        if (!toastHost) {
            toastHost = document.createElement('div');
            toastHost.className = 'pr-toasts';
            document.body.appendChild(toastHost);
        }
        const mark = type === 'error' ? '!' : type === 'info' ? '›' : '✓';
        const kind = type === 'error' ? 'error' : type === 'info' ? 'info' : 'ok';
        const el = document.createElement('div');
        el.className = `pr-toast pr-toast-${kind}`;
        el.setAttribute('role', type === 'error' ? 'alert' : 'status');
        el.innerHTML = `<span class="pr-toast-mark">${mark}</span><span>${esc(msg)}</span>`;
        toastHost.appendChild(el);
        setTimeout(() => {
            el.classList.add('is-leaving');
            setTimeout(() => el.remove(), 200);
        }, 4200);
    }

    /* ═══════════════════════════ Router ═══════════════════════════ */

    const pages = {
        '/dashboard': pgDashboard, '/jobs': pgJobs, '/jobs/new': pgWizard,
        '/jobs/edit': pgWizard, '/automation': pgAutomationUpsell,
        '/logs': pgLogs, '/settings': pgSettings, '/wizard': pgOnboarding,
    };

    function guardPage(p) {
        if (!S.auth?.is_connected && p !== '/settings' && p !== '/wizard') return '/settings';
        return p;
    }

    function applyRoute(p, pushHash) {
        p = guardPage(p);
        if (p === '/jobs/new') { S.editJobId = null; resetWizard(); }
        S.page = p;
        if (pushHash) location.hash = p;
        render();
        emit('route', p);
    }

    const nav = (p) => applyRoute(p, true);

    window.addEventListener('hashchange', () => {
        applyRoute(location.hash.replace('#', '') || '/dashboard', false);
    });

    /* ═══════════════════════════ Render ═══════════════════════════ */

    const DOCS_URL = 'https://getpushrow.com/docs/';
    const SUPPORT_URL = 'https://getpushrow.com/contact/';
    const PRICING_URL = 'https://getpushrow.com/pricing/';
    const COMPANY_URL = 'https://wpankit.com/';
    const NEW_TAB = '<span class="screen-reader-text"> (opens in a new tab)</span>';

    /** The PushRow mark: a teal tile of rows with the amber row pushed out as an arrow. */
    const MARK = `<svg class="pr-mark" viewBox="0.95 -1 40 40" aria-hidden="true" focusable="false">
        <rect x="1" y="2" width="34" height="34" rx="9" fill="#0E7C86"/>
        <rect x="8" y="9.5" width="16" height="5" rx="2.5" fill="#fff" fill-opacity=".6"/>
        <rect x="8" y="23.5" width="16" height="5" rx="2.5" fill="#fff" fill-opacity=".6"/>
        <path fill="#F5A524" d="M10.5 16.2H28.4L26.9 13.2A1.7 1.7 0 0 1 29.3 11L40 17.6A1.65 1.65 0 0 1 40 20.4L29.3 27A1.7 1.7 0 0 1 26.9 24.8L28.4 21.8H10.5A2.8 2.8 0 0 1 10.5 16.2Z"/>
    </svg>`;

    const icon = (name) => `<span class="dashicons ${name}" aria-hidden="true"></span>`;

    function render() {
        const app = root();
        if (!app) return;

        // Keep the viewport steady across re-renders of the same page.
        const y = window.scrollY;
        app.classList.add('pr-app');

        if (S.loading) {
            app.innerHTML = `${topbar({ minimal: true })}<div class="pr-main">${skeleton()}</div>`;
            return;
        }

        const fn = filter('pages', { ...pages })[S.page] || pgDashboard;
        const onboarding = S.page === '/wizard';
        app.classList.toggle('is-onboarding', onboarding);
        app.innerHTML = onboarding
            ? `${topbar({ minimal: true })}<div class="pr-main pr-main-onboard">${fn()}</div>${footer()}`
            : `${topbar()}${tabs()}<div class="pr-main">${fn()}</div>${footer()}`;

        if (app.querySelector('[data-col-chip]')) renumberColumns();

        window.scrollTo({ top: y });
    }

    function topbar(opts = {}) {
        const a = S.auth || {};
        let end = '';
        if (!opts.minimal) {
            const status = a.is_connected
                ? `<span class="pr-conn is-on" title="${esc(S.accountEmail || 'Google Sheets connected')}">
                        <span class="pr-conn-dot" aria-hidden="true"></span>
                        <span class="pr-conn-text">${S.accountEmail ? esc(S.accountEmail) : 'Google connected'}</span>
                   </span>`
                : `<button type="button" class="pr-conn is-off" data-nav="/settings">
                        <span class="pr-conn-dot" aria-hidden="true"></span>
                        <span class="pr-conn-text">Google not connected</span>
                   </button>`;
            end = `<div class="pr-topbar-end">
                ${status}
                ${a.is_connected ? `<button type="button" class="pr-btn pr-btn-primary" data-nav="/jobs/new">${icon('dashicons-plus-alt2')}New sync job</button>` : ''}
            </div>`;
        }
        return `<div class="pr-topbar">
            <div class="pr-brand">
                ${MARK}
                <span class="pr-brand-name">PushRow</span>
                ${IS_PRO ? '<span class="pr-pro">Pro</span>' : ''}
            </div>
            ${end}
        </div>`;
    }

    const TABS = [
        ['/dashboard', 'Overview', 'dashicons-dashboard'],
        ['/jobs', 'Sync jobs', 'dashicons-randomize'],
        ['/automation', 'Automation', 'dashicons-controls-repeat'],
        ['/logs', 'Activity', 'dashicons-list-view'],
        ['/settings', 'Settings', 'dashicons-admin-generic'],
    ];

    function tabs() {
        const connected = S.auth?.is_connected;
        const current = S.page.indexOf('/jobs') === 0 ? '/jobs' : S.page;
        return `<nav class="pr-tabs" aria-label="PushRow sections"><div class="pr-tabs-inner">${TABS.map(([p, label, ic]) => {
            const on = current === p;
            const locked = !connected && p !== '/settings';
            const n = p === '/jobs' ? S.jobs.length : 0;
            const base = p === '/automation' ? '<span class="pr-pill-pro">Pro</span>' : (n ? `<span class="pr-tab-count">${n}</span>` : '');
            const count = filter('tabs.badge', base, p);
            return `<button type="button" class="pr-tab ${on ? 'is-active' : ''}" data-nav="${p}" ${on ? 'aria-current="page"' : ''} ${locked ? 'disabled' : ''}>
                ${icon(ic)}<span>${label}</span>${count}
            </button>`;
        }).join('')}</div></nav>`;
    }

    function skeleton() {
        return `<div class="pr-skeleton" aria-busy="true" aria-live="polite">
            <span class="screen-reader-text">Loading your workspace…</span>
            <div class="pr-sk pr-sk-title"></div>
            <div class="pr-kpis">${'<div class="pr-sk pr-sk-card"></div>'.repeat(4)}</div>
            <div class="pr-sk pr-sk-panel"></div>
        </div>`;
    }

    function footer() {
        return `<div class="pr-footer">
            <span class="pr-footer-product">${MARK}PushRow for Google Sheets${IS_PRO ? ' Pro' : ''} <span class="pr-footer-ver">v${esc(version)}</span></span>
            <nav class="pr-footer-links" aria-label="PushRow resources">
                <a href="${DOCS_URL}" target="_blank" rel="noopener">Documentation${NEW_TAB}</a>
                <a href="${SUPPORT_URL}" target="_blank" rel="noopener">Support${NEW_TAB}</a>
                <span>Built by <a href="${COMPANY_URL}" target="_blank" rel="noopener">WPAnkit${NEW_TAB}</a></span>
            </nav>
        </div>`;
    }

    /** Page title row: heading, one-line description and optional actions. */
    function pageHead(title, desc, actions = '') {
        return `<div class="pr-head">
            <div class="pr-head-text">
                <h1 class="pr-title">${title}</h1>
                ${desc ? `<p class="pr-desc">${desc}</p>` : ''}
            </div>
            ${actions ? `<div class="pr-head-actions">${actions}</div>` : ''}
        </div>`;
    }

    function emptyState(ic, title, text, actions = '') {
        return `<div class="pr-card pr-empty">
            <span class="pr-empty-icon">${icon(ic)}</span>
            <h2>${title}</h2>
            <p>${text}</p>
            ${actions ? `<div class="pr-btn-row pr-btn-row-center">${actions}</div>` : ''}
        </div>`;
    }

    function pager(total, page, perPage, attr) {
        const pageCount = Math.ceil(total / perPage);
        if (pageCount <= 1) return '';
        const from = (page - 1) * perPage + 1;
        const to = Math.min(page * perPage, total);
        return `<div class="pr-pager">
            <span class="pr-pager-count">Showing ${from}–${to} of ${total}</span>
            <div class="pr-pager-nav">
                <button type="button" class="pr-btn pr-btn-secondary pr-btn-sm" data-page-${attr}="${page - 1}" ${page <= 1 ? 'disabled' : ''}>${icon('dashicons-arrow-left-alt2')}Previous</button>
                <span class="pr-pager-pos">Page ${page} of ${pageCount}</span>
                <button type="button" class="pr-btn pr-btn-secondary pr-btn-sm" data-page-${attr}="${page + 1}" ${page >= pageCount ? 'disabled' : ''}>Next${icon('dashicons-arrow-right-alt2')}</button>
            </div>
        </div>`;
    }

    /** Source → destination indicator for a job. */
    function flowRail(job, live) {
        const isExport = job.direction === 'wp_to_sheet';
        const sheet = [job.spreadsheet_name || 'Spreadsheet', job.sheet_tab_name].filter(Boolean).join(' · ');
        const wp = dataTypeLabel(job);
        const a = isExport ? wp : sheet;
        const b = isExport ? sheet : wp;
        const iconA = isExport ? 'dashicons-wordpress-alt' : 'dashicons-media-spreadsheet';
        const iconB = isExport ? 'dashicons-media-spreadsheet' : 'dashicons-wordpress-alt';
        return `<span class="pr-flow ${live ? 'is-live' : ''}" data-flow="${isExport ? 'export' : 'import'}">
            <span class="pr-flow-node" title="${esc(a)}">${icon(iconA)}<span class="pr-flow-text">${esc(a)}</span></span>
            <span class="pr-flow-arrow">${icon('dashicons-arrow-right-alt')}<span class="screen-reader-text">${isExport ? 'exports to' : 'imports into'}</span></span>
            <span class="pr-flow-node" title="${esc(b)}">${icon(iconB)}<span class="pr-flow-text">${esc(b)}</span></span>
        </span>`;
    }

    function statusBadge(status) {
        if (status === 'active') return '<span class="pr-badge pr-badge-ok"><span class="pr-dot"></span>Active</span>';
        if (status === 'paused') return '<span class="pr-badge pr-badge-warn"><span class="pr-dot"></span>Paused</span>';
        return '<span class="pr-badge pr-badge-neutral"><span class="pr-dot"></span>Draft</span>';
    }

    function outcomeBadge(status) {
        return status === 'success'
            ? '<span class="pr-badge pr-badge-ok"><span class="pr-dot"></span>Success</span>'
            : '<span class="pr-badge pr-badge-bad"><span class="pr-dot"></span>Failed</span>';
    }

    const LOG_TYPES = { export: 'Export', import: 'Import', sync_single: 'Real-time', scheduled: 'Scheduled' };
    const logType = (t) => LOG_TYPES[t] || String(t || '').replace(/_/g, ' ');

    /* ═══════════════════════════ Overview ═══════════════════════════ */

    function pgDashboard() {
        const connected = S.auth?.is_connected;
        if (!connected && !S.auth?.has_credentials) return pgOnboarding();

        if (!S.jobs.length) {
            return `${pageHead('Welcome to PushRow', 'Create a sync job to choose what moves, where it lands and when it runs.')}
            ${startCards()}
            ${resourcesCard()}`;
        }

        const count = (st) => S.jobs.filter((j) => j.status === st).length;
        const stats = S.logs.reduce((acc, l) => {
            if (l.status === 'success') { acc.rows += parseInt(l.rows_processed, 10) || 0; acc.ok++; } else acc.failed++;
            return acc;
        }, { ok: 0, rows: 0, failed: 0 });
        const runs = S.logs.length;

        return `${pageHead('Overview', 'Your WordPress and Google Sheets workspace at a glance.')}
        <div class="pr-kpis">
            ${kpi('dashicons-randomize', 'Sync jobs', S.jobs.length, `${count('active')} active · ${count('paused')} paused · ${count('draft')} draft`)}
            ${kpi('dashicons-editor-table', 'Rows synced', stats.rows.toLocaleString(), runs ? `Across the last ${runs} run${runs === 1 ? '' : 's'}` : 'No runs yet')}
            ${filter('dashboard.automationKpi', upsellKpi())}
            ${kpi(stats.failed ? 'dashicons-warning' : 'dashicons-yes-alt', 'Failed runs', stats.failed, stats.failed ? 'Check the activity log for details' : 'Recent runs all succeeded', stats.failed ? 'bad' : 'ok')}
        </div>
        <div class="pr-split">
            <section class="pr-card pr-card-flush" aria-labelledby="pr-recent">
                <div class="pr-card-head">
                    <h2 id="pr-recent">Recent activity</h2>
                    ${S.logs.length ? '<button type="button" class="pr-link-btn" data-nav="/logs">View all activity' + icon('dashicons-arrow-right-alt2') + '</button>' : ''}
                </div>
                ${S.logs.length ? activityList(S.logs.slice(0, 6)) : '<p class="pr-card-empty">Runs appear here as soon as a job syncs.</p>'}
            </section>
            <div class="pr-stack">
                <section class="pr-card" aria-labelledby="pr-health">
                    <div class="pr-card-head pr-card-head-tight">
                        <h2 id="pr-health">Jobs</h2>
                        <button type="button" class="pr-link-btn" data-nav="/jobs">Manage${icon('dashicons-arrow-right-alt2')}</button>
                    </div>
                    <ul class="pr-health">${S.jobs.slice(0, 5).map((j) => `<li>
                        <span class="pr-health-dot ${j.last_run_status === 'error' ? 'is-bad' : j.status === 'active' ? 'is-ok' : 'is-idle'}" aria-hidden="true"></span>
                        <span class="pr-health-name">${esc(j.name || 'Untitled')}</span>
                        <span class="pr-health-meta">${j.last_run_at ? (j.last_run_status === 'error' ? 'Failed ' : 'Ran ') + esc(timeAgo(j.last_run_at)) : 'Never run'}</span>
                    </li>`).join('')}</ul>
                </section>
                ${resourcesCard()}
            </div>
        </div>`;
    }

    function kpi(ic, label, value, sub, tone = '') {
        return `<div class="pr-kpi ${tone ? 'is-' + tone : ''}">
            <span class="pr-kpi-icon">${icon(ic)}</span>
            <span class="pr-kpi-label">${esc(label)}</span>
            <span class="pr-kpi-value">${esc(value)}</span>
            <span class="pr-kpi-sub">${esc(sub)}</span>
        </div>`;
    }

    function startCards() {
        return `<div class="pr-start">
            <button type="button" class="pr-start-card" data-nav="/jobs/new">
                <span class="pr-start-art" data-flow="export">${icon('dashicons-wordpress-alt')}${icon('dashicons-arrow-right-alt')}${icon('dashicons-media-spreadsheet')}</span>
                <strong>Export to Google Sheets</strong>
                <span>${filter('dashboard.exportText', 'Send posts, pages and users to a sheet, and update the rows whenever you run the job.')}</span>
                <span class="pr-start-cta">Create an export job${icon('dashicons-arrow-right-alt2')}</span>
            </button>
            ${filter('dashboard.importCard', upsellImportCard())}
        </div>`;
    }

    /* ═══════════════════════════ Upgrade prompts ═══════════════════════════ */

    // Defaults for the Pro slots. Pro replaces each through its filter.

    const PRO_PILL = '<span class="pr-pill-pro">Pro</span>';

    function proLink(label, cls = 'pr-btn pr-btn-primary') {
        return `<a class="${cls}" href="${esc(upgradeUrl)}" target="_blank" rel="noopener">${label}${NEW_TAB}</a>`;
    }

    function upsellKpi() {
        return `<a class="pr-kpi pr-kpi-upsell" href="${esc(upgradeUrl)}" target="_blank" rel="noopener">
            <span class="pr-kpi-icon">${icon('dashicons-controls-repeat')}</span>
            <span class="pr-kpi-label">Automation ${PRO_PILL}</span>
            <span class="pr-kpi-value pr-kpi-value-text">Schedules and real-time sync</span>
            <span class="pr-kpi-sub">Keep sheets current automatically${NEW_TAB}</span>
        </a>`;
    }

    function upsellImportCard() {
        return `<a class="pr-start-card pr-start-card-upsell" href="${esc(upgradeUrl)}" target="_blank" rel="noopener">
            <span class="pr-start-art" data-flow="import">${icon('dashicons-media-spreadsheet')}${icon('dashicons-arrow-right-alt')}${icon('dashicons-wordpress-alt')}</span>
            <strong>Import into WordPress ${PRO_PILL}</strong>
            <span>Turn sheet rows into posts, users, products, coupons or database records with PushRow Pro.</span>
            <span class="pr-start-cta">See PushRow Pro${NEW_TAB}${icon('dashicons-external')}</span>
        </a>`;
    }

    function upsellDirCard() {
        return `<a class="pr-dir pr-dir-upsell" href="${esc(upgradeUrl)}" target="_blank" rel="noopener">
            <span class="pr-dir-art" data-flow="import">${icon('dashicons-media-spreadsheet')}${icon('dashicons-arrow-right-alt')}${icon('dashicons-wordpress-alt')}</span>
            <strong>Import into WordPress ${PRO_PILL}</strong>
            <span>Turn sheet rows into posts, products, users or table records with PushRow Pro.${NEW_TAB}</span>
        </a>`;
    }

    function upsellDataTypes() {
        return `<div class="pr-subpanel pr-upsell-strip">
            <span class="pr-upsell-strip-icon">${icon('dashicons-database-add')}</span>
            <p><strong>More data types in PushRow Pro.</strong> WooCommerce and WooCommerce Subscriptions; Gravity Forms, WPForms, Elementor Forms, Forminator, MetForm, SureForms, Ninja Forms, Fluent Forms and Formidable Forms; Easy Digital Downloads, LearnDash, Amelia, custom post types with ACF, and database tables.</p>
            ${proLink('See PushRow Pro', 'pr-btn pr-btn-secondary pr-btn-sm')}
        </div>`;
    }

    function scheduleUpsell() {
        return `<div class="pr-field">
            <span class="pr-label">When it runs</span>
            <p class="pr-hint pr-hint-top">When you click <strong>Run now</strong>. ${proLink('PushRow Pro', 'pr-link')} adds schedules and real-time sync.</p>
        </div>`;
    }

    function importNeedsPro() {
        return `${wizHead(2, 'Choose where rows land')}
        <div class="pr-subpanel pr-upsell-strip">
            <span class="pr-upsell-strip-icon">${icon('dashicons-download')}</span>
            <p><strong>Importing from Google Sheets needs PushRow Pro.</strong> It turns sheet rows into posts, users, products, coupons or database records.</p>
            ${proLink('See PushRow Pro', 'pr-btn pr-btn-secondary pr-btn-sm')}
        </div>
        <div class="pr-wiz-actions">
            <button type="button" class="pr-btn pr-btn-ghost" data-act="wiz-prev2">${icon('dashicons-arrow-left-alt2')}Back</button>
            <span></span>
        </div>`;
    }

    function upgradeCard() {
        return `<section class="pr-card pr-upsell" aria-labelledby="pr-set-plan">
            <div class="pr-card-head pr-card-head-tight">
                <h2 id="pr-set-plan">PushRow Pro</h2>
                ${PRO_PILL}
            </div>
            <p class="pr-hint pr-hint-top">Everything in the free plugin, plus:</p>
            <ul class="pr-check-list">
                <li>${icon('dashicons-yes')}Imports from Google Sheets into WordPress</li>
                <li>${icon('dashicons-yes')}Schedules and real-time sync</li>
                <li>${icon('dashicons-yes')}WooCommerce, more form plugins, Easy Digital Downloads, LearnDash and Amelia</li>
                <li>${icon('dashicons-yes')}Custom post types with ACF, and database tables</li>
            </ul>
            ${proLink(`${icon('dashicons-star-filled')}See PushRow Pro`)}
        </section>`;
    }

    function pgAutomationUpsell() {
        return `${pageHead('Automation', 'Run jobs on a schedule, or send rows the moment something changes in WordPress.')}
        <section class="pr-card pr-upsell pr-upsell-wide" aria-labelledby="pr-auto-pro">
            <div class="pr-card-head pr-card-head-tight">
                <h2 id="pr-auto-pro">Schedules and real-time sync are in PushRow Pro</h2>
                ${PRO_PILL}
            </div>
            <p>Here, a job runs when you click <strong>Run now</strong>. With PushRow Pro, jobs can also:</p>
            <ul class="pr-check-list">
                <li>${icon('dashicons-yes')}Run every 5, 15 or 30 minutes, hourly, every 6 or 12 hours, daily or weekly</li>
                <li>${icon('dashicons-yes')}Send a row as soon as a record is created, updated, deleted or changes status</li>
                <li>${icon('dashicons-yes')}Pull edited rows from a sheet back into WordPress on a schedule</li>
            </ul>
            <p class="pr-hint">Contact Form 7 entries already go to your sheet as they arrive, from the Google Sheets tab of each form.</p>
            <div class="pr-btn-row">
                ${proLink('See PushRow Pro')}
                <a class="pr-btn pr-btn-secondary" href="${DOCS_URL}scheduled-sync-automation/" target="_blank" rel="noopener">How schedules work${NEW_TAB}</a>
            </div>
        </section>`;
    }

    function resourcesCard() {
        return `<section class="pr-card pr-resources" aria-labelledby="pr-help">
            <h2 id="pr-help">Help and resources</h2>
            <ul>
                <li><a href="${DOCS_URL}" target="_blank" rel="noopener">${icon('dashicons-book-alt')}Documentation${NEW_TAB}</a></li>
                <li><a href="${DOCS_URL}creating-your-first-sync-job/" target="_blank" rel="noopener">${icon('dashicons-welcome-learn-more')}Create your first sync job${NEW_TAB}</a></li>
                <li><a href="${SUPPORT_URL}" target="_blank" rel="noopener">${icon('dashicons-sos')}Contact support${NEW_TAB}</a></li>
            </ul>
        </section>`;
    }

    /** Compact activity list for the overview. */
    function activityList(logs) {
        return `<ul class="pr-activity">${logs.map((l) => {
            const job = S.jobs.find((j) => String(j.id) === String(l.job_id));
            const ok = l.status === 'success';
            return `<li>
                <span class="pr-activity-mark ${ok ? 'is-ok' : 'is-bad'}">${icon(ok ? 'dashicons-yes' : 'dashicons-no-alt')}</span>
                <span class="pr-activity-body">
                    <span class="pr-activity-title">${job ? esc(job.name) : 'Job #' + esc(l.job_id)} <span class="pr-tag">${esc(logType(l.type))}</span></span>
                    <span class="pr-activity-text">${esc(l.message || '')}</span>
                </span>
                <span class="pr-activity-when" title="${esc(l.created_at)}">${esc(timeAgo(l.created_at))}</span>
            </li>`;
        }).join('')}</ul>`;
    }

    /* ═══════════════════════════ Jobs ═══════════════════════════ */

    function pgJobs() {
        const perPage = 10;
        const total = S.jobs.length;
        const maxPage = Math.ceil(total / perPage) || 1;
        if (S.jobsPage > maxPage) S.jobsPage = maxPage;
        const slice = S.jobs.slice((S.jobsPage - 1) * perPage, S.jobsPage * perPage);
        const connected = S.auth?.is_connected;

        const head = pageHead('Sync jobs', 'Each job moves one data type between WordPress and one sheet tab.',
            `<button type="button" class="pr-btn pr-btn-primary" data-nav="/jobs/new" ${!connected ? 'disabled' : ''}>${icon('dashicons-plus-alt2')}New sync job</button>`);

        if (!total) {
            return `${head}${emptyState('dashicons-randomize', 'No sync jobs yet',
                'A job connects one WordPress data type to one sheet tab, in one direction. Create one to start syncing.',
                `<button type="button" class="pr-btn pr-btn-primary" data-nav="/jobs/new">${icon('dashicons-plus-alt2')}Create a sync job</button>`)}`;
        }

        return `${head}
        <div class="pr-card pr-card-flush">
            <table class="pr-table pr-table-jobs">
                <thead><tr>
                    <th scope="col">Job</th>
                    <th scope="col">Last run</th>
                    ${filter('jobs.nextRunColumn', false) ? '<th scope="col">Next run</th>' : ''}
                    <th scope="col">Status</th>
                    <th scope="col"><span class="screen-reader-text">Actions</span></th>
                </tr></thead>
                <tbody>${slice.map(jobRow).join('')}</tbody>
            </table>
        </div>
        ${pager(total, S.jobsPage, perPage, 'jobs')}`;
    }

    function jobRow(j) {
        const filters = j.filters && typeof j.filters === 'object' ? j.filters : {};
        const entries = Object.entries(filters).filter(([k, v]) => v !== '' && v !== null && v !== undefined && k !== 'post_type');
        const chips = [];
        const cadence = cadenceLabel(j.schedule_interval);
        chips.push(`<span class="pr-chip">${icon('dashicons-clock')}${cadence ? esc(cadence) : 'Manual'}</span>`);
        if (j.realtime_enabled) chips.push(`<span class="pr-chip pr-chip-live"><span class="pr-dot pr-dot-pulse"></span>Real-time</span>`);
        entries.forEach(([k, v]) => chips.push(`<span class="pr-chip pr-chip-quiet">${esc(k.replace(/_/g, ' '))}: ${esc(Array.isArray(v) ? v.join(', ') : String(v))}</span>`));

        const lastRun = j.last_run_at
            ? `${outcomeBadge(j.last_run_status)}<span class="pr-cell-meta" title="${esc(j.last_run_at)}">${esc(timeAgo(j.last_run_at))}</span>`
            : '<span class="pr-muted">Never run</span>';
        const nextRun = j.next_run
            ? `<span class="pr-cell-strong" title="${esc(j.next_run)}">${esc(timeAgo(j.next_run))}</span>`
            : '<span class="pr-muted">—</span>';
        const name = esc(j.name || 'Untitled');

        return `<tr data-job-row="${j.id}">
            <td class="pr-job">
                <span class="pr-job-name">${name}</span>
                ${flowRail(j, !!j.realtime_enabled && j.status === 'active')}
                <span class="pr-chips">${chips.join('')}</span>
            </td>
            <td data-label="Last run" data-cell="last-run"><span class="pr-cell-stack">${lastRun}</span></td>
            ${filter('jobs.nextRunColumn', false) ? `<td data-label="Next run">${nextRun}</td>` : ''}
            <td data-label="Status">${statusBadge(j.status)}</td>
            <td class="pr-job-actions">
                <button type="button" class="pr-btn pr-btn-secondary pr-btn-sm" data-job-run="${j.id}">${icon('dashicons-controls-play')}Run now</button>
                <div class="pr-menu-wrap">
                    <button type="button" class="pr-icon-btn" data-toggle-actions="${j.id}" aria-haspopup="true" aria-expanded="false" aria-label="More actions for ${name}">${icon('dashicons-ellipsis')}</button>
                    <div class="pr-menu" id="actions-${j.id}" role="menu">
                        <button type="button" role="menuitem" data-job-test="${j.id}">${icon('dashicons-visibility')}Test run (10 rows)</button>
                        <button type="button" role="menuitem" data-job-edit="${j.id}">${icon('dashicons-edit')}Edit</button>
                        <button type="button" role="menuitem" data-job-dup="${j.id}">${icon('dashicons-admin-page')}Duplicate</button>
                        ${j.status === 'active'
                            ? `<button type="button" role="menuitem" data-job-pause="${j.id}">${icon('dashicons-controls-pause')}Pause</button>`
                            : `<button type="button" role="menuitem" data-job-resume="${j.id}">${icon('dashicons-controls-play')}Resume</button>`}
                        <div class="pr-menu-sep" role="separator"></div>
                        <button type="button" role="menuitem" class="pr-danger" data-job-del="${j.id}">${icon('dashicons-trash')}Delete</button>
                    </div>
                </div>
            </td>
        </tr>`;
    }

    /* ═══════════════════════════ Onboarding ═══════════════════════════ */

    const ONBOARD_STEPS = [
        ['Before you start', 'A Google account and a few minutes'],
        ['API credentials', 'Paste your Client ID and secret'],
        ['Authorize', 'Let PushRow reach your sheets'],
    ];

    function pgOnboarding() {
        const step = S.wiz.step;
        const body = step === 1 ? onboard1() : step === 2 ? onboard2() : step === 3 ? onboard3() : onboard4();
        return `<div class="pr-onboard">
            <aside class="pr-onboard-side">
                <div class="pr-onboard-mark">${MARK}</div>
                <h1>Connect WordPress to Google Sheets</h1>
                <p>PushRow talks to Google with your own OAuth credentials, so your data goes straight from this site to your spreadsheets.</p>
                <ol class="pr-onboard-steps">${ONBOARD_STEPS.map(([t, d], i) => {
                    const n = i + 1;
                    const state = step > n || step === 4 ? 'is-done' : step === n ? 'is-active' : '';
                    return `<li class="${state}" ${step === n ? 'aria-current="step"' : ''}>
                        <span class="pr-onboard-num">${state === 'is-done' ? icon('dashicons-yes') : n}</span>
                        <span><strong>${t}</strong><span>${d}</span></span>
                    </li>`;
                }).join('')}</ol>
            </aside>
            <section class="pr-onboard-main">${body}</section>
        </div>`;
    }

    function redirectField() {
        return `<div class="pr-copy">
            <code class="pr-copy-value">${esc(S.auth?.redirect_uri || 'Loading…')}</code>
            <button type="button" class="pr-btn pr-btn-secondary pr-btn-sm" data-act="copy-redirect">${icon('dashicons-admin-page')}Copy</button>
        </div>`;
    }

    function onboard1() {
        return `<span class="pr-kicker">Step 1 of 3</span>
        <h2>Before you start</h2>
        <p>You'll create an OAuth client in Google Cloud, paste two keys here, and approve access in your Google account. You need:</p>
        <ul class="pr-check-list">
            <li>${icon('dashicons-yes')}A Google account that can open your spreadsheets</li>
            <li>${icon('dashicons-yes')}Access to a Google Cloud project (a free one is fine)</li>
            <li>${icon('dashicons-yes')}About five minutes</li>
        </ul>
        <div class="pr-wiz-actions">
            <a class="pr-link-btn" href="${DOCS_URL}setting-up-google-api-credentials/" target="_blank" rel="noopener">Read the setup guide${NEW_TAB}</a>
            <button type="button" class="pr-btn pr-btn-primary pr-btn-lg" data-act="onboard-next">Start setup${icon('dashicons-arrow-right-alt2')}</button>
        </div>`;
    }

    function onboard2() {
        return `<span class="pr-kicker">Step 2 of 3</span>
        <h2>Create and paste your API credentials</h2>
        <ol class="pr-num-list">
            <li>Open <a href="https://console.cloud.google.com/apis/credentials" target="_blank" rel="noopener">Google Cloud Console → Credentials${NEW_TAB}</a> and pick or create a project.</li>
            <li>Enable the <strong>Google Sheets API</strong> and the <strong>Google Drive API</strong>.</li>
            <li>Choose <strong>Create credentials → OAuth client ID</strong>, with the type <strong>Web application</strong>.</li>
            <li>Add this URL under <strong>Authorized redirect URIs</strong>:${redirectField()}</li>
        </ol>
        <div class="pr-field">
            <label class="pr-label" for="wiz-client-id">Client ID</label>
            <input class="pr-input pr-input-mono" id="wiz-client-id" placeholder="xxxx.apps.googleusercontent.com" autocomplete="off" spellcheck="false">
        </div>
        <div class="pr-field">
            <label class="pr-label" for="wiz-client-secret">Client secret</label>
            <input class="pr-input pr-input-mono" id="wiz-client-secret" type="password" placeholder="GOCSPX-…" autocomplete="off" spellcheck="false">
        </div>
        <div class="pr-wiz-actions">
            <button type="button" class="pr-btn pr-btn-ghost" data-act="onboard-back">${icon('dashicons-arrow-left-alt2')}Back</button>
            <button type="button" class="pr-btn pr-btn-primary" data-act="onboard-save-creds">Save and continue${icon('dashicons-arrow-right-alt2')}</button>
        </div>`;
    }

    function onboard3() {
        if (S.auth?.is_connected) { S.wiz.step = 4; return onboard4(); }
        return `<span class="pr-kicker">Step 3 of 3</span>
        <h2>Authorize your Google account</h2>
        <p>You'll be sent to Google to approve access, then brought back here. PushRow asks for two permissions:</p>
        <ul class="pr-check-list">
            <li>${icon('dashicons-yes')}Read and write the spreadsheets you sync</li>
            <li>${icon('dashicons-yes')}See your spreadsheet names in Google Drive (read-only)</li>
        </ul>
        <p class="pr-inline-error" id="auth-error" role="alert" hidden></p>
        <div class="pr-wiz-actions">
            <button type="button" class="pr-btn pr-btn-ghost" data-act="onboard-back3">${icon('dashicons-arrow-left-alt2')}Back</button>
            <button type="button" class="pr-btn pr-btn-primary pr-btn-lg" id="connect-google" data-act="connect-google">${googleG()}Authorize with Google</button>
        </div>`;
    }

    function onboard4() {
        return `<div class="pr-done">
            <span class="pr-done-icon">${icon('dashicons-yes')}</span>
            <span class="pr-kicker">All set</span>
            <h2>You're connected</h2>
            <p>Create a sync job to choose what moves, where it lands and when it runs.</p>
            <div class="pr-btn-row pr-btn-row-center">
                <button type="button" class="pr-btn pr-btn-primary pr-btn-lg" data-nav="/jobs/new">${icon('dashicons-plus-alt2')}Create a sync job</button>
                <button type="button" class="pr-btn pr-btn-secondary pr-btn-lg" data-nav="/dashboard">Go to overview</button>
            </div>
        </div>`;
    }

    /** Small monochrome "G" for the Google button (a letter, not Google's logo artwork). */
    function googleG() {
        return '<span class="pr-g" aria-hidden="true">G</span>';
    }

    /* ═══════════════════════════ Job wizard ═══════════════════════════ */

    const WIZ_STEPS = [
        'Name and direction',
        'Choose the data',
        'Pick the sheet',
        'Map the columns',
        'Review and save',
    ];

    /** One-line summary of what each finished wizard step chose. */
    function wizSummary(i) {
        const w = S.wiz;
        const isExport = w.direction === 'wp_to_sheet';
        if (i === 0) return w.direction ? (isExport ? 'WordPress → Sheet' : 'Sheet → WordPress') : '';
        if (i === 1) return (w.provider_id || w.target_id) ? dataTypeLabel({ direction: w.direction, provider_id: w.provider_id, target_id: w.target_id, filters: w.filters, target_settings: w.target_settings }) : '';
        if (i === 2) return w.spreadsheet_id ? [w.spreadsheet_name || w.spreadsheet_id, w.sheet_tab_name].filter(Boolean).join(' · ') : '';
        if (i === 3) {
            const n = isExport ? w.field_mapping.length : w.field_mapping.filter((m) => m.wp_field).length;
            return n ? `${n} column${n === 1 ? '' : 's'}` : '';
        }
        return '';
    }

    function pgWizard() {
        const w = S.wiz;
        const isEdit = S.page === '/jobs/edit';
        const body = [wizStep1, wizStep2, wizStep3, wizStep4, wizStep5][w.step - 1]();

        return `${pageHead(isEdit ? 'Edit sync job' : 'New sync job', esc(w.name || 'Untitled job'),
            `<button type="button" class="pr-btn pr-btn-secondary" data-nav="/jobs">${icon('dashicons-arrow-left-alt2')}All jobs</button>`)}
        <div class="pr-wizard">
            <nav class="pr-wiz-nav" aria-label="Job setup steps">
                <ol class="pr-steps">${filter('wizard.steps', WIZ_STEPS.slice()).map((label, i) => {
                    const done = i + 1 < w.step;
                    const active = i + 1 === w.step;
                    const sum = done ? wizSummary(i) : '';
                    return `<li class="pr-step ${done ? 'is-done' : ''} ${active ? 'is-active' : ''}" ${active ? 'aria-current="step"' : ''}>
                        <span class="pr-step-mark">${done ? icon('dashicons-yes') : i + 1}</span>
                        <span class="pr-step-text">
                            <span class="pr-step-name">${label}</span>
                            ${sum ? `<span class="pr-step-sum">${esc(sum)}</span>` : ''}
                        </span>
                    </li>`;
                }).join('')}</ol>
            </nav>
            <section class="pr-card pr-wiz-body">${body}</section>
        </div>`;
    }

    function wizHead(n, title, desc) {
        return `<span class="pr-kicker">Step ${n} of 5</span>
        <h2 class="pr-wiz-title">${title}</h2>
        ${desc ? `<p class="pr-wiz-desc">${desc}</p>` : ''}`;
    }

    function wizActions(prevAct, nextId, nextLabel = 'Continue') {
        return `<div class="pr-wiz-actions">
            ${prevAct ? `<button type="button" class="pr-btn pr-btn-ghost" data-act="${prevAct}">${icon('dashicons-arrow-left-alt2')}Back</button>` : '<span></span>'}
            <button type="button" class="pr-btn pr-btn-primary" id="${nextId}" data-act="${nextId}">${nextLabel}${icon('dashicons-arrow-right-alt2')}</button>
        </div>`;
    }

    // Step 1 — name + direction
    function wizStep1() {
        const w = S.wiz;
        const dirCard = (dir, title, text, a, b) => `
            <div class="pr-dir ${w.direction === dir ? 'is-selected' : ''}" data-dir="${dir}" role="button" tabindex="0" aria-pressed="${w.direction === dir}">
                <span class="pr-dir-check">${icon('dashicons-yes')}</span>
                <span class="pr-dir-art" data-flow="${dir === 'wp_to_sheet' ? 'export' : 'import'}">${icon(a)}${icon('dashicons-arrow-right-alt')}${icon(b)}</span>
                <strong>${title}</strong>
                <span>${text}</span>
            </div>`;
        // Pro adds Sheet → WordPress; until then that card is an upgrade prompt.
        const dirs = filter('wizard.directions', [
            { dir: 'wp_to_sheet', title: 'Export to a spreadsheet', text: 'Write WordPress records into sheet rows, and keep them up to date.', from: 'dashicons-wordpress-alt', to: 'dashicons-media-spreadsheet' },
        ]);
        return `${wizHead(1, 'Name the job and choose its direction')}
        <div class="pr-field">
            <label class="pr-label" for="wiz-name">Job name</label>
            <input class="pr-input" id="wiz-name" value="${esc(w.name)}" placeholder="Export blog posts">
            <p class="pr-hint">Shown in the jobs list and the activity log.</p>
        </div>
        <span class="pr-label" id="wiz-dir-label">Direction</span>
        <div class="pr-dirs" role="group" aria-labelledby="wiz-dir-label">
            ${dirs.map((d) => dirCard(d.dir, d.title, d.text, d.from, d.to)).join('')}
            ${dirs.some((d) => d.dir === 'sheet_to_wp') ? '' : upsellDirCard()}
        </div>
        ${wizActions('', 'wiz-next1')}`;
    }

    /** Shared picker-card markup for providers, targets and post types. */
    function pickCard(attr, value, label, description, ic, selected) {
        return `<div class="pr-pick ${selected ? 'is-selected' : ''}" ${attr}="${esc(value)}" role="button" tabindex="0" aria-pressed="${selected ? 'true' : 'false'}">
            <span class="pr-pick-icon">${icon(esc(ic || 'dashicons-admin-generic'))}</span>
            <span class="pr-pick-body">
                <strong>${esc(label)}</strong>
                ${description ? `<span>${esc(description)}</span>` : ''}
            </span>
            <span class="pr-pick-check">${icon('dashicons-yes')}</span>
        </div>`;
    }

    function pickGroup(title, ic, cards) {
        if (!cards.length) return '';
        return `<div class="pr-group">
            <h3 class="pr-group-head">${icon(ic)}${esc(title)}</h3>
            <div class="pr-grid">${cards.join('')}</div>
        </div>`;
    }

    // Step 2 — data type (+ filters on export)
    function wizStep2() {
        const w = S.wiz;
        if (w.direction !== 'wp_to_sheet') return filter('wizard.step2', importNeedsPro(), w);

        const postsProvider = S.providers.find((p) => p.id === 'posts');
        const postTypes = postsProvider?.post_types || [];
        const selectedPt = w.provider_id === 'posts' ? (w.filters.post_type || '') : '';

        const ptCard = (pt) => pickCard('data-provider-pt', pt.value, pt.label, pt.description, pt.icon || 'dashicons-admin-post',
            w.provider_id === 'posts' && selectedPt === pt.value);
        const pCard = (p) => pickCard('data-provider', p.id, p.label, p.description, p.icon, w.provider_id === p.id);

        // Card groups in order. A group lists provider ids, or post types
        // ('core' = posts and pages, 'custom' = the rest). Pro adds its groups;
        // providers in no group and not hidden land in "Other".
        const groups = filter('wizard.providerGroups', [
            { title: 'WordPress', icon: 'dashicons-wordpress-alt', postTypes: 'core' },
            { title: 'Users', icon: 'dashicons-admin-users', ids: ['users'] },
            { title: 'Custom post types', icon: 'dashicons-portfolio', postTypes: 'custom' },
        ]);
        // CF7 jobs come from the form's own Google Sheets tab, not from here.
        const hidden = filter('wizard.hiddenProviders', ['cf7', 'posts']);
        const known = [...hidden, ...groups.flatMap((g) => g.ids || [])];

        const pick = (ids) => S.providers.filter((p) => ids.includes(p.id)).map(pCard);
        const cardsFor = (g) => (g.postTypes
            ? postTypes.filter((pt) => ['post', 'page'].includes(pt.value) === (g.postTypes === 'core')).map(ptCard)
            : pick(g.ids || []));

        return `${wizHead(2, 'Choose what to export', 'Pick the WordPress data this job reads from. Data types appear when their plugin is active.')}
        ${groups.map((g) => pickGroup(g.title, g.icon, cardsFor(g))).join('')}
        ${pickGroup('Other', 'dashicons-admin-plugins', S.providers.filter((p) => !known.includes(p.id)).map(pCard))}
        ${filter('wizard.step2Footer', upsellDataTypes(), w)}
        ${wizFilters()}
        ${wizActions('wiz-prev2', 'wiz-next2')}`;
    }

    function wizFilters() {
        const w = S.wiz;
        const filters = S.providerFilters || [];
        if (!w.provider_id || !filters.length) return '';

        const visible = (w.provider_id === 'posts' && w.filters.post_type)
            ? filters.filter((f) => f.key !== 'post_type')
            : filters;
        if (!visible.length) return '';

        return `<div class="pr-subpanel">
            <h3 class="pr-subpanel-title">Narrow the selection <span class="pr-optional">Optional</span></h3>
            <div class="pr-filters-grid">
            ${visible.map((f) => {
                const saved = w.filters[f.key] || '';
                const fid = `wiz-filter-${esc(f.key)}`;
                if (f.type === 'select') {
                    return `<div class="pr-field">
                        <label class="pr-label" for="${fid}">${esc(f.label)}</label>
                        <select class="pr-select ss-filter-input" id="${fid}" data-filter-key="${esc(f.key)}">
                            ${(f.options || []).map((o) => `<option value="${esc(o.value)}" ${saved === o.value ? 'selected' : ''}>${esc(o.label)}</option>`).join('')}
                        </select>
                    </div>`;
                }
                const type = f.type === 'date' ? 'date' : 'text';
                return `<div class="pr-field">
                    <label class="pr-label" for="${fid}">${esc(f.label)}</label>
                    <input type="${type}" class="pr-input ss-filter-input" id="${fid}" data-filter-key="${esc(f.key)}" value="${esc(saved)}">
                </div>`;
            }).join('')}
            </div>
        </div>`;
    }

    // Step 3 — spreadsheet + tab
    function wizStep3() {
        const w = S.wiz;
        return `${wizHead(3, 'Pick the spreadsheet and tab', 'Choose one of your spreadsheets, paste a link, or create a new one.')}
        <div class="pr-subpanel">
            <h3 class="pr-subpanel-title">${icon('dashicons-media-spreadsheet')}Spreadsheet</h3>
            <div class="pr-field">
                <label class="pr-label" for="wiz-sheet-select">Your spreadsheets</label>
                <div class="pr-inline">
                    <select class="pr-select" id="wiz-sheet-select">
                        <option value="">Select a spreadsheet</option>
                        <option value="__new">+ Create a new spreadsheet</option>
                        ${S.spreadsheets.map((s) => `<option value="${esc(s.id)}" ${w.spreadsheet_id === s.id ? 'selected' : ''}>${esc(s.name)}</option>`).join('')}
                    </select>
                    <button type="button" class="pr-icon-btn pr-icon-btn-bordered" id="wiz-refresh-sheets" data-act="wiz-refresh-sheets" title="Reload the list from Google">
                        ${icon('dashicons-update')}<span class="screen-reader-text">Reload spreadsheets</span>
                    </button>
                </div>
            </div>
            <div class="pr-field" id="wiz-new-sheet-wrap" style="display:none">
                <label class="pr-label" for="wiz-new-sheet-name">New spreadsheet name</label>
                <div class="pr-inline">
                    <input class="pr-input" id="wiz-new-sheet-name" placeholder="WordPress exports">
                    <button type="button" class="pr-btn pr-btn-primary" id="wiz-create-sheet" data-act="wiz-create-sheet">Create</button>
                </div>
            </div>
            <div class="pr-field">
                <label class="pr-label" for="wiz-sheet-id">Or paste a spreadsheet link or ID</label>
                <input class="pr-input pr-input-mono" id="wiz-sheet-id" value="${esc(w.spreadsheet_id)}" placeholder="https://docs.google.com/spreadsheets/d/…">
            </div>
            <div id="wiz-sheet-status" aria-live="polite"></div>
        </div>
        <div class="pr-subpanel">
            <h3 class="pr-subpanel-title">${icon('dashicons-index-card')}Tab</h3>
            <div class="pr-field-row">
                <div class="pr-field">
                    <label class="pr-label" for="wiz-tab-select">Sheet tab</label>
                    <select class="pr-select" id="wiz-tab-select">
                        ${S.tabs.length
                            ? S.tabs.map((t) => `<option value="${esc(t.title)}" ${w.sheet_tab_name === t.title ? 'selected' : ''}>${esc(t.title)}</option>`).join('')
                            : '<option value="Sheet1">Sheet1</option>'}
                    </select>
                </div>
                <div class="pr-field">
                    <label class="pr-label" for="wiz-new-tab-name">Or add a new tab</label>
                    <div class="pr-inline">
                        <input class="pr-input" id="wiz-new-tab-name" placeholder="Submissions">
                        <button type="button" class="pr-btn pr-btn-secondary" id="wiz-create-tab" data-act="wiz-create-tab">Add tab</button>
                    </div>
                </div>
            </div>
        </div>
        ${wizActions('wiz-prev3', 'wiz-next3')}`;
    }

    // Step 4 — column mapping
    function wizStep4() {
        const w = S.wiz;
        const isExport = w.direction === 'wp_to_sheet';
        const fields = S.providerFields || [];

        let rows = '';
        if (isExport) {
            const groups = {};
            fields.forEach((f) => { (groups[f.group || 'General'] = groups[f.group || 'General'] || []).push(f); });
            rows = Object.entries(groups).map(([group, gFields]) => (
                `<div class="pr-map-group">${esc(group)}</div>` +
                gFields.map((f) => {
                    const checked = w.field_mapping.find((m) => m.wp_field === f.key) || f.default;
                    return `<div class="pr-map-row">
                        <label class="pr-map-name">
                            <input type="checkbox" class="map-cb" value="${esc(f.key)}" ${checked ? 'checked' : ''}>
                            <span>${esc(f.label)}</span>
                        </label>
                        <span class="pr-map-arrow" aria-hidden="true">${icon('dashicons-arrow-right-alt')}</span>
                        <span class="pr-map-target"><span class="pr-col-chip" data-col-chip></span><span class="pr-muted" data-col-label></span></span>
                    </div>`;
                }).join('')
            )).join('');
        } else {
            // Sheet → WordPress mapping comes from Pro.
            rows = filter('wizard.importMapping', '', w);
        }

        const allChecked = isExport && fields.length > 0 && fields.every((f) => w.field_mapping.find((m) => m.wp_field === f.key) || f.default);
        const uniqueOptions = filter('wizard.uniqueOptions',
            fields.filter((f) => ['ID', 'post_name', 'product_id', 'product_sku', 'order_id', 'customer_id', 'email', 'user_email', 'entry_id'].includes(f.key)), w);

        return `${wizHead(4, isExport ? 'Choose the columns to write' : 'Match each column to a field',
            isExport ? 'Ticked fields become sheet columns, in this order.' : 'Every mapped column is written into WordPress. Unmapped columns are skipped.')}
        ${isExport ? '' : filter('wizard.mappingTools', '', w)}
        <div class="pr-mapper">
            <div class="pr-mapper-head">
                <span>${isExport
                    ? `<label class="pr-map-name"><input type="checkbox" id="wiz-select-all-fields" ${allChecked ? 'checked' : ''}><span>WordPress field</span></label>`
                    : 'Sheet column'}</span>
                <span></span>
                <span>${isExport ? 'Sheet column' : 'WordPress field'}</span>
            </div>
            <div class="pr-mapper-scroll">${rows}</div>
        </div>
        <div class="pr-subpanel">
            <h3 class="pr-subpanel-title">${icon('dashicons-admin-network')}Matching records</h3>
            <p class="pr-hint pr-hint-top">Pick the field that identifies a record. Rows with a matching value update the existing record instead of adding a duplicate.</p>
            <div class="pr-field-row">
                <div class="pr-field">
                    <label class="pr-label" for="wiz-unique-key">Unique key</label>
                    <select class="pr-select" id="wiz-unique-key">
                        <option value="">None — always add new</option>
                        ${uniqueOptions.map((f) => `<option value="${esc(f.key)}" ${w.unique_key === f.key ? 'selected' : ''}>${esc(f.label)}</option>`).join('')}
                    </select>
                </div>
                <div class="pr-field">
                    <label class="pr-label" for="wiz-behavior">When a record already exists</label>
                    <select class="pr-select" id="wiz-behavior">
                        <option value="create_update" ${w.sync_behavior === 'create_update' ? 'selected' : ''}>Create and update</option>
                        <option value="create_only" ${w.sync_behavior === 'create_only' ? 'selected' : ''}>Create only — skip existing</option>
                        <option value="update_only" ${w.sync_behavior === 'update_only' ? 'selected' : ''}>Update only — skip new</option>
                    </select>
                </div>
            </div>
        </div>
        ${wizActions('wiz-prev4', 'wiz-next4')}`;
    }

    // Step 5 — how it runs + review
    function wizStep5() {
        const w = S.wiz;
        const isExport = w.direction === 'wp_to_sheet';
        const mappedCount = isExport ? w.field_mapping.length : w.field_mapping.filter((m) => m.wp_field).length;

        // [label, html] pairs. Pro adds real-time and the table, and fills in the schedule.
        const review = filter('wizard.reviewRows', [
            ['Name', `<strong>${esc(w.name || 'Untitled')}</strong>`],
            ['Direction', isExport ? 'WordPress → Sheet' : 'Sheet → WordPress'],
            ['Data type', esc(dataTypeLabel({ direction: w.direction, provider_id: w.provider_id, target_id: w.target_id, filters: w.filters, target_settings: w.target_settings }))],
            ['Spreadsheet', esc(w.spreadsheet_name || w.spreadsheet_id || 'New spreadsheet')],
            ['Tab', esc(w.sheet_tab_name)],
            ['Mapped fields', `${mappedCount} field${mappedCount !== 1 ? 's' : ''}`],
            ['Unique key', esc(w.unique_key || 'None')],
            ['On conflict', esc(w.sync_behavior.replace(/_/g, ' '))],
            ['Schedule', 'Manual only'],
        ], w);

        return `${wizHead(5, filter('wizard.step5Title', 'Check the details and save', w))}
        ${filter('wizard.step5Panels', [], w).join('')}
        <div class="pr-subpanel">
            <h3 class="pr-subpanel-title">${icon('dashicons-clock')}${filter('wizard.runTitle', 'Running the job', w)}</h3>
            <div class="pr-field-row">
                ${filter('wizard.scheduleField', scheduleUpsell(), w)}
                <div class="pr-field">
                    <label class="pr-label" for="wiz-chunk">Rows per batch</label>
                    <input class="pr-input" id="wiz-chunk" type="number" value="${esc(w.chunk_size)}" min="10" max="5000">
                    <p class="pr-hint">Lower this if large syncs time out on your host.</p>
                </div>
            </div>
            ${isExport ? `<label class="pr-check">
                <input type="checkbox" id="wiz-clear-sheet" ${w.clear_before_sync ? 'checked' : ''}>
                <span>Clear the tab before each sync <span class="pr-muted">— removes existing rows before writing</span></span>
            </label>` : ''}
        </div>
        <div class="pr-review">
            <h3 class="pr-subpanel-title">${icon('dashicons-visibility')}Review</h3>
            <dl>${review.map(([k, v]) => `<div class="pr-review-row"><dt>${k}</dt><dd>${v}</dd></div>`).join('')}</dl>
        </div>
        <div class="pr-wiz-actions">
            <button type="button" class="pr-btn pr-btn-ghost" data-act="wiz-prev5">${icon('dashicons-arrow-left-alt2')}Back</button>
            <div class="pr-btn-row">
                <button type="button" class="pr-btn pr-btn-secondary" id="wiz-save-draft" data-act="wiz-save-draft">Save as draft</button>
                <button type="button" class="pr-btn pr-btn-primary" id="wiz-save-run" data-act="wiz-save-run">${icon('dashicons-controls-play')}Save and run now</button>
            </div>
        </div>`;
    }

    /* ═══════════════════════════ Activity ═══════════════════════════ */

    function pgLogs() {
        const perPage = 20;
        const total = S.logs.length;
        const maxPage = Math.ceil(total / perPage) || 1;
        if (S.logsPage > maxPage) S.logsPage = maxPage;
        const slice = S.logs.slice((S.logsPage - 1) * perPage, S.logsPage * perPage);
        const f = S.logFilters;

        return `${pageHead('Activity', 'Every sync run, newest first, with the rows it wrote and anything that went wrong.',
            `<button type="button" class="pr-btn pr-btn-danger" id="clear-logs" data-act="clear-logs">${icon('dashicons-trash')}Clear activity</button>`)}
        <div class="pr-toolbar" role="search" aria-label="Filter activity">
            <div class="pr-field">
                <label class="pr-label" for="log-filter-job">Job</label>
                <select class="pr-select" id="log-filter-job">
                    <option value="">All jobs</option>
                    ${S.jobs.map((j) => `<option value="${j.id}" ${String(f.job_id) === String(j.id) ? 'selected' : ''}>${esc(j.name)}</option>`).join('')}
                </select>
            </div>
            <div class="pr-field">
                <label class="pr-label" for="log-filter-status">Outcome</label>
                <select class="pr-select" id="log-filter-status">
                    <option value="">All outcomes</option>
                    <option value="success" ${f.status === 'success' ? 'selected' : ''}>Success</option>
                    <option value="error" ${f.status === 'error' ? 'selected' : ''}>Failed</option>
                </select>
            </div>
            <div class="pr-field">
                <label class="pr-label" for="log-filter-type">Type</label>
                <select class="pr-select" id="log-filter-type">
                    <option value="">All types</option>
                    ${filter('logs.types', [['export', 'Export']]).map(([v, l]) => `<option value="${esc(v)}" ${f.type === v ? 'selected' : ''}>${esc(l)}</option>`).join('')}
                </select>
            </div>
            <div class="pr-toolbar-actions">
                <button type="button" class="pr-btn pr-btn-primary" id="log-filter-apply" data-act="log-filter-apply">Apply</button>
                <button type="button" class="pr-btn pr-btn-ghost" id="log-filter-reset" data-act="log-filter-reset">Reset</button>
            </div>
        </div>
        ${logsTable(slice)}
        ${pager(total, S.logsPage, perPage, 'logs')}`;
    }

    function logsTable(logs) {
        if (!logs?.length) {
            return emptyState('dashicons-list-view', 'No activity yet', 'Runs appear here as soon as a job syncs, whether it succeeds or fails.');
        }

        return `<div class="pr-card pr-card-flush">
            <table class="pr-table pr-table-logs">
                <thead><tr>
                    <th scope="col">Outcome</th>
                    <th scope="col">Job</th>
                    <th scope="col">Rows</th>
                    <th scope="col">Detail</th>
                    <th scope="col">Took</th>
                    <th scope="col">When</th>
                </tr></thead>
                <tbody>${logs.map((l, idx) => {
                    const job = S.jobs.find((j) => String(j.id) === String(l.job_id));
                    const details = l.error_details || [];
                    const hasDetails = details.length > 0;
                    return `<tr>
                        <td data-label="Outcome">${outcomeBadge(l.status)}</td>
                        <td data-label="Job">
                            <span class="pr-cell-strong">${job ? esc(job.name) : (l.job_id > 0 ? 'Job #' + esc(l.job_id) : '—')}</span>
                            <span class="pr-tag">${esc(logType(l.type))}</span>
                        </td>
                        <td data-label="Rows"><span class="pr-num">${esc(l.rows_processed)}</span>${l.errors > 0 ? ` <span class="pr-num pr-num-bad">${esc(l.errors)} failed</span>` : ''}</td>
                        <td data-label="Detail" class="pr-log-message">
                            ${l.message ? esc(l.message) : '<span class="pr-muted">—</span>'}
                            ${hasDetails ? `<button type="button" class="pr-log-toggle ss-log-toggle" data-idx="${idx}" aria-expanded="false" aria-controls="log-errors-${idx}">Show ${details.length} detail${details.length > 1 ? 's' : ''}</button>
                                <div class="pr-log-detail" id="log-errors-${idx}" style="display:none">
                                    <ul>${details.map((e) => `<li class="${/^(Row |Delete: Failed)/.test(e) ? 'is-error' : ''}">${esc(e)}</li>`).join('')}</ul>
                                </div>` : ''}
                        </td>
                        <td data-label="Took"><span class="pr-num">${esc(l.duration)}s</span></td>
                        <td data-label="When"><span class="pr-num" title="${esc(l.created_at)}">${esc(timeAgo(l.created_at))}</span></td>
                    </tr>`;
                }).join('')}</tbody>
            </table>
        </div>`;
    }

    /* ═══════════════════════════ Settings ═══════════════════════════ */

    function pgSettings() {
        const a = S.auth, has = a?.has_credentials, connected = a?.is_connected;

        const account = !has
            ? `<p class="pr-hint pr-hint-top">Save your API credentials first, then authorize your Google account here.</p>`
            : connected
                ? `<div class="pr-account">
                        <span class="pr-account-icon">${icon('dashicons-yes')}</span>
                        <span><strong>Connected</strong><span>${S.accountEmail ? 'Signed in as ' + esc(S.accountEmail) : 'Google Sheets is authorized.'}</span></span>
                   </div>
                   <button type="button" class="pr-btn pr-btn-danger" id="disconnect-google" data-act="disconnect-google">Disconnect account</button>`
                : `<p class="pr-hint pr-hint-top">Authorize PushRow to read and write the spreadsheets in your Google account.</p>
                   <p class="pr-inline-error" id="auth-error" role="alert" hidden></p>
                   <button type="button" class="pr-btn pr-btn-primary" id="connect-google" data-act="connect-google">${googleG()}Authorize with Google</button>`;

        return `${pageHead('Settings', 'Your Google connection, API credentials, plan and diagnostics.')}
        <div class="pr-settings">
            <div class="pr-stack">
                <section class="pr-card" aria-labelledby="pr-set-account">
                    <div class="pr-card-head pr-card-head-tight">
                        <h2 id="pr-set-account">Google account</h2>
                        ${connected ? '<span class="pr-badge pr-badge-ok"><span class="pr-dot"></span>Connected</span>' : '<span class="pr-badge pr-badge-warn"><span class="pr-dot"></span>Not connected</span>'}
                    </div>
                    ${account}
                </section>

                <section class="pr-card" aria-labelledby="pr-set-creds">
                    <div class="pr-card-head pr-card-head-tight">
                        <h2 id="pr-set-creds">API credentials</h2>
                        ${has ? '<span class="pr-badge pr-badge-ok"><span class="pr-dot"></span>Saved</span>' : ''}
                    </div>
                    <div class="pr-field">
                        <span class="pr-label">Authorized redirect URI</span>
                        ${redirectField()}
                        <p class="pr-hint">Add this exact URL to your Google OAuth client.</p>
                    </div>
                    <div class="pr-field">
                        <label class="pr-label" for="g-client-id">Client ID</label>
                        <input class="pr-input pr-input-mono" id="g-client-id" value="${esc(a?.client_id || '')}" placeholder="xxxx.apps.googleusercontent.com" autocomplete="off" spellcheck="false">
                    </div>
                    <div class="pr-field">
                        <label class="pr-label" for="g-client-secret">Client secret</label>
                        <input class="pr-input pr-input-mono" id="g-client-secret" type="password" value="" autocomplete="off" spellcheck="false"
                            placeholder="${has ? 'Saved — enter a new value to replace it' : 'GOCSPX-…'}">
                    </div>
                    <button type="button" class="pr-btn pr-btn-primary" id="save-creds" data-act="save-creds">${has ? 'Update credentials' : 'Save credentials'}</button>
                </section>
            </div>

            <div class="pr-stack">
                ${!connected ? `<section class="pr-card" aria-labelledby="pr-set-guide">
                    <h2 id="pr-set-guide">Setup guide</h2>
                    <ol class="pr-num-list">
                        <li>Open <a href="https://console.cloud.google.com/" target="_blank" rel="noopener">Google Cloud Console${NEW_TAB}</a> and create or select a project.</li>
                        <li>Under <strong>APIs &amp; Services → Library</strong>, enable the <strong>Google Sheets API</strong> and the <strong>Google Drive API</strong>.</li>
                        <li>Under <strong>OAuth consent screen</strong>, choose <strong>External</strong> and add the app name and contact email.</li>
                        <li>Under <strong>Credentials</strong>, create an <strong>OAuth client ID</strong> of type <strong>Web application</strong>, with the redirect URI shown here.</li>
                        <li>Paste the Client ID and secret, save, then authorize.</li>
                    </ol>
                    <a class="pr-link-btn" href="${DOCS_URL}setting-up-google-api-credentials/" target="_blank" rel="noopener">Full setup guide${NEW_TAB}${icon('dashicons-external')}</a>
                </section>` : ''}

                ${filter('settings.planCard', upgradeCard())}

                <section class="pr-card" aria-labelledby="pr-set-diag">
                    <h2 id="pr-set-diag">Diagnostics</h2>
                    <p class="pr-hint pr-hint-top">Copy your environment details to include with a support request.</p>
                    <button type="button" class="pr-btn pr-btn-secondary" id="copy-debug" data-act="copy-debug">${icon('dashicons-clipboard')}Copy diagnostic report</button>
                    <div id="debug-output"></div>
                </section>
            </div>
        </div>`;
    }

    /* ═══════════════════ Event delegation (bound once) ═══════════════════ */

    /** Click actions keyed by data-act. */
    const ACTIONS = {
        /* Onboarding */
        'onboard-next': () => { S.wiz.step = 2; render(); },
        'onboard-back': () => { S.wiz.step = 1; render(); },
        'onboard-back3': () => { S.wiz.step = 2; render(); },
        'onboard-save-creds': async () => {
            const r = await api('auth/credentials', {
                method: 'POST',
                body: { client_id: val('wiz-client-id'), client_secret: val('wiz-client-secret') },
            });
            if (r.success) { S.auth = await api('auth/status'); S.wiz.step = 3; render(); }
            else toast(r.message || 'Could not save credentials.', 'error');
        },

        /* Wizard navigation */
        'wiz-next1': wizNext1,
        'wiz-next2': wizNext2,
        'wiz-next3': wizNext3,
        'wiz-next4': wizNext4,
        'wiz-prev2': () => { S.wiz.step = 1; render(); },
        'wiz-prev3': () => { S.wiz.step = 2; render(); },
        'wiz-prev4': () => { S.wiz.step = 3; render(); },
        'wiz-prev5': () => { S.wiz.step = 4; render(); },
        'wiz-refresh-sheets': async () => {
            S.spreadsheets = asList(await api('spreadsheets'));
            render();
            toast('Spreadsheet list reloaded.');
        },
        'wiz-create-sheet': createSpreadsheet,
        'wiz-create-tab': createTab,
        'wiz-save-draft': () => saveJob('draft'),
        'wiz-save-run': () => saveJob('active', true),

        /* Settings */
        'save-creds': saveCreds,
        'connect-google': connectGoogle,
        'disconnect-google': disconnectGoogle,
        'copy-debug': copyDebug,
        'copy-redirect': async (el) => {
            const uri = S.auth?.redirect_uri || '';
            try {
                await navigator.clipboard.writeText(uri);
                toast('Redirect URI copied.');
            } catch (e) {
                const code = el.closest('.pr-copy')?.querySelector('.pr-copy-value');
                if (code) window.getSelection().selectAllChildren(code);
                toast('Clipboard unavailable — the URI is selected, press Ctrl+C or Cmd+C.', 'info');
            }
        },

        /* Activity */
        'clear-logs': async () => {
            if (!confirm('Clear all activity records? This cannot be undone.')) return;
            await api('logs/clear', { method: 'POST' });
            S.logs = [];
            render();
            toast('Activity cleared.');
        },
        'log-filter-apply': async () => {
            S.logsPage = 1;
            S.logFilters = {
                job_id: val('log-filter-job'),
                status: val('log-filter-status'),
                type: val('log-filter-type'),
            };
            const params = new URLSearchParams();
            Object.entries(S.logFilters).forEach(([k, v]) => { if (v) params.set(k, v); });
            params.set('limit', '100');
            S.logs = asList(await api('logs?' + params.toString()));
            render();
        },
        'log-filter-reset': async () => {
            S.logFilters = { job_id: '', status: '', type: '' };
            S.logsPage = 1;
            S.logs = asList(await api('logs?limit=100'));
            render();
        },
    };

    function wireDelegation() {
        const app = root();
        if (!app) return;

        app.addEventListener('click', onClick);
        app.addEventListener('change', onChange);
        // Enter/Space on the card-style radio surfaces.
        app.addEventListener('keydown', (e) => {
            if (e.key !== 'Enter' && e.key !== ' ') return;
            const card = e.target.closest('[role="button"][tabindex="0"]');
            if (card) { e.preventDefault(); onClick(e); }
        });

        // One document listener for the whole page lifetime, not one per render.
        document.addEventListener('click', (e) => {
            if (e.target.closest('[data-toggle-actions]')) return;
            closeMenus();
        });
    }

    function closeMenus() {
        document.querySelectorAll('.pr-menu.is-open').forEach((m) => {
            m.classList.remove('is-open');
            m.parentElement?.querySelector('[data-toggle-actions]')?.setAttribute('aria-expanded', 'false');
        });
    }

    function onClick(e) {
        for (const [selector, fn] of extClicks) {
            const hit = e.target.closest(selector);
            if (hit && !hit.disabled) { fn(hit, e); return; }
        }

        const el = e.target.closest('[data-act], [data-nav], [data-dir], [data-provider], [data-provider-pt],'
            + ' [data-toggle-actions], [data-job-run], [data-job-test],'
            + ' [data-job-edit], [data-job-dup], [data-job-pause], [data-job-resume], [data-job-del],'
            + ' [data-page-jobs], [data-page-logs], .ss-log-toggle');
        if (!el || el.disabled) return;

        const d = el.dataset;

        if (d.act) { e.preventDefault(); ACTIONS[d.act]?.(el, e); return; }
        if (d.nav) { e.preventDefault(); nav(d.nav); return; }

        if (d.toggleActions) {
            e.preventDefault();
            e.stopPropagation();
            const menu = $('actions-' + d.toggleActions);
            const wasOpen = menu?.classList.contains('is-open');
            closeMenus();
            if (menu && !wasOpen) {
                menu.classList.add('is-open');
                el.setAttribute('aria-expanded', 'true');
            }
            return;
        }

        if (d.dir !== undefined && el.classList.contains('pr-dir')) { selectDirection(el, d.dir); return; }
        if (d.provider) { selectProvider(d.provider); return; }
        if (d.providerPt) { selectProviderPostType(d.providerPt); return; }

        if (d.jobRun) return jobAction('run', d.jobRun);
        if (d.jobTest) return jobAction('test-run', d.jobTest);
        if (d.jobEdit) return editJob(d.jobEdit);
        if (d.jobDup) return jobAction('duplicate', d.jobDup);
        if (d.jobPause) return jobAction('pause', d.jobPause);
        if (d.jobResume) return jobAction('resume', d.jobResume);
        if (d.jobDel) return deleteJob(d.jobDel);

        if (d.pageJobs) { S.jobsPage = parseInt(d.pageJobs, 10); render(); return; }
        if (d.pageLogs) { S.logsPage = parseInt(d.pageLogs, 10); render(); return; }

        if (el.classList.contains('ss-log-toggle')) {
            e.preventDefault();
            const box = $('log-errors-' + d.idx);
            if (!box) return;
            const hidden = box.style.display === 'none';
            box.style.display = hidden ? 'block' : 'none';
            el.setAttribute('aria-expanded', String(hidden));
            el.textContent = hidden ? 'Hide details' : `Show ${box.querySelectorAll('li').length} details`;
        }
    }

    function onChange(e) {
        const t = e.target;

        for (const fn of extChanges) {
            if (fn(t, e) === true) return;
        }

        if (t.id === 'wiz-sheet-select') return onSheetSelect(t);
        if (t.id === 'wiz-sheet-id') return onSheetIdPaste(t);

        if (t.id === 'wiz-select-all-fields') {
            root().querySelectorAll('.map-cb').forEach((cb) => { cb.checked = t.checked; });
            renumberColumns();
            return;
        }
        if (t.classList.contains('map-cb')) {
            const all = root().querySelectorAll('.map-cb');
            const checked = root().querySelectorAll('.map-cb:checked').length;
            const master = $('wiz-select-all-fields');
            if (master) {
                master.indeterminate = checked > 0 && checked < all.length;
                master.checked = checked === all.length;
            }
            renumberColumns();
        }
    }

    /* ═══════════════════════════ Selection ═══════════════════════════ */

    function selectDirection(el, dir) {
        if (S.wiz.direction !== dir) {
            S.wiz.direction = dir;
            if (dir === 'sheet_to_wp') S.wiz.provider_id = '';
            else { S.wiz.target_id = ''; S.wiz.target_settings = {}; }
        }
        root().querySelectorAll('.pr-dir').forEach((x) => {
            x.classList.remove('is-selected');
            x.setAttribute('aria-pressed', 'false');
        });
        el.classList.add('is-selected');
        el.setAttribute('aria-pressed', 'true');
    }

    async function selectProvider(pid) {
        if (S.wiz.provider_id !== pid) {
            S.wiz.provider_id = pid;
            S.wiz.filters = {};
            S.providerFilters = asList(await api(`providers/${pid}/filters`));
        }
        render();
    }

    async function selectProviderPostType(pt) {
        if (S.wiz.provider_id !== 'posts' || S.wiz.filters.post_type !== pt) {
            S.wiz.provider_id = 'posts';
            S.wiz.filters = { post_type: pt };
            S.providerFilters = asList(await api('providers/posts/filters'));
        }
        render();
    }

    /* ═══════════════════════════ Wizard steps ═══════════════════════════ */

    function busy(id, on, label) {
        const btn = $(id);
        if (!btn) return;
        if (on) {
            btn.dataset.prevHtml = btn.innerHTML;
            btn.disabled = true;
            btn.innerHTML = `<span class="pr-spin"></span> ${label || 'Working…'}`;
        } else {
            btn.disabled = false;
            btn.innerHTML = btn.dataset.prevHtml || label || 'Continue';
        }
    }

    function wizNext1() {
        S.wiz.name = val('wiz-name');
        if (!S.wiz.name) return toast('Give the job a name first.', 'error');
        if (!S.wiz.direction) return toast('Choose a sync direction.', 'error');
        S.wiz.step = 2;
        render();
    }

    async function wizNext2() {
        if (S.wiz.direction === 'wp_to_sheet') {
            if (!S.wiz.provider_id) return toast('Choose a data type to export.', 'error');

            root().querySelectorAll('.ss-filter-input').forEach((el) => {
                const key = el.dataset.filterKey;
                if (!key) return;
                if (el.value) S.wiz.filters[key] = el.value;
                else delete S.wiz.filters[key];
            });

            if (S.wiz.provider_id === 'db_table' && !S.wiz.filters.table_name) {
                return toast('Choose a database table.', 'error');
            }
        }

        const err = filter('wizard.validate', '', 2, S.wiz);
        if (err) return toast(err, 'error');

        busy('wiz-next2', true, 'Loading spreadsheets…');
        S.wiz.step = 3;
        S.spreadsheets = asList(await api('spreadsheets'));
        if (S.wiz.spreadsheet_id && !S.tabs.length) {
            S.tabs = asList(await api(`spreadsheets/${S.wiz.spreadsheet_id}/tabs`));
        }
        render();
    }

    async function wizNext3() {
        const selectVal = val('wiz-sheet-select');
        const pasteId = val('wiz-sheet-id');
        const sheetId = (selectVal && selectVal !== '__new') ? selectVal : pasteId;

        const err = filter('wizard.validate', '', 3, { ...S.wiz, spreadsheet_id: sheetId });
        if (err) return toast(err, 'error');

        S.wiz.spreadsheet_id = sheetId;
        S.wiz.sheet_tab_name = val('wiz-tab-select') || 'Sheet1';

        const match = S.spreadsheets.find((s) => s.id === sheetId);
        if (match) S.wiz.spreadsheet_name = match.name;

        busy('wiz-next3', true, 'Reading the sheet…');

        if (S.wiz.direction === 'wp_to_sheet') {
            const params = new URLSearchParams();
            if (S.wiz.filters?.form_id) params.set('form_id', S.wiz.filters.form_id);
            if (S.wiz.provider_id === 'db_table' && S.wiz.filters?.table_name) params.set('table_name', S.wiz.filters.table_name);
            const qs = params.toString();
            S.providerFields = asList(await api(`providers/${S.wiz.provider_id}/fields${qs ? '?' + qs : ''}`));
        }

        // Pro loads what a Sheet → WordPress mapping needs: target fields, keys and sheet headers.
        await filter('wizard.beforeStep4', Promise.resolve(), S.wiz);

        if (S.wiz.field_mapping.length === 0 && S.wiz.direction === 'wp_to_sheet') {
            S.wiz.field_mapping = S.providerFields.filter((f) => f.default).map((f) => ({ wp_field: f.key, sheet_column: '' }));
        }

        S.wiz.step = 4;
        render();
    }

    async function wizNext4() {
        collectMapping();
        S.wiz.unique_key = val('wiz-unique-key');
        S.wiz.sync_behavior = val('wiz-behavior') || 'create_update';

        busy('wiz-next4', true, 'Loading options…');

        // Pro loads real-time events and import settings for step 5.
        await filter('wizard.beforeStep5', Promise.resolve(), S.wiz);

        S.wiz.step = 5;
        render();
    }

    /**
     * Label each export row with the sheet column it will actually occupy.
     * Only checked fields are written, so unchecked rows consume no letter.
     */
    function renumberColumns() {
        const rows = root().querySelectorAll('.pr-map-row');
        let col = 0;
        rows.forEach((row) => {
            const cb = row.querySelector('.map-cb');
            const chip = row.querySelector('[data-col-chip]');
            const label = row.querySelector('[data-col-label]');
            if (!cb || !chip || !label) return;
            if (cb.checked) {
                const letter = colLetter(col++);
                chip.textContent = letter;
                chip.style.visibility = '';
                label.textContent = `Column ${letter}`;
            } else {
                chip.textContent = '';
                chip.style.visibility = 'hidden';
                label.textContent = 'Not exported';
            }
        });
    }

    function collectMapping() {
        const w = S.wiz;
        if (w.direction === 'wp_to_sheet') {
            w.field_mapping = Array.from(root().querySelectorAll('.map-cb:checked'))
                .map((cb, idx) => ({ wp_field: cb.value, sheet_column: idx }));
        } else {
            w.field_mapping = Array.from(root().querySelectorAll('.ss-mapper-select'))
                .map((sel, idx) => ({ wp_field: sel.value, sheet_column: idx }));
        }
    }

    /* ═══════════════════════════ Sheet pickers ═══════════════════════════ */

    async function onSheetSelect(select) {
        const sid = select.value;
        const wrap = $('wiz-new-sheet-wrap');
        if (wrap) wrap.style.display = sid === '__new' ? '' : 'none';
        if (!sid || sid === '__new') return;

        S.wiz.spreadsheet_id = sid;
        S.wiz.spreadsheet_name = select.options[select.selectedIndex]?.textContent || sid;
        const idInput = $('wiz-sheet-id');
        if (idInput) idInput.value = sid;

        await loadTabs(sid);
    }

    async function onSheetIdPaste(input) {
        const raw = input.value.trim();
        const urlMatch = raw.match(/\/spreadsheets\/d\/([a-zA-Z0-9_-]+)/);
        const sid = urlMatch ? urlMatch[1] : raw;
        if (!sid) return;

        input.value = sid;
        S.wiz.spreadsheet_id = sid;
        S.wiz.spreadsheet_name = sid;

        await loadTabs(sid);

        const status = $('wiz-sheet-status');
        if (status) {
            status.innerHTML = S.tabs.length
                ? `<span class="pr-badge pr-badge-ok"><span class="pr-dot"></span>Connected — ${S.tabs.length} tab${S.tabs.length > 1 ? 's' : ''} found</span>`
                : '<span class="pr-badge pr-badge-bad"><span class="pr-dot"></span>Could not read that spreadsheet</span>';
        }
    }

    async function loadTabs(sid) {
        S.tabs = asList(await api(`spreadsheets/${sid}/tabs`));
        const tabSelect = $('wiz-tab-select');
        if (tabSelect && S.tabs.length) {
            tabSelect.innerHTML = S.tabs
                .map((t) => `<option value="${esc(t.title)}" ${S.wiz.sheet_tab_name === t.title ? 'selected' : ''}>${esc(t.title)}</option>`)
                .join('');
        }
    }

    async function createSpreadsheet() {
        const name = val('wiz-new-sheet-name');
        if (!name) return toast('Enter a name for the new spreadsheet.', 'error');

        busy('wiz-create-sheet', true, 'Creating…');
        const r = await api('spreadsheets/create', { method: 'POST', body: { title: name } });

        if (r && r.id) {
            S.wiz.spreadsheet_id = r.id;
            S.wiz.spreadsheet_name = name;
            S.spreadsheets.unshift({ id: r.id, name });
            S.tabs = [{ title: 'Sheet1' }];
            S.wiz.sheet_tab_name = 'Sheet1';
            render();
            toast(`Created “${name}”.`);
        } else {
            busy('wiz-create-sheet', false, 'Create');
            toast(r?.message || 'Could not create the spreadsheet.', 'error');
        }
    }

    async function createTab() {
        const tabName = val('wiz-new-tab-name');
        if (!tabName) return toast('Enter a name for the new tab.', 'error');

        const selectVal = val('wiz-sheet-select');
        const sheetId = (selectVal && selectVal !== '__new') ? selectVal : val('wiz-sheet-id');
        if (!sheetId) return toast('Choose a spreadsheet first.', 'error');

        busy('wiz-create-tab', true, 'Adding…');
        const r = await api(`spreadsheets/${sheetId}/tabs`, { method: 'POST', body: { title: tabName } });

        if (r.success) {
            S.wiz.sheet_tab_name = tabName;
            await loadTabs(sheetId);
            render();
            toast(`Added the “${tabName}” tab.`);
        } else {
            busy('wiz-create-tab', false, 'Add tab');
            toast(r.message || 'Could not add the tab.', 'error');
        }
    }

    /* ═══════════════════════════ Job actions ═══════════════════════════ */

    async function jobAction(action, id) {
        if (action === 'pause' && !confirm('Pause this job? Automatic syncs stop until you resume it.')) return;
        closeMenus();

        const isSync = action === 'run' || action === 'test-run';
        const attr = action === 'test-run' ? 'test' : action;
        const btn = root().querySelector(`[data-job-${attr}="${id}"]`);
        const row = root().querySelector(`[data-job-row="${id}"]`);
        const cell = row?.querySelector('[data-cell="last-run"]');

        if (btn) {
            btn.disabled = true;
            btn.innerHTML = isSync ? '<span class="pr-spin"></span> Syncing…' : 'Working…';
        }
        if (isSync) {
            row?.classList.add('pr-row-syncing');
            if (cell) cell.innerHTML = '<span class="pr-badge pr-badge-live"><span class="pr-spin"></span> Syncing</span>';
        }

        const r = await api(`jobs/${id}/${action}`, { method: 'POST' });
        const ok = r.success !== false;

        if (isSync && btn) {
            btn.innerHTML = ok ? '✓ Done' : '✕ Failed';
            btn.classList.add(ok ? 'pr-btn-done' : 'pr-btn-failed');
            await new Promise((done) => setTimeout(done, 1100));
        }

        const [jobs, logs] = await Promise.all([api('jobs'), api('logs')]);
        S.jobs = asList(jobs);
        S.logs = asList(logs);

        toast(r.message || (ok ? `Job ${action.replace('-', ' ')} complete.` : `Job ${action.replace('-', ' ')} failed.`), ok ? 'success' : 'error');
        render();
    }

    async function editJob(id) {
        const r = await api(`jobs/${id}`);
        if (!r || r.message) return toast('Could not load that job.', 'error');

        S.wiz = {
            step: 1,
            name: r.name,
            direction: r.direction,
            provider_id: r.provider_id,
            target_id: r.target_id || '',
            target_settings: r.target_settings || {},
            spreadsheet_id: r.spreadsheet_id,
            spreadsheet_name: r.spreadsheet_name || '',
            sheet_tab_name: r.sheet_tab_name || 'Sheet1',
            sheet_tab_id: r.sheet_tab_id || 0,
            field_mapping: r.field_mapping || [],
            unique_key: r.unique_key || '',
            sync_behavior: r.sync_behavior || 'create_update',
            schedule_interval: r.schedule_interval || 'none',
            chunk_size: r.chunk_size || 100,
            realtime_enabled: !!r.realtime_enabled,
            realtime_triggers: r.realtime_triggers || [],
            filters: r.filters || {},
            clear_before_sync: !!r.clear_before_sync,
        };
        S.editJobId = r.id;

        // Preload everything the wizard steps need, in parallel. Pro adds real-time
        // events and the import target's fields, keys and settings.
        const jobs = [];
        if (r.provider_id) {
            jobs.push(api(`providers/${r.provider_id}/filters`).then((v) => { S.providerFilters = asList(v); }));
        }
        jobs.push(api('spreadsheets').then((v) => { S.spreadsheets = asList(v); }));
        if (r.spreadsheet_id) {
            jobs.push(api(`spreadsheets/${r.spreadsheet_id}/tabs`).then((v) => { S.tabs = asList(v); }));
        }
        await Promise.all(filter('wizard.preload', jobs, r));

        nav('/jobs/edit');
    }

    async function deleteJob(id) {
        if (!confirm('Delete this job? This cannot be undone.')) return;
        closeMenus();
        await api(`jobs/${id}`, { method: 'DELETE' });
        S.jobs = asList(await api('jobs'));
        toast('Job deleted.');
        render();
    }

    async function saveJob(status, runNow = false) {
        const w = S.wiz;
        w.chunk_size = parseInt(val('wiz-chunk'), 10) || 100;

        const clearCb = $('wiz-clear-sheet');
        if (clearCb) w.clear_before_sync = clearCb.checked;

        // Pro adds the schedule, real-time and import target fields.
        const body = filter('wizard.payload', {
            name: w.name, direction: w.direction, provider_id: w.provider_id,
            spreadsheet_id: w.spreadsheet_id, spreadsheet_name: w.spreadsheet_name,
            sheet_tab_name: w.sheet_tab_name, sheet_tab_id: w.sheet_tab_id,
            field_mapping: w.field_mapping, unique_key: w.unique_key,
            sync_behavior: w.sync_behavior, chunk_size: w.chunk_size, status,
            filters: w.filters || {}, clear_before_sync: !!w.clear_before_sync,
        }, w);

        const activeId = runNow ? 'wiz-save-run' : 'wiz-save-draft';
        const otherBtn = $(runNow ? 'wiz-save-draft' : 'wiz-save-run');
        busy(activeId, true, runNow ? 'Saving…' : 'Saving…');
        if (otherBtn) otherBtn.disabled = true;

        const r = S.editJobId
            ? await api(`jobs/${S.editJobId}`, { method: 'PUT', body })
            : await api('jobs', { method: 'POST', body });

        if (!r.success) {
            busy(activeId, false, runNow ? 'Save and run now' : 'Save as draft');
            if (otherBtn) otherBtn.disabled = false;
            toast(r.errors ? r.errors.join(' ') : (r.message || 'Could not save the job.'), 'error');
            return;
        }

        const savedId = r.job?.id || S.editJobId;

        if (runNow && savedId) {
            const btn = $(activeId);
            if (btn) btn.innerHTML = '<span class="pr-spin"></span> Running sync…';
            const runResult = await api(`jobs/${savedId}/run`, { method: 'POST' });
            toast(runResult?.message || 'Job saved and synced.', runResult?.success === false ? 'error' : 'success');
        } else {
            toast('Job saved.');
        }

        S.editJobId = null;
        resetWizard();
        const [jobs, logs] = await Promise.all([api('jobs'), api('logs')]);
        S.jobs = asList(jobs);
        S.logs = asList(logs);
        nav('/jobs');
    }

    /* ═══════════════════════════ Settings actions ═══════════════════════════ */

    async function saveCreds() {
        const clientId = val('g-client-id');
        const clientSecret = val('g-client-secret');

        if (!clientId) return toast('Client ID is required.', 'error');
        if (!clientSecret && !S.auth?.has_credentials) return toast('Client secret is required.', 'error');

        const body = { client_id: clientId };
        if (clientSecret) body.client_secret = clientSecret;

        const r = await api('auth/credentials', { method: 'POST', body });
        if (r.success) {
            S.auth = await api('auth/status');
            toast('Credentials saved.');
            render();
        } else {
            toast(r.message || 'Could not save credentials.', 'error');
        }
    }

    async function connectGoogle() {
        const box = $('auth-error');
        if (box) box.hidden = true;
        if (!S.auth?.has_credentials) return authError('Save your Client ID and Client Secret first, then authorize.');

        busy('connect-google', true, 'Opening Google…');
        const r = await api('auth/url');
        if (r?.url) { location.href = r.url; return; }

        busy('connect-google', false);
        authError(r?.message || 'Could not start authorization. Check your Client ID and Client Secret.');
    }

    /** Shows an authorization problem beside the Authorize button and in a toast. */
    function authError(msg) {
        const box = $('auth-error');
        if (box) {
            box.textContent = msg;
            box.hidden = false;
        }
        toast(msg, 'error');
    }

    async function disconnectGoogle() {
        if (!confirm('Disconnect this Google account? Syncs stop until you reconnect.')) return;
        const r = await api('auth/disconnect', { method: 'POST' });
        if (r && !r.success && r.message) toast(r.message, 'error');
        S.auth = await api('auth/status');
        S.accountEmail = null;
        toast('Account disconnected.');
        render();
    }

    async function copyDebug() {
        const r = await api('debug-report');
        const text = Object.entries(r).map(([k, v]) => `${k}: ${v}`).join('\n');
        try {
            await navigator.clipboard.writeText(text);
            toast('Diagnostic report copied.');
        } catch (e) {
            const out = $('debug-output');
            if (out) out.innerHTML = `<pre class="pr-code">${esc(text)}</pre>`;
            toast('Clipboard unavailable — the report is shown below.', 'info');
        }
    }

    /* ═══════════════════════════ Init ═══════════════════════════ */

    async function init() {
        if (!root()) return;

        wireDelegation();
        render(); // Paint the skeleton immediately.

        if (authQuery?.auth === 'success') { S.wiz.step = 4; S.page = '/wizard'; }
        else if (authQuery?.auth === 'error') toast(authQuery.message || 'Authorization failed.', 'error');

        try {
            // Pro adds its own startup requests (import targets, schedule intervals).
            const [auth, providers, jobs, logs] = await Promise.all([
                api('auth/status'), api('providers'), api('jobs'), api('logs'),
                ...filter('boot', []),
            ]);
            S.auth = auth;
            S.providers = asList(providers);
            S.jobs = asList(jobs);
            S.logs = asList(logs);

            if (auth?.is_connected) {
                api('auth/account').then((r) => {
                    if (r?.email) { S.accountEmail = r.email; render(); }
                });
            }
        } catch (e) {
            console.error('PushRow failed to start:', e);
            toast('Could not load your workspace. Reload the page to try again.', 'error');
        }

        if (!S.auth?.has_credentials) S.page = '/wizard';
        else if (S.page !== '/wizard') S.page = guardPage(S.page);

        if (S.page === '/jobs/new') { S.editJobId = null; resetWizard(); }

        S.loading = false;
        render();

        emit('route', S.page);
    }

    /* ═══════════════════════════ Toolkit for extensions ═══════════════════════════ */

    window.PushRowAdmin = {
        S, api, asList, esc, icon, render, nav, toast, $, val, root, busy, closeMenus,
        timeAgo, cadenceLabel, dataTypeLabel, flowRail, statusBadge, pageHead, emptyState,
        pickCard, pickGroup, wizHead, wizActions, colLetter, isScheduled, isAutomated, kpi,
        actions: ACTIONS,
        onClick: (selector, fn) => { extClicks.push([selector, fn]); },
        onChange: (fn) => { extChanges.push(fn); },
        DOCS_URL, PRICING_URL, NEW_TAB,
    };

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
    else init();
})();
