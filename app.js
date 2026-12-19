'use strict';

// Localized strings stay in text-only properties. Missing labels use English.
function cxLabelsFor(element) {
    let labels;
    try { labels = JSON.parse(element.dataset.cxLabels || '{}'); } catch {}
    return key => labels && Object.hasOwn(labels,key) && typeof labels[key] === 'string' ? labels[key] : key;
}
const root = document.documentElement;
const cxUi = cxLabelsFor(root);
const themeKey = 'cx-theme-' + root.dataset.layout;
try { root.dataset.theme = localStorage.getItem(themeKey) || root.dataset.theme || 'light'; } catch {}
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
document.querySelector('.theme')?.addEventListener('click', () => {
    root.dataset.theme = root.dataset.theme === 'dark' ? 'light' : 'dark';
    try { localStorage.setItem(themeKey, root.dataset.theme); } catch {}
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
document.querySelectorAll('.avatar img,.thumbnail img,.member-cover').forEach(image => {
    image.addEventListener('error', () => { image.hidden = true; });
    if (image.complete && !image.naturalWidth) image.hidden = true;
});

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
    let nextThumbnail = Promise.resolve();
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
                badge.replaceChildren(thumb);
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
            detail.append(cxAttachmentThumbnail(file),info);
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
                controls.forEach(el => { el.disabled = false; });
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

// Measure the actual translated links, account controls and artwork together.
// Reuse the server-rendered links so menu audiences and keyboard order agree.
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
        const small = window.matchMedia('(max-width: 900px)').matches;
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
    };
    toggle.addEventListener('click', () => setOpen(toggle.getAttribute('aria-expanded') !== 'true'));
    nav.querySelectorAll('details').forEach(item => item.addEventListener('toggle', () => position(item)));
    document.addEventListener('click', event => {
        if (event.target !== toggle && (!nav.contains(event.target) || event.target.closest('a'))) setOpen(false);
    });
    document.addEventListener('focusin', event => {
        if (event.target !== toggle && !nav.contains(event.target)) setOpen(false);
    });
    // Let the first Escape close an open submenu and the next close the list.
    mast.addEventListener('keydown', event => {
        if (event.key !== 'Escape' || !compact() || event.target.closest('details[open]')) return;
        if (toggle.getAttribute('aria-expanded') === 'true') {
            setOpen(false);
            toggle.focus();
        }
    });
    fit();
    window.addEventListener('resize', fit);
    document.fonts?.ready.then(fit);
    if ('ResizeObserver' in window) {
        const observer = new ResizeObserver(fit);
        [mast, mast.querySelector('.brand'), mast.querySelector('.userbar')].forEach(el => {
            if (el) observer.observe(el);
        });
    }
})();
