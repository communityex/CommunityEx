// Generate a local CLI profile. These controls never participate in a request.
(() => {
    'use strict';
    const panel = document.getElementById('media-profile');
    if (!panel) return;
    const field = id => panel.querySelector('#media-' + id);
    const library = field('library'), name = field('name'), protocol = field('protocol');
    const host = field('host'), port = field('port'), user = field('user'), base = field('base');
    const key = field('key'), pin = field('pin'), consent = field('consent'), status = field('status');
    const ports = {sftp:22, ssh:22, ftps:21, 'ftps-implicit':990, ftp:21};
    const ssh = () => ['sftp','ssh'].includes(protocol.value);
    const validName = () => /^[a-z][a-z0-9_-]{0,31}$/.test(name.value);
    function update() {
        const plain = protocol.value === 'ftp';
        field('ssh').hidden = pin.disabled = key.disabled = !ssh();
        field('risk').hidden = consent.disabled = !plain;
        field('tls').hidden = ssh() || plain;
        if (!plain) consent.checked = false;
        const profile = validName() ? name.value : 'PROFILE';
        field('json').textContent = profile + '.json';
        field('key-file').textContent = profile + '.key';
        field('key-help').hidden = !(ssh() && key.checked);
        field('pass-help').hidden = ssh() && key.checked;
        field('command').textContent = 'php console.php media-copy ' + library.value + ' DEST ' + profile;
        status.textContent = '';
    }
    // Keep parity with MediaSource::relative, including its UTF-8 byte limits.
    const bytes = value => new TextEncoder().encode(value).length;
    function validBase(path) {
        if (!path.startsWith('/') || bytes(path.slice(1)) > 3072 ||
            /[\p{C}:\\?#<>|*"]|%[0-9a-f]{2}/iu.test(path)) return false;
        return path.slice(1).split('/').every(part => part && bytes(part) <= 255 &&
            !/^[. ]|[. ]$|^(?:con|prn|aux|nul|com[1-9]|lpt[1-9])(?:\.|$)|\.(?:php\d*|phtml|phar|user\.ini)(?:\.|$)/i.test(part));
    }
    function validPin(value) {
        const match = /^(?:SHA256:)?([A-Za-z0-9+/]{43})=?$/.exec(value);
        return match && btoa(atob(match[1] + '=')) === match[1] + '=';
    }
    panel.addEventListener('input', event => {
        event.target.setCustomValidity?.('');
        update();
    });
    protocol.addEventListener('change', () => {
        port.value = ports[protocol.value];
        consent.checked = false;
        update();
    });
    library.addEventListener('change', () => {
        name.value = 'old-' + library.value;
        base.value = '';
        base.placeholder = '/srv/forum/' + library.value;
        update();
    });
    field('download').addEventListener('click', () => {
        const hostname = host.value.trim();
        const ipv4 = /^\d+(?:\.\d+){3}$/.test(hostname);
        const goodHost = ipv4 ? hostname.split('.').every(part => String(Number(part)) === part && Number(part) < 256)
            : hostname.split('.').every(part => /^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/i.test(part));
        name.setCustomValidity(validName() ? '' : 'Choose a lowercase profile name starting with a letter.');
        host.setCustomValidity(goodHost ? '' : 'Enter only the host name or IPv4 address, without the protocol, path or port.');
        user.setCustomValidity(user.value.trim() && !/[\x00-\x1f\x7f]/.test(user.value) ? '' : 'Enter the remote username.');
        base.setCustomValidity(validBase(base.value) ? '' : 'Enter a dedicated absolute folder such as /srv/forum/uploads, with no trailing slash or relative segments.');
        pin.setCustomValidity(!ssh() || validPin(pin.value.trim()) ? '' : 'Enter a valid Base64 SHA-256 host key fingerprint.');
        for (const input of panel.querySelectorAll('input,select')) {
            if (!input.disabled && !input.reportValidity()) return;
        }
        const config = {protocol:protocol.value, host:hostname, port:port.valueAsNumber, username:user.value.trim(), base:base.value};
        if (ssh()) {
            config.host_sha256 = pin.value.trim();
            config.key = key.checked;
        }
        if (protocol.value === 'ftp') {
            if (!consent.checked) return;
            config.allow_plain_ftp = true;
        }
        const blob = new Blob([JSON.stringify(config, null, 2) + '\n'], {type:'application/json'});
        const link = document.createElement('a');
        const url = URL.createObjectURL(blob);
        link.href = url;
        link.download = name.value + '.json';
        panel.append(link);
        link.click();
        link.remove();
        setTimeout(() => URL.revokeObjectURL(url), 30000);
        status.textContent = 'Download requested for ' + link.download + '. Install it privately in step 2.';
    });
    field('profile-fields').disabled = false;
    update();
})();

// Keep the database out of the final form submission. Only the anonymous
// private-inbox name is sent to the preview and the server pins the choice.
(() => {
    'use strict';
    const byId = id => document.getElementById(id);
    const task = byId('import-task');
    const preview = document.querySelector('input[value="import-preview"]')?.form;
    const apply = document.querySelector('input[value="import-apply"]')?.form;
    if (!task || !preview || !window.fetch || !window.FormData || !window.AbortController) return;
    const endpoint = new URL(preview.getAttribute('action') || './', document.baseURI);
    if (endpoint.origin !== location.origin) return;
    const csrf = preview.elements.csrf.value;
    const platform = preview.elements.platform;
    const source = byId('file-source');
    if (source) {
        const displaySource = () => {
            const strategy = byId('source-strategy');
            strategy.disabled = strategy.hidden = !['auto', 'folder'].includes(source.value);
            for (const mode of ['auto', 'folder', 'remote']) {
                const section = byId('source-' + mode);
                section.hidden = source.value !== mode;
                if (mode === 'remote') section.disabled = section.hidden;
            }
        };
        source.addEventListener('change', displaySource);
        window.addEventListener('pageshow', displaySource);
        byId('profile-help').addEventListener('click', () => {byId('media-profile').open = true;});
        displaySource();
    }
    const designs = byId('invision-settings');
    const themeOptions = byId('import-designs');
    const smfOptions = byId('smf-settings');
    if (platform && designs) {
        const updateOptions = () => {
            const visible = platform.value === 'auto' || platform.value.startsWith('invision');
            designs.hidden = !visible;
            designs.disabled = !visible;
            if (smfOptions) {
                const supported = platform.value === 'auto' || platform.value === 'smf';
                smfOptions.hidden = !supported;
                smfOptions.disabled = !supported;
            }
            if (themeOptions) {
                const supported = visible || ['smf','mybb','phpbb'].includes(platform.value);
                themeOptions.hidden = !supported;
                themeOptions.disabled = !supported;
            }
            const skip = preview.elements.skip_themes;
            if (skip) preview.elements.activate_theme.disabled = skip.checked;
        };
        platform.addEventListener('change', updateOptions);
        preview.elements.skip_themes?.addEventListener('change', updateOptions);
        window.addEventListener('pageshow', updateOptions);
        updateOptions();
    }
    // Wake only a pending timer on tab restore. Never start a second poll or
    // repeat the preview/apply request. Retry-After deadlines still apply.
    const wait = (ms, wakeEarly = false, signal) => new Promise(resolve => {
        const due = Date.now() + ms;
        const timer = setTimeout(finish, ms);
        function resume() {
            if (!document.hidden && (wakeEarly || Date.now() >= due)) finish();
        }
        function finish() {
            clearTimeout(timer);
            document.removeEventListener('visibilitychange', resume);
            window.removeEventListener('pageshow', resume);
            signal?.removeEventListener('abort', finish);
            resolve();
        }
        document.addEventListener('visibilitychange', resume);
        window.addEventListener('pageshow', resume);
        signal?.addEventListener('abort', finish, {once:true});
        if (signal?.aborted) finish();
    });
    const number = n => n.toLocaleString();
    const bytes = n => n < 1048576 ? Math.ceil(n / 1024) + ' KiB' : (n / 1048576).toFixed(1) + ' MiB';
    const send = async (action, values = {}, signal) => {
        const data = values instanceof FormData ? values : new FormData();
        if (values !== data) for (const [key, value] of Object.entries(values)) data.set(key, value);
        data.set('csrf', csrf);
        data.set('action', action);
        const abort = new AbortController();
        const cancel = () => abort.abort();
        const timer = setTimeout(cancel, 90000);
        if (signal?.aborted) cancel();
        signal?.addEventListener('abort', cancel, {once:true});
        try {
            const r = await fetch(endpoint, {method:'POST', body:data, credentials:'same-origin',
                cache:'no-store', redirect:'error', signal:abort.signal, headers:{Accept:'application/json'}});
            let json = null;
            if (r.headers.get('content-type')?.includes('application/json')) json = await r.json().catch(() => null);
            if (!r.ok || !json || json.error && !json.status) {
                const message = json?.error || (r.status === 413 ? 'Server request limit reached.' : 'The server did not accept the request.');
                throw Object.assign(new Error(message), {status:r.status, retry:Number(r.headers.get('retry-after'))});
            }
            return json;
        } finally {
            clearTimeout(timer);
            signal?.removeEventListener('abort', cancel);
        }
    };
    const banner = (text, active = true, progress = 0, total = 0) => {
        task.hidden = false;
        byId('import-phase').textContent = text;
        const meter = task.querySelector('progress');
        meter.hidden = !active;
        if (total > 0) {meter.max = total; meter.value = progress;}
        else meter.removeAttribute('value');
        byId('import-help').hidden = !active;
    };
    const transfer = byId('sql-transfer');
    const input = byId('sql-file');
    const backup = preview.elements.backup;
    const pause = byId('sql-pause'), cancel = byId('sql-cancel');
    let busy = !!task.dataset.job, uploading = false, cancelling = false, stale = false;
    function buttons() {
        const disabled = busy || uploading || cancelling || stale;
        for (const form of [preview, apply]) {
            if (form) form.querySelector('button.primary').disabled = disabled;
        }
        if (input) input.disabled = disabled;
        backup.disabled = disabled;
        if (pause) pause.disabled = stale || busy || cancelling;
        if (cancel) cancel.disabled = stale || busy || cancelling;
    }
    function reopen(transferInterrupted = false) {
        // Unlocking administration rotates the CSRF token. This page cannot
        // use the old one to resume, even if another tab has signed in.
        stale = true; buttons();
        const message = transferInterrupted
            ? 'Reopen Import forums and sign in if asked. Select the same file in this browser within 24 hours to resume any saved upload.'
            : 'Reopen Import forums and sign in if asked. A submitted job may still be running. Check its status before starting another.';
        if (transferInterrupted) byId('sql-message').textContent = message;
        banner(message, false);
        byId('import-refresh').textContent = 'Reopen Import forums';
        task.scrollIntoView({block:'nearest'});
    }

    // A dropped status connection never submits an operation a second time.
    async function poll() {
        let failures = 0;
        while (busy) {
            try {
                const result = await send('import-job-status');
                failures = 0;
                if (result.status === 'review' || result.status === 'complete') {
                    const target = new URL(result.status === 'review' ? '?p=imports#review' : '?p=migration', endpoint);
                    // A fragment-only navigation leaves the old page and its
                    // previous approval ticket intact. Fetch a fresh review.
                    if (target.pathname === location.pathname && target.search === location.search) {
                        history.replaceState(history.state, '', target);
                        location.reload();
                    } else location.replace(target);
                    return;
                }
                if (result.status === 'failed' || result.status === 'idle') {
                    banner(result.error || 'This preview has expired. Run a new preview.', false);
                    busy = false; buttons(); return;
                }
                const {total, position, stage, online} = result;
                const unit = /SQL|backup|database$|tables/i.test(stage) && !/^Processing/.test(stage) ? bytes : number;
                const detail = position ? ' · ' + unit(position) + (total ? ' of ' + unit(total) : '') : '';
                banner(online ? stage + detail : 'Waiting for a worker. Run php import-worker.php --watch on the server.', true, position, total);
                await wait(online ? 2000 : 4500, true);
            } catch (err) {
                if (err.status === 403) return reopen();
                // A SQLite writer can legitimately hold the lock across more
                // than eight checks. Only retry the read-only status request.
                if (err.status === 503 && err.retry === 2) {
                    banner('Database busy. Checking progress again in 2 seconds…');
                    await wait(2000);
                    continue;
                }
                if (++failures > 8) {
                    banner('Unable to reach the server. Refresh status before starting another import.', false);
                    return;
                }
                banner('Reconnecting to the import worker…');
                await wait(Math.min(65, Math.max(1, err.retry || 4)) * 1000, !err.retry);
            }
        }
    }
    async function submit(event) {
        event.preventDefault();
        if (busy || uploading || cancelling || stale) return;
        const form = event.currentTarget;
        const data = new FormData(form);
        busy = true; buttons();
        banner('Queuing the ' + (form === apply ? 'import' : 'preview') + '…');
        task.scrollIntoView({block:'nearest'});
        try {
            await send(form === apply ? 'import-job-apply' : 'import-job-preview', data);
            await poll();
        } catch (err) {
            if (err.status === 403) return reopen();
            if (!err.status || err.status >= 500 || err.status === 200) {
                banner('Connection interrupted. Refresh status to check whether the request arrived.', false);
                return;
            }
            banner(err.message, false);
            busy = false; buttons();
        }
    }
    preview.addEventListener('submit', submit);
    apply?.addEventListener('submit', submit);
    buttons();
    if (busy) poll();
    if (!transfer || !crypto.subtle) return;
    transfer.hidden = false;
    const meter = byId('sql-progress').querySelector('progress');
    const note = text => {byId('sql-message').textContent = text;};
    const display = (n, size) => {
        meter.value = n / size * 100;
        byId('sql-bytes').textContent = bytes(n) + ' of ' + bytes(size) + ' · ' + Math.floor(n / size * 100) + '%';
    };
    const digest = async data => new Uint8Array(await crypto.subtle.digest('SHA-256',data));
    const hex = data => Array.from(data, n => n.toString(16).padStart(2,'0')).join('');
    // A resume identity covers the entire file, including interior blocks.
    // This is separate from the complete SHA-256 computed by the worker.
    async function fingerprint(file, signal) {
        const length = 4194304, count = Math.ceil(file.size / length);
        const digests = new Uint8Array(count * 32);
        for (let i = 0; i < count; i++) {
            if (signal.aborted) throw Error('Paused');
            const start = i * length;
            digests.set(await digest(await file.slice(start,start + length).arrayBuffer()),i * 32);
            display(Math.min(start + length,file.size), file.size);
        }
        return hex(await digest(digests));
    }
    const saved = (key, id) => {
        try {
            if (id === null) localStorage.removeItem(key);
            else if (id) localStorage.setItem(key,id);
            else return localStorage.getItem(key) || '';
        } catch {return '';}
    };
    let current, controller;
    async function upload() {
        if (!current || uploading || busy || cancelling || stale) return;
        const item = current, file = item.file;
        controller = new AbortController();
        const signal = controller.signal;
        const request = async (name, fields) => {
            for (let retry = 0; ; retry++) {
                try {
                    return await send('import-upload-' + name,fields,signal);
                } catch (err) {
                    if (signal.aborted || retry >= 8 || (err.status && ![429,502,503,504].includes(err.status))) throw err;
                    const seconds = Math.max(1, Math.min(65,err.retry || 2 ** retry));
                    const deadline = Date.now() + seconds * 1000;
                    while (Date.now() < deadline) {
                        if (signal.aborted) throw err;
                        const left = deadline - Date.now();
                        note('Waiting for the server. Retrying in ' + Math.ceil(left / 1000) + ' seconds…');
                        await wait(Math.min(1000, left), false, signal);
                    }
                }
            }
        };
        uploading = true; buttons(); pause.textContent = 'Pause';
        byId('sql-progress').hidden = false;
        try {
            if (!item.fingerprint) {
                note('Checking the selected file for a previous upload…');
                item.fingerprint = await fingerprint(file,signal);
                item.key = 'cx.sql.' + endpoint.pathname + '.' + item.fingerprint;
            }
            const fields = {name:file.name, size:file.size, fingerprint:item.fingerprint, id:item.id || saved(item.key)};
            let result;
            try {result = await request('start',fields);}
            catch (err) {
                if (fields.id && err.status === 409) {
                    saved(item.key,null); item.id = '';
                    throw Error('The saved transfer expired or changed. Resume to start from the beginning.');
                }
                throw err;
            }
            item.id = result.id; saved(item.key,item.id);
            let limit = result.chunkSize;
            display(result.offset,file.size);
            while (result.offset < file.size) {
                if (signal.aborted) throw Error('Paused');
                const offset = result.offset;
                const chunk = file.slice(offset, offset + limit);
                const sha256 = hex(await digest(await chunk.arrayBuffer()));
                note('Uploading to the private inbox…');
                try {
                    result = await request('part',{id:item.id,offset,sha256,chunk});
                    if (result.offset <= offset || result.offset > file.size) throw Error('Unexpected upload position.');
                    display(result.offset,file.size);
                } catch (err) {
                    if (err.status !== 413 || limit <= 4096) throw err;
                    limit = Math.max(4096,Math.floor(limit / 2));
                }
            }
            if (!result.complete) result = await request('finish',{id:item.id});
            if (!result.complete || !result.backup) throw Error('The backup could not be staged.');
            saved(item.key,null);
            const option = new Option(file.name + ' · ' + bytes(file.size),result.backup,true,true);
            backup.add(option); backup.value = result.backup;
            byId('sql-empty').hidden = true;
            note('Upload complete. Check the platform and media folder, then run the preview.');
            input.value = ''; current = null;
            byId('sql-progress').hidden = true;
        } catch (err) {
            if (err.status === 403) return reopen(true);
            note(signal.aborted ? 'Paused. Resume to continue from the last accepted piece.' :
                (err.message || 'Upload interrupted. Resume to try again.'));
            pause.textContent = 'Resume';
        } finally {uploading = false; buttons();}
    }
    input.addEventListener('change', () => {
        const file = input.files[0];
        if (!file) return;
        if (!/\.(sql|sql\.gz|tar\.gz|tgz)$/i.test(file.name) || file.size < 2 || file.size > Number(transfer.dataset.budget)) {
            note('Choose a .sql, .sql.gz, .tar.gz or .tgz backup within the ' + bytes(Number(transfer.dataset.budget)) + ' upload budget.');
            input.value = ''; return;
        }
        backup.value = '';
        current = {file}; upload();
    });
    pause.addEventListener('click', () => {
        if (uploading) {pause.disabled = true; controller.abort();}
        else upload();
    });
    cancel.addEventListener('click', async () => {
        if (!current || cancelling || busy || stale) return;
        cancelling = true; buttons();
        controller?.abort();
        try {
            while (uploading) await wait(80);
            if (stale) return;
            if (current?.id) await send('import-upload-cancel',{id:current.id});
            if (current?.key) saved(current.key,null);
            input.value = ''; current = null;
            byId('sql-progress').hidden = true;
            note('Transfer cancelled. Select a file to start again.');
        } catch (err) {
            if (err.status === 403) return reopen(true);
            note(err.message);
        } finally {cancelling = false; buttons();}
    });
})();

