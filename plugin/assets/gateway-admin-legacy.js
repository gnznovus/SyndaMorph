/* SyndaMorph client access administration; all credentials remain server-side except the once-issued client key. */
(() => {
    'use strict';
    const cfg = window.SyndaMorphGatewayAdmin;
    const root = document.getElementById('syndamorph-gateway-root');
    const status = document.getElementById('syndamorph-gateway-status');
    if (!cfg || !root || !status) return;
    let overview = { customers: [], credentials: [], packages: [], leases: [] };
    let customerId = '';
    let revealedKey = null;
    const element = (tag, value, attrs = {}) => {
        const e = document.createElement(tag);
        if (value !== undefined && value !== null) e.textContent = String(value);
        for (const [key, v] of Object.entries(attrs)) {
            if (key === 'className') e.className = v;
            else if (key === 'type') e.type = v;
            else e.setAttribute(key, v);
        }
        return e;
    };
    const attach = (parent, ...children) => { for (const child of children) parent.append(child); return parent; };
    const button = (label, handler, secondary = false) => {
        const b = element('button', label, { type: 'button', className: secondary ? 'sm-gateway-button sm-gateway-button-secondary' : 'sm-gateway-button sm-gateway-button-primary' });
        b.addEventListener('click', handler);
        return b;
    };
    const section = (title) => {
        const node = element('section', null, { className: 'sm-card sm-gateway-panel' });
        attach(node, element('h2', title, { className: 'sm-card-title' }));
        return node;
    };
    const field = (label, value = '', type = 'text') => {
        const wrapper = element('label', null, { className: 'sm-field sm-gateway-field' });
        attach(wrapper, element('span', label, { className: 'sm-field-label' }));
        const control = element('input', null, { type, className: 'sm-control' });
        control.value = value;
        wrapper.append(control);
        return { wrapper, control };
    };
    const select = (items, selected, label) => {
        const wrapper = element('label', null, { className: 'sm-gateway-field' });
        wrapper.append(element('span', label, { className: 'sm-field-label' }));
        const box = element('select', null, { className: 'sm-control' });
        for (const item of items) {
            const opt = element('option', item.label);
            opt.value = item.value;
            if (item.value === selected) opt.selected = true;
            box.append(opt);
        }
        wrapper.append(box);
        return { wrapper, control: box };
    };
    const notice = (message, error = false) => {
        status.replaceChildren(element('p', message, { className: 'sm-gateway-message ' + (error ? 'is-error' : 'is-success') }));
    };
    const errors = {
        invalid_version: 'Enter a version in major.minor.patch format.',
        version_exists: 'This version already exists. Choose a new version number.',
        missing_artifact: 'Choose a portable ZIP and check the WordPress upload limit.',
        artifact_too_large: 'The archive exceeds the upload limit.',
        invalid_portable_zip: 'This ZIP failed portable package validation. Export the selection again and check the ZIP.',
        artifact_integrity_mismatch: 'The received archive does not match its checksum or size. Retry the upload.',
        artifact_receipt_mismatch: 'The publication response could not be verified. Refresh the package before retrying.',
        upload_busy: 'A publication is already running. Try again shortly.',
        gateway_unreachable: 'The private Gateway could not be reached. Check its status before retrying.',
        gateway_storage_unavailable: 'The native Gateway database is unavailable. Check the registry and retry.',
        native_publication_pending: 'Native package publication is not enabled yet.',
        invalid_name: 'Enter a nonempty name (up to 120 bytes).',
        invalid_dates: 'Enter a valid lease expiry after its start.',
        lease_exists: 'This package already has a non-revoked lease.',
        revoked_lease: 'A revoked lease cannot be resumed. Assign a new lease.',
    };
    const activityLabels = {
        authenticated: 'Authenticated',
        packages_listed: 'Listed packages',
        versions_listed: 'Listed versions',
        download_authorized: 'Authorized a download',
        downloaded: 'Served a package download',
    };
    const activityStatuses = {
        never_connected: 'Never connected',
        recently_active: 'Recently active',
        inactive: 'Inactive',
    };
    const timestamp = value => value ? new Date(value).toLocaleString() : 'Never';
    async function call(operation, payload = {}, artifact = null) {
        const fields = {
            action: 'syndamorph_gateway_admin',
            nonce: cfg.nonce,
            operation,
            payload: JSON.stringify(payload),
        };
        const form = artifact ? new FormData() : new URLSearchParams(fields);
        if (artifact) {
            for (const [name, value] of Object.entries(fields)) form.append(name, value);
            form.append('artifact', artifact);
        }
        const response = await fetch(cfg.ajaxUrl, {
            method: 'POST', credentials: 'same-origin',
            body: form,
        });
        if (response.status === 413) throw new Error(errors.artifact_too_large);
        const result = await response.json().catch(() => null);
        if (!response.ok || !result?.success) {
            throw new Error(errors[result?.data?.error] || result?.data?.error || 'Gateway request failed');
        }
        return result.data;
    }
    async function refresh() {
        try {
            overview = await call('overview');
            if (!overview.customers.some(c => c.id === customerId)) customerId = overview.customers[0]?.id || '';
            render();
        } catch (error) { notice(error.message, true); }
    }
    async function perform(operation, payload, { message = 'Saved', reveal = false } = {}) {
        try {
            const result = await call(operation, payload);
            if (reveal) revealedKey = result.token;
            else revealedKey = null;
            notice(message);
            await refresh();
        } catch (error) { notice(error.message, true); }
    }
    const current = () => overview.customers.find(c => c.id === customerId);
    const row = (...cells) => attach(element('div', null, { className: 'sm-gateway-row' }), ...cells);
    function publicationForm(owner, pkg) {
        const form = element('form');
        const version = field('Version to publish');
        version.control.required = true;
        version.control.maxLength = 32;
        version.control.pattern = '(?:0|[1-9][0-9]*)\\.(?:0|[1-9][0-9]*)\\.(?:0|[1-9][0-9]*)';
        version.control.placeholder = '1.0.0';
        const archive = field('Portable ZIP', '', 'file');
        archive.control.required = true;
        archive.control.accept = '.zip,application/zip';
        const submit = element('button', 'Publish version', { type: 'submit', className: 'sm-gateway-button sm-gateway-button-primary' });
        form.append(row(version.wrapper, archive.wrapper, submit));
        form.addEventListener('submit', async event => {
            event.preventDefault();
            if (submit.disabled) return;
            const artifact = archive.control.files[0];
            if (!artifact) return notice(errors.missing_artifact, true);
            if (artifact.size > cfg.maxArtifactBytes) return notice(errors.artifact_too_large, true);
            submit.disabled = true;
            notice('Uploading and validating the archive…');
            try {
                const published = await call('publish_version', { customerId: owner.id, packageId: pkg.id,
                    version: version.control.value }, artifact);
                notice('Version ' + published.version + ' published.');
                await refresh();
            } catch (error) {
                notice(error.message, true);
            } finally {
                submit.disabled = false;
            }
        });
        return form;
    }
    function render() {
        root.replaceChildren();
        const stats = document.getElementById('syndamorph-gateway-stats');
        if (stats) {
            const counts = {
                customers: overview.customers.length,
                packages: overview.packages.length,
                leases: overview.leases.filter(l => l.effectiveStatus === 'active').length,
            };
            for (const [key, value] of Object.entries(counts)) {
                const target = stats.querySelector('[data-stat="' + key + '"]');
                if (target) target.textContent = String(value).padStart(2, '0');
            }
        }
        const picker = section('Clients');
        picker.append(button('Refresh Gateway activity', refresh, true));
        const create = field('New client name');
        const createRow = row(create.wrapper, button('Register client', async () => {
            const name = create.control.value.trim();
            if (!name) return notice('Client name is required', true);
            try {
                const result = await call('create_customer', { name });
                customerId = result.id;
                revealedKey = null;
                notice('Client registered');
                await refresh();
            } catch (error) { notice(error.message, true); }
        }));
        picker.append(createRow);
        if (overview.customers.length) {
            const choices = overview.customers.map(c => ({ value: c.id, label: c.name + ' · ' + c.status }));
            const selected = select(choices, customerId, 'Manage client');
            selected.control.addEventListener('change', () => { customerId = selected.control.value; revealedKey = null; render(); });
            picker.append(selected.wrapper);
        }
        root.append(picker);
        const owner = current();
        if (!owner) return;
        const clientPanel = section('Client access');
        attach(clientPanel,
            row(element('strong', owner.name), element('span', 'Status: ' + owner.status)),
            button(owner.status === 'active' ? 'Suspend client' : 'Resume client', () => {
                if (!window.confirm('Change access for ' + owner.name + '?')) return;
                perform('set_customer_status', { customerId, status: owner.status === 'active' ? 'suspended' : 'active' }, { message: 'Client status updated' });
            }, true)
        );
        clientPanel.append(row(element('strong', activityStatuses[owner.activityStatus] || 'Never connected'),
            element('span', 'Last seen: ' + timestamp(owner.lastSeenAt)),
            element('span', activityLabels[owner.lastActivity] || 'No recorded activity')));
        const keys = overview.credentials.filter(c => c.customerId === customerId);
        clientPanel.append(element('h3', 'API credentials'));
        for (const key of keys) {
            const info = element('span', key.prefix + '… · ' + key.status + ' · Last used: ' + timestamp(key.lastUsedAt));
            clientPanel.append(row(info, key.status === 'active'
                ? button('Revoke', () => {
                    if (window.confirm('Revoke this credential? Existing installations using it will lose Gateway access.')) {
                        perform('revoke_key', { customerId, keyId: key.id }, { message: 'Credential revoked' });
                    }
                }, true)
                : element('span', 'Revoked')));
        }
        if (owner.status === 'active') clientPanel.append(button('Issue new client API key', () => {
            if (window.confirm('Generate a new client credential? It will be displayed only once.')) {
                perform('issue_key', { customerId }, { message: 'Key issued. Copy it now.', reveal: true });
            }
        }));
        if (revealedKey) {
            const secret = section('New API key — shown once');
            attach(secret, element('p', 'Copy this credential now. It is not stored in the browser or retrievable from the Gateway.'),
                element('code', revealedKey),
                button('Copy key', () => navigator.clipboard?.writeText(revealedKey).then(() => notice('Key copied')).catch(() => notice('Copy unavailable', true)), true),
                button('Dismiss', () => { revealedKey = null; render(); }, true));
            clientPanel.append(secret);
        }
        root.append(clientPanel);
        const packagesPanel = section('Client packages');
        const addPackage = field('New package name');
        packagesPanel.append(row(addPackage.wrapper, button('Create package', () => {
            if (!addPackage.control.value.trim()) return notice('Package name is required', true);
            perform('create_package', { customerId, name: addPackage.control.value.trim() }, { message: 'Package created' });
        })));
        const packages = overview.packages.filter(p => p.customerId === customerId);
        for (const pkg of packages) {
            const card = section(pkg.name);
            card.append(element('p', pkg.versions.length + ' published version(s) · ' + pkg.id));
            for (const version of pkg.versions) card.append(element('p', 'v' + version.version + ' · ' + version.status +
                ' · ' + version.size.toLocaleString() + ' bytes · ' + timestamp(version.publishedAt)));
            if (cfg.native) card.append(element('p', 'Package publication pending native export integration.'));
            else card.append(publicationForm(owner, pkg));
            const lease = overview.leases.find(l => l.packageId === pkg.id && l.status !== 'revoked');
            if (!lease) {
                const expiry = field('Lease expiry (optional)', '', 'date');
                card.append(row(expiry.wrapper, button('Assign lease', () => {
                    const expiresAt = expiry.control.value ? new Date(expiry.control.value + 'T23:59:59Z').toISOString() : null;
                    perform('create_lease', { customerId, packageId: pkg.id, expiresAt }, { message: 'Package lease assigned' });
                })));
            } else {
                card.append(element('p', 'Lease: ' + lease.effectiveStatus + (lease.expiresAt ? ' · Expires ' + lease.expiresAt.slice(0, 10) : ' · No expiration')));
                const actions = element('div', null, { className: 'sm-gateway-actions' });
                if (lease.status === 'active' || lease.status === 'suspended') {
                    actions.append(button(lease.status === 'active' ? 'Suspend lease' : 'Resume lease', () => perform('update_lease', {
                        customerId, leaseId: lease.id, status: lease.status === 'active' ? 'suspended' : 'active', expiresAt: lease.expiresAt,
                    }, { message: 'Lease updated' }), true));
                    const changeDate = field('Renew / change expiry', lease.expiresAt?.slice(0, 10) || '', 'date');
                    actions.append(changeDate.wrapper);
                    actions.append(button('Save expiry', () => perform('update_lease', {
                        customerId, leaseId: lease.id, status: lease.status,
                        expiresAt: changeDate.control.value ? new Date(changeDate.control.value + 'T23:59:59Z').toISOString() : null,
                    }, { message: 'Lease expiration updated' }), true));
                    actions.append(button('Revoke lease', () => {
                        if (window.confirm('Permanently revoke this lease? Installed content will remain available.')) {
                            perform('update_lease', { customerId, leaseId: lease.id, status: 'revoked', expiresAt: lease.expiresAt }, { message: 'Lease revoked' });
                        }
                    }, true));
                }
                card.append(actions);
            }
            packagesPanel.append(card);
        }
        if (!packages.length) packagesPanel.append(element('p', 'No packages yet.'));
        root.append(packagesPanel);
    }
    if (cfg.configured) refresh();
})();
