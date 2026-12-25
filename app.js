'use strict';

// Only a page with due work carries a one-use ticket. A worker never blocks rendering.
const taskWakeup = document.head.querySelector('meta[name="cx-tasks"]');
if (taskWakeup && document.currentScript?.src) {
    // The script directory remains the application root on nested friendly URLs.
    const url = new URL('./', document.currentScript.src);
    window.addEventListener('load', () => {
        if (url.origin !== location.origin) return;
        const body = new URLSearchParams({action: 'task-tick', csrf: taskWakeup.dataset.csrf, ticket: taskWakeup.content});
        fetch(url, {method: 'POST', body, mode: 'same-origin', redirect: 'error',
            credentials: 'same-origin', referrerPolicy: 'no-referrer'}).catch(() => {});
    }, {once: true});
}

// A due release lookup runs after rendering. No GitHub request originates
// from the reader's browser, and an offline check leaves the cached notice.
const releaseBanner = document.querySelector('main > aside[data-check-release]');
if (releaseBanner) {
    window.addEventListener('load', async () => {
        const form = releaseBanner.querySelector('form');
        try {
            const body = new URLSearchParams({action: 'update-browse', csrf: form.elements.csrf.value});
            const response = await fetch(form.action, {method: 'POST', body, mode: 'same-origin',
                credentials: 'same-origin', redirect: 'error', referrerPolicy: 'no-referrer'});
            if (!response.ok) return;
            const {version} = await response.json();
            if (version === '') { releaseBanner.hidden = true; return; }
            if (typeof version !== 'string' || !/^\d{1,5}\.\d{1,5}\.\d{1,5}$/.test(version)) return;
            releaseBanner.querySelector('[data-release-label]').textContent = 'CommunityEx ' + version + ' is available';
            form.elements.version.value = version;
            releaseBanner.hidden = false;
        } catch { /* Keep the last verified version visible. */ }
    }, {once: true});
}

// Localized strings stay in text-only properties. Missing labels use English.
function cxLabelsFor(element) {
    let labels;
    try { labels = JSON.parse(element.dataset.cxLabels || '{}'); } catch {}
    return key => labels && Object.hasOwn(labels,key) && typeof labels[key] === 'string' ? labels[key] : key;
}
let cxListScope = new AbortController();
const root = document.documentElement;
let cxUi = cxLabelsFor(root);

// Defer every connection to the external player until the reader requests it.
// A delegated listener also works for a newly rendered composer preview.
document.addEventListener('click', event => {
    const button = event.target.closest('.body .post-video > button[data-load-video]');
    if (!button || !event.isTrusted) return;
    const id = button.dataset.loadVideo;
    if (!/^[A-Za-z0-9_-]{11}$/.test(id)) return;
    const box = button.parentElement;
    const existing = box.querySelector('iframe');
    if (existing) {
        existing.remove();
        button.setAttribute('aria-expanded','false');
        button.textContent = cxUi('Load YouTube video');
        return;
    }
    const player = document.createElement('iframe');
    player.title = cxUi('YouTube video') + ' ' + id;
    player.referrerPolicy = 'strict-origin-when-cross-origin';
    player.allow = 'encrypted-media; picture-in-picture; fullscreen';
    player.allowFullscreen = true;
    player.src = 'https://www.youtube-nocookie.com/embed/' + id;
    box.append(player);
    button.setAttribute('aria-expanded','true');
    button.textContent = cxUi('Close YouTube player');
});

// Category titles remain ordinary links. Keep folding local to this view so it
// cannot hide a different account's newly accessible forums on a shared device.
function cxFoldControls() {
document.querySelectorAll('.boards > .sectiontitle .forum-fold').forEach(button => {
    const rows = button.closest('.boards').querySelectorAll(':scope > .boardrow');
    const collapse = button.getAttribute('aria-label');
    button.addEventListener('click', () => {
        const open = button.getAttribute('aria-expanded') !== 'true';
        rows.forEach(row => {row.hidden = !open;});
        button.setAttribute('aria-expanded',String(open));
        button.setAttribute('aria-label',open ? collapse : button.dataset.expand);
    });
    button.hidden = false;
});
}
cxFoldControls();

// Use the server-rendered permalink, never the current page's query parameters.
// A denied clipboard request leaves a selectable link and the post number intact.
function enablePostLinks(container) {
    container.querySelectorAll('article.post > .row > .post-links > a[href] + .copy-post[hidden]').forEach(button => {
        const box = button.parentElement, status = button.nextElementSibling;
        const link = new URL(button.previousElementSibling.href);
        if (link.origin !== location.origin) return;
        link.username = link.password = '';
        let timer;
        button.addEventListener('click', async () => {
            clearTimeout(timer);
            if (box.querySelector('input')) {
                box.querySelector('input').select();
                return;
            }
            try {
                await navigator.clipboard.writeText(link.href);
                status.textContent = button.dataset.copied;
                button.classList.add('copied');
                timer = setTimeout(() => {
                    status.textContent = '';
                    button.classList.remove('copied');
                },2200);
            } catch {
                const field = document.createElement('input');
                field.type = 'text';
                field.readOnly = true;
                field.value = link.href;
                field.setAttribute('aria-label',button.title);
                field.addEventListener('blur',() => field.remove());
                field.addEventListener('keydown',event => {
                    if (event.key === 'Escape') button.focus();
                });
                box.append(field);
                field.focus();
                field.select();
            }
        });
        button.hidden = false;
    });
}
enablePostLinks(document);
document.addEventListener('cx:discussion',event => enablePostLinks(event.target));

// The ordinary GET form remains available without JavaScript. Keep DOM focus on
// the search box while arrows move the active result, including on touch keyboards.
document.querySelectorAll('.admin-finder').forEach(form => {
    const input = form.elements.namedItem('find_settings');
    const results = form.querySelector('[role=listbox]');
    const status = form.querySelector('[role=status]');
    const popup = results.parentElement;
    input.setAttribute('role','combobox');
    input.setAttribute('aria-controls',results.id);
    input.setAttribute('aria-expanded','false');
    input.setAttribute('aria-autocomplete','list');
    let timer, request, active = -1;

    function clear() {
        clearTimeout(timer);
        request?.abort();
        request = null;
        active = -1;
        input.removeAttribute('aria-activedescendant');
        input.setAttribute('aria-expanded','false');
        popup.hidden = true;
        status.textContent = '';
        results.replaceChildren();
    }
    function select(index) {
        const options = results.children;
        if (!options.length) return;
        if (active >= 0) options[active].setAttribute('aria-selected','false');
        active = (index + options.length) % options.length;
        const next = options[active];
        next.setAttribute('aria-selected','true');
        input.setAttribute('aria-activedescendant',next.id);
        next.scrollIntoView({block:'nearest'});
    }
    function append(hit) {
        if (!/^\?p=[a-z-]+(?:&filter=(all|albums))?(?:#[a-z-]+)?$/.test(hit.href)) return;
        const item = document.createElement('a');
        item.id = results.id + '-' + results.childElementCount;
        item.href = new URL(hit.href,form.action).href;
        item.tabIndex = -1;
        item.setAttribute('role','option');
        item.setAttribute('aria-selected','false');
        item.textContent = hit.label;
        const context = document.createElement('small');
        context.textContent = hit.context;
        item.append(context);
        results.append(item);
    }
    async function lookup(openFirst) {
        clear();
        const query = input.value.trim();
        if (query.length < 2) return;
        const current = request = new AbortController();
        const url = new URL(form.action);
        url.search = new URLSearchParams({p:'admin',settings_search:query});
        popup.hidden = false;
        input.setAttribute('aria-expanded','true');
        status.textContent = cxUi('Searching…');
        try {
            const response = await fetch(url,{signal:current.signal,cache:'no-store',credentials:'same-origin'});
            if (!response.ok || !response.headers.get('content-type')?.includes('application/json')) throw new Error();
            const data = await response.json();
            if (current !== request) return;
            data.results.forEach(append);
            const count = results.childElementCount;
            status.textContent = count ? cxUi('Search results') + ' · ' + count : cxUi('No matching settings.');
            if (openFirst && count) results.firstElementChild.click();
        } catch {
            if (current === request) status.textContent = cxUi('Search unavailable. Reload administration and try again.');
        }
    }
    function changed() {
        clear();
        if (input.value.trim().length >= 2) timer = setTimeout(() => lookup(false),180);
    }
    input.addEventListener('input',event => {if (!event.isComposing) changed();});
    input.addEventListener('compositionend',changed);
    input.addEventListener('focus',() => {if (popup.hidden) changed();});
    input.addEventListener('keydown',event => {
        if (event.isComposing) return;
        if (event.key === 'Tab') clear();
        if (event.key === 'Escape' && !popup.hidden) {
            event.preventDefault();
            clear();
        } else if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            if (popup.hidden) lookup(false);
            else if (event.key === 'ArrowDown') select(active + 1);
            else select(active < 0 ? -1 : active - 1);
        }
    });
    form.addEventListener('submit',event => {
        event.preventDefault();
        if (results.childElementCount) results.children[Math.max(active,0)].click();
        else lookup(true);
    });
    // Preserve a pointer click on a suggestion before the input loses focus.
    results.addEventListener('mousedown',event => event.preventDefault());
    form.addEventListener('focusout',event => {if (!form.contains(event.relatedTarget)) clear();});
    document.addEventListener('pointerdown',event => {if (!form.contains(event.target)) clear();});
    window.addEventListener('pagehide',clear);
});
const themeKey = () => 'cx-theme-' + root.dataset.layout;
function cxColorPreference() {
try { root.dataset.theme = localStorage.getItem(themeKey()) || root.dataset.theme || 'light'; } catch {}
}
cxColorPreference();
document.querySelectorAll('[data-art]').forEach(input => input.addEventListener('change', () => {
    const file = input.files[0];
    const target = input.form.elements.namedItem(input.dataset.art);
    target.value = '';
    input.setCustomValidity('');
    if (!file) return;
    if (file.size > 2097152) {
        input.setCustomValidity(cxUi('Use an image up to 2 MiB.'));
        input.reportValidity();
        return;
    }
    const reader = new FileReader();
    input.setCustomValidity(cxUi('Reading artwork…'));
    reader.addEventListener('load', () => {
        if (file !== input.files[0]) return;
        target.value = reader.result;
        input.setCustomValidity('');
    });
    reader.addEventListener('error', () => input.setCustomValidity(cxUi('Cannot read this image.')));
    reader.readAsDataURL(file);
}));
document.addEventListener('click', event => {
    if (!event.target.closest('header button.theme')) return;
    root.dataset.theme = root.dataset.theme === 'dark' ? 'light' : 'dark';
    try { localStorage.setItem(themeKey(), root.dataset.theme); } catch {}
});

document.addEventListener('keydown', event => {
    if (event.key === '/' && !event.ctrlKey && !event.altKey && !event.metaKey && !event.target.closest('input,select,textarea,[contenteditable]')) {
        event.preventDefault();
        document.querySelector('.search input[type=search]')?.focus();
    }
    if (event.key === 'Escape') document.querySelector('.menu')?.removeAttribute('open');
});
document.addEventListener('click', event => {
    if (!event.target.closest('.menu')) document.querySelector('.menu')?.removeAttribute('open');
});

// A missing legacy preview falls back to the initials or the download link.
function cxImageFallback() {
document.querySelectorAll('.avatar img,.thumbnail img,.member-cover').forEach(image => {
    image.addEventListener('error', () => { image.hidden = true; });
    if (image.complete && !image.naturalWidth) image.hidden = true;
});
}
cxImageFallback();

// Preserve the imported crop in source pixels as the profile header resizes.
document.querySelectorAll('.member-cover[data-cover-offset]').forEach(image => {
    const position = () => {
        if (!image.naturalWidth || !image.clientWidth) return;
        const scale = image.clientWidth / image.naturalWidth;
        const overflow = Math.max(0, image.naturalHeight * scale - image.clientHeight);
        const shift = Math.min(overflow, Number(image.dataset.coverOffset) * scale);
        image.style.objectPosition = 'center -' + shift + 'px';
    };
    image.addEventListener('load', position);
    if (window.ResizeObserver) new ResizeObserver(position).observe(image);
    position();
});

const databaseMode = document.querySelector('[data-db-mode]');
if (databaseMode) {
    const creator = document.querySelector('[data-db-creator]');
    const toggleCreator = () => {
        creator.hidden = databaseMode.value !== 'create';
        creator.querySelectorAll('input').forEach(input => {
            input.disabled = creator.hidden;
            if (creator.hidden) input.value = '';
        });
    };
    databaseMode.addEventListener('change', toggleCreator);
    toggleCreator();
}
const destination = document.querySelector('[data-destination]');
if (destination) {
    const refresh = () => document.querySelectorAll('[data-for]').forEach(row => {
        row.hidden = !row.dataset.for.split(' ').includes(destination.value);
    });
    destination.addEventListener('change', refresh);
    refresh();
}
document.addEventListener('click', event => {
    document.querySelectorAll('.drop[open]').forEach(menu => {
        if (!menu.contains(event.target) || event.target.closest('a')) menu.open = false;
    });
});
document.addEventListener('keydown', event => {
    const menu = event.target.closest('.drop');
    if (!menu) return;
    if (event.key === 'Escape') {
        menu.open = false;
        menu.querySelector('summary').focus();
    }
    if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
        event.preventDefault();
        menu.open = true;
        const links = Array.from(menu.querySelectorAll('a'));
        const i = links.indexOf(event.target);
        links[event.key === 'ArrowDown' ? (i+1)%links.length : (i<=0?links.length:i)-1]?.focus();
    }
});

// Shared by the composer and the single-file previews.
const cxAttachmentThumbnail = (() => {
    // Check dimensions before asking the browser to decode even a small file.
    // Unknown formats, animation and unusually large headers keep the type badge.
    function previewDimensions(data) {
        if (data.byteLength < 30) return;
        if (data.getUint32(0) === 0x89504e47 && data.getUint32(4) === 0x0d0a1a0a &&
            data.getUint32(12) === 0x49484452) {
            for (let i=8; i+8<=data.byteLength; i+=data.getUint32(i)+12) {
                if (data.getUint32(i+4) === 0x6163544c) return;
                if (data.getUint32(i+4) === 0x49444154) return [data.getUint32(16), data.getUint32(20)];
            }
        }
        if (data.getUint32(0) === 0x52494646 && data.getUint32(8) === 0x57454250) {
            if (data.getUint32(12) === 0x56503820 && data.getUint16(23) === 0x9d01 && data.getUint8(25) === 0x2a)
                return [data.getUint16(26,true)&16383, data.getUint16(28,true)&16383];
            if (data.getUint32(12) === 0x5650384c && data.getUint8(20) === 0x2f) {
                const dimensions = data.getUint32(21,true);
                return [1+(dimensions&16383), 1+((dimensions>>>14)&16383)];
            }
        }
        if (data.getUint16(0) === 0xffd8) {
            for (let i=2; i+9<=data.byteLength && data.getUint8(i)===255;) {
                const marker = data.getUint8(i+1), length = data.getUint16(i+2);
                if (length<2 || marker===0xda || marker===0xd9) return;
                if (marker>=0xc0 && marker<=0xc2 && length>=8)
                    return [data.getUint16(i+7),data.getUint16(i+5)];
                i+=2+length;
            }
        }
    }
    // Hold a file reference only while its thumbnail is part of the form.
    // Render a larger canvas on demand instead of retaining full-size bitmaps.
    const pictures = new WeakMap();
    let nextThumbnail = Promise.resolve();
    function inspect(trigger) {
        if (trigger.closest('.is-uploading') || trigger.disabled) return;
        const group = trigger.closest('[data-files],.upload-detail');
        const items = [...(group || trigger.parentElement).querySelectorAll('.cx-zoom')].filter(b => pictures.has(b));
        let index = items.indexOf(trigger);
        if (index < 0) return;
        const modal = document.createElement('dialog');
        modal.className = 'cx-inspect';
        modal.setAttribute('aria-label',cxUi('Preview'));
        modal.innerHTML = '<header><div aria-live="polite"><bdi></bdi><small></small></div><button type="button" class="soft" autofocus>×</button></header>' +
            '<div class="cx-photo"><canvas></canvas></div><div class="cx-step"><button type="button" class="soft">←</button><span></span><button type="button" class="soft">→</button></div>';
        const [close,previous,next] = modal.querySelectorAll('button');
        const canvas = modal.querySelector('canvas');
        const nav = modal.querySelector('.cx-step');
        nav.hidden = items.length < 2;
        for (const [button,key] of [[close,'Done'],[previous,'Previous'],[next,'Next']]) {
            button.title = cxUi(key);
            button.setAttribute('aria-label',button.title);
        }
        let version = 0;
        function display(delta) {
            index = (index + delta + items.length) % items.length;
            const button = items[index];
            if (!button.isConnected || !pictures.has(button)) { modal.close(); return; }
            const {file,width,height} = pictures.get(button);
            modal.querySelector('bdi').textContent = file.name;
            modal.querySelector('small').textContent = width+' × '+height+' px · '+Math.ceil(file.size/1024)+' KiB';
            nav.querySelector('span').textContent = (index+1)+' / '+items.length;
            // Keep a usable thumbnail if the local file becomes unavailable.
            canvas.width = canvas.height = 96;
            canvas.getContext('2d').drawImage(button.querySelector('canvas'),0,0);
            const ticket = ++version;
            const current = () => ticket===version && modal.open && button.isConnected;
            nextThumbnail = nextThumbnail.then(async () => {
                if (!current()) return;
                const image = await createImageBitmap(file);
                try {
                    if (!current()) return;
                    const ratio = Math.min(1,1600/Math.max(image.width,image.height));
                    canvas.width = Math.max(1,Math.round(image.width*ratio));
                    canvas.height = Math.max(1,Math.round(image.height*ratio));
                    canvas.getContext('2d').drawImage(image,0,0,canvas.width,canvas.height);
                } finally { image.close(); }
            }).catch(() => {});
        }
        previous.onclick = () => display(-1);
        next.onclick = () => display(1);
        close.onclick = () => modal.close();
        modal.addEventListener('keydown',event => {
            if (nav.hidden || event.altKey || event.ctrlKey || event.metaKey) return;
            if (event.key==='ArrowLeft' || event.key==='ArrowRight') {
                event.preventDefault();
                display(event.key==='ArrowLeft' ? -1 : 1);
            }
        });
        modal.addEventListener('click',event => { if (event.target===modal) modal.close(); });
        const dismiss = () => modal.close();
        modal.addEventListener('close',() => {
            window.removeEventListener('pagehide',dismiss);
            canvas.width = canvas.height = 0;
            modal.remove();
        },{once:true});
        window.addEventListener('pagehide',dismiss,{once:true});
        document.body.append(modal);
        // A pointer click in WebKit can leave focus on the editor. Give the
        // native dialog the correct return target before it moves focus.
        trigger.focus({preventScroll:true});
        modal.showModal();
        display(0);
    }
    function attachmentThumbnail(file) {
        const badge = document.createElement('span');
        badge.className = 'compose-thumbnail';
        badge.setAttribute('aria-hidden','true');
        badge.textContent = file.name.split('.').pop().slice(0,4).toUpperCase();
        if (!window.createImageBitmap || file.size>2097152 || !/\.(png|jpe?g|webp)$/i.test(file.name)) return badge;
        // One decode at a time. The canvas owns only its thumbnail pixels, with
        // no object URLs, external requests or CSP exceptions for previews.
        nextThumbnail = nextThumbnail.then(async () => {
            if (!badge.isConnected) return;
            const head = new DataView(await file.slice(0,65536).arrayBuffer());
            const [width,height] = previewDimensions(head) || [];
            if (!width || !height || width>4096 || height>4096 || width*height>4194304 || !badge.isConnected) return;
            const bitmap = await createImageBitmap(file);
            try {
                if (!badge.isConnected) return;
                const thumb = document.createElement('canvas');
                thumb.width = thumb.height = 96;
                const scale = 96/Math.min(bitmap.width,bitmap.height);
                const w = bitmap.width*scale, h = bitmap.height*scale;
                thumb.getContext('2d').drawImage(bitmap,(96-w)/2,(96-h)/2,w,h);
                if (!window.HTMLDialogElement?.prototype.showModal) {
                    badge.replaceChildren(thumb);
                    return;
                }
                const zoom = document.createElement('button');
                zoom.type = 'button';
                zoom.className = 'cx-zoom';
                zoom.title = cxUi('Preview')+' · '+file.name;
                zoom.setAttribute('aria-label',zoom.title);
                zoom.setAttribute('aria-haspopup','dialog');
                zoom.disabled = !!badge.closest('.is-uploading') || !!badge.closest('.upload-meter')?.hasAttribute('aria-busy');
                zoom.append(thumb);
                pictures.set(zoom,{file,width:bitmap.width,height:bitmap.height});
                zoom.addEventListener('click',() => inspect(zoom));
                badge.removeAttribute('aria-hidden');
                badge.replaceChildren(zoom);
            } finally { bitmap.close(); }
        }).catch(() => { /* The extension badge also works without decoding. */ });
        return badge;
    }
    return attachmentThumbnail;
})();

// These single-file forms keep ordinary browser validation and multipart
// submission on clients without upload progress support.
(() => {
    if (!window.FormData || !window.XMLHttpRequest || !('upload' in new XMLHttpRequest())) return;
    const actions = new Map([
        ['image','gallery-upload'], ['package','submit-download'], ['avatar','identity-avatar'],
        ['feed','rss-import-preview'], ['theme_package','theme-inspect']
    ]);
    document.querySelectorAll('input[type=file]').forEach(input => {
        const form = input.form;
        if (!form || form.method !== 'post' || form.enctype !== 'multipart/form-data' ||
            !actions.has(input.name) || form.elements.namedItem('action')?.value !== actions.get(input.name)) return;
        const gallery = input.closest('.ga-pick');
        const panel = document.createElement('div');
        panel.className = 'upload-meter';
        panel.hidden = true;
        panel.innerHTML = '<div class="upload-detail"></div><div class="upload-state" role="status" aria-live="polite"></div>' +
            '<progress hidden max="100"></progress><button type="button" hidden class="soft"></button>';
        const [detail,status,bar,cancel] = panel.children;
        cancel.textContent = cxUi('Cancel upload');
        bar.setAttribute('aria-label',cxUi('Uploading'));
        (gallery || input.closest('label') || input).after(panel);
        const remove = document.createElement('button');
        remove.type = 'button';
        remove.className = 'soft cx-clear';
        remove.textContent = '×';
        remove.title = cxUi('Remove file');
        remove.setAttribute('aria-label',remove.title);
        remove.onclick = () => {
            if (current || input.disabled) return;
            input.value = '';
            input.dispatchEvent(new Event('change',{bubbles:true}));
            input.focus();
        };
        let current;
        function selected() {
            if (current) return;
            const file = input.files[0];
            panel.hidden = !file;
            panel.classList.remove('upload-error');
            detail.replaceChildren();
            status.textContent = '';
            if (!file) return;
            const info = document.createElement('span');
            const size = file.size >= 1048576 ? (file.size / 1048576).toFixed(2)+' MiB' : Math.ceil(file.size / 1024)+' KiB';
            // The gallery already announces the file name and size, including drops.
            info.textContent = gallery ? cxUi('Files upload when you submit.') : file.name+' · '+size;
            detail.append(cxAttachmentThumbnail(file),info,remove);
        }
        input.addEventListener('change',selected);
        gallery?.addEventListener('drop',event => {
            if (!current) return queueMicrotask(selected);
            event.preventDefault();
            event.stopImmediatePropagation();
        },true);
        form.addEventListener('reset',() => setTimeout(selected,0));
        selected();
        cancel.addEventListener('click',() => current?.abort());
        form.addEventListener('submit',event => {
            if (event.defaultPrevented) return;
            if (current) { event.preventDefault(); return; }
            if (!input.files.length || !form.hasAttribute('action') || event.submitter?.hasAttribute('formaction')) return;
            const endpoint = new URL(form.getAttribute('action'),location.href);
            if (endpoint.origin !== location.origin || endpoint.username || endpoint.password) return;
            const data = new FormData(form);
            if (event.submitter?.name) data.append(event.submitter.name,event.submitter.value);
            const xhr = new XMLHttpRequest();
            xhr.open('POST',endpoint.href);
            xhr.setRequestHeader('X-CommunityEx-Upload','1');
            xhr.responseType = 'json';
            xhr.timeout = 180000;
            event.preventDefault();
            current = xhr;
            panel.setAttribute('aria-busy','true');
            const controls = [...form.elements].filter(el => !el.disabled && el !== cancel && 'disabled' in el);
            controls.forEach(el => { el.disabled = true; });
            panel.hidden = cancel.hidden = bar.hidden = false;
            panel.classList.remove('upload-error');
            bar.value = 0;
            status.textContent = cxUi('Uploading');
            const failure = cxUi('Upload failed. Your files and text are still here. Try again.');
            function finish(message) {
                if (current !== xhr) return;
                current = null;
                panel.removeAttribute('aria-busy');
                controls.forEach(el => { el.disabled = false; });
                const zoom = detail.querySelector('.cx-zoom');
                if (zoom) zoom.disabled = false;
                bar.hidden = cancel.hidden = true;
                if (!message) {
                    input.value = '';
                    selected();
                    return;
                }
                panel.classList.add('upload-error');
                status.textContent = message;
            }
            xhr.upload.onprogress = e => {
                if (current !== xhr || !e.lengthComputable || !e.total) return;
                bar.value = Math.floor(e.loaded * 100 / e.total);
                status.textContent = cxUi('Uploading')+' · '+bar.value+'%';
            };
            xhr.upload.onload = () => {
                // Once the request has arrived, stopping the browser cannot
                // reliably cancel publication. Wait for the server verdict.
                if (current !== xhr) return;
                cancel.hidden = true;
                bar.removeAttribute('value');
                status.textContent = cxUi('Submitting…');
            };
            xhr.onabort = () => finish(cxUi('Upload canceled. Your files and text are still here.'));
            xhr.onerror = xhr.ontimeout = () => finish(failure);
            xhr.onload = () => {
                if (current !== xhr) return;
                const {next,error} = xhr.response || {};
                if (xhr.status === 200 && typeof next === 'string' && /^\.\/(?:\?p=[a-z0-9-]+(?:[&#].*)?)?$/.test(next)) {
                    const target = new URL(next,endpoint);
                    if (target.origin === location.origin && target.pathname === endpoint.pathname) {
                        // Returning via browser history must not leave controls
                        // disabled or resubmit a successfully delivered file.
                        window.addEventListener('pageshow',() => finish(),{once:true});
                        // A fragment-only navigation would keep the old
                        // avatar or theme form instead of loading its result.
                        if (target.hash && target.pathname === location.pathname && target.search === location.search) {
                            history.replaceState(history.state,'',target.href);
                            location.reload();
                        } else location.assign(target.href);
                        return;
                    }
                }
                finish(xhr.status >= 400 && typeof error === 'string' && error ? error : failure);
            };
            try { xhr.send(data); } catch { finish(failure); }
        });
    });
})();

// Keep the chosen timer fields accessible without submitting the form.
// Without JavaScript the server reads only the selected mode's fields.
;(() => {
    for (const fields of document.querySelectorAll('.lock-fields')) {
        const mode = fields.querySelector('select[name=lock_mode]');
        if (!mode) continue;
        const render = () => {
            for (const group of fields.querySelectorAll('[data-lock-mode]')) {
                group.hidden = group.dataset.lockMode !== mode.value;
                for (const input of group.querySelectorAll('input,select')) {
                    input.disabled = group.hidden;
                    input.required = !group.hidden;
                }
            }
        };
        mode.addEventListener('change',render);
        window.addEventListener('pageshow',render);
        render();
    }
})();

// Live replies use the normal write transaction and the same authorized
// page renderer as a first visit. Never replace the page or the composer.
;(() => {
    const stream = document.querySelector('#main .cx-stream[data-watch][data-pages]');
    if (!stream || !window.fetch || !window.AbortController || !window.FormData) return;
    const meta = stream.dataset;
    const delay = Number(meta.delay)*1000;
    const form = document.querySelector('#reply > form, #message-reply > form');
    const submit = form?.querySelector('button[type=submit]');
    const lockNotice = document.querySelector('[data-topic-lock]');
    const memberReply = form?.closest('[data-respect-lock]');
    let lockChanged = false;
    function syncLock(value) {
        if (!lockNotice || value===null) return;
        const closed = value==='1';
        if (lockNotice.hidden!==closed) return;
        lockNotice.hidden = !closed;
        const date = document.querySelector('[data-lock-date]');
        if (date && closed) date.hidden = true;
        if (memberReply) {
            lockChanged = closed;
            if (submit) submit.disabled = closed || sending;
            const jump = document.querySelector('[data-reply-jump]');
            if (jump) jump.hidden = closed;
            stream.querySelectorAll('[data-quote]').forEach(el=>el.hidden=closed);
            if (closed) status(lockNotice.textContent.trim(),'error');
            else feedback.replaceChildren();
        }
    }
    const feedback = document.createElement('div');
    feedback.className = 'cx-reply-feedback';
    feedback.setAttribute('role','status');
    const notice = document.createElement('div');
    notice.className = 'cx-new';
    notice.setAttribute('role','status');
    const button = document.createElement('button');
    button.className = 'primary';
    button.type = 'button';
    button.hidden = true;
    notice.append(button);
    document.body.append(notice);
    let timer, poll, sending = false, paused = false, stopped = false, failures = 0;
    let unseen, remote = false, receipt = false, clearStatus;
    const entries = list => [...list.querySelectorAll(':scope > article.post[id]')];
    const editing = () => form && (form.contains(document.activeElement) || form.querySelector('.is-expanded'));
    function atEnd() {
        const last = stream.querySelector(':scope > article:last-of-type');
        const bottom = (last || stream).getBoundingClientRect().bottom;
        return bottom>=0 && bottom<=innerHeight+28;
    }
    function offer(text,fetchPage = false) {
        remote = fetchPage;
        button.textContent = text+' ↓';
        button.hidden = false;
    }
    function dismiss() {
        button.hidden = true;
        remote = false;
        unseen = null;
    }
    function localUrl(value) {
        const url = new URL(value,document.baseURI);
        if (!value || url.origin!==location.origin || url.username || url.password) throw Error();
        return url;
    }
    function reveal(item,focus) {
        if (focus) {
            item.tabIndex = -1;
            item.focus({preventScroll:true});
        }
        item.scrollIntoView({block:item.offsetHeight>innerHeight*.7?'start':'nearest',
            behavior:matchMedia('(prefers-reduced-motion: reduce)').matches?'instant':'smooth'});
    }
    function schedule(ms) {
        clearTimeout(timer);
        if (!paused && !stopped && !sending && !poll && !document.hidden && !remote)
            timer = setTimeout(() => check(false),ms);
    }
    function status(text,kind,next) {
        clearTimeout(clearStatus);
        feedback.replaceChildren(text);
        feedback.dataset.state = kind;
        if (next) {
            const link = document.createElement('a');
            link.href = next;
            link.textContent = meta.view;
            feedback.append(' ',link);
        } else if (kind==='sent') clearStatus=setTimeout(()=>feedback.replaceChildren(),4200);
    }

    // Keep existing cards mounted on the normal append path. This preserves
    // selections, open menus, media playback and unsent edits in the reader.
    function apply(html,mode,anchor='') {
        const template = document.createElement('template');
        template.innerHTML = html;
        const fresh = template.content.firstElementChild;
        if (!fresh?.matches('.cx-stream') || fresh.dataset.watch!==meta.watch ||
            fresh.nextElementSibling || fresh.querySelector('script,base')) throw Error();
        const moved = fresh.dataset.page!==meta.page;
        const old = entries(stream);
        const rows = entries(fresh);
        const ids = new Set(old.map(el=>el.id));
        const added = rows.filter(el=>!ids.has(el.id));
        if (anchor && !rows.some(el=>el.id===anchor)) throw Error();
        const automatic = mode==='auto';
        const busy = editing() || document.querySelector('dialog[open],.cx-stream details[open],.topic-choice[aria-busy]') ||
            window.getSelection()?.isCollapsed===false;
        const follow = atEnd() && !busy;
        const append = !moved && old.every((el,i)=>rows[i]?.id===el.id);
        if (automatic && !append && (!follow || meta.page!==meta.pages)) {
            offer(meta.update,true);
            return;
        }
        const address = localUrl(fresh.dataset.address);
        if (anchor) address.hash = anchor;
        if (anchor || moved) history.replaceState(history.state,'',address);
        const pin = form && (editing() || mode==='draft') && form.getBoundingClientRect().top<innerHeight;
        const top = pin && form.getBoundingClientRect().top;
        if (append) {
            const tail = old.at(-1);
            if (tail) tail.after(...added);
            else stream.prepend(...added);
        } else stream.replaceChildren(...fresh.childNodes);
        Object.assign(meta,fresh.dataset);
        const count = document.querySelector('.topic-meta [data-reply-count]');
        if (count && meta.replies) count.textContent = meta.replies;
        stream.dispatchEvent(new Event('cx:discussion',{bubbles:true}));
        for (const card of added) {
            card.classList.add('cx-arrived');
            setTimeout(()=>card.classList.remove('cx-arrived'),2600);
        }
        if (pin) window.scrollBy({top:form.getBoundingClientRect().top-top,behavior:'instant'});
        const target = anchor ? rows.find(el=>el.id===anchor) : added[0];
        if (mode==='draft' || (automatic && !follow)) {
            unseen = unseen?.isConnected ? unseen : target;
            if (unseen) offer(meta.update);
        } else {
            dismiss();
            if (target) reveal(target,!automatic);
        }
    }

    async function fetchUpdate(url,load,signal) {
        const headers = {'X-CommunityEx-Watch':meta.watch,'X-CommunityEx-After':meta.latest};
        if (load) headers['X-CommunityEx-Load']=load;
        else if (receipt && !unseen && !remote) headers['X-CommunityEx-Viewed']='1';
        const response = await fetch(url,{headers,signal,credentials:'same-origin',mode:'same-origin',
            redirect:'error',cache:'no-store'});
        if ([401,403,404,410].includes(response.status)) stopped=true;
        if (response.ok && !signal.aborted) syncLock(response.headers.get('X-CommunityEx-Topic-Locked'));
        if (response.status===204) return null;
        if (!response.ok || !response.headers.get('content-type')?.startsWith('application/json')) throw Error();
        return response.json();
    }
    async function check(explicit) {
        if (poll || sending || paused || stopped || document.hidden) return;
        const job = poll = new AbortController();
        const timeout = setTimeout(()=>job.abort(),20000);
        button.disabled = true;
        const current = () => poll===job && !job.signal.aborted && !document.hidden && !paused;
        try {
            if (!explicit) {
                const result = await fetchUpdate(location.href,'',job.signal);
                if (!current()) return;
                failures = 0;
                if (!result) {
                    if (!unseen) receipt=false;
                    return;
                }
                if (result.page!==Number(meta.page) && (meta.page!==meta.pages || !atEnd() || editing())) {
                    offer(meta.update,true);
                    return;
                }
            }
            const background = !explicit && (!atEnd() || editing());
            const result = await fetchUpdate(location.href,background?'background':'1',job.signal);
            if (!current()) return;
            if (!result) { dismiss(); return; }
            if (typeof result.html!=='string') throw Error();
            apply(result.html,explicit?'jump':'auto');
            receipt = background;
            failures = 0;
        } catch {
            if (poll!==job) return;
            if (stopped) dismiss();
            else if (!document.hidden && !paused) {
                failures++;
                if (explicit) offer(meta.again,true);
            }
        } finally {
            clearTimeout(timeout);
            if (poll===job) {
                poll = null;
                button.disabled = false;
                schedule(Math.min(120000,delay*2**Math.min(failures,4)));
            }
        }
    }
    function pausePoll() {
        clearTimeout(timer);
        poll?.abort();
        poll = null;
        button.disabled = false;
    }
    function viewed() {
        if (button.hidden || remote || !unseen || document.hidden || editing() || !atEnd()) return;
        dismiss();
        if (receipt) schedule(300);
    }
    button.addEventListener('click',() => {
        if (remote) { check(true); return; }
        if (unseen?.isConnected) reveal(unseen,true);
        dismiss();
        if (receipt) schedule(300);
    });
    window.addEventListener('scroll',viewed,{passive:true});
    document.addEventListener('visibilitychange',() => {
        if (document.hidden) pausePoll();
        else schedule(900);
    });
    window.addEventListener('pagehide',() => { paused=true; pausePoll(); });
    window.addEventListener('pageshow',e => { if (e.persisted) { paused=false; schedule(900); } });
    schedule(delay);

    if (!submit || !form.querySelector('textarea[name=body]')) return;
    const endpoint = localUrl(form.getAttribute('action'));
    form.dataset.liveReply='1';
    form.append(feedback);
    // Listen after validation and the chunk uploader. Its final requestSubmit
    // is the only submit that carries the completed attachment references.
    document.addEventListener('submit',async event => {
        if (event.target!==form || event.defaultPrevented) return;
        event.preventDefault();
        if (sending || lockChanged) return;
        sending = true;
        pausePoll();
        const data = new FormData(form);
        const image = !!data.get('sample_image[]')?.name;
        if (image) data.set('sample_image_expected','1');
        const body = form.querySelector('textarea[name=body]');
        const unchanged = () => body.value===data.get('body');
        const job = new AbortController();
        const timeout = setTimeout(()=>job.abort(),90000);
        let accepted = false, next, error = meta.failure;
        form.setAttribute('aria-busy','true');
        submit.disabled = true;
        form.dispatchEvent(new Event('cx:reply-sending'));
        feedback.replaceChildren();
        try {
            const response = await fetch(endpoint,{method:'POST',body:data,credentials:'same-origin',
                mode:'same-origin',redirect:'error',cache:'no-store',signal:job.signal,
                headers:{'X-CommunityEx-Reply':meta.watch}});
            if (!response.headers.get('content-type')?.startsWith('application/json')) throw Error();
            const result = await response.json();
            if (!response.ok) {
                if (typeof result.error==='string' && result.error) error=result.error;
                throw Error();
            }
            if (typeof result.pending==='string' && result.pending) {
                accepted=true;
                status(result.pending,'pending');
                return;
            }
            next = localUrl(result.next);
            if (!/^#(?:post|message)-[1-9]\d*$/.test(next.hash)) throw Error();
            // Never replay a committed POST, even if the subsequent read fails.
            accepted = true;
            const page = await fetchUpdate(next,'posted',job.signal);
            if (typeof page?.html!=='string') throw Error();
            apply(page.html,unchanged()?'sent':'draft',next.hash.slice(1));
            status(meta.sent,'sent');
            receipt=false;
        } catch {
            if (accepted) status(meta.sent,'sent',next);
            else status(error,'error');
        } finally {
            clearTimeout(timeout);
            const detail = {unchanged:unchanged(),image};
            if (accepted && detail.unchanged && !form.querySelector('[data-composer].is-interactive')) body.value='';
            form.removeAttribute('aria-busy');
            submit.disabled = lockChanged;
            form.dispatchEvent(new CustomEvent(accepted?'cx:reply-sent':'cx:reply-failed',{detail}));
            sending = false;
            schedule(delay);
        }
    });
})();
// Measure the actual translated links, account controls and artwork together.
// Delegate to the page so newly arrived replies also work. If the server
// cannot confirm a change, leave the original state and draft untouched.
;(() => {
    if (!window.fetch || !window.AbortController || !document.querySelector('.topic-meta')) return;
    document.addEventListener('submit', async event => {
        const form = event.target;
        if (event.defaultPrevented || !form.matches('form.topic-choice')) return;
        // The hidden field named "action" shadows the form's action property.
        const endpoint = new URL(form.getAttribute('action'),document.baseURI);
        if (endpoint.origin !== location.origin) return;
        event.preventDefault();
        if (form.hasAttribute('aria-busy')) return;
        const button = form.querySelector('button');
        const status = form.querySelector('[role=status]');
        const data = new FormData(form);
        const want = button.getAttribute('aria-pressed') !== 'true';
        data.set('set_to',want?'1':'0');
        form.setAttribute('aria-busy','true');
        button.setAttribute('aria-disabled','true');
        status.textContent = '';
        const controller = new AbortController();
        const timeout = setTimeout(() => controller.abort(),15000);
        try {
            const response = await fetch(endpoint,{
                method:'POST', body:data, credentials:'same-origin', mode:'same-origin',
                redirect:'error', signal:controller.signal, headers:{'X-CommunityEx-Choice':'1'}
            });
            if (!response.ok || !response.headers.get('content-type')?.startsWith('application/json')) throw Error();
            const result = await response.json();
            if (result.action!==data.get('action') || String(result.id)!==data.get('id') || typeof result.active!=='boolean') throw Error();
            if (!form.isConnected) return;
            if (result.action==='like') {
                const bar = form.closest('.postbar');
                const counts = document.createDocumentFragment();
                for (const text of result.reactions) {
                    const badge = document.createElement('span');
                    badge.className = 'badge reaction-total';
                    badge.textContent = text;
                    counts.append(badge);
                }
                bar.querySelectorAll(':scope > .reaction-total').forEach(b => b.remove());
                bar.prepend(counts);
            }
            const label = result.active ? button.dataset.on : button.dataset.off;
            button.setAttribute('aria-pressed',String(result.active));
            button.lastChild.textContent = label;
        } catch {
            status.textContent = status.dataset.error;
        } finally {
            clearTimeout(timeout);
            button.removeAttribute('aria-disabled');
            form.removeAttribute('aria-busy');
        }
    });
})();

// Reuse the server-rendered links so menu audiences and keyboard order agree.


// Filter only the display. Submit every selected group, including hidden rows.
;(() => {
    const filter = document.querySelector('.forum-permission-editor .forum-filter');
    if (!filter) return;
    const form = filter.closest('form');
    const search = filter.querySelector('[type=search]');
    const only = filter.querySelector('[type=checkbox]');
    const status = filter.querySelector('[role=status]');
    const rows = Array.from(form.querySelectorAll('#forum-rows tr'), row => ({
        row, text: row.cells[0].textContent.toLowerCase(),
        boxes: Array.from(row.querySelectorAll('input[type=checkbox]'))
    }));
    const counts = Array.from(form.querySelectorAll('[data-rule-count]'));
    function update() {
        const query = search.value.trim().toLowerCase();
        const totals = counts.map(() => 0);
        let shown = 0, selected = 0, hidden = 0;
        rows.forEach(({row, text, boxes}) => {
            let checked = false;
            boxes.forEach((box, i) => {
                if (box.checked) { totals[i]++; checked = true; }
            });
            if (checked) selected++;
            row.hidden = !text.includes(query) || (only.checked && !checked);
            if (!row.hidden) shown++;
            else if (checked) hidden++;
        });
        counts.forEach((label, i) => {
            const active = form.elements.namedItem('access_mode[' + label.dataset.ruleCount + ']').value === 'groups';
            label.textContent = active ? totals[i] + ' selected' : (totals[i] ? totals[i] + ' ignored' : 'Rule above');
            label.classList.toggle('active', active);
        });
        status.textContent = (shown ? shown + ' of ' + rows.length + ' groups' : 'No matching groups') +
            ' · ' + selected + ' checked' + (hidden ? ' (' + hidden + ' hidden by filters)' : '');
    }
    search.addEventListener('input', update);
    search.addEventListener('keydown', event => {
        if (event.key === 'Enter') event.preventDefault();
    });
    filter.querySelector('button').addEventListener('click', () => {
        search.value = '';
        only.checked = false;
        update();
        search.focus();
    });
    form.addEventListener('change', event => {
        update();
        if (event.target.closest('tr[hidden]')) only.focus();
    });
    window.addEventListener('pageshow', update);
    update();
    filter.hidden = false;
})();

// Filter add-ons in place, without reading or replacing their settings forms.
;(() => {
    const filters = document.querySelector('.ax-manage .ax-filters');
    if (!filters) return;
    const search = filters.querySelector('input[type=search]');
    const state = filters.querySelector('[data-ax-state]');
    const area = filters.querySelector('[data-ax-area]');
    const status = filters.querySelector('[role=status]');
    const normalize = text => text.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '');
    const packages = Array.from(filters.parentElement.querySelectorAll('.ax-package'), card => {
        const heading = card.querySelector('.ax-head h2');
        const areas = Array.from(card.querySelectorAll('.ax-places li'), item => item.textContent);
        const text = [card.id.slice(6), heading.textContent, card.querySelector('.ax-description')?.textContent, ...areas];
        return {card, heading, areas, states:card.dataset.axStatus.split(' '), text:normalize(text.join(' '))};
    });
    function update() {
        const terms = normalize(search.value.trim()).split(/\s+/);
        let shown = 0;
        for (const item of packages) {
            item.card.hidden = (state.value && !item.states.includes(state.value)) ||
                (area.value && !item.areas.includes(area.value)) || !terms.every(term => item.text.includes(term));
            if (!item.card.hidden) shown++;
        }
        status.classList.toggle('ax-empty', !shown);
        status.textContent = shown ? shown + ' of ' + packages.length + ' add-ons shown' :
            'No matching add-ons. Try another search or clear filters.';
    }
    function clear() {
        search.value = state.value = area.value = '';
        update();
        search.focus();
    }
    search.addEventListener('input', update);
    state.addEventListener('change', update);
    area.addEventListener('change', update);
    search.addEventListener('keydown', event => {
        if (event.isComposing) return;
        if (event.key === 'Escape') {
            event.preventDefault();
            clear();
        } else if (event.key === 'Enter') {
            event.preventDefault();
            packages.find(item => !item.card.hidden)?.heading.focus();
        }
    });
    filters.querySelector('button').addEventListener('click', clear);
    function restore() {
        update();
        // A package link or form redirect takes priority over restored filters.
        const target = packages.find(item => '#' + item.card.id === location.hash);
        if (target?.card.hidden) {
            search.value = state.value = area.value = '';
            update();
            target.card.scrollIntoView();
        }
    }
    filters.hidden = false;
    restore();
    window.addEventListener('pageshow', restore);
    window.addEventListener('hashchange', restore);
})();


// Keep the same search field and the same permitted links on compact screens.



// Clearing a phrase never submits a search or changes the selected filters.
function cxClearControls() {
document.querySelectorAll('.topic-search [data-clear-query]').forEach(button => {
    const input = button.form.elements.namedItem('q');
    const sync = () => { button.hidden = !input.value; };
    const clear = () => {
        input.value = '';
        input.dispatchEvent(new Event('input', {bubbles:true}));
        input.focus();
    };
    button.addEventListener('click', clear);
    input.addEventListener('input', sync);
    input.addEventListener('keydown', event => {
        if (event.key !== 'Escape' || event.isComposing || !input.value) return;
        event.preventDefault();
        clear();
    });
    window.addEventListener('pageshow', sync,{once:true,signal:cxListScope.signal});
    sync();
});
}
cxClearControls();

let cxNavScope;
function cxBindNavigation() {
    cxNavScope?.abort();
    cxNavScope=new AbortController();
    const {signal}=cxNavScope;
(() => {
    const mast = document.querySelector('header .mast[data-menu-label]');
    const nav = mast?.querySelector('nav.tabs');
    if (!nav || !nav.children.length) return;
    const toggle = document.createElement('button');
    toggle.type = 'button';
    toggle.className = 'nav-toggle';
    toggle.textContent = mast.dataset.menuLabel;
    toggle.hidden = true;
    nav.id = 'site-navigation';
    toggle.setAttribute('aria-controls', nav.id);
    nav.before(toggle);

    const compact = () => mast.dataset.nav === 'compact';
    const smallScreen = matchMedia('(max-width: 900px)');
    const searchBox = document.getElementById('forum-search');
    const fullHint = searchBox?.placeholder;
    const setOpen = open => {
        toggle.setAttribute('aria-expanded', String(open));
        if (!open) nav.querySelectorAll('details[open]').forEach(item => item.open = false);
    };
    const position = item => {
        delete item.dataset.align;
        if (compact() || !item.open) return;
        const rect = item.querySelector('.card')?.getBoundingClientRect();
        if (rect?.right > document.documentElement.clientWidth - 8) item.dataset.align = 'right';
        else if (rect?.left < 8) item.dataset.align = 'left';
    };
    const fit = () => {
        const wasCompact = compact();
        const focused = document.activeElement;
        const small = smallScreen.matches;
        const crowded = () => nav.scrollWidth > nav.clientWidth + 1 ||
            mast.scrollWidth > mast.clientWidth + 1;
        if (!small) {
            mast.dataset.nav = 'bar';
            // Give longer menus their own row before hiding the links.
            if (crowded()) mast.dataset.nav = 'rail';
        }
        const fold = small || crowded();
        if (fold) mast.dataset.nav = 'compact';
        toggle.hidden = !fold;
        if (wasCompact !== fold || !toggle.hasAttribute('aria-expanded')) {
            setOpen(fold && nav.contains(focused));
            if (!fold && focused === toggle) nav.querySelector('a,summary')?.focus();
        }
        nav.querySelectorAll('details[open]').forEach(position);
        if (searchBox?.dataset.short) {
            const hint = searchBox.clientWidth < 150 ? searchBox.dataset.short : fullHint;
            if (searchBox.placeholder !== hint) searchBox.placeholder = hint;
        }
    };
    toggle.addEventListener('click', () => setOpen(toggle.getAttribute('aria-expanded') !== 'true'));
    nav.querySelectorAll('details').forEach(item => item.addEventListener('toggle', () => position(item)));
    document.addEventListener('click', event => {
        if (event.target !== toggle && (!nav.contains(event.target) || event.target.closest('a'))) setOpen(false);
    },{signal});
    document.addEventListener('focusin', event => {
        if (event.target !== toggle && !nav.contains(event.target)) setOpen(false);
    },{signal});
    // Let the first Escape close an open submenu and the next close the list.
    mast.addEventListener('keydown', event => {
        if (event.key !== 'Escape' || !compact() || event.target.closest('details[open]')) return;
        if (toggle.getAttribute('aria-expanded') === 'true') {
            setOpen(false);
            toggle.focus();
        }
    });
    fit();
    // Changing the menu layout also resizes the header. Batch those changes
    // outside ResizeObserver delivery, even when the fonts finish loading.
    let fitPending = false;
    const scheduleFit = () => {
        if (fitPending) return;
        fitPending = true;
        requestAnimationFrame(() => {
            fitPending = false;
            fit();
        });
    };
    window.addEventListener('resize', scheduleFit,{signal});
    // Switch navigation before the first narrow frame can stretch the page.
    smallScreen.addEventListener('change', fit,{signal});
    document.fonts?.ready.then(scheduleFit);
    if ('ResizeObserver' in window) {
        const observer = new ResizeObserver(scheduleFit);
        [mast, mast.querySelector('.brand'), mast.querySelector('.userbar'), searchBox].forEach(el => {
            if (el) observer.observe(el);
        });
        signal.addEventListener("abort",()=>observer.disconnect(),{once:true});
    }
})();
;(() => {
    const mast = document.querySelector('header .mast[data-menu-label]');
    const nav = mast?.querySelector('#site-navigation');
    const toggle = mast?.querySelector('.nav-toggle');
    if (!nav || !toggle) return;
    const menu = mast.querySelector('.menu');
    const bar = mast.querySelector('.userbar');
    const trailSearch = document.querySelector('.trail .search');
    if (trailSearch && mast.querySelector('.brand') && bar) {
        const original = trailSearch.parentElement;
        const narrow = matchMedia('(max-width:700px)');
        const position = () => {
            const focused = trailSearch.contains(document.activeElement) ? document.activeElement : null;
            if (narrow.matches) bar.before(trailSearch);
            else original.append(trailSearch);
            focused?.focus({preventScroll:true});
        };
        narrow.addEventListener('change', position,{signal});
        if (narrow.matches) position();
    }

    // The standard destinations have server-rendered current markers. A custom
    // link or item under More can also point directly to the current document.
    if (!nav.querySelector('[aria-current]')) {
        const item = Array.from(nav.querySelectorAll('a')).find(link =>
            link.origin === location.origin && link.pathname === location.pathname &&
            link.search === location.search && !link.hash);
        item?.setAttribute('aria-current', 'page');
    }
    toggle.addEventListener('keydown', event => {
        if (!['ArrowDown','ArrowUp'].includes(event.key)) return;
        event.preventDefault();
        if (toggle.getAttribute('aria-expanded') !== 'true') toggle.click();
        const items = nav.querySelectorAll(':scope > a,:scope > details > summary');
        items[event.key === 'ArrowUp' ? items.length - 1 : 0]?.focus();
    });
    nav.addEventListener('focusin', event => {
        nav.querySelectorAll('.drop[open]').forEach(item => {
            if (!item.contains(event.target)) item.open = false;
        });
    });
    if (!menu) return;
    const summary = menu.querySelector('summary');
    menu.addEventListener('keydown', event => {
        if (event.key === 'Escape' && menu.open) {
            menu.open = false;
            summary.focus();
        } else if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            menu.open = true;
            const items = [...menu.querySelectorAll('.panel a,.panel button')].filter(el => el.getClientRects().length);
            const i = items.indexOf(event.target);
            items[event.key === 'ArrowDown' ? (i+1)%items.length : i <= 0 ? items.length - 1 : i - 1]?.focus();
        }
    });
    document.addEventListener('focusin', event => {
        if (menu.open && !menu.contains(event.target)) menu.open = false;
    },{signal});
})();
}
cxBindNavigation();
function cxBindListing() {
    cxListScope.abort();
    cxListScope=new AbortController();
    cxImageFallback();
    cxUi=cxLabelsFor(root);
    cxFoldControls();
    cxClearControls();
}

// Refresh a server-rendered listing. Only explicitly supported views participate.
// The server still resolves the viewer, permissions, page boundaries and filters.
;(() => {
    const main = document.querySelector('main#main');
    const base = document.currentScript?.src && new URL('./',document.currentScript.src);
    if (!main || !base || base.origin !== location.origin || !window.fetch || !window.AbortController ||
        !window.DOMParser || !HTMLFormElement.prototype.requestSubmit) return;
    const route = doc => doc.body.dataset.cxPage || doc.querySelector('main#main')?.dataset.cxPage;
    const page = route(document);
    if (!page) return;
    const listings = ['home','board','activity','leaderboard','search','blogs','downloads','gallery','shop','members'];
    const browse = listings.includes(page) && (page !== 'downloads' || !!main.querySelector('form.filters'));
    const filter = f => browse && f?.matches('form.filters') && main.contains(f) && f.method === 'get' &&
        f.elements.namedItem('p')?.value === page;
    const picker = f => f?.matches('footer form.theme-picker') && f.method === 'post' &&
        ['language-pick','theme-pick'].includes(f.elements.namedItem('action')?.value);
    const local = u => u.origin === base.origin && u.pathname.startsWith(base.pathname) && !u.username && !u.password;
    const options = {mode:'same-origin',credentials:'same-origin',cache:'no-store',redirect:'error'};
    const status = document.createElement('span');
    status.className = 'cx-filter-status';
    status.setAttribute('role','status');
    document.body.append(status);
    let controller, timer, picking=false, current=location.href;
    const busy = value => {
        if (value) main.setAttribute('aria-busy','true');
        else main.removeAttribute('aria-busy');
        document.body.classList.toggle('cx-refreshing',value);
    };
    function cancel() {
        clearTimeout(timer);
        controller?.abort();
        controller=null;
        busy(false);
    }
    function animate(el) {
        if (el?.animate && !matchMedia('(prefers-reduced-motion: reduce)').matches)
            el.animate([{opacity:.65,transform:'translateY(3px)'},{opacity:1,transform:'none'}],
                       {duration:160,easing:'ease-out'});
    }
    const guarded = node => node.querySelector('textarea,input[type=file],input[type=password],[contenteditable=true],.cx-stream,[data-composer],script,iframe,object,embed');
    const themeLink = doc => doc.head.querySelector('link[rel=stylesheet][href*="p=theme-css"]');
    function syncAppearance(doc) {
        const prev=themeLink(document), next=themeLink(doc);
        if (next) {
            const url=new URL(next.getAttribute('href'),location.href);
            if (!local(url) || url.searchParams.get('p')!=='theme-css') throw Error();
            if (prev) prev.replaceWith(next);
            else document.head.querySelector('link[href*="panels.css"]')?.after(next);
        } else prev?.remove();
        for (const name of ['lang','dir','data-layout','data-theme','data-night','data-exchange','data-cx-labels']) {
            const value=doc.documentElement.getAttribute(name);
            if (value===null) root.removeAttribute(name);
            else root.setAttribute(name,value);
        }
        cxColorPreference();
        const header=doc.querySelector('body > header');
        const trail=doc.querySelector('body > .trail');
        document.querySelector('body > .trail')?.remove();
        document.querySelector('body > header').replaceWith(header);
        if (trail) header.after(trail);
        document.querySelector('body > .ribbon')?.remove();
        const ribbon=doc.querySelector('body > .ribbon');
        if (ribbon) header.before(ribbon);
        for (const selector of ['.skip','.demo-banner']) {
            const updated=doc.querySelector('body > '+selector);
            if (updated) document.querySelector('body > '+selector)?.replaceWith(updated);
        }
        cxBindNavigation();
        const foot=document.querySelector('body > footer'), fresh=doc.querySelector('body > footer');
        if (!foot || !fresh) return;
        // Keep the demo theme selector and its tab-local choices connected.
        const old=foot.querySelector('select[name=choice]'), nextSelect=fresh.querySelector('select[name=choice]');
        if (old && nextSelect) {
            const live=old.form, source=nextSelect.form;
            for(const opt of old.options) if (opt.value.startsWith('cx-')) nextSelect.append(opt.cloneNode(true));
            const selected=old.value.startsWith('cx-') ? old.value : nextSelect.value;
            old.replaceChildren(...nextSelect.childNodes);
            old.value=selected;
            nextSelect.replaceWith(old);
            live.replaceChildren(...source.childNodes);
            source.replaceWith(live);
        }
        foot.replaceChildren(...fresh.childNodes);
    }
    function syncLocation(doc) {
        const selector='header .userbar [data-page-edit]';
        const edit=document.querySelector(selector), updated=doc.querySelector(selector);
        if (edit && updated) edit.replaceWith(updated);
        else if (edit) edit.remove();
        const next=doc.querySelector('header a.signin');
        if (next) document.querySelector('header a.signin')?.setAttribute('href',next.getAttribute('href'));
        const search=doc.querySelector('#forum-search'), original=document.querySelector('#forum-search');
        if (search && original && document.activeElement!==original) original.value=search.value;
        const trail=doc.querySelector('.trail > .wrap'), live=document.querySelector('.trail > .wrap');
        if (live && trail) {
            const kept=live.querySelector('.search');
            trail.querySelector('.search')?.remove();
            live.replaceChildren(...trail.childNodes);
            if (kept) live.append(kept);
        }
        for (const f of document.querySelectorAll('footer form.theme-picker')) {
            const name=f.elements.namedItem('action')?.value;
            if (!picker(f)) continue;
            const fresh=doc.querySelector('footer input[name=action][value="'+name+'"]')?.form;
            if (!fresh) continue;
            f.querySelectorAll('input[name^="back["]').forEach(input=>input.remove());
            for (const input of fresh.querySelectorAll('input[name^="back["]')) f.append(input);
        }
    }
    function safeListing(doc) {
        const proposed=doc.querySelector('main#main');
        return proposed && route(doc)===page && !guarded(proposed) && !guarded(main) &&
            !doc.querySelector('base') && !!document.querySelector('header .signin')===!!doc.querySelector('header .signin');
    }
    // A challenge or other intermediary may have delivered the current
    // document via POST. Reloading would replay that POST to a read-only
    // route. Use a fresh GET and avoid a fragment-only navigation.
    function revisit() {
        const url=new URL(location.href);
        url.hash='';
        location.replace(url.href);
    }
    const canReplace=()=>{
        const editor=document.querySelector('body > dialog[data-page-drawer][open]');
        return !editor || editor.dispatchEvent(new Event('cx-before-listing-change',{cancelable:true}));
    };
    document.addEventListener('cx-page-editing',cancel);
    async function update(url, mode, trigger) {
        if (!local(url) || (picking && mode!=='pick')) return;
        cancel();
        if (!canReplace()) {
            if (mode==='pop') history.pushState({cxView:page},'',current);
            else if (trigger?.matches('form.filters')) trigger.reset();
            return;
        }
        const request=controller=new AbortController();
        const timeout=setTimeout(()=>request.abort(),15000);
        const focus=document.activeElement;
        const field=focus?.name, expanded=main.querySelector('.topic-search details')?.open;
        const period=trigger?.closest('nav.download-periods') || page==='home';
        busy(true);
        status.textContent='';
        try {
            const result=await fetch(url,{...options,signal:request.signal});
            if (!result.ok || !result.headers.get('content-type')?.startsWith('text/html')) throw Error();
            const doc=new DOMParser().parseFromString(await result.text(),'text/html');
            if (controller!==request) return;
            const fresh=doc.querySelector('main#main');
            const partial=period && mode!=='pick' && page!=='downloads';
            const panel=main.querySelector('#top-downloads'), replacement=fresh?.querySelector('#top-downloads');
            if (partial && (!panel || !replacement || guarded(replacement) || route(doc)!==page)) throw Error();
            if (!partial && !safeListing(doc)) throw Error();
            if (mode!=='pick' && (doc.documentElement.lang!==root.lang ||
                doc.documentElement.dataset.layout!==root.dataset.layout)) throw Error();
            if (mode==='push' && url.href!==location.href) history.pushState({cxView:page},'',url);
            current=location.href;
            const keepFocus=focus===document.activeElement;
            const isFooter=focus?.closest('footer');
            const distance=isFooter?document.documentElement.scrollHeight-scrollY:0;
            document.title=doc.title;
            if (mode==='pick') syncAppearance(doc);
            else syncLocation(doc);
            if (partial) {
                panel.replaceWith(replacement);
                const form=main.querySelector('form.filters');
                if (page==='board' && filter(form)) {
                    form.elements.namedItem('period')?.remove();
                    const incoming=fresh.querySelector('form.filters input[name=period]');
                    if (incoming) form.append(incoming);
                    const jumps=fresh.querySelectorAll('nav > .pagejump');
                    main.querySelectorAll('nav > .pagejump').forEach((jump,i)=>{
                        if (jumps[i]) jump.parentElement.replaceWith(jumps[i].parentElement);
                    });
                }
            }
            else {
                main.replaceChildren(...fresh.childNodes);
                if (expanded && main.querySelector('.topic-search details')) main.querySelector('.topic-search details').open=true;
                cxBindListing();
            }
            let active;
            if (field && keepFocus && (isFooter || focus?.form?.matches('.filters')))
                active=[...(isFooter?document:main).querySelectorAll(isFooter?'footer select':'.filters [name]')].find(el=>el.name===field);
            if (!active && trigger && keepFocus) active=Array.from(main.querySelectorAll('a[href]')).find(a=>a.href===url.href);
            active?.focus({preventScroll:true});
            if (isFooter) scrollTo({top:document.documentElement.scrollHeight-distance,behavior:'instant'});
            if (period && mode==='push') main.querySelector('#top-downloads')?.scrollIntoView({block:'nearest',behavior:'instant'});
            animate(period && mode!=='pick'?main.querySelector('#top-downloads'):main);
            const heading=main.querySelector('.query-info strong, h1, h2');
            status.textContent=(heading?.textContent || doc.title).trim();
        } catch {
            if (controller!==request) return;
            if (mode==='pick' || mode==='pop') revisit();
            else location.assign(url.href);
        } finally {
            clearTimeout(timeout);
            if (controller===request) {controller=null;busy(false);}
        }
    }
    async function choose(form) {
        if (picking) return;
        if (!canReplace()) {form.reset();return;}
        const url=new URL(form.getAttribute('action')||location.href,document.baseURI);
        if (!local(url)) return;
        cancel();
        const body=new FormData(form), inputs=[...document.querySelectorAll('footer form.theme-picker select,footer form.theme-picker button')];
        picking=true;
        inputs.forEach(input=>input.disabled=true);
        form.setAttribute('aria-busy','true');
        const timeout=new AbortController(), stop=setTimeout(()=>timeout.abort(),15000);
        busy(true);
        try {
            const result=await fetch(url,{...options,method:'POST',body,headers:{'X-CommunityEx-Pick':'1'},signal:timeout.signal});
            if (!result.ok || (await result.json()).ok!==true) throw Error();
            // Editors, calls and specialized themes manage their own live state.
            // Keep drafts and selected files until the user chooses to navigate.
            if (main.querySelector('textarea,input[type=file],[contenteditable=true],input[type=password]') &&
                [...main.querySelectorAll('textarea,input[type=file],[contenteditable=true],input[type=password]')].some(el=>
                    el.isContentEditable ? el.textContent.trim() : el.value!==el.defaultValue || el.files?.length)) {
                form.classList.add('cx-pick-saved');
                return;
            }
            if (!browse || guarded(main) || root.dataset.cxSkin || main.querySelector('.cx-feature') ||
                document.querySelector('body > dialog[data-page-drawer]') ||
                document.querySelector('body > header script')) { revisit(); return; }
            await update(new URL(location.href),'pick');
        } catch {
            form.classList.add('cx-pick-retry');
            form.querySelector('button')?.removeAttribute('hidden');
        } finally {
            picking=false;
            form.removeAttribute('aria-busy');
            clearTimeout(stop);
            inputs.forEach(input=>input.disabled=false);
            busy(false);
        }
    }
    document.addEventListener('change',e=>{
        const el=e.target, f=el.form;
        if (!el.matches('select:not([multiple])') || !f || picking || e.defaultPrevented) return;
        if (picker(f)) {
            f.classList.remove('cx-pick-retry','cx-pick-saved');
            f.requestSubmit();
        } else if (filter(f)) {
            cancel();
            timer=setTimeout(()=>{
                if (!f.isConnected) return;
                // A topic field and its search value are one optional filter.
                // Let the visitor finish entering or clearing both halves.
                const field=f.elements.namedItem('topic_field');
                const value=f.elements.namedItem('field_value');
                if (field && value && Boolean(field.value)!==Boolean(value.value.trim())) return;
                if (f.checkValidity()) f.requestSubmit();
            },180);
        }
    });
    document.addEventListener('input',e=>{
        if (!picking && e.target.matches('input') && filter(e.target.form)) cancel();
    });
    document.addEventListener('submit',e=>{
        const f=e.target;
        if (e.defaultPrevented) return;
        if (picker(f)) {
            if (f.classList.contains('cx-pick-retry')) return;
            e.preventDefault();
            choose(f);
        } else if (filter(f) && !guarded(main)) {
            const url=new URL(f.getAttribute('action')||location.href,document.baseURI);
            if(!local(url)) return;
            e.preventDefault();
            const params=new URLSearchParams(new FormData(f));
            const path=f.elements.namedItem('category')?.selectedOptions?.[0]?.dataset.cxPath;
            if (path && (page==='downloads' || page==='blogs') && !params.has('id') &&
                path.startsWith(base.pathname+page+'/')) {
                const dest=new URL(path,base);
                if (local(dest) && dest.pathname===path) {
                    url.pathname=dest.pathname;
                    params.delete('p');
                    params.delete('category');
                    if (!params.get('q')) params.delete('q');
                    if (page==='downloads') {
                        if (params.get('sort')==='updated') params.delete('sort');
                        if (params.get('per_page')==='20') params.delete('per_page');
                    }
                }
            }
            url.search=params.toString();
            url.hash='';
            update(url,'push',f);
        }
    });
    if (browse) {
        main.addEventListener('click',e=>{
            if (e.defaultPrevented || e.button!==0 || e.ctrlKey || e.metaKey || e.altKey || e.shiftKey || picking) return;
            const a=e.target.closest('a[href]');
            if (!a || a.target || a.hasAttribute('download')) return;
            const u=new URL(a.href);
            if (!local(u)) return;
            const period=a.closest('nav.download-periods') && u.hash==='#top-downloads';
            const tab=(page==='activity' && a.closest('.tools.filters')) ||
                (page==='leaderboard' && a.closest('nav.tools')) ||
                (page==='gallery' && a.closest('.ga-tabs') && !u.searchParams.get('p')?.includes('review') && !guarded(main));
            if (!period && !tab) return;
            e.preventDefault();
            update(u,'push',a);
        });
        window.addEventListener('popstate',()=>{
            if (current.split('#')[0]===location.href.split('#')[0]) {current=location.href;return;}
            update(new URL(location.href),'pop');
        });
    }
    window.addEventListener('pagehide',cancel);
})();

// Dragging is optional. With scripts disabled, move buttons and the position
// picker still work. Only handles capture pointers so touch scrolling is native.
function cxLayoutSort(root,signal,endpoint) {
    if (!root || !window.PointerEvent || !window.fetch || !window.DOMParser) return;
    const all=(selector,parent=root)=>Array.from(parent.querySelectorAll(selector));
    const status=message=>{root.querySelector('[data-layout-status]').textContent=message;};
    const order=(parent=root)=>JSON.stringify(Object.fromEntries(all('[data-layout-slot]',parent).map(slot=>
        [slot.dataset.layoutSlot,all(':scope > [data-layout-item]',slot).map(row=>Number(row.dataset.layoutItem))])));
    const menu=root.hasAttribute('data-menu-sort');
    const noun=menu?'Menu':'Block';
    let drag=null, pending=false, frame=0;
    root.classList.add('can-drag');
    async function save(before) {
        const form=root.querySelector('form.layout-order-form');
        const current=order();
        if (before===current) return;
        const editor=menu?document.querySelector('#edit-menu form'):null;
        pending=true;
        root.setAttribute('aria-busy','true');
        root.inert=true;
        status(cxUi('Saving order...'));
        try {
            const data=new FormData(form);
            data.set('order',current);
            const response=await fetch(endpoint || form.getAttribute('action') || './',{method:'POST',body:data,mode:'same-origin',credentials:'same-origin',cache:'no-store'});
            if (!response.ok) throw new Error(menu && response.status===422?'review':'order');
            const page=new DOMParser().parseFromString(await response.text(),'text/html');
            const next=page.querySelector('[data-layout-sort]');
            const nextForm=next?.querySelector('form.layout-order-form');
            const revision=nextForm?.elements.namedItem('revision')?.value;
            if (!revision || revision===data.get('revision') || order(next)!==current ||
                nextForm.elements.namedItem('action').value!==data.get('action') ||
                (nextForm.elements.namedItem('type')?.value??null)!==data.get('type')) throw new Error('confirmation');
            // Replace only the saved list. Keep any unsaved page introduction
            // and move its optimistic concurrency check to the new revision.
            root.replaceChildren(...next.childNodes);
            for (const field of document.querySelectorAll('.layout-admin input[name="revision"]')) {
                if (field.value===data.get('revision')) field.value=revision;
            }
            if (menu) {
                const fresh=page.querySelector('#edit-menu form');
                if (editor && fresh && editor.elements.namedItem('id').value!=='0') {
                    // Keep unsaved label, destination and audience edits.
                    for (const key of ['position','parent','revision']) {
                        const old=editor.elements.namedItem(key);
                        const value=fresh.elements.namedItem(key)?.value;
                        if (!old || value===undefined) continue;
                        if (old.tagName==='SELECT') {
                            const selected=old.value;
                            const untouched=Array.from(old.options).every(o=>o.selected===o.defaultSelected);
                            const source=fresh.elements.namedItem(key);
                            old.replaceChildren(...source.childNodes);
                            old.value=untouched?value:selected;
                        } else {
                            if (old.value===old.defaultValue || key==='revision') old.value=value;
                            old.defaultValue=value;
                        }
                    }
                }
                const tabs=document.querySelector('nav.tabs'), freshTabs=page.querySelector('nav.tabs');
                if (tabs && freshTabs) tabs.replaceChildren(...freshTabs.childNodes);
            }
            status(cxUi(noun+' order saved.'));
            root.dispatchEvent(new CustomEvent('cx-layout-saved',{bubbles:true}));
        } catch (error) {
            // A disconnected browser may have lost only the acknowledgement.
            // Do not retry the POST or assume which version is current.
            const rows=new Map(all('[data-layout-item]').map(row=>[Number(row.dataset.layoutItem),row]));
            const previous=JSON.parse(before);
            for (const slot of all('[data-layout-slot]')) {
                for (const id of previous[slot.dataset.layoutSlot]) slot.append(rows.get(id));
            }
            status(error.message==='review'?'Move refused. Use Edit to review the link audience and parent.':
                'Could not confirm the new order. Reload before making more changes.');
        } finally {
            pending=false;
            root.inert=false;
            root.removeAttribute('aria-busy');
        }
    }
    function clearTarget() {
        drag.space?.remove();
        drag.slot?.classList.remove('is-over');
        drag.mark?.classList.remove('drop-before','drop-after');
        drag.mark=drag.slot=drag.before=null;
    }
    function locate() {
        // Keep the insertion gap under a stationary pointer. Measuring the
        // list after closing it would otherwise make neighboring rows jump.
        if (drag.space?.isConnected) {
            const r=drag.space.getBoundingClientRect();
            if (drag.x>=r.left && drag.x<=r.right && drag.y>=r.top && drag.y<=r.bottom) return;
        }
        clearTarget();
        const hit=document.elementFromPoint(drag.x,drag.y);
        let slot=hit?.closest('[data-layout-slot]') || hit?.closest('.layout-slot')?.querySelector('[data-layout-slot]');
        // Folders travel as a unit. They can never nest inside another one.
        if (slot && menu && drag.row.hasAttribute('data-layout-folder'))
            slot=slot.closest('[data-layout-slot="main"]');
        if (!slot || !root.contains(slot)) return;
        drag.slot=slot;
        slot.classList.add('is-over');
        const rows=all(':scope > [data-layout-item]',slot).filter(row=>row!==drag.row);
        drag.before=rows.find(row=>{
            const box=(row.querySelector(':scope > .menu-link') || row).getBoundingClientRect();
            return drag.y<box.top+box.height/2;
        })||null;
        if (!menu) {
            if (!drag.space) {
                drag.space=document.createElement('li');
                drag.space.className='block-insertion';
                drag.space.setAttribute('aria-hidden','true');
                drag.space.textContent=drag.row.querySelector('.block-info .subject')?.textContent || slot.dataset.drop;
            }
            slot.insertBefore(drag.space,drag.before);
            return;
        }
        drag.mark=drag.before || rows.at(-1);
        drag.mark?.classList.add(drag.before?'drop-before':'drop-after');
    }
    function scroll() {
        frame=0;
        if (!drag?.active) return;
        const area=root.closest('.page-drawer-scroll');
        const box=area?.getBoundingClientRect() || {top:0,bottom:innerHeight};
        const delta=drag.y<box.top+56?-13:drag.y>box.bottom-56?13:0;
        if (!delta) return;
        const old=area?.scrollTop??scrollY;
        (area || window).scrollBy({top:delta,behavior:'instant'});
        if ((area?.scrollTop??scrollY)!==old) {
            locate();
            frame=requestAnimationFrame(scroll);
        }
    }
    function finish(commit=false) {
        if (!drag) return;
        if (commit && drag.active) locate();
        const {id,row,handle,active,slot,before}=drag;
        cancelAnimationFrame(frame);
        frame=0;
        clearTarget();
        row.classList.remove('is-dragging');
        drag=null;
        if (handle.hasPointerCapture(id)) handle.releasePointerCapture(id);
        if (!active) return;
        status('');
        if (!commit || !slot) return;
        const initial=order();
        slot.insertBefore(row,before);
        save(initial);
    }
    root.addEventListener('pointerdown',event=>{
        const handle=event.target.closest('[data-layout-handle]');
        if (!handle || drag || pending || !event.isPrimary || event.button!==0) return;
        event.preventDefault();
        handle.setPointerCapture(event.pointerId);
        drag={handle,id:event.pointerId,row:handle.closest('[data-layout-item]'),x:event.clientX,y:event.clientY};
    },{signal});
    root.addEventListener('pointermove',event=>{
        if (!drag || drag.id!==event.pointerId) return;
        if (!drag.active) {
            if (Math.hypot(drag.x-event.clientX,drag.y-event.clientY)<5) return;
            drag.active=true;
            drag.row.classList.add('is-dragging');
            status(cxUi('Drop to save. Press Escape to cancel.'));
        }
        drag.x=event.clientX;
        drag.y=event.clientY;
        locate();
        if (!frame) frame=requestAnimationFrame(scroll);
    },{signal});
    root.addEventListener('pointerup',event=>{
        if (drag?.id!==event.pointerId) return;
        drag.x=event.clientX;
        drag.y=event.clientY;
        finish(true);
    },{signal});
    for (const name of ['pointercancel','lostpointercapture']) {
        root.addEventListener(name,event=>{ if (drag?.id===event.pointerId) finish(); },{signal});
    }
    window.addEventListener('blur',()=>finish(),{signal});
    document.addEventListener('keydown',event=>{
        if (drag && event.key==='Escape') { event.preventDefault(); finish(); }
    },{signal});
}
cxLayoutSort(document.querySelector('[data-layout-sort]'));

// Mount a draft in the selected slot. Only temporary wrappers are removed on
// teardown; existing article nodes, unsent replies and their listeners survive.
function cxBlockPreview(form,base,panel,signal) {
    const tools=form?.querySelector('[data-preview-tools]');
    if (!tools) return;
    const main=document.querySelector('main#main');
    const field=name=>form.elements.namedItem(name);
    const value=name=>field(name).value;
    const jump=tools.querySelector('[data-preview-jump]');
    const status=tools.querySelector('[data-preview-status]');
    const compact=matchMedia('(max-width:1099.98px)');
    const wrapper=document.createElement('div');
    wrapper.dataset.blockPreview='';
    const badge=document.createElement('strong');
    badge.className='cx-draft-label';
    const body=document.createElement('div');
    body.dataset.blockPreviewBody='';
    body.inert=true;
    const readable=document.createElement('span');
    readable.className='cx-draft-readable';
    readable.setAttribute('role','status');
    wrapper.append(badge,body,readable);
    const observe=new MutationObserver(()=>{readable.textContent=body.innerText;});
    observe.observe(body,{childList:true,subtree:true,characterData:true});
    const back=document.createElement('button');
    back.type='button';
    back.className='primary';
    back.dataset.previewReturn='';
    back.textContent=cxUi('Edit block');
    if (panel) panel.append(back);
    tools.hidden=false;
    const id=value('id');
    const original=panel && Array.from(main.querySelectorAll('[data-page-block]')).find(n=>n.dataset.pageBlock===id);
    const order=tools.dataset.order.split(',');
    const placement=field('placement');
    let undo,slotName,timer,fetching,focusBefore;
    function relocate(parent,node,before=null) {
        if (parent.moveBefore && parent.isConnected && node.isConnected) parent.moveBefore(node,before);
        else parent.insertBefore(node,before);
    }
    function removeDraft() {
        wrapper.remove();
        undo?.();
        undo=null;
        if (original) original.removeAttribute('data-preview-original');
    }
    function mount() {
        removeDraft();
        slotName=placement.value;
        if (!panel) {tools.after(wrapper);return;}
        const start=main.querySelector('template[data-page-start]');
        const end=main.querySelector('template[data-page-end]');
        const core=main.querySelector('template[data-core-start]');
        const tail=main.querySelector('template[data-core-end]');
        if (!start || !end || !core || !tail) {tools.after(wrapper);return;}
        original?.setAttribute('data-preview-original','');
        const shared=['home','board'].includes(value('type'));
        let host;
        if (slotName==='side') {
            host=main.querySelector(shared?':scope > .columns > aside.stack':':scope > .page-layout-grid > aside.stack');
            if (!host) {
                const grid=document.createElement('div');
                grid.className=(shared?'columns':'page-layout-grid')+' page-layout-'+tools.dataset.side;
                const column=document.createElement('div');
                column.className='page-layout-content';
                host=document.createElement('aside');
                host.className='stack';
                grid.append(column,host);
                const home=value('type')==='home';
                const first=home?main.querySelector(':scope > div.stack:not(.page-layout-top,.page-layout-bottom)'):core.nextSibling;
                if (first && first!==tail) {
                    first.before(grid);
                    while (grid.nextSibling && grid.nextSibling!==tail) {
                        relocate(column,grid.nextSibling);
                        if (home) break;
                    }
                } else tail.before(grid);
                undo=()=>{
                    if (grid.parentNode) while (column.firstChild) relocate(grid.parentNode,column.firstChild,grid);
                    grid.remove();
                };
            }
        } else {
            host=main.querySelector(':scope > .page-layout-'+slotName);
            if (!host) {
                host=document.createElement('div');
                host.className='stack page-layout-'+slotName;
                if (slotName==='top') start.after(host); else end.before(host);
                undo=()=>host.remove();
            }
        }
        const index=id==='0'?order.length:order.indexOf(id);
        const next=Array.from(host.children).find(n=>n.dataset.pageBlock ?
            order.indexOf(n.dataset.pageBlock)>=index : slotName==='side');
        host.insertBefore(wrapper,next || null);
    }
    function reveal() {
        if (!wrapper.isConnected) return;
        wrapper.scrollIntoView({block:wrapper.offsetHeight>innerHeight*.65?'start':'center',behavior:'instant'});
    }
    function edit() {
        panel?.classList.remove('is-previewing');
        (focusBefore?.isConnected?focusBefore:jump).focus({preventScroll:true});
    }
    function show() {
        if (panel && compact.matches) {
            focusBefore=document.activeElement;
            panel.classList.add('is-previewing');
            back.focus({preventScroll:true});
        }
        reveal();
    }
    back.addEventListener('click',edit);
    jump.addEventListener('click',show,{signal});
    compact.addEventListener('change',()=>{
        if (!compact.matches && panel?.classList.contains('is-previewing')) edit();
    },{signal});
    function placeholder() {
        const section=document.createElement('section');
        section.className='card pad';
        const title=document.createElement('h2');
        title.textContent=value('title').trim() || field('kind').selectedOptions[0].textContent;
        const hint=document.createElement('div');
        hint.className='muted';
        hint.textContent=['text','html'].includes(value('kind'))?cxUi('Block content'):'…';
        section.append(title,hint);
        body.replaceChildren(section);
    }
    function update(event) {
        const move=slotName!==placement.value;
        if (move) mount();
        badge.textContent=cxUi('Preview')+' · '+placement.selectedOptions[0].textContent;
        clearTimeout(timer);
        fetching?.abort();
        const controller=fetching=new AbortController();
        const current=()=>!signal.aborted && controller===fetching;
        const text=['text','html'].includes(value('kind'));
        status.textContent='';
        if (!event || event.target===field('kind') || (text && !value('body').trim())) placeholder();
        if (move && panel && !compact.matches) reveal();
        if (text && !value('body').trim()) {body.removeAttribute('aria-busy');return;}
        body.setAttribute('aria-busy','true');
        timer=setTimeout(async()=>{
            const data=new FormData(form);
            data.set('action','layout-block-preview');
            try {
                const response=await fetch(base,{method:'POST',body:data,credentials:'same-origin',mode:'same-origin',
                    redirect:'error',cache:'no-store',headers:{Accept:'application/json'},signal:controller.signal});
                if (!current()) return;
                if (!response.ok) throw Object.assign(Error(),{status:response.status});
                const payload=await response.json();
                if (!current() || typeof payload.html!=='string') return;
                // Only the administrator-only renderer returns markup. Never
                // parse a form field, a sign-in page or an error response as HTML.
                const fragment=document.createElement('template');
                fragment.innerHTML=payload.html;
                if (fragment.content.firstElementChild) {
                    body.replaceChildren(fragment.content);
                    if (move && panel && !compact.matches && wrapper.getBoundingClientRect().top>=innerHeight) reveal();
                } else {
                    body.textContent=cxUi('Unavailable');
                }
            } catch(error) {
                if (!current()) return;
                const problem=error.status===403?'Administrator session expired. Sign in to continue editing.':
                    error.status===422 && value('kind')==='html'?'Safe HTML supports paragraphs, headings, lists, quotes and inline formatting. Close paired tags and use quoted HTTPS addresses for links.':'Unavailable';
                status.textContent=cxUi(problem);
                body.textContent=cxUi(problem);
            } finally {if (current()) body.removeAttribute('aria-busy');}
        },event?350:0);
    }
    signal.addEventListener('abort',()=>{
        clearTimeout(timer);
        fetching?.abort();
        observe.disconnect();
        removeDraft();
        back.remove();
        panel?.classList.remove('is-previewing');
    },{once:true});
    form.addEventListener('input',update,{signal});
    form.addEventListener('change',e=>{if (e.target.matches('select')) update(e);},{signal});
    update();
}

const standaloneBlock=document.querySelector('main .admin-main form.layout-editor:has([data-preview-tools])');
if (standaloneBlock && document.currentScript?.src && window.AbortController && window.fetch)
    cxBlockPreview(standaloneBlock,new URL('./',document.currentScript.src),null,new AbortController().signal);

// Only the account menu can open this editor. Every screen and every write
// still goes through the regular server-side administration and CSRF checks.
(() => {
    const panel=document.querySelector('body > dialog[data-page-drawer]');
    if (!panel?.showModal || !document.currentScript?.src || !window.fetch || !window.AbortController) return;
    const base=new URL('./',document.currentScript.src);
    if (base.origin!==location.origin) return;
    const trigger='header .userbar details.menu .panel a[data-page-edit]';
    const view=panel.querySelector('.page-drawer-scroll');
    const tabs=panel.querySelector('.page-drawer-tabs');
    const content=tabs.querySelector('[data-page-content]'), layout=tabs.querySelector('[data-page-layout]');
    const status=panel.querySelector('[data-page-status]');
    const done=panel.querySelector('[data-page-close]');
    let type, label, page, current, pending=false, bindings, summary, dirty, paused;
    const busy=()=>pending || !!view.querySelector('[data-layout-sort][aria-busy=true]');
    // A two-line toolbar can be considerably taller than the one-line dock.
    // Keep the caret clear of the actual obstruction after zoom or rotation.
    const dockScreen=matchMedia('(max-width:1099.98px)');
    function measureDock() {
        const height=panel.open && dockScreen.matches && panel.matches('.is-writing,.is-bar,.is-previewing')
            ?Math.ceil(panel.getBoundingClientRect().height):0;
        document.body.style.setProperty('--cx-editor-dock-height',height+'px');
    }
    if (window.ResizeObserver) new ResizeObserver(measureDock).observe(panel);
    dockScreen.addEventListener('change',measureDock);
    const custom=()=>type.startsWith('page-');
    const target=body=>new URL('?p=layouts&type='+encodeURIComponent(type)+(body?'&content=1':''),base);
    const add=panel.querySelector('[data-page-add]');
    const palette=panel.querySelector('.page-palette');
    const kinds=palette.querySelector('.palette-kinds');
    const back=palette.querySelector('[data-palette-back]');
    const help=palette.querySelector('.palette-status');
    const ghost=palette.querySelector('.palette-ghost');
    const slots=Array.from(palette.querySelectorAll('[data-page-drop]'));
    let moving=null, chosen=null, active=null, paletteScroll=0;
    const toggle=panel.querySelector('[data-page-toggle]');
    const savePage=panel.querySelector('[data-save-article]');
    const main=document.querySelector('main#main');
    const cancelMove=palette.querySelector('[data-move-cancel]');
    let article=null,disposeComposer=null,shift=null,dragFrame=0,focusBlock=null;
    const overview=()=>panel.open && !!view.querySelector('.layout-order-form');
    const blockRows=()=>Array.from(view.querySelectorAll('[data-layout-slot] > [data-layout-item]'));
    const blockId=row=>row.dataset.layoutItem;

    // Only authentication needs a modal dialog. Once authorized, the editor
    // docks to the edge of the page and normal wheel and touch scrolling work.
    function dock(compact) {
        panel.classList.toggle('is-bar',compact);
        toggle.setAttribute('aria-expanded',String(!compact));
        toggle.querySelector('span').textContent=cxUi(compact?'Page settings':'Back to layout');
        if (compact && view.contains(document.activeElement)) toggle.focus({preventScroll:true});
    }
    toggle.addEventListener('click',()=>{
        if (busy() || !overview()) return;
        const open=panel.classList.contains('is-bar');
        dock(!open);
        if (open) view.focus({preventScroll:true});
    });
    savePage.addEventListener('click',()=>{
        if (article && !busy()) view.querySelector('form').requestSubmit();
    });
    function leaveArticle(keep=false) {
        if (article) {
            view.replaceWith(article);
            palette.before(view);
            article=null;
            view.classList.remove('is-inline-page');
            panel.classList.remove('is-writing');
            savePage.hidden=true;
        }
        if (!keep) {
            disposeComposer?.();
            disposeComposer=null;
        }
    }
    function writeArticle() {
        const original=main.querySelector('article.editorial');
        if (!original) return;
        article=original;
        view.classList.add('is-inline-page');
        panel.classList.add('is-writing');
        measureDock();
        savePage.hidden=false;
        original.replaceWith(view);
        const box=view.querySelector('[data-composer]');
        if (box && window.cxPageComposer) disposeComposer=window.cxPageComposer(box);
        const title=view.querySelector('input[name=title]');
        title?.focus({preventScroll:true});
        // WebKit can drop focus while moving the editor out of the drawer.
        requestAnimationFrame(()=>{
            if (title?.isConnected && document.activeElement===document.body && view.classList.contains('is-inline-page')) {
                title.focus({preventScroll:true});
            }
        });
        const rect=view.getBoundingClientRect();
        if (rect.top<0 || rect.top>innerHeight*.4) view.scrollIntoView({block:'start',behavior:'instant'});
    }
    function removeControls() {
        cancelShift();
        main.querySelectorAll('.cx-block-controls').forEach(el=>el.remove());
        main.querySelectorAll('.cx-editable-block').forEach(el=>el.classList.remove('cx-editable-block','cx-block-saved'));
    }
    function moveAllowed() {
        if (busy() || !overview() || !palette.hidden) return false;
        if (!dirty) return true;
        dock(false);
        message('Save settings before editing blocks.',true);
        dirty.scrollIntoView({block:'nearest'});
        return false;
    }
    function showBlock(id) {
        const el=main.querySelector('.cx-editable-block[data-page-block="'+id+'"]');
        if (!el) return false;
        dock(true);
        el.classList.add('cx-block-saved');
        el.querySelector('[data-page-move]')?.focus({preventScroll:true});
        el.scrollIntoView({block:el.offsetHeight>innerHeight*.65?'start':'center',behavior:'instant'});
        return true;
    }
    function decorate() {
        removeControls();
        if (!overview()) return;
        const rows=new Map(blockRows().map(row=>[blockId(row),row]));
        for (const block of main.querySelectorAll('section[data-page-block]')) {
            const id=block.dataset.pageBlock;
            const row=rows.get(id);
            if (!row || !/^[1-9]\d*$/.test(id)) continue;
            rows.delete(id);
            const name=row.querySelector('.block-info .subject').textContent.trim();
            const controls=document.createElement('div');
            controls.className='cx-block-controls';
            function button(label,caption) {
                const b=document.createElement('button');
                b.type='button';
                b.className='soft';
                b.setAttribute('aria-label',cxUi(label)+' · '+name);
                b.title=cxUi(label);
                b.textContent=caption || cxUi(label);
                controls.append(b);
                return b;
            }
            const handle=button('Move');
            handle.dataset.pageMove=id;
            const buttons=row.querySelectorAll('.block-arrows button');
            for (const arrow of buttons) {
                const up=arrow.value==='up';
                const b=button(up?'Move up':'Move down',up?'↑':'↓');
                b.disabled=arrow.disabled;
                b.addEventListener('click',()=>{
                    if (moveAllowed()) arrow.form.requestSubmit(arrow);
                });
            }
            button('Edit').addEventListener('click',()=>{
                if (!busy() && palette.hidden) load(new URL(row.querySelector('.block-info .subject').getAttribute('href'),base));
            });
            block.classList.add('cx-editable-block');
            block.prepend(controls);
            // WebKit may still dispatch a pointer click after an Escape
            // cancellation, even when pointerup went to a different element.
            let dragged=false;
            handle.addEventListener('click',event=>{
                if (dragged && event.detail) return;
                if (shift?.handle===handle) {
                    if (shift.active) return;
                    cancelShift();
                }
                if (!moveAllowed()) return;
                beginMove({id,block,name,handle});
                slots[0].focus({preventScroll:true});
            });
            handle.addEventListener('pointerdown',event=>{
                dragged=false;
                if (!event.isPrimary || event.button!==0 || shift || !moveAllowed()) return;
                handle.setPointerCapture(event.pointerId);
                shift={id,block,name,handle,pointer:event.pointerId,x:event.clientX,y:event.clientY};
            });
            handle.addEventListener('pointermove',event=>{
                if (event.pointerId!==shift?.pointer) return;
                if (!shift.active && Math.hypot(event.clientX-shift.x,event.clientY-shift.y)<6) return;
                dragged=true;
                if (!shift.active) beginMove(shift);
                shift.x=event.clientX;
                shift.y=event.clientY;
                locateShift();
                if (!dragFrame) dragFrame=requestAnimationFrame(scrollShift);
            });
            handle.addEventListener('pointerup',event=>{
                if (event.pointerId!==shift?.pointer) return;
                if (!shift.active) {cancelShift();return;}
                shift.x=event.clientX;
                shift.y=event.clientY;
                locateShift();
                finishShift(shift.destination,shift.relative,shift.after);
            });
            for (const event of ['lostpointercapture','pointercancel']) handle.addEventListener(event,e=>{
                if (shift?.pointer===e.pointerId) cancelShift();
            });
        }
    }
    function beginMove(operation) {
        shift=operation;
        shift.active=true;
        shift.block.classList.add('cx-shifting');
        palette.querySelector('.page-move-info strong').textContent=cxUi('Move')+' · '+shift.name;
        panel.classList.add('is-shifting');
        palette.hidden=false;
    }
    function cancelShift() {
        if (!shift) return;
        const op=shift;
        shift=null;
        cancelAnimationFrame(dragFrame);
        dragFrame=0;
        if (op.pointer!==undefined && op.handle.hasPointerCapture(op.pointer)) op.handle.releasePointerCapture(op.pointer);
        if (!op.active) return;
        op.block.classList.remove('cx-shifting');
        op.gap?.remove();
        highlight(null);
        panel.classList.remove('is-shifting');
        palette.hidden=true;
        op.handle.focus({preventScroll:true});
    }
    function locateShift() {
        const {x,y}=shift;
        const hit=document.elementFromPoint(x,y);
        if (shift.gap?.contains(hit)) return;
        const slot=hit?.closest('[data-page-drop]');
        const other=hit?.closest('.cx-editable-block');
        const sibling=other && main.contains(other) && other!==shift.block;
        let after=false;
        if (sibling) {
            const rect=other.getBoundingClientRect();
            after=y>rect.top+rect.height/2;
        }
        if (sibling && shift.relative===other.dataset.pageBlock && shift.after===after) return;
        shift.gap?.remove();
        shift.destination=slots.includes(slot)?slot.dataset.pageDrop:null;
        shift.relative=sibling?other.dataset.pageBlock:null;
        shift.after=after;
        highlight(shift.destination?slot:null);
        if (!sibling) return;
        shift.gap=document.createElement('div');
        shift.gap.className='cx-page-gap';
        shift.gap.textContent=shift.name;
        other[after?'after':'before'](shift.gap);
    }
    function scrollShift() {
        dragFrame=0;
        if (!shift?.active || shift.pointer===undefined) return;
        // A side panel leaves the whole height available for dragging.
        // Moving over its buttons must not scroll the page underneath.
        const rect=panel.getBoundingClientRect();
        if (shift.x>=rect.left && shift.x<rect.right && shift.y>=rect.top && shift.y<rect.bottom) return;
        const bottom=rect.width>=document.documentElement.clientWidth-1 ? rect.top : innerHeight;
        const y=shift.y;
        const speed=y<64?-Math.min(22,Math.ceil((64-y)/3)):
            y>bottom-64 && y<bottom?Math.min(22,Math.ceil((y-bottom+64)/3)):0;
        if (!speed) return;
        const old=scrollY;
        window.scrollBy({top:speed,behavior:'instant'});
        if (scrollY!==old) {
            locateShift();
            dragFrame=requestAnimationFrame(scrollShift);
        }
    }
    // Serialize the authenticated editor's complete list, including scheduled
    // and restricted blocks. The visible page alone is never the source of order.
    function finishShift(destination,relative,after) {
        const id=shift.id;
        cancelShift();
        if (!moveAllowed() || (!destination && !relative)) return;
        const form=view.querySelector('form.layout-order-form');
        const order=Object.fromEntries(Array.from(view.querySelectorAll('[data-layout-slot]'),slot=>
            [slot.dataset.layoutSlot,Array.from(slot.querySelectorAll(':scope > [data-layout-item]'),row=>Number(blockId(row)))]));
        const before=JSON.stringify(order);
        const source=Object.values(order).find(list=>list.includes(Number(id)));
        if (!source) return;
        source.splice(source.indexOf(Number(id)),1);
        const list=relative?Object.values(order).find(ids=>ids.includes(Number(relative))):order[destination];
        if (!list) return;
        list.splice(relative?list.indexOf(Number(relative))+Number(after):list.length,0,Number(id));
        const next=JSON.stringify(order);
        if (before===next) {showBlock(id);return;}
        form.elements.namedItem('order').value=next;
        focusBlock=id;
        form.requestSubmit();
    }
    cancelMove.addEventListener('click',cancelShift);
    window.addEventListener('blur',cancelShift);
    function highlight(slot) {
        if (active===slot) return;
        if (active) {
            active.classList.remove('is-over');
            active.removeAttribute('data-block-name');
        }
        active=slot;
        if (slot) {
            slot.classList.add('is-over');
            slot.dataset.blockName=shift?.name || chosen.textContent.trim();
        }
    }
    function selectKind(button) {
        chosen=button;
        for (const item of kinds.children) item.setAttribute('aria-pressed',String(item===button));
        help.textContent=button?cxUi('Choose a position')+' · '+button.textContent.trim():'';
    }
    function clearDrag() {
        const drag=moving;
        moving=null;
        if (drag?.button.hasPointerCapture(drag.id)) drag.button.releasePointerCapture(drag.id);
        highlight(null);
        ghost.hidden=true;
        if (drag) drag.button.classList.remove('is-moving');
    }
    function exitPalette() {
        clearDrag();
        selectKind(null);
        panel.classList.remove('is-placing');
        palette.hidden=true;
        main.scrollTop=0;
        window.scrollTo({top:paletteScroll,behavior:'instant'});
        if (panel.open && !add.hidden) add.focus({preventScroll:true});
    }
    // Use only choices supplied by this page's authenticated layout editor.
    // Placing a type opens its normal form. Nothing is persisted by a drop.
    add.addEventListener('click',()=>{
        if (busy()) return;
        kinds.replaceChildren();
        for (const a of view.querySelectorAll('#layout-top .layout-kinds a')) {
            const kind=new URL(a.getAttribute('href'),base).searchParams.get('add');
            if (!kind) continue;
            const button=document.createElement('button');
            button.type='button';
            button.className='soft';
            button.dataset.pageKind=kind;
            button.setAttribute('aria-pressed','false');
            button.append(...a.cloneNode(true).childNodes);
            kinds.append(button);
        }
        if (!kinds.firstElementChild) return;
        message();
        paletteScroll=scrollY;
        const bounds=main.getBoundingClientRect();
        const progress=Math.min(1,Math.max(0,-bounds.top/Math.max(1,bounds.height-innerHeight)));
        palette.hidden=false;
        panel.classList.add('is-placing');
        panel.dataset.side=view.querySelector('[name=side]')?.value==='left'?'left':'right';
        main.scrollTop=progress*(main.scrollHeight-main.clientHeight);
        kinds.firstElementChild.focus({preventScroll:true});
    });
    function place(slot) {
        if (shift?.active) {finishShift(slot.dataset.pageDrop);return;}
        if (!chosen) {
            help.textContent=cxUi('Select a block type first.');
            kinds.firstElementChild?.focus();
            return;
        }
        const url=target(false);
        url.searchParams.set('add',chosen.dataset.pageKind);
        url.searchParams.set('placement',slot.dataset.pageDrop);
        exitPalette();
        load(url);
    }
    back.addEventListener('click',exitPalette);
    for (const slot of slots) {
        slot.addEventListener('click',()=>place(slot));
        slot.addEventListener('pointerenter',()=>{if ((chosen || (shift?.active && shift.pointer===undefined)) && !moving) highlight(slot);});
        slot.addEventListener('pointerleave',()=>{if (!moving) highlight(null);});
        slot.addEventListener('focus',()=>{if ((chosen || (shift?.active && shift.pointer===undefined)) && !moving) highlight(slot);});
        slot.addEventListener('blur',()=>{if (!moving) highlight(null);});
    }
    kinds.addEventListener('click',event=>{
        const button=event.target.closest('[data-page-kind]');
        if (button && !moving && !palette.hidden) selectKind(button);
    });
    kinds.addEventListener('pointerdown',event=>{
        const button=event.target.closest('[data-page-kind]');
        if (!button || moving || !event.isPrimary || event.button!==0) return;
        event.preventDefault();
        highlight(null);
        selectKind(button);
        button.setPointerCapture(event.pointerId);
        moving={button,id:event.pointerId,x:event.clientX,y:event.clientY,drag:false};
    });
    function hit(event) {
        const node=document.elementFromPoint(event.clientX,event.clientY)?.closest('[data-page-drop]');
        return slots.includes(node)?node:null;
    }
    kinds.addEventListener('pointermove',event=>{
        if (!moving || event.pointerId!==moving.id) return;
        if (!moving.drag) {
            if (Math.hypot(event.clientX-moving.x,event.clientY-moving.y)<5) return;
            moving.drag=true;
            moving.button.classList.add('is-moving');
            ghost.textContent=chosen.textContent.trim();
            ghost.hidden=false;
        }
        highlight(hit(event));
        // The highlighted slot takes over the moving label on contact.
        const x=event.clientX+12, y=event.clientY+15;
        ghost.style.transform='translate('+Math.max(4,Math.min(panel.clientWidth-ghost.offsetWidth-8,x))+'px,'+
            Math.max(4,Math.min(panel.clientHeight-ghost.offsetHeight-8,y))+'px)';
    });
    kinds.addEventListener('pointerup',event=>{
        if (!moving || event.pointerId!==moving.id) return;
        const slot=moving.drag?hit(event):null;
        clearDrag();
        if (slot) place(slot);
    });
    for (const event of ['lostpointercapture','pointercancel']) {
        kinds.addEventListener(event,e=>{if (moving?.id===e.pointerId) clearDrag();});
    }
    window.addEventListener('blur',clearDrag);
    function message(text='',error=false) {
        status.toggleAttribute('data-error',error);
        status.textContent=cxUi(text);
    }
    function discard() {
        return !dirty || window.confirm(cxUi('Discard unsaved page changes?'));
    }
    function close() {
        if (shift) {cancelShift();return;}
        if (!palette.hidden) {exitPalette();return;}
        if (panel.classList.contains('is-previewing')) {panel.querySelector('[data-preview-return]').click();return;}
        if (busy() || !discard()) return;
        leaveArticle();
        removeControls();
        panel.close();
        panel.classList.remove('is-bar');
        bindings?.abort();
        view.replaceChildren();
        paused=dirty=null;
        summary?.focus({preventScroll:true});
    }
    panel.addEventListener('cancel',e=>{e.preventDefault();close();});
    document.addEventListener('keydown',e=>{
        if (e.key!=='Escape' || e.defaultPrevented || !panel.open || panel.matches(':modal') ||
            view.querySelector('[data-layout-sort] .is-dragging') ||
            document.querySelector('dialog:modal') || view.querySelector('.composer.is-expanded,.compose-panel:not([hidden])')) return;
        e.preventDefault();
        close();
    });
    done.addEventListener('click',close);
    panel.addEventListener('cx-before-listing-change',event=>{
        // A category can have its own layout. Never detach the live preview
        // or carry a draft onto a different page as a side effect of filtering.
        if (busy() || shift || !palette.hidden || panel.classList.contains('is-previewing')) {
            event.preventDefault();
            return;
        }
        close();
        if (panel.open) event.preventDefault();
    });
    window.addEventListener('beforeunload',e=>{
        if (dirty) {e.preventDefault();e.returnValue='';}
    });
    async function request(url,data) {
        const response=await fetch(url,{method:data?'POST':'GET',body:data,credentials:'same-origin',
            cache:'no-store',mode:'same-origin',headers:{'X-CommunityEx-Page-Edit':'1'}});
        const doc=new DOMParser().parseFromString(await response.text(),'text/html');
        if (!response.ok) {
            const reason=doc.querySelector('main.request-error h1')?.textContent;
            throw Object.assign(new Error(reason || 'Unable to open this editor. Check your sign-in.'),{status:response.status});
        }
        return doc;
    }
    function region(doc,name) {
        const start=doc.querySelector('main template[data-'+name+'-start]');
        const end=doc.querySelector('main template[data-'+name+'-end]');
        if (!start || !end || start.parentNode!==end.parentNode) throw Error('Missing page boundaries.');
        const range=doc.createRange();
        range.setStartAfter(start);
        range.setEndBefore(end);
        return range;
    }
    async function refresh() {
        const doc=await request(page);
        if (location.href!==page || doc.querySelector(trigger)?.dataset.pageType!==type) throw Error('Page changed.');
        const existing=region(document,'page'), updated=region(doc,'page');
        // Keep live discussion nodes, event handlers and partially written replies.
        // Only directories with built-in sections and custom articles need a new body.
        if (!custom() && !['home','board','members','downloads'].includes(type)) {
            const previous=region(document,'core'), next=region(doc,'core');
            const similar=doc.querySelector('main [data-similar-topics]');
            const kept=previous.extractContents();
            if (type==='topic') {
                const old=kept.querySelector('[data-similar-topics]');
                if (old && !similar) old.remove();
                if (similar && !old) kept.append(similar);
            }
            next.deleteContents();
            next.insertNode(kept);
        }
        existing.deleteContents();
        existing.insertNode(updated.extractContents());
        if (custom()) {
            document.title=doc.title;
            const trail=doc.querySelector('.trail > .wrap'), live=document.querySelector('.trail > .wrap');
            if (live && trail) {
                const search=live.querySelector('.search');
                trail.querySelector('.search')?.remove();
                live.replaceChildren(...trail.childNodes);
                if (search) live.append(search);
            }
        }
    }
    function jump(hash) {
        if (!/^#layout-[a-z0-9-]+$/.test(hash)) return;
        view.querySelector(hash)?.scrollIntoView({block:'nearest'});
    }
    function display(doc,url) {
        const unlock=doc.querySelector('main input[name=action][value=admin-unlock]')?.form;
        const editor=doc.querySelector('.admin-main > .layout-admin');
        if (!unlock && (!editor || editor.querySelector('form input[name=type]')?.value!==type))
            throw Error('The editor is unavailable. Check your administrator session.');
        removeControls();
        // A draft parked for reauthentication retains its original composer.
        leaveArticle(!!paused || !!(dirty && editor?.contains(dirty)));
        bindings?.abort();
        toggle.hidden=true;
        add.hidden=!!unlock || !editor?.querySelector('#layout-top .layout-kinds a');
        dock(false);
        if (unlock) {
            if (!panel.matches(':modal')) {panel.close();panel.showModal();}
            tabs.hidden=true;
            const box=document.createElement('section');
            box.className='card pad stack';
            const title=document.createElement('h2');
            title.textContent=doc.title;
            const note=document.createElement('p');
            note.textContent=cxUi('Confirm your password to edit this page. You will return here after signing in.');
            unlock.querySelector('strong')?.remove();
            unlock.querySelector('button').textContent=cxUi('Sign in and continue editing');
            box.append(title,note,unlock);
            view.replaceChildren(box);
            view.querySelector('input[type=password]').focus();
        } else {
            if (panel.matches(':modal')) {panel.close();panel.show();}
            const body=url.searchParams.get('content')==='1';
            const detail=!!editor.querySelector('.layout-editor');
            tabs.hidden=!custom() && !detail;
            content.hidden=!custom();
            content.setAttribute('aria-pressed',String(body));
            layout.setAttribute('aria-pressed',String(!body && !detail));
            view.replaceChildren(editor);
            bindings=new AbortController();
            cxLayoutSort(view.querySelector('[data-layout-sort]'),bindings.signal,base);
            toggle.hidden=!overview();
            if (body) writeArticle();
            if (detail) cxBlockPreview(editor.querySelector('form.layout-editor'),base,panel,bindings.signal);
            if (overview()) {
                decorate();
                dock(!dirty && !url.hash && !url.searchParams.has('settings'));
            }
            if (article || panel.classList.contains('is-bar')) {
                if (!article) toggle.focus({preventScroll:true});
            } else view.focus({preventScroll:true});
        }
        current=url;
        view.scrollTop=0;
        jump(url.hash);
    }
    async function run(fn) {
        if (busy()) return;
        pending=true;
        done.disabled=savePage.disabled=true;
        // Lock only the old editor. Newly loaded forms can receive focus while
        // the page refreshes and failed saves keep all entered values.
        const previous=view.firstElementChild;
        if (previous) previous.inert=true;
        view.setAttribute('aria-busy','true');
        try { await fn(); }
        catch(e) {message(e.message || 'Unable to load the page editor.',true);}
        finally {
            if (previous) previous.inert=false;
            pending=false;done.disabled=savePage.disabled=false;view.removeAttribute('aria-busy');
        }
    }
    function load(url) {
        if (busy() || !discard()) return;
        run(async()=>{
            message('Opening editor...');
            const doc=await request(url);
            display(doc,url);
            dirty=null;
            message();
        });
    }
    document.addEventListener('click',event=>{
        const link=event.target.closest(trigger);
        if (!link || event.defaultPrevented || event.button || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        event.preventDefault();
        if (busy() || panel.open || document.querySelector('footer .theme-picker[aria-busy=true]')) return;
        document.dispatchEvent(new Event('cx-page-editing'));
        toggle.hidden=true;
        page=location.href;
        type=link.dataset.pageType;
        label=link.dataset.pageLabel;
        summary=link.closest('details').querySelector('summary');
        link.closest('details').open=false;
        add.hidden=true;
        panel.querySelector('h2').textContent=label;
        tabs.hidden=true;
        panel.showModal();
        load(target(custom()));
    });
    content.addEventListener('click',()=>load(target(true)));
    layout.addEventListener('click',()=>load(target(false)));
    view.addEventListener('click',event=>{
        const a=event.target.closest('a[href]');
        if (!a) return;
        event.preventDefault();
        if (busy()) return;
        const href=a.getAttribute('href');
        if (href.startsWith('#')) {jump(href);return;}
        const url=new URL(href,base);
        if (url.origin===base.origin && url.pathname===base.pathname && url.searchParams.get('p')==='layouts'
            && url.searchParams.get('type')===type) load(url);
    });
    view.addEventListener('input',event=>{
        const form=event.target.form;
        if (form && form.elements.namedItem('action')?.value.startsWith('layout-')) dirty=form;
    });
    async function showSaved() {
        message('Updating the page...');
        try {
            await refresh();
            decorate();
            message('Saved. The page is up to date.');
        }
        catch {message('Saved. Reload the page to see the changes.',true);}
    }
    view.addEventListener('cx-layout-saved',()=>queueMicrotask(()=>run(showSaved)));
    view.addEventListener('submit',event=>{
        event.preventDefault();
        if (busy()) return;
        const form=event.target;
        const data=new FormData(form,event.submitter);
        const action=data.get('action');
        const unlock=action==='admin-unlock';
        if (!unlock && (!action?.startsWith('layout-') || data.get('type')!==type)) return;
        if (!unlock && dirty && dirty!==form && !discard()) return;
        if (!unlock && (location.href.split('#')[0]!==page.split('#')[0] ||
            document.querySelector(trigger)?.dataset.pageType!==type)) {
            message('Page changed.',true);
            return;
        }
        run(async()=>{
            message(unlock?'Signing in...':'Saving...');
            if (unlock) form.querySelector('input[type=password]').value='';
            let result;
            try {result=await request(base,data);}
            catch (e) {
                // Never retry a save automatically. Keep the unsaved fields and
                // their original revision when a grant expires mid-edit.
                if (!unlock && e.status===403) {
                    const doc=await request(current);
                    if (doc.querySelector('main input[name=action][value=admin-unlock]')) {
                        paused=view.firstElementChild;
                        display(doc,current);
                        message('Administrator session expired. Sign in to continue editing.',true);
                        return;
                    }
                }
                throw e;
            }
            if (unlock) {
                if (current.searchParams.has('add') || current.searchParams.has('id')) result=await request(current);
                const token=result.querySelector('.admin-main .layout-admin input[name=csrf]')?.value;
                if (!token || result.querySelector('.admin-main .layout-admin input[name=type]')?.value!==type)
                    throw Error('Unable to resume this editor. Reopen Edit page.');
                // Reauthentication rotates the session token. Keep existing
                // forms on the same page usable without refreshing the tab.
                for (const tree of [document,paused]) {
                    if (!tree) continue;
                    for (const field of tree.querySelectorAll('form[method=post] input[type=hidden][name=csrf]')) {
                        const path=new URL(field.form.getAttribute('action') || './',base);
                        if (path.href===base.href && field.form.elements.namedItem('action')) field.value=token;
                    }
                }
                if (paused) {
                    result.querySelector('.admin-main .layout-admin').replaceWith(paused);
                    paused=null;
                }
                display(result,current);
                message(dirty?'Your edits are ready. Review them and save again.':'');
                return;
            }
            dirty=null;
            const url=target(action==='layout-content');
            if (action==='layout-content') {
                leaveArticle();
                await showSaved();
                display(result,url);
                return;
            }
            let reveal=action==='layout-order'?focusBlock:null;
            focusBlock=null;
            if (action==='layout-save') url.searchParams.set('settings','1');
            if (action.startsWith('layout-block-')) {
                // The server allocates max(id)+1 for additions, independently of block order.
                const id=data.get('id')==='0'?Math.max(0,...Array.from(result.querySelectorAll('.layout-admin [data-layout-item]'),
                    row=>Number(row.dataset.layoutItem))):data.get('id');
                if (id) url.hash='layout-block-'+id;
                if (action==='layout-block-save' || action==='layout-block-move') reveal=id;
            }
            display(result,url);
            await showSaved();
            if (reveal) showBlock(reveal);
        });
    });
})();
