/**
 * Pushrow for Google Sheets Admin App
 * Complete single-page admin interface with Job management and 5-step wizard.
 */
(function () {
    'use strict';

    const { restUrl, nonce, adminUrl, version, authQuery, isLite } = window.pushrowData || {};

    /* ═══════ API Helper ═══════ */
    async function api(endpoint, opts = {}) {
        const cfg = { headers: { 'X-WP-Nonce': nonce, 'Content-Type': 'application/json' }, ...opts };
        if (cfg.body && typeof cfg.body === 'object') cfg.body = JSON.stringify(cfg.body);
        try {
            const r = await fetch(restUrl + endpoint, cfg);
            return await r.json();
        } catch (e) { console.error('API error:', e); return { success: false, message: e.message }; }
    }

    /* ═══════ State ═══════ */
    let S = {
        page: location.hash.replace('#', '') || '/dashboard',
        auth: null, providers: [], jobs: [], logs: [],
        intervals: [], bulkJobs: {},
        loading: true, editJobId: null,
        // Wizard state
        wiz: { step: 1, name: '', direction: '', provider_id: '', spreadsheet_id: '', spreadsheet_name: '',
               sheet_tab_name: 'Sheet1', sheet_tab_id: 0, field_mapping: [], unique_key: '',
               sync_behavior: 'create_update', schedule_interval: 'none', chunk_size: 100,
               },
        // Temp data for wizard
        spreadsheets: [], tabs: [], sheetHeaders: [], providerFields: [],
        accountEmail: null,
        logFilters: { job_id: '', status: '', type: '' },
        automationTriggers: {},
        jobsPage: 1, logsPage: 1, autoPage: 1,
    };

    /* ═══════ Router ═══════ */
    const pages = {
        '/dashboard': pgDashboard, '/jobs': pgJobs, '/jobs/new': pgWizard,
        '/jobs/edit': pgWizard, '/automation': pgAutomation,
        '/logs': pgLogs, '/settings': pgSettings, '/wizard': pgOnboarding,
    };

    function guardPage(p) {
        if (!S.auth?.is_connected && p !== '/settings' && p !== '/wizard') return '/settings';
        return p;
    }

    function nav(p) {
        p = guardPage(p);
        if (p === '/jobs/new') { S.editJobId = null; resetWizard(); }
        S.page = p; location.hash = p; render();
        if (p === '/automation') loadAutomationTriggers();
    }
    window.addEventListener('hashchange', () => {
        let p = location.hash.replace('#', '') || '/dashboard';
        p = guardPage(p);
        if (p === '/jobs/new') { S.editJobId = null; resetWizard(); }
        S.page = p; render();
        if (p === '/automation') loadAutomationTriggers();
    });

    /* ═══════ Render ═══════ */
    function render() {
        const app = document.getElementById('pushrow-admin-app');
        if (!app) return;
        const fn = pages[S.page] || pgDashboard;
        const isOnboarding = S.page === '/wizard';
        app.innerHTML = isOnboarding ? fn() : `${topbar()}${fn()}${footer()}`;
        bindAll();
    }

    function topbar() {
        const connected = S.auth?.is_connected;
        const items = connected ? [
            ['/dashboard','Dashboard','dashicons-dashboard'],
            ['/jobs','Sync Jobs','dashicons-update'],
            ['/automation','Automation','dashicons-controls-repeat'],
            ['/logs','Logs','dashicons-list-view'],
            ['/settings','Settings','dashicons-admin-generic'],
        ] : [
            ['/settings','Settings','dashicons-admin-generic'],
        ];
        return `<div class="ss-topbar">
            <h1>Pushrow for Google Sheets <span class="ss-muted ss-text-sm">v${version}</span></h1>
            <div class="ss-nav">${items.map(([p,l,icon]) =>
                `<button class="ss-nav-btn ${S.page===p?'active':''}" data-nav="${p}"><span class="dashicons ${icon} ss-nav-icon"></span>${l}</button>`
            ).join('')}</div>
        </div>`;
    }

    function footer() {
        return `<div class="ss-footer">
            <span>Pushrow for Google Sheets for WordPress v${version}</span>
            <span>Made with &#10084; by <a href="https://pluginstack.dev" target="_blank">PluginStackDev</a></span>
        </div>`;
    }

    function paginator(total, page, perPage, attr) {
        const pages = Math.ceil(total / perPage);
        if (pages <= 1) return '';
        const from = (page - 1) * perPage + 1;
        const to = Math.min(page * perPage, total);
        return `<div class="ss-pagination">
            <span class="ss-muted ss-text-sm">Showing ${from}&ndash;${to} of ${total}</span>
            <div class="ss-pagination-btns">
                <button class="ss-btn ss-btn-outline ss-btn-sm" data-page-${attr}="${page - 1}" ${page <= 1 ? 'disabled' : ''}>&lsaquo; Prev</button>
                <span class="ss-pagination-info">${page} / ${pages}</span>
                <button class="ss-btn ss-btn-outline ss-btn-sm" data-page-${attr}="${page + 1}" ${page >= pages ? 'disabled' : ''}>Next &rsaquo;</button>
            </div>
        </div>`;
    }

    function toast(msg, type = 'success') {
        const div = document.createElement('div');
        div.className = `ss-toast ss-toast-${type}`;
        div.innerHTML = `<span>${type==='success'?'&#10003;':'&#10007;'}</span> ${msg}`;
        // Place inside the current card/wizard content if available, otherwise top of app
        const card = document.querySelector('.ss-wizard .ss-card') || document.querySelector('.ss-card');
        if (card) {
            card.insertBefore(div, card.firstChild);
        } else {
            document.getElementById('pushrow-admin-app')?.prepend(div);
        }
        setTimeout(() => div.remove(), 4000);
    }

    /* ═══════ Dashboard ═══════ */
    function pgDashboard() {
        const c = S.auth?.is_connected;
        if (!c && !S.auth?.has_credentials) return pgOnboarding();

        const active = S.jobs.filter(j=>j.status==='active').length;
        const paused = S.jobs.filter(j=>j.status==='paused').length;

        const stats = S.logs.reduce((a, l) => {
            if (l.status === 'success') { a.rows += parseInt(l.rows_processed)||0; a.syncs++; }
            else a.errors++;
            return a;
        }, { syncs: 0, rows: 0, errors: 0 });

        return `
        ${c ? `<div class="ss-banner ss-banner-success"><span class="ss-banner-icon">&#10003;</span>
            <div class="ss-banner-content"><strong>Connected to Google Sheets</strong>
            ${S.accountEmail ? `<p>Signed in as ${esc(S.accountEmail)}</p>` : '<p>Ready to sync.</p>'}</div></div>`
            : `<div class="ss-banner ss-banner-warning"><span class="ss-banner-icon">!</span>
            <div class="ss-banner-content"><strong>Google Account Not Connected</strong><p>Complete setup in Settings.</p></div>
            <button class="ss-btn ss-btn-primary" data-nav="/settings">Connect</button></div>`}

        <div class="ss-stats">
            <div class="ss-stat"><div class="ss-stat-value">${S.jobs.length}</div><div class="ss-stat-label">Total Jobs</div></div>
            <div class="ss-stat"><div class="ss-stat-value">${active}</div><div class="ss-stat-label">Active</div></div>
            <div class="ss-stat"><div class="ss-stat-value">${paused}</div><div class="ss-stat-label">Paused</div></div>
            <div class="ss-stat"><div class="ss-stat-value">${stats.rows.toLocaleString()}</div><div class="ss-stat-label">Rows Synced</div></div>
            <div class="ss-stat"><div class="ss-stat-value">${stats.errors}</div><div class="ss-stat-label">Errors</div></div>
        </div>

        <div class="ss-flex-between ss-mb-16">
            <h2>Quick Actions</h2>
            <button class="ss-btn ss-btn-primary" data-nav="/jobs/new" ${!c?'disabled':''}>+ New Sync Job</button>
        </div>

        <h2 class="ss-mb-16">Recent Activity</h2>
        ${logsTable(S.logs.slice(0, 8))}`;
    }

    /* ═══════ Jobs List ═══════ */
    function pgJobs() {
        const perPage = 10;
        const total = S.jobs.length;
        const maxPage = Math.ceil(total / perPage) || 1;
        if (S.jobsPage > maxPage) S.jobsPage = maxPage;
        const slice = S.jobs.slice((S.jobsPage - 1) * perPage, S.jobsPage * perPage);

        return `<div class="ss-flex-between ss-mb-16">
            <h2>Sync Jobs</h2>
            <button class="ss-btn ss-btn-primary" data-nav="/jobs/new" ${!S.auth?.is_connected?'disabled':''}>+ New Job</button>
        </div>
        ${total === 0
            ? `<div class="ss-card"><p class="ss-muted" style="text-align:center;padding:32px">
                No sync jobs yet.<br><button class="ss-btn ss-btn-primary ss-mt-16" data-nav="/jobs/new">Create Your First Job</button></p></div>`
            : `<div class="ss-card" style="padding:0;overflow:visible"><table class="ss-table">
                <thead><tr><th>Name</th><th>Direction</th><th>Provider</th><th>Sheet</th><th>Filters</th><th>Last Run</th><th>Status</th><th>Actions</th></tr></thead>
                <tbody>${slice.map(j => {
                    const dirBadge = j.direction === 'wp_to_sheet'
                        ? '<span class="ss-badge ss-badge-blue">WP &rarr; Sheet</span>'
                        : '<span class="ss-badge ss-badge-purple">Sheet &rarr; WP</span>';
                    const statusBadge = j.status === 'active'
                        ? '<span class="ss-badge ss-badge-green">Active</span>'
                        : j.status === 'paused'
                        ? '<span class="ss-badge ss-badge-yellow">Paused</span>'
                        : '<span class="ss-badge ss-badge-gray">Draft</span>';
                    const lastRun = j.last_run_at
                        ? `<span class="ss-badge ${j.last_run_status==='success'?'ss-badge-green':'ss-badge-red'}">${j.last_run_status}</span><br><span class="ss-text-sm ss-muted">${j.last_run_at}</span>`
                        : '<span class="ss-muted">Never</span>';
                    const filtersObj = j.filters && typeof j.filters === 'object' ? j.filters : {};
                    const filterEntries = Object.entries(filtersObj).filter(([,v]) => v !== '' && v !== null && v !== undefined);
                    const filtersHtml = filterEntries.length > 0
                        ? filterEntries.map(([k,v]) => `<span class="ss-text-sm">${esc(k.replace(/_/g,' '))}: <strong>${esc(Array.isArray(v) ? v.join(', ') : String(v))}</strong></span>`).join('<br>')
                        : '<span class="ss-muted">None</span>';
                    return `<tr>
                        <td><strong>${esc(j.name||'Untitled')}</strong>
                            ${j.schedule_interval && j.schedule_interval!=='none' ? `<br><span class="ss-text-sm ss-muted">Every ${j.schedule_interval.replace(/_/g,' ')}</span>` : ''}</td>
                        <td>${dirBadge}</td>
                        <td>${esc(j.provider_id)}</td>
                        <td>${j.spreadsheet_name ? esc(j.spreadsheet_name) : '<span class="ss-muted">Not set</span>'}</td>
                        <td>${filtersHtml}</td>
                        <td>${lastRun}</td>
                        <td>${statusBadge}</td>
                        <td>
                            <div class="ss-actions-dropdown">
                                <button class="ss-btn ss-btn-outline ss-btn-sm" data-toggle-actions="${j.id}">Actions &#9662;</button>
                                <div class="ss-actions-menu" id="actions-${j.id}">
                                    <button data-job-run="${j.id}">Run Now</button>
                                    <button data-job-test="${j.id}">Test Run (10 rows)</button>
                                    <button data-job-edit="${j.id}">Edit</button>
                                    <button data-job-dup="${j.id}">Duplicate</button>
                                    ${j.status==='active'
                                        ? `<button data-job-pause="${j.id}">Pause</button>`
                                        : `<button data-job-resume="${j.id}">Resume</button>`}
                                    <button class="ss-text-danger" data-job-del="${j.id}">Delete</button>
                                </div>
                            </div>
                        </td>
                    </tr>`;
                }).join('')}</tbody></table></div>
            ${paginator(total, S.jobsPage, perPage, 'jobs')}`}`;
    }

    /* ═══════ Automation ═══════ */
    const FORM_PROVIDERS = ['cf7','gravity_forms','wpforms','elementor_forms','ninja_forms','fluent_forms','formidable_forms'];

    async function loadAutomationTriggers() {
        const eligible = S.jobs.filter(j => j.direction === 'wp_to_sheet' && !FORM_PROVIDERS.includes(j.provider_id));
        const providerIds = [...new Set(eligible.map(j => j.provider_id))];
        const toLoad = providerIds.filter(pid => !S.automationTriggers[pid]);
        await Promise.all(toLoad.map(async pid => {
            const t = await api(`providers/${pid}/triggers`);
            S.automationTriggers[pid] = Array.isArray(t) ? t : [];
        }));
        if (toLoad.length) render();
    }

    function pgAutomation() {
        return `<div class="ss-flex-between ss-mb-16">
            <div><h2>Automation</h2>
            <p class="ss-muted ss-text-sm">Schedule and automate your sync jobs.</p></div>
        </div>
        <div class="ss-card" style="text-align:center;padding:48px">
            <span class="dashicons dashicons-clock" style="font-size:48px;color:#94a3b8;margin-bottom:16px;display:block"></span>
            <h3 style="margin:0 0 8px">Coming Soon</h3>
            <p class="ss-muted" style="max-width:480px;margin:0 auto">Automated scheduling and real-time sync are coming soon. Stay tuned!</p>
        </div>`;
    }

    /* ═══════ Onboarding Wizard ═══════ */
    function pgOnboarding() {
        const step = S.wiz.step;
        const steps = ['Welcome', 'API Setup', 'Connect', 'Done'];
        return `<div class="ss-wizard ss-wizard-onboard">
            <div class="ss-wizard-steps">${steps.map((s,i) => `
                <div class="ss-wizard-step ${i+1<step?'done':''} ${i+1===step?'active':''}">
                    <div class="ss-wizard-dot">${i+1<step?'&#10003;':i+1}</div>
                    <span class="ss-wizard-label">${s}</span>
                </div>`).join('')}
            </div>
            <div class="ss-card">
                ${step===1 ? onboardStep1() : step===2 ? onboardStep2() : step===3 ? onboardStep3() : onboardStep4()}
            </div>
        </div>`;
    }

    function onboardStep1() {
        return `<div style="text-align:center;padding:20px 0">
            <h2 style="font-size:22px;margin-bottom:8px">Welcome to Pushrow for Google Sheets</h2>
            <p style="max-width:400px;margin:0 auto 24px;font-size:15px">Let's connect your WordPress site to Google Sheets. This takes about 2 minutes.</p>
            <button class="ss-btn ss-btn-primary ss-btn-lg" id="wiz-next">Get Started &rarr;</button>
        </div>`;
    }

    function onboardStep2() {
        return `<h2 class="ss-mb-8">Google API Setup</h2>
        <p>Follow these steps to create your Google API credentials:</p>
        <ol style="font-size:14px;color:#374151;line-height:2;padding-left:20px;margin:16px 0">
            <li>Go to <a href="https://console.cloud.google.com/apis/credentials" target="_blank">Google Cloud Console &rarr; Credentials</a></li>
            <li>Create a new project (or select existing)</li>
            <li>Enable <strong>Google Sheets API</strong> and <strong>Google Drive API</strong></li>
            <li>Click <strong>Create Credentials &rarr; OAuth Client ID</strong></li>
            <li>Set Application type to <strong>Web application</strong></li>
            <li>Add this Redirect URI: <code class="ss-code">${S.auth?.redirect_uri||''}</code></li>
            <li>Copy the Client ID and Client Secret below</li>
        </ol>
        <div class="ss-field"><label class="ss-label">Client ID</label><input class="ss-input" id="wiz-client-id" placeholder="xxxx.apps.googleusercontent.com"></div>
        <div class="ss-field"><label class="ss-label">Client Secret</label><input class="ss-input" id="wiz-client-secret" type="password" placeholder="GOCSPX-xxxxx"></div>
        <div class="ss-btn-group"><button class="ss-btn ss-btn-outline" id="wiz-back">&larr; Back</button>
        <button class="ss-btn ss-btn-primary" id="wiz-save-creds">Save &amp; Continue &rarr;</button></div>`;
    }

    function onboardStep3() {
        if (S.auth?.is_connected) { S.wiz.step = 4; return onboardStep4(); }
        return `<div style="text-align:center;padding:20px 0">
            <h2 class="ss-mb-8">Connect Your Google Account</h2>
            <p style="max-width:420px;margin:0 auto 24px">Click below to authorize Pushrow for Google Sheets. You'll be redirected to Google and back.</p>
            <button class="ss-btn ss-btn-primary ss-btn-lg" id="wiz-connect">Connect Google Account</button>
            <div class="ss-mt-16"><button class="ss-btn ss-btn-outline" id="wiz-back3">&larr; Back</button></div>
        </div>`;
    }

    function onboardStep4() {
        return `<div style="text-align:center;padding:20px 0">
            <h2 style="font-size:22px;margin-bottom:8px">You're All Set!</h2>
            <p style="max-width:420px;margin:0 auto 24px;font-size:15px">Pushrow for Google Sheets is connected. Create your first sync job now.</p>
            <div class="ss-btn-group" style="justify-content:center">
                <button class="ss-btn ss-btn-primary ss-btn-lg" data-nav="/jobs/new">+ Create Sync Job</button>
                <button class="ss-btn ss-btn-outline ss-btn-lg" data-nav="/dashboard">Go to Dashboard</button>
            </div>
        </div>`;
    }

    /* ═══════ 5-Step Job Wizard ═══════ */
    function pgWizard() {
        const w = S.wiz;
        const stepLabels = ['Name & Direction', 'Data Type', 'Spreadsheet', 'Column Mapping', 'Review & Save'];
        const isEdit = S.page === '/jobs/edit';

        return `<div class="ss-wizard">
            <div class="ss-flex-between ss-mb-16">
                <h2 style="margin:0">${isEdit ? 'Edit' : 'New'} Sync Job</h2>
                <button class="ss-btn ss-btn-outline ss-btn-sm" data-nav="/jobs">&larr; Back to Jobs</button>
            </div>
            <div class="ss-wizard-steps">${stepLabels.map((s,i) => `
                <div class="ss-wizard-step ${i+1<w.step?'done':''} ${i+1===w.step?'active':''}">
                    <div class="ss-wizard-dot">${i+1<w.step?'&#10003;':i+1}</div>
                    <span class="ss-wizard-label">${s}</span>
                </div>`).join('')}
            </div>
            <div class="ss-card">
                ${w.step===1 ? wizStep1() : w.step===2 ? wizStep2() : w.step===3 ? wizStep3() : w.step===4 ? wizStep4() : wizStep5()}
            </div>
        </div>`;
    }

    // Step 1: Name + Direction
    function wizStep1() {
        const w = S.wiz;
        return `<h2 class="ss-mb-16">Job Name & Sync Direction</h2>
        <div class="ss-field"><label class="ss-label">Job Name</label>
            <input class="ss-input" id="wiz-name" value="${esc(w.name)}" placeholder="e.g. Export Blog Posts"></div>
        <label class="ss-label ss-mb-8">Sync Direction</label>
        <div class="ss-direction-cards">
            <div class="ss-dir-card ${w.direction==='wp_to_sheet'?'selected':''}" data-dir="wp_to_sheet">
                <div class="ss-dir-icon">&rarr;</div>
                <strong>WordPress &rarr; Google Sheet</strong>
                <p>Export WP data to a spreadsheet. Rows are created or updated in the sheet.</p>
            </div>
            <div class="ss-dir-card ss-dir-disabled" style="opacity:0.5;cursor:not-allowed;pointer-events:none;position:relative">
                <span style="position:absolute;top:8px;right:8px;background:#f0ad4e;color:#fff;font-size:11px;padding:2px 8px;border-radius:10px;font-weight:600">Coming Soon</span>
                <div class="ss-dir-icon">&larr;</div>
                <strong>Google Sheet &rarr; WordPress</strong>
                <p>Import sheet data into WP. Creates or updates posts, products, etc.</p>
            </div>
        </div>
        <div class="ss-btn-group ss-mt-16" style="justify-content:flex-end">
            <button class="ss-btn ss-btn-primary" id="wiz-next1">Next &rarr;</button>
        </div>`;
    }

    // Step 2: Data Type + Filters
    function wizStep2() {
        const w = S.wiz;
        const filters = S.providerFilters || [];
        let filterHtml = '';

        if (w.provider_id && filters.length > 0) {
            filterHtml = `<div class="ss-filter-panel ss-mt-16" style="background:#f9f9f9;border:1px solid #e0e0e0;border-radius:8px;padding:16px">
                <h3 style="margin:0 0 12px;font-size:14px;font-weight:600">Filters <span style="font-weight:400;color:#888">(optional)</span></h3>
                <div class="ss-filter-grid" style="display:grid;grid-template-columns:repeat(auto-fill,minmax(220px,1fr));gap:12px">
                ${filters.map(f => {
                    const savedVal = w.filters[f.key] || '';
                    if (f.type === 'select') {
                        return `<div class="ss-field" style="margin:0">
                            <label class="ss-label" style="font-size:13px">${esc(f.label)}</label>
                            <select class="ss-select ss-filter-input" data-filter-key="${f.key}">
                                ${f.options.map(o => `<option value="${esc(o.value)}" ${savedVal===o.value?'selected':''}>${esc(o.label)}</option>`).join('')}
                            </select>
                        </div>`;
                    } else if (f.type === 'date') {
                        return `<div class="ss-field" style="margin:0">
                            <label class="ss-label" style="font-size:13px">${esc(f.label)}</label>
                            <input type="date" class="ss-input ss-filter-input" data-filter-key="${f.key}" value="${esc(savedVal)}">
                        </div>`;
                    } else {
                        return `<div class="ss-field" style="margin:0">
                            <label class="ss-label" style="font-size:13px">${esc(f.label)}</label>
                            <input type="text" class="ss-input ss-filter-input" data-filter-key="${f.key}" value="${esc(savedVal)}" placeholder="${esc(f.label)}">
                        </div>`;
                    }
                }).join('')}
                </div>
            </div>`;
        }

        const providerCard = (p) => `<div class="ss-provider-card ${w.provider_id===p.id?'selected':''}" data-provider="${p.id}">
                <div class="ss-provider-icon"><span class="dashicons ${p.icon}"></span></div>
                <strong>${esc(p.label)}</strong>
            </div>`;

        return `<h2 class="ss-mb-16">Choose Data Type</h2>

        <div class="ss-card-grid" style="margin-bottom:20px">${S.providers.map(providerCard).join('')}</div>
        ${filterHtml}
        <div class="ss-btn-group ss-mt-16" style="justify-content:space-between">
            <button class="ss-btn ss-btn-outline" id="wiz-prev2">&larr; Back</button>
            <button class="ss-btn ss-btn-primary" id="wiz-next2">Next &rarr;</button>
        </div>`;
    }

    // Step 3: Spreadsheet + Tab
    function wizStep3() {
        const w = S.wiz;
        return `<h2 class="ss-mb-16">Select Spreadsheet & Tab</h2>

        <div class="ss-field">
            <label class="ss-label">Spreadsheet</label>
            <div class="ss-flex ss-gap-8">
                <select class="ss-select" id="wiz-sheet-select" style="flex:1">
                    <option value="">-- Select a spreadsheet --</option>
                    <option value="__new">+ Create New Spreadsheet</option>
                    ${S.spreadsheets.map(s => `<option value="${s.id}" ${w.spreadsheet_id===s.id?'selected':''}>${esc(s.name)}</option>`).join('')}
                </select>
                <button class="ss-btn ss-btn-outline" id="wiz-refresh-sheets" title="Refresh list">&#8635;</button>
            </div>
        </div>

        <div class="ss-field" id="wiz-new-sheet-wrap" style="display:none">
            <label class="ss-label">New Spreadsheet Name</label>
            <div class="ss-flex ss-gap-8">
                <input class="ss-input" id="wiz-new-sheet-name" placeholder="e.g. My WP Export" style="flex:1">
                <button class="ss-btn ss-btn-primary" id="wiz-create-sheet">Create</button>
            </div>
        </div>

        <div class="ss-field">
            <label class="ss-label">Or paste Spreadsheet URL / ID</label>
            <input class="ss-input" id="wiz-sheet-id" value="${esc(w.spreadsheet_id)}" placeholder="https://docs.google.com/spreadsheets/d/xxxxx/edit  or  spreadsheet ID">
        </div>

        <div id="wiz-sheet-status" style="margin-bottom:12px"></div>

        <div class="ss-field">
            <label class="ss-label">Sheet Tab</label>
            <div class="ss-flex ss-gap-8">
                <select class="ss-select" id="wiz-tab-select" style="flex:1">
                    ${S.tabs.length
                        ? S.tabs.map(t => `<option value="${t.title}" ${w.sheet_tab_name===t.title?'selected':''}>${esc(t.title)}</option>`).join('')
                        : `<option value="Sheet1" ${w.sheet_tab_name==='Sheet1'?'selected':''}>Sheet1</option>`}
                </select>
            </div>
        </div>

        <div class="ss-field">
            <label class="ss-label">Or Create New Tab</label>
            <div class="ss-flex ss-gap-8">
                <input class="ss-input" id="wiz-new-tab-name" placeholder="e.g. Submissions" style="flex:1">
                <button class="ss-btn ss-btn-outline" id="wiz-create-tab">+ Create Tab</button>
            </div>
        </div>

        <div class="ss-btn-group ss-mt-16" style="justify-content:space-between">
            <button class="ss-btn ss-btn-outline" id="wiz-prev3">&larr; Back</button>
            <button class="ss-btn ss-btn-primary" id="wiz-next3">Next &rarr;</button>
        </div>`;
    }

    // Step 4: Column Mapping
    function wizStep4() {
        const w = S.wiz;
        const isExport = w.direction === 'wp_to_sheet';
        const fields = S.providerFields || [];
        const headers = S.sheetHeaders || [];
        const groups = {};
        fields.forEach(f => { (groups[f.group||'General'] = groups[f.group||'General'] || []).push(f); });

        const allChecked = fields.length > 0 && fields.every(f => w.field_mapping.find(m => m.wp_field === f.key) || f.default);

        let mappingRows = '';
        if (isExport) {
            // For export: show WP fields, let user pick which to include and column order
            const groupEntries = Object.entries(groups);
            mappingRows = groupEntries.map(([group, gFields]) => {
                return `<div class="ss-mapper-group">${esc(group)}</div>` +
                    gFields.map((f, idx) => {
                        const mapped = w.field_mapping.find(m => m.wp_field === f.key);
                        const checked = mapped || f.default;
                        return `<div class="ss-mapper-row">
                            <label class="ss-mapper-check"><input type="checkbox" class="map-cb" value="${f.key}" ${checked?'checked':''}> ${esc(f.label)}</label>
                            <div class="ss-mapper-arrow">&rarr;</div>
                            <div class="ss-mapper-col-label">Column ${String.fromCharCode(65+idx)}</div>
                        </div>`;
                    }).join('');
            }).join('');
        } else {
            // For import: map sheet columns to WP fields
            mappingRows = headers.length > 0
                ? headers.map((h, idx) => {
                    const existing = w.field_mapping[idx];
                    const selectedKey = existing?.wp_field || '';
                    return `<div class="ss-mapper-row">
                        <div class="ss-mapper-col-label"><strong>Col ${String.fromCharCode(65+idx)}:</strong> ${esc(h)}</div>
                        <div class="ss-mapper-arrow">&rarr;</div>
                        <select class="ss-select ss-mapper-select" data-col="${idx}">
                            <option value="">(skip)</option>
                            ${fields.map(f => `<option value="${f.key}" ${selectedKey===f.key?'selected':''}>${esc(f.label)}</option>`).join('')}
                        </select>
                    </div>`;
                }).join('')
                : '<p class="ss-muted">No headers detected. Go back and select a spreadsheet with data.</p>';
        }

        return `<h2 class="ss-mb-8">Column Mapping</h2>
        <p class="ss-mb-16">${isExport ? 'Select which WordPress fields to export as columns.' : 'Map each sheet column to a WordPress field.'}</p>
        ${!isExport && headers.length > 0 ? `<div class="ss-flex-between ss-mb-8"><span></span><button class="ss-btn ss-btn-outline ss-btn-sm" id="wiz-automap">Auto-Map</button></div>` : ''}
        <div class="ss-mapper">
            <div class="ss-mapper-header">
                <div>${isExport
                    ? `<label style="display:flex;align-items:center;gap:6px;cursor:pointer"><input type="checkbox" id="wiz-select-all-fields" ${allChecked?'checked':''}> WordPress Field</label>`
                    : 'Sheet Column'}</div>
                <div></div>
                <div>${isExport?'Sheet Column':'WordPress Field'}</div>
            </div>
            ${mappingRows}
        </div>

        <div class="ss-card ss-mt-16" style="background:#f8fafc">
            <h3 class="ss-mb-8">Unique Key (for update vs create)</h3>
            <p class="ss-text-sm ss-muted ss-mb-8">Select which field identifies unique records. Matching rows will be updated instead of duplicated.</p>
            <select class="ss-select" id="wiz-unique-key" style="max-width:300px">
                <option value="">None (always create new)</option>
                ${fields.filter(f=>['ID','post_name','product_id','product_sku','order_id','customer_id','email','user_email','entry_id'].includes(f.key))
                    .map(f=>`<option value="${f.key}" ${w.unique_key===f.key?'selected':''}>${esc(f.label)}</option>`).join('')}
            </select>
        </div>

        <div class="ss-field ss-mt-16">
            <label class="ss-label">Sync Behavior</label>
            <select class="ss-select" id="wiz-behavior" style="max-width:300px">
                <option value="create_update" ${w.sync_behavior==='create_update'?'selected':''}>Create &amp; Update</option>
                <option value="create_only" ${w.sync_behavior==='create_only'?'selected':''}>Create Only (skip existing)</option>
                <option value="update_only" ${w.sync_behavior==='update_only'?'selected':''}>Update Only (skip new)</option>
            </select>
        </div>

        <div class="ss-btn-group ss-mt-16" style="justify-content:space-between">
            <button class="ss-btn ss-btn-outline" id="wiz-prev4">&larr; Back</button>
            <button class="ss-btn ss-btn-primary" id="wiz-next4">Next &rarr;</button>
        </div>`;
    }

    // Step 5: Review (Lite — no schedule/realtime options)
    function wizStep5() {
        const w = S.wiz;
        const isExport = w.direction === 'wp_to_sheet';
        const prov = S.providers.find(p=>p.id===w.provider_id);
        const mappedCount = isExport
            ? w.field_mapping.length
            : w.field_mapping.filter(m=>m.wp_field).length;

        return `<h2 class="ss-mb-16">Review & Save</h2>

        ${isExport ? `<label class="ss-checkbox-label ss-mb-16">
            <input type="checkbox" id="wiz-clear-sheet" ${w.clear_before_sync?'checked':''}>
            Clear sheet before each sync
            <span class="ss-muted ss-text-sm" style="margin-left:4px">(removes existing rows before writing new data)</span>
        </label>` : ''}

        <div class="ss-card" style="background:#f0fdf4;border-color:#bbf7d0">
            <h3 class="ss-mb-8">Review</h3>
            <table class="ss-review-table">
                <tr><td>Name</td><td><strong>${esc(w.name||'Untitled')}</strong></td></tr>
                <tr><td>Direction</td><td>${isExport?'WordPress &rarr; Sheet':'Sheet &rarr; WordPress'}</td></tr>
                <tr><td>Data Type</td><td>${prov ? esc(prov.label) : esc(w.provider_id)}</td></tr>
                <tr><td>Spreadsheet</td><td>${w.spreadsheet_name ? esc(w.spreadsheet_name) : (w.spreadsheet_id ? esc(w.spreadsheet_id.substring(0,20))+'...' : 'New spreadsheet')}</td></tr>
                <tr><td>Tab</td><td>${esc(w.sheet_tab_name)}</td></tr>
                <tr><td>Mapped Fields</td><td>${mappedCount} field${mappedCount!==1?'s':''}</td></tr>
                <tr><td>Unique Key</td><td>${w.unique_key || 'None'}</td></tr>
                <tr><td>Behavior</td><td>${w.sync_behavior.replace(/_/g,' ')}</td></tr>
                <tr><td>Schedule</td><td>Manual only</td></tr>
            </table>
        </div>


        <div class="ss-btn-group ss-mt-16" style="justify-content:space-between">
            <button class="ss-btn ss-btn-outline" id="wiz-prev5">&larr; Back</button>
            <div class="ss-btn-group">
                <button class="ss-btn ss-btn-outline" id="wiz-save-draft">Save as Draft</button>
                <button class="ss-btn ss-btn-primary ss-btn-lg" id="wiz-save-run">Save &amp; Run Now</button>
            </div>
        </div>`;
    }

    /* ═══════ Logs ═══════ */
    function pgLogs() {
        const jobOpts = S.jobs.map(j => `<option value="${j.id}" ${S.logFilters?.job_id==j.id?'selected':''}>${esc(j.name)}</option>`).join('');
        const perPage = 20;
        const total = S.logs.length;
        const maxPage = Math.ceil(total / perPage) || 1;
        if (S.logsPage > maxPage) S.logsPage = maxPage;
        const slice = S.logs.slice((S.logsPage - 1) * perPage, S.logsPage * perPage);

        return `<div class="ss-flex-between ss-mb-16"><h2>Sync Logs</h2>
            <button class="ss-btn ss-btn-danger" id="clear-logs">Clear All</button></div>
        <div class="ss-card ss-mb-16" style="padding:14px 20px">
            <div class="ss-flex ss-gap-8" style="flex-wrap:wrap;align-items:center">
                <select class="ss-select" id="log-filter-job" style="width:auto;min-width:140px">
                    <option value="">All Jobs</option>${jobOpts}</select>
                <select class="ss-select" id="log-filter-status" style="width:auto;min-width:120px">
                    <option value="">All Statuses</option>
                    <option value="success" ${S.logFilters?.status==='success'?'selected':''}>Success</option>
                    <option value="error" ${S.logFilters?.status==='error'?'selected':''}>Error</option></select>
                <select class="ss-select" id="log-filter-type" style="width:auto;min-width:120px">
                    <option value="">All Types</option>
                    <option value="export" ${S.logFilters?.type==='export'?'selected':''}>Export</option>
                    <option value="import" ${S.logFilters?.type==='import'?'selected':''}>Import</option></select>
                <button class="ss-btn ss-btn-outline ss-btn-sm" id="log-filter-apply">Filter</button>
                <button class="ss-btn ss-btn-outline ss-btn-sm" id="log-filter-reset">Reset</button>
            </div>
        </div>
        ${logsTable(slice)}
        ${paginator(total, S.logsPage, perPage, 'logs')}`;
    }

    function logsTable(logs) {
        if (!logs?.length) return '<div class="ss-card"><p class="ss-muted" style="text-align:center;padding:24px">No logs yet.</p></div>';
        return `<div class="ss-card" style="padding:0;overflow:visible"><table class="ss-table">
            <thead><tr><th>Type</th><th>Job</th><th>Provider</th><th>Rows</th><th>Status</th><th>Duration</th><th>Date</th></tr></thead>
            <tbody>${logs.map(l => {
                const job = S.jobs.find(j => j.id == l.job_id);
                return `<tr>
                <td>${esc(l.type)}</td>
                <td>${job ? esc(job.name) : (l.job_id > 0 ? '#' + l.job_id : '<span class="ss-muted">-</span>')}</td>
                <td>${esc(l.provider_id)}</td><td>${l.rows_processed}</td>
                <td><span class="ss-badge ${l.status==='success'?'ss-badge-green':'ss-badge-red'}">${esc(l.status)}</span></td>
                <td>${l.duration}s</td><td>${esc(l.created_at)}</td>
            </tr>`;}).join('')}</tbody></table></div>`;
    }

    /* ═══════ Settings ═══════ */
    function pgSettings() {
        const a = S.auth, has = a?.has_credentials, con = a?.is_connected;
        const savedId = a?.client_id || '';

        return `<h2 class="ss-mb-16">Google Sheets Connection</h2>

        ${!con ? `<div class="ss-card ss-max-w-700 ss-mb-16">
            <h3>Setup Guide</h3>
            <ol style="margin:0;padding-left:20px;line-height:1.8">
                <li>Go to <a href="https://console.cloud.google.com/" target="_blank">Google Cloud Console</a> and create a new project (or select an existing one).</li>
                <li>Go to <strong>APIs &amp; Services</strong> &rarr; <strong>Library</strong>, search for and enable both:
                    <ul style="margin:4px 0 4px 16px">
                        <li><strong>Google Sheets API</strong> &mdash; for reading and writing spreadsheet data</li>
                        <li><strong>Google Drive API</strong> &mdash; for listing your spreadsheets</li>
                    </ul>
                </li>
                <li>Go to <strong>APIs &amp; Services</strong> &rarr; <strong>OAuth consent screen</strong>, select <strong>External</strong> user type, and fill in the required fields (App name, email).</li>
                <li>Go to <strong>APIs &amp; Services</strong> &rarr; <strong>Credentials</strong>, click <strong>Create Credentials</strong> &rarr; <strong>OAuth client ID</strong>.</li>
                <li>Set <strong>Application type</strong> to <strong>Web application</strong>.</li>
                <li>Under <strong>Authorized redirect URIs</strong>, add the Redirect URI shown below.</li>
                <li>Copy the <strong>Client ID</strong> and <strong>Client Secret</strong> into the fields below and click Save.</li>
                <li>Click <strong>Connect Google Account</strong> to authorize.</li>
            </ol>
        </div>` : ''}

        <div class="ss-card ss-max-w-700">
            <h3>API Credentials ${has ? '<span class="ss-badge ss-badge-green" style="margin-left:8px;font-size:11px">Saved</span>' : ''}</h3>
            <div class="ss-banner ss-banner-info ss-mb-16"><span class="ss-banner-icon">&#9432;</span>
                <div class="ss-banner-content"><strong>Redirect URI</strong><p>Add this as an Authorized redirect URI:</p>
                <code class="ss-code">${a?.redirect_uri||'Loading...'}</code></div></div>
            <div class="ss-field"><label class="ss-label">Client ID</label>
                <input class="ss-input" id="g-client-id" value="${esc(savedId)}" placeholder="xxxx.apps.googleusercontent.com"></div>
            <div class="ss-field"><label class="ss-label">Client Secret</label>
                <input class="ss-input" id="g-client-secret" type="password" value="" placeholder="${has ? '********** (saved, enter new value to change)' : 'GOCSPX-xxxxx'}"></div>
            <button class="ss-btn ss-btn-primary" id="save-creds">${has ? 'Update Credentials' : 'Save Credentials'}</button>
        </div>

        <div class="ss-card ss-max-w-700 ss-mt-16" ${!has ? 'style="opacity:0.5;pointer-events:none"' : ''}>
            <h3>Authorization</h3>
            ${!has ? '<p style="color:#888">Save your API credentials first to enable authorization.</p>' :
            con ? `<div class="ss-banner ss-banner-success"><span class="ss-banner-icon">&#10003;</span>
                <div class="ss-banner-content"><strong>Connected</strong>
                ${S.accountEmail ? `<p>Signed in as <strong>${esc(S.accountEmail)}</strong></p>` : '<p>Google Sheets authorized.</p>'}
                </div></div>
                <button class="ss-btn ss-btn-danger" id="disconnect-google">Disconnect</button>`
                : `<p>Click below to authorize Pushrow for Google Sheets with your Google account.</p>
                <button class="ss-btn ss-btn-primary ss-btn-lg" id="connect-google">Connect Google Account</button>`}
        </div>

        <div class="ss-card ss-max-w-700 ss-mt-16">
            <h3>Debug Info</h3>
            <button class="ss-btn ss-btn-outline" id="copy-debug">Copy Debug Report</button>
            <div id="debug-output" class="ss-mt-8"></div>
        </div>`;
    }

    /* ═══════ Event Binding ═══════ */
    function bindAll() {
        // Nav
        document.querySelectorAll('[data-nav]').forEach(b =>
            b.addEventListener('click', () => nav(b.dataset.nav)));

        // Actions dropdown toggle
        document.querySelectorAll('[data-toggle-actions]').forEach(b =>
            b.addEventListener('click', (e) => {
                e.stopPropagation();
                const menu = document.getElementById('actions-' + b.dataset.toggleActions);
                document.querySelectorAll('.ss-actions-menu.open').forEach(m => { if(m!==menu) m.classList.remove('open'); });
                menu?.classList.toggle('open');
            }));
        document.addEventListener('click', () =>
            document.querySelectorAll('.ss-actions-menu.open').forEach(m => m.classList.remove('open')));

        // Job actions
        document.querySelectorAll('[data-job-run]').forEach(b => b.addEventListener('click', () => jobAction('run', b.dataset.jobRun)));
        document.querySelectorAll('[data-job-test]').forEach(b => b.addEventListener('click', () => jobAction('test-run', b.dataset.jobTest)));
        document.querySelectorAll('[data-job-edit]').forEach(b => b.addEventListener('click', () => editJob(b.dataset.jobEdit)));
        document.querySelectorAll('[data-job-dup]').forEach(b => b.addEventListener('click', () => jobAction('duplicate', b.dataset.jobDup)));
        document.querySelectorAll('[data-job-pause]').forEach(b => b.addEventListener('click', () => jobAction('pause', b.dataset.jobPause)));
        document.querySelectorAll('[data-job-resume]').forEach(b => b.addEventListener('click', () => jobAction('resume', b.dataset.jobResume)));
        document.querySelectorAll('[data-job-del]').forEach(b => b.addEventListener('click', () => deleteJob(b.dataset.jobDel)));

        // Direction cards
        document.querySelectorAll('[data-dir]').forEach(c =>
            c.addEventListener('click', () => {
                S.wiz.direction = c.dataset.dir;
                document.querySelectorAll('.ss-dir-card').forEach(x => x.classList.remove('selected'));
                c.classList.add('selected');
            }));

        // Provider cards — load filters when a provider is selected
        document.querySelectorAll('[data-provider]').forEach(c =>
            c.addEventListener('click', async () => {
                const pid = c.dataset.provider;
                if (S.wiz.provider_id !== pid) {
                    S.wiz.provider_id = pid;
                    S.wiz.filters = {};
                    // Load available filters for this provider
                    S.providerFilters = await api(`providers/${pid}/filters`) || [];
                    if (!Array.isArray(S.providerFilters)) S.providerFilters = [];
                }
                document.querySelectorAll('.ss-provider-card').forEach(x => x.classList.remove('selected'));
                c.classList.add('selected');
                render();
            }));

        // Wizard navigation
        bind('wiz-next1', async () => {
            S.wiz.name = val('wiz-name');
            if (!S.wiz.name) return toast('Enter a job name.', 'error');
            if (!S.wiz.direction) return toast('Select a direction.', 'error');
            S.wiz.step = 2; render();
        });
        bind('wiz-next2', async () => {
            if (!S.wiz.provider_id) return toast('Select a data type.', 'error');

            // Collect filter values from UI
            document.querySelectorAll('.ss-filter-input').forEach(el => {
                const key = el.dataset.filterKey;
                const fval = el.value;
                if (key && fval) {
                    S.wiz.filters[key] = fval;
                } else if (key) {
                    delete S.wiz.filters[key];
                }
            });

            wizLoading('wiz-next2', true);
            S.wiz.step = 3;
            // Load spreadsheets
            S.spreadsheets = await api('spreadsheets') || [];
            if (!Array.isArray(S.spreadsheets)) S.spreadsheets = [];
            // If editing an existing job, pre-load its tabs so the saved tab stays selected
            if (S.wiz.spreadsheet_id && !S.tabs.length) {
                S.tabs = await api(`spreadsheets/${S.wiz.spreadsheet_id}/tabs`) || [];
                if (!Array.isArray(S.tabs)) S.tabs = [];
            }
            render();
        });
        bind('wiz-next3', async () => {
            const selectVal = val('wiz-sheet-select');
            const pasteId = val('wiz-sheet-id');
            const sheetId = (selectVal && selectVal !== '__new') ? selectVal : pasteId;

            if (S.wiz.direction === 'sheet_to_wp' && !sheetId) {
                return toast('Select or paste a spreadsheet ID for import.', 'error');
            }

            S.wiz.spreadsheet_id = sheetId;
            S.wiz.sheet_tab_name = val('wiz-tab-select') || 'Sheet1';

            // Set spreadsheet name from list
            const match = S.spreadsheets.find(s => s.id === sheetId);
            if (match) S.wiz.spreadsheet_name = match.name;

            wizLoading('wiz-next3', true);
            // Load provider fields
            const fieldsParams = new URLSearchParams();
            if (S.wiz.filters?.form_id) fieldsParams.set('form_id', S.wiz.filters.form_id);
            const fieldsQs = fieldsParams.toString();
            S.providerFields = await api(`providers/${S.wiz.provider_id}/fields${fieldsQs ? '?' + fieldsQs : ''}`) || [];
            if (!Array.isArray(S.providerFields)) S.providerFields = [];

            // For import: load sheet headers
            if (S.wiz.direction === 'sheet_to_wp' && sheetId) {
                const hdr = await api(`sheets/${sheetId}/headers/${encodeURIComponent(S.wiz.sheet_tab_name)}`);
                S.sheetHeaders = hdr?.headers || [];
            }

            // Auto-build field mapping if empty
            if (S.wiz.field_mapping.length === 0) {
                if (S.wiz.direction === 'wp_to_sheet') {
                    S.wiz.field_mapping = S.providerFields.filter(f=>f.default).map(f => ({wp_field: f.key, sheet_column: ''}));
                }
            }

            S.wiz.step = 4; render();
        });
        bind('wiz-next4', async () => {
            // Collect mapping from UI
            collectMapping();
            S.wiz.unique_key = val('wiz-unique-key') || '';
            S.wiz.sync_behavior = val('wiz-behavior') || 'create_update';
            S.wiz.step = 5; render();
        });

        bind('wiz-prev2', () => { S.wiz.step = 1; render(); });
        bind('wiz-prev3', () => { S.wiz.step = 2; render(); });
        bind('wiz-prev4', () => { S.wiz.step = 3; render(); });
        bind('wiz-prev5', () => { S.wiz.step = 4; render(); });

        bind('wiz-refresh-sheets', async () => {
            delete_transient();
            S.spreadsheets = await api('spreadsheets') || [];
            if (!Array.isArray(S.spreadsheets)) S.spreadsheets = [];
            render();
        });

        // Sheet select -> load tabs or show create-new UI
        const sheetSelect = document.getElementById('wiz-sheet-select');
        const newSheetWrap = document.getElementById('wiz-new-sheet-wrap');
        if (sheetSelect) {
            sheetSelect.addEventListener('change', async () => {
                const sid = sheetSelect.value;
                // Toggle "Create New" name input
                if (newSheetWrap) newSheetWrap.style.display = sid === '__new' ? '' : 'none';

                if (sid && sid !== '__new') {
                    S.wiz.spreadsheet_id = sid;
                    const opt = sheetSelect.options[sheetSelect.selectedIndex];
                    S.wiz.spreadsheet_name = opt ? opt.textContent : sid;
                    document.getElementById('wiz-sheet-id').value = sid;

                    // Load tabs for this spreadsheet
                    S.tabs = await api(`spreadsheets/${sid}/tabs`) || [];
                    if (!Array.isArray(S.tabs)) S.tabs = [];
                    const tabSelect = document.getElementById('wiz-tab-select');
                    if (tabSelect) {
                        tabSelect.innerHTML = S.tabs.map(t => `<option value="${t.title}">${esc(t.title)}</option>`).join('');
                    }
                }
            });
        }

        // Paste spreadsheet URL/ID -> extract ID and load tabs
        const sheetIdInput = document.getElementById('wiz-sheet-id');
        if (sheetIdInput) {
            sheetIdInput.addEventListener('change', async () => {
                let raw = sheetIdInput.value.trim();
                // Extract ID from full Google Sheets URL
                const urlMatch = raw.match(/\/spreadsheets\/d\/([a-zA-Z0-9_-]+)/);
                const sid = urlMatch ? urlMatch[1] : raw;
                if (!sid) return;
                sheetIdInput.value = sid;
                S.wiz.spreadsheet_id = sid;
                S.wiz.spreadsheet_name = sid;

                // Load tabs
                S.tabs = await api(`spreadsheets/${sid}/tabs`) || [];
                if (!Array.isArray(S.tabs)) S.tabs = [];
                const tabSelect = document.getElementById('wiz-tab-select');
                if (tabSelect) {
                    tabSelect.innerHTML = S.tabs.map(t => `<option value="${t.title}">${esc(t.title)}</option>`).join('');
                }
                const statusEl = document.getElementById('wiz-sheet-status');
                if (statusEl) statusEl.innerHTML = '<span style="color:#00a32a">Spreadsheet connected. ' + S.tabs.length + ' tab(s) loaded.</span>';
            });
        }

        // Create new spreadsheet
        bind('wiz-create-sheet', async () => {
            const nameInput = document.getElementById('wiz-new-sheet-name');
            const name = nameInput ? nameInput.value.trim() : '';
            if (!name) return toast('Enter a spreadsheet name.', 'error');

            const btn = document.getElementById('wiz-create-sheet');
            if (btn) { btn.disabled = true; btn.textContent = 'Creating...'; }

            try {
                const r = await api('spreadsheets/create', { method: 'POST', body: { title: name } });
                if (r && r.id) {
                    toast('Spreadsheet "' + name + '" created!');
                    S.wiz.spreadsheet_id = r.id;
                    S.wiz.spreadsheet_name = name;
                    S.spreadsheets.unshift({ id: r.id, name: name });
                    S.tabs = [{ title: 'Sheet1' }];
                    S.wiz.sheet_tab_name = 'Sheet1';
                    render();
                } else {
                    toast(r?.message || 'Failed to create spreadsheet.', 'error');
                }
            } catch (e) {
                toast('Failed to create spreadsheet.', 'error');
            }
            if (btn) { btn.disabled = false; btn.textContent = 'Create'; }
        });

        // Create new tab
        bind('wiz-create-tab', async () => {
            const tabName = val('wiz-new-tab-name');
            if (!tabName) return toast('Enter a tab name.', 'error');

            const selectVal = val('wiz-sheet-select');
            const pasteId = val('wiz-sheet-id');
            const sheetId = (selectVal && selectVal !== '__new') ? selectVal : pasteId;

            if (!sheetId) return toast('Select or paste a spreadsheet first.', 'error');

            const btn = document.getElementById('wiz-create-tab');
            if (btn) { btn.disabled = true; btn.textContent = 'Creating...'; }

            try {
                const r = await api(`spreadsheets/${sheetId}/tabs`, { method: 'POST', body: { title: tabName } });
                if (r.success) {
                    toast('Tab "' + tabName + '" created.');
                    // Reload tabs and select the new one
                    S.tabs = await api(`spreadsheets/${sheetId}/tabs`) || [];
                    if (!Array.isArray(S.tabs)) S.tabs = [];
                    const tabSelect = document.getElementById('wiz-tab-select');
                    if (tabSelect) {
                        tabSelect.innerHTML = S.tabs.map(t => `<option value="${t.title}" ${t.title===tabName?'selected':''}>${esc(t.title)}</option>`).join('');
                    }
                    document.getElementById('wiz-new-tab-name').value = '';
                } else {
                    toast(r.message || 'Failed to create tab.', 'error');
                }
            } catch (e) {
                toast('Failed to create tab.', 'error');
            }
            if (btn) { btn.disabled = false; btn.textContent = '+ Create Tab'; }
        });

        bind('wiz-automap', async () => {
            const r = await api('field-mapper/auto-map', { method: 'POST', body: {
                provider_id: S.wiz.provider_id, headers: S.sheetHeaders
            }});
            if (r?.mapping) {
                const selects = document.querySelectorAll('.ss-mapper-select');
                Object.entries(r.mapping).forEach(([idx, key]) => {
                    if (selects[idx]) selects[idx].value = key || '';
                });
                toast('Auto-mapping applied.');
            }
        });

        // Select All Fields checkbox (export column mapping)
        const selectAllCb = document.getElementById('wiz-select-all-fields');
        if (selectAllCb) {
            selectAllCb.addEventListener('change', function () {
                document.querySelectorAll('.map-cb').forEach(cb => { cb.checked = this.checked; });
            });
            document.querySelectorAll('.map-cb').forEach(cb => {
                cb.addEventListener('change', () => {
                    const all = document.querySelectorAll('.map-cb');
                    const checkedCount = document.querySelectorAll('.map-cb:checked').length;
                    selectAllCb.indeterminate = checkedCount > 0 && checkedCount < all.length;
                    selectAllCb.checked = checkedCount === all.length;
                });
            });
        }

        // Realtime toggle — enable/disable triggers section
        const rtToggle = document.getElementById('wiz-realtime-toggle');
        if (rtToggle) {
            rtToggle.addEventListener('change', function () {
                const wrap = document.getElementById('wiz-triggers-wrap');
                if (wrap) {
                    wrap.style.opacity = this.checked ? '1' : '0.5';
                    wrap.style.pointerEvents = this.checked ? '' : 'none';
                }
                S.wiz.realtime_enabled = this.checked;
            });
        }

        // Automation page — toggle triggers visibility
        document.querySelectorAll('.auto-rt-toggle').forEach(cb => {
            cb.addEventListener('change', function () {
                const jid = this.dataset.autoToggle;
                const wrap = document.querySelector(`[data-auto-triggers="${jid}"]`);
                if (wrap) {
                    wrap.style.opacity = this.checked ? '1' : '0.5';
                    wrap.style.pointerEvents = this.checked ? '' : 'none';
                }
            });
        });

        // Automation page — save per-job
        document.querySelectorAll('.auto-save-btn').forEach(btn => {
            btn.addEventListener('click', async function () {
                const jid = this.dataset.autoSave;
                const card = document.querySelector(`[data-auto-card="${jid}"]`);
                if (!card) return;

                const toggle = card.querySelector('.auto-rt-toggle');
                const enabled = toggle ? toggle.checked : false;
                const triggers = [];
                card.querySelectorAll('.auto-trigger-cb:checked').forEach(cb => triggers.push(cb.value));

                if (enabled && !triggers.length) {
                    return toast('Select at least one trigger when enabling real-time sync.', 'error');
                }

                this.disabled = true;
                this.innerHTML = '<span class="ss-spinner"></span>';

                const r = await api(`jobs/${jid}`, {
                    method: 'PUT',
                    body: { realtime_enabled: enabled, realtime_triggers: triggers }
                });

                if (r?.success !== false) {
                    // Update local job state
                    const job = S.jobs.find(j => String(j.id) === String(jid));
                    if (job) {
                        job.realtime_enabled = enabled;
                        job.realtime_triggers = triggers;
                    }
                    toast('Automation settings saved.');
                } else {
                    toast(r?.message || 'Failed to save.', 'error');
                }

                this.disabled = false;
                this.textContent = 'Save';
            });
        });

        // Save job
        bind('wiz-save-draft', () => saveJob('draft'));
        bind('wiz-save-run', () => saveJob('active', true));

        // Onboarding wizard
        bind('wiz-next', () => { S.wiz.step = 2; render(); });
        bind('wiz-back', () => { S.wiz.step = 1; render(); });
        bind('wiz-back3', () => { S.wiz.step = 2; render(); });
        bind('wiz-save-creds', async () => {
            const r = await api('auth/credentials', { method: 'POST', body: {
                client_id: val('wiz-client-id'), client_secret: val('wiz-client-secret')
            }});
            if (r.success) { S.auth = await api('auth/status'); S.wiz.step = 3; render(); }
            else toast(r.message || 'Failed.', 'error');
        });
        bind('wiz-connect', connectGoogle);

        // Settings
        bind('save-creds', saveCreds);
        bind('connect-google', connectGoogle);
        bind('disconnect-google', disconnectGoogle);
        bind('copy-debug', copyDebug);

        // Logs
        bind('clear-logs', async () => {
            if (!confirm('Clear all logs?')) return;
            await api('logs/clear', { method: 'POST' }); S.logs = []; render();
        });
        bind('log-filter-apply', async () => {
            S.logsPage = 1;
            S.logFilters = {
                job_id: val('log-filter-job'),
                status: val('log-filter-status'),
                type: val('log-filter-type'),
            };
            const params = new URLSearchParams();
            if (S.logFilters.job_id) params.set('job_id', S.logFilters.job_id);
            if (S.logFilters.status) params.set('status', S.logFilters.status);
            if (S.logFilters.type) params.set('type', S.logFilters.type);
            params.set('limit', '100');
            S.logs = await api('logs?' + params.toString());
            render();
        });
        bind('log-filter-reset', async () => {
            S.logFilters = { job_id: '', status: '', type: '' };
            S.logsPage = 1;
            S.logs = await api('logs?limit=100');
            render();
        });

        // Pagination
        document.querySelectorAll('[data-page-jobs]').forEach(b =>
            b.addEventListener('click', () => { S.jobsPage = parseInt(b.dataset.pageJobs); render(); }));
        document.querySelectorAll('[data-page-logs]').forEach(b =>
            b.addEventListener('click', () => { S.logsPage = parseInt(b.dataset.pageLogs); render(); }));
        document.querySelectorAll('[data-page-auto]').forEach(b =>
            b.addEventListener('click', () => { S.autoPage = parseInt(b.dataset.pageAuto); render(); }));
    }

    /* ═══════ Helpers ═══════ */
    function bind(id, fn) { document.getElementById(id)?.addEventListener('click', fn); }
    function val(id) { return document.getElementById(id)?.value?.trim() || ''; }
    function esc(s) { const d = document.createElement('div'); d.textContent = s; return d.innerHTML; }
    function delete_transient() { /* Spreadsheet cache is server-side, refresh will get fresh data */ }

    function wizLoading(id, loading) {
        const btn = document.getElementById(id);
        if (!btn) return;
        if (loading) {
            btn._origText = btn.innerHTML;
            btn.disabled = true;
            btn.innerHTML = '<span class="ss-spinner"></span> Loading...';
        } else {
            btn.disabled = false;
            btn.innerHTML = btn._origText || 'Next &rarr;';
        }
    }

    function collectMapping() {
        const w = S.wiz;
        if (w.direction === 'wp_to_sheet') {
            const checked = document.querySelectorAll('.map-cb:checked');
            w.field_mapping = Array.from(checked).map((cb, idx) => ({
                wp_field: cb.value, sheet_column: idx
            }));
        } else {
            const selects = document.querySelectorAll('.ss-mapper-select');
            w.field_mapping = Array.from(selects).map((sel, idx) => ({
                wp_field: sel.value, sheet_column: idx
            }));
        }
    }

    function resetWizard() {
        const jobNum = S.jobs.length + 1;
        S.wiz = { step: 1, name: 'Sync Job #' + jobNum, direction: 'wp_to_sheet', provider_id: '', spreadsheet_id: '', spreadsheet_name: '',
                   sheet_tab_name: 'Sheet1', sheet_tab_id: 0, field_mapping: [], unique_key: '',
                   sync_behavior: 'create_update', schedule_interval: 'none', chunk_size: 100,
                   realtime_enabled: false, realtime_triggers: [], filters: {}, clear_before_sync: false };
        S.spreadsheets = []; S.tabs = []; S.sheetHeaders = []; S.providerFields = []; S.providerFilters = [];
        S.providerTriggers = [];
    }

    /* ═══════ Job Actions ═══════ */
    async function jobAction(action, id) {
        if (action === 'pause' && !confirm('Pause this job? Scheduled syncs will stop.')) return;

        const isSync = action === 'run' || action === 'test-run';
        const btnAttr = action === 'test-run' ? 'test' : action;
        const btn = document.querySelector(`[data-job-${btnAttr}="${id}"]`);
        const row = btn?.closest('tr');

        if (btn) {
            btn.disabled = true;
            if (isSync) {
                btn.innerHTML = '<span class="ss-spinner"></span> Syncing...';
                row?.classList.add('ss-row-syncing');
                // Show syncing badge in the Last Run column.
                const lastRunCell = row?.querySelectorAll('td')[4];
                if (lastRunCell) {
                    lastRunCell.dataset.prevHtml = lastRunCell.innerHTML;
                    lastRunCell.innerHTML = '<span class="ss-badge ss-badge-syncing"><span class="ss-spinner"></span> Syncing...</span>';
                }
            } else {
                btn.textContent = 'Working...';
            }
        }

        const r = await api(`jobs/${id}/${action}`, { method: 'POST' });

        // Brief success/error state before re-render.
        if (isSync && btn) {
            if (r.success !== false) {
                btn.innerHTML = '&#10003; Done!';
                btn.classList.add('ss-btn-done');
            } else {
                btn.innerHTML = '&#10007; Failed';
                btn.classList.add('ss-btn-failed');
            }
            await new Promise(ok => setTimeout(ok, 1200));
        }

        S.jobs = await api('jobs') || [];
        S.logs = await api('logs') || [];

        if (r.success !== false) {
            toast(r.message || `Job ${action} successful.`);
        } else {
            toast(r.message || `Job ${action} failed.`, 'error');
        }
        render();
    }

    async function editJob(id) {
        const r = await api(`jobs/${id}`);
        if (!r || r.message) return toast('Could not load job.', 'error');

        S.wiz = {
            step: 1, name: r.name, direction: r.direction, provider_id: r.provider_id,
            spreadsheet_id: r.spreadsheet_id, spreadsheet_name: r.spreadsheet_name || '',
            sheet_tab_name: r.sheet_tab_name || 'Sheet1', sheet_tab_id: r.sheet_tab_id || 0,
            field_mapping: r.field_mapping || [], unique_key: r.unique_key || '',
            sync_behavior: r.sync_behavior || 'create_update',
            schedule_interval: r.schedule_interval || 'none',
            chunk_size: r.chunk_size || 100,
            realtime_enabled: !!r.realtime_enabled,
            realtime_triggers: r.realtime_triggers || [],
            filters: r.filters || {},
            clear_before_sync: !!r.clear_before_sync
        };
        S.editJobId = r.id;
        // Pre-load filters and triggers for the provider
        if (r.provider_id) {
            S.providerFilters = await api(`providers/${r.provider_id}/filters`) || [];
            if (!Array.isArray(S.providerFilters)) S.providerFilters = [];
            S.providerTriggers = await api(`providers/${r.provider_id}/triggers`) || [];
            if (!Array.isArray(S.providerTriggers)) S.providerTriggers = [];
        }
        // Pre-load spreadsheets list and tabs for the saved spreadsheet
        S.spreadsheets = await api('spreadsheets') || [];
        if (!Array.isArray(S.spreadsheets)) S.spreadsheets = [];
        if (r.spreadsheet_id) {
            S.tabs = await api(`spreadsheets/${r.spreadsheet_id}/tabs`) || [];
            if (!Array.isArray(S.tabs)) S.tabs = [];
        }
        nav('/jobs/edit');
    }

    async function deleteJob(id) {
        if (!confirm('Delete this job? This cannot be undone.')) return;
        await api(`jobs/${id}`, { method: 'DELETE' });
        S.jobs = await api('jobs') || [];
        toast('Job deleted.');
        render();
    }

    async function saveJob(status, runNow = false) {
        const w = S.wiz;
        const clearCb = document.getElementById('wiz-clear-sheet');
        if (clearCb) w.clear_before_sync = clearCb.checked;

        // Lite: force manual-only, no realtime
        w.schedule_interval = 'none';
        w.realtime_enabled = false;
        w.realtime_triggers = [];
        w.chunk_size = 100;

        const body = {
            name: w.name, direction: w.direction, provider_id: w.provider_id,
            spreadsheet_id: w.spreadsheet_id, spreadsheet_name: w.spreadsheet_name,
            sheet_tab_name: w.sheet_tab_name, sheet_tab_id: w.sheet_tab_id,
            field_mapping: w.field_mapping, unique_key: w.unique_key,
            sync_behavior: w.sync_behavior, schedule_interval: 'none',
            chunk_size: w.chunk_size, status: status,
            realtime_enabled: false, realtime_triggers: [],
            filters: w.filters || {}, clear_before_sync: !!w.clear_before_sync
        };

        // Disable buttons and show loading state
        const saveBtn = document.getElementById('wiz-save-run');
        const draftBtn = document.getElementById('wiz-save-draft');
        const origText = runNow ? (saveBtn?.textContent || '') : (draftBtn?.textContent || '');
        const activeBtn = runNow ? saveBtn : draftBtn;
        if (activeBtn) { activeBtn.disabled = true; activeBtn.innerHTML = '<span class="ss-spinner"></span> ' + (runNow ? 'Saving & Running...' : 'Saving...'); }
        if (saveBtn && !runNow) saveBtn.disabled = true;
        if (draftBtn && runNow) draftBtn.disabled = true;

        let r;
        if (S.editJobId) {
            r = await api(`jobs/${S.editJobId}`, { method: 'PUT', body });
        } else {
            r = await api('jobs', { method: 'POST', body });
        }

        if (r.success) {
            const savedId = r.job?.id || S.editJobId;
            if (runNow && savedId) {
                if (activeBtn) activeBtn.innerHTML = '<span class="ss-spinner"></span> Running sync...';
                await api(`jobs/${savedId}/run`, { method: 'POST' });
                if (activeBtn) activeBtn.innerHTML = '&#10003; Sync Complete!';
                toast('Job saved and sync completed successfully!', 'success');
                await new Promise(ok => setTimeout(ok, 1500));
            } else {
                toast('Job saved successfully.');
            }
            S.editJobId = null;
            resetWizard();
            S.jobs = await api('jobs') || [];
            S.logs = await api('logs') || [];
            nav('/jobs');
        } else {
            const msg = r.errors ? r.errors.join(', ') : (r.message || 'Save failed.');
            toast(msg, 'error');
            // Re-enable buttons on failure
            if (activeBtn) { activeBtn.disabled = false; activeBtn.innerHTML = origText; }
            if (saveBtn) saveBtn.disabled = false;
            if (draftBtn) draftBtn.disabled = false;
        }
    }

    /* ═══════ Settings Actions ═══════ */
    async function saveCreds() {
        const clientId = val('g-client-id');
        const clientSecret = val('g-client-secret');
        if (!clientId) return toast('Client ID is required.', 'error');
        // If credentials already saved and secret is empty, user just wants to update the ID
        if (!clientSecret && !S.auth?.has_credentials) return toast('Client Secret is required.', 'error');
        const body = { client_id: clientId };
        if (clientSecret) body.client_secret = clientSecret;
        const r = await api('auth/credentials', { method: 'POST', body });
        if (r.success) { S.auth = await api('auth/status'); toast('Credentials saved.'); render(); }
        else toast(r.message || 'Failed.', 'error');
    }

    async function connectGoogle() {
        if (!S.auth?.has_credentials) return toast('Save your API credentials first.', 'error');
        toast('Redirecting to Google...', 'info');
        const r = await api('auth/url');
        if (r?.url) location.href = r.url;
        else toast(r?.message || r?.data?.message || 'Failed to get authorization URL. Check your credentials.', 'error');
    }

    async function disconnectGoogle() {
        if (!confirm('Disconnect from Google?')) return;
        try {
            const r = await api('auth/disconnect', { method: 'POST' });
            if (r && !r.success && r.message) toast(r.message, 'error');
        } catch (e) { /* proceed anyway */ }
        S.auth = await api('auth/status'); S.accountEmail = null;
        toast('Disconnected.'); render();
    }

    async function copyDebug() {
        const r = await api('debug-report');
        const text = Object.entries(r).map(([k,v]) => `${k}: ${v}`).join('\n');
        try {
            await navigator.clipboard.writeText(text);
            toast('Debug report copied to clipboard.');
        } catch(e) {
            const el = document.getElementById('debug-output');
            if (el) el.innerHTML = `<pre class="ss-code" style="white-space:pre-wrap;font-size:12px">${esc(text)}</pre>`;
        }
    }

    /* ═══════ Init ═══════ */
    async function init() {
        if (authQuery?.auth === 'success') { S.wiz.step = 4; S.page = '/wizard'; }
        else if (authQuery?.auth === 'error') toast('Auth failed: ' + (authQuery.message || 'Unknown'), 'error');

        try {
            const [auth, providers, jobs, logs, intervals] = await Promise.all([
                api('auth/status'), api('providers'), api('jobs'),
                api('logs'), api('scheduler/intervals'),
            ]);
            S.auth = auth;
            S.providers = Array.isArray(providers) ? providers : [];
            S.jobs = Array.isArray(jobs) ? jobs : [];
            S.logs = Array.isArray(logs) ? logs : [];
            S.intervals = Array.isArray(intervals) ? intervals : [];

            // Load account email if connected
            if (auth?.is_connected) {
                api('auth/account').then(r => { S.accountEmail = r?.email; });
            }
        } catch (e) { console.error('Pushrow for Google Sheets init error:', e); }

        if (!S.auth?.has_credentials) S.page = '/wizard';
        else S.page = guardPage(S.page);

        S.loading = false;
        if (S.page === '/jobs/new') { S.editJobId = null; resetWizard(); }
        render();

        if (S.page === '/automation') loadAutomationTriggers();
    }

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
    else init();
})();
