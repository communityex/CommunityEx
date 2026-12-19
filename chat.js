'use strict';

(() => {
    const chat = document.querySelector('[data-chat]');
    if (!chat) return;
    const rail = chat.querySelector('.cx-rail');
    const compact = matchMedia('(max-width: 740px)');
    const resize = () => { rail.open = !compact.matches || chat.dataset.room === '0'; };
    resize();
    compact.addEventListener?.('change', resize);

    const part = name => chat.querySelector('[data-part="' + name + '"]');
    const feed = part('feed');
    if (!feed || chat.dataset.history === '1' || !window.fetch || !window.AbortController) return;
    const ui = typeof cxUi === 'function' ? cxUi : label => label;
    const status = chat.querySelector('[data-connection]');
    const error = chat.querySelector('.cx-error');
    const saved = chat.querySelector('.cx-saved');
    const jump = chat.querySelector('.cx-jump');
    const read = chat.querySelector('.cx-read');
    // The hidden input named "action" shadows the browser's form.action property.
    const endpoint = new URL(read.getAttribute('action'), location.href);
    const compose = () => chat.querySelector('.cx-compose');
    const atBottom = () => feed.scrollHeight - feed.scrollTop - feed.clientHeight < 48;
    const newest = () => feed.lastElementChild?.dataset.mid || '0';
    const showEnd = () => {
        feed.scrollTop = feed.scrollHeight;
        jump.hidden = true;
    };
    const notice = message => {
        error.hidden = !message;
        error.textContent = message;
    };
    const enhance = () => {
        const form = compose();
        if (!form) return;
        form.querySelector('[data-keys]').hidden = false;
        const count = form.querySelector('[data-counter]');
        count.hidden = false;
        count.textContent = form.elements.body.value.length + ' / 2000';
    };
    let revision = chat.dataset.revision;
    let feedRevision = chat.dataset.feed;
    let attempt = 0, timer = 0, activity = Date.now(), lastTyping = 0, savedTimer = 0;
    let busy = false, refresh = false, scrollAfterSend = false, closed = false;
    let lastSeen = '', lastPresence = 0, pendingPresence = false;
    // Poll only an active tab, never overlap requests or replay a failed write.
    const active = () => !closed && !document.hidden && Date.now() - activity < 300000;
    const schedule = delay => {
        clearTimeout(timer);
        if (active()) timer = setTimeout(poll, delay);
        else status.textContent = ui('Paused');
    };
    function changedSession() {
        if (closed) return;
        closed = true;
        clearTimeout(timer);
        chat.replaceChildren(document.createTextNode(ui('Refreshing your session…')));
        endpoint.search = '?p=chat';
        location.replace(endpoint.href);
    }

    async function request(url, options) {
        const controller = new AbortController();
        const timeout = setTimeout(() => controller.abort(), 15000);
        try {
            return await fetch(url, {
                credentials: 'same-origin', mode: 'same-origin', redirect: 'error',
                cache: 'no-store', signal: controller.signal, ...options
            });
        } finally {
            clearTimeout(timeout);
        }
    }

    async function write(data) {
        const response = await request(endpoint, {
            method: 'POST', body: data, headers: {'X-CommunityEx-Chat': '1'}
        });
        if (response.status === 204) return true;
        const page = new DOMParser().parseFromString(await response.text(), 'text/html');
        const text = page.querySelector('main h1')?.textContent;
        throw new Error(text || (response.status === 429 ? ui('Too many requests. Please wait a minute.') : ui('Could not save your changes.')));
    }

    function signal(action, id) {
        const data = new FormData(read);
        data.set('action', action);
        data.set('message', id);
        return write(data);
    }
    function presence() {
        if (!active() || pendingPresence || !document.hasFocus()) return;
        const last = feed.lastElementChild?.getBoundingClientRect();
        const visible = last && last.bottom <= window.innerHeight + 4 && last.bottom > 0;
        const message = visible && atBottom() ? newest() : '0';
        if ((message === '0' || lastSeen === message) && Date.now() - lastPresence < 45000) return;
        pendingPresence = true;
        lastPresence = Date.now();
        signal('chat-read', message).then(() => {
            if (message !== '0') lastSeen = message;
        }).catch(() => {
            // An ordinary poll handles access changes. Don't flood the server
            // if presence has been rate-limited while the room is busy.
            lastSeen = message;
        }).finally(() => { pendingPresence = false; });
    }

    // Use only server-rendered, escaped fragments from this user's own room.
    // Keeping existing nodes for unchanged messages preserves keyboard focus
    // and any edit or report the reader has already started.
    function updateFeed(fragment) {
        const follow = atBottom() || scrollAfterSend;
        const previous = newest();
        const top = feed.getBoundingClientRect().top;
        const anchor = [...feed.children].find(el => el.id && el.getBoundingClientRect().bottom >= top);
        const position = anchor?.getBoundingClientRect().top;
        const ids = new Set([...fragment.children].map(el => el.id));
        for (const current of [...feed.children]) {
            if (!current.id || !ids.has(current.id)) current.remove();
        }
        let pointer = feed.firstElementChild;
        for (const next of [...fragment.children]) {
            if (!pointer || !next.id || next.id !== pointer.id) {
                feed.insertBefore(next, pointer);
                continue;
            }
            const current = pointer;
            pointer = pointer.nextElementSibling;
            const oldDetails = [...current.querySelectorAll('details')];
            for (const [index, detail] of [...next.querySelectorAll('details')].entries()) {
                if (oldDetails[index]?.open && oldDetails[index].firstElementChild.isEqualNode(detail.firstElementChild)) detail.open = true;
            }
            if (!current.isEqualNode(next)) {
                // Preserve an unfinished form when only reaction totals change.
                for (const form of current.querySelectorAll('details[open] .cx-mini')) {
                    const action = form.elements.namedItem('action').value;
                    const replacement = [...next.querySelectorAll('.cx-mini')].find(el => el.elements.namedItem('action').value === action);
                    if (replacement?.isEqualNode(form)) replacement.replaceWith(form);
                }
                current.replaceWith(next);
            }
        }
        if (follow) showEnd();
        else {
            if (anchor && document.getElementById(anchor.id)) feed.scrollTop += document.getElementById(anchor.id).getBoundingClientRect().top - position;
            if (newest() !== previous && newest() !== '0') jump.hidden = false;
        }
        if (newest() !== previous && newest() !== '0') {
            chat.querySelector('[data-incoming]').textContent = ui('New message') + ' · ' + feed.lastElementChild.querySelector('strong').textContent;
        }
        scrollAfterSend = false;
    }

    function paint(data) {
        if (String(data.room) !== chat.dataset.room || data.view !== chat.dataset.view) return changedSession();
        const badge = document.querySelector('.userbar a.glyph[href$="?p=chat"]');
        const menu = document.querySelector('.userbar .menu a[href$="?p=chat"]');
        if (badge && Number.isSafeInteger(data.unread)) {
            badge.classList.toggle('dot', data.unread > 0);
            badge.setAttribute('aria-label', badge.title + ' (' + data.unread + ')');
            if (menu) menu.textContent = badge.title + (data.unread ? ' (' + data.unread + ')' : '');
        }
        for (const name of ['start','rooms','blocks','heading','people','reports','pin','composer','feed']) {
            if (typeof data.fragments[name] !== 'string') continue;
            const target = part(name);
            const template = document.createElement('template');
            template.innerHTML = data.fragments[name];
            const fragment = template.content;
            if (name === 'feed') { updateFeed(fragment); continue; }
            if (name === 'composer' && compose() && fragment.querySelector('.cx-compose')) {
                compose().querySelector('.cx-tip').replaceWith(fragment.querySelector('.cx-tip'));
                enhance();
                continue;
            }
            const details = [...target.querySelectorAll('details')];
            for (const [i, item] of [...fragment.querySelectorAll('details')].entries()) {
                if (details[i]?.open && (name === 'people' || details[i].firstElementChild.isEqualNode(item.firstElementChild))) item.open = true;
            }
            if (target.innerHTML !== template.innerHTML) target.replaceChildren(fragment);
            if (name === 'composer') enhance();
        }
        revision = data.revision;
        feedRevision = data.feedRevision;
    }

    async function poll() {
        if (!active()) return schedule(0);
        if (busy) { refresh = true; return; }
        busy = true;
        try {
            const response = await request(chat.dataset.poll, {headers: {
                'X-Chat-View': chat.dataset.view, 'X-Chat-Revision': revision, 'X-Chat-Feed': feedRevision
            }});
            if ([401,403,404].includes(response.status)) return changedSession();
            if (!response.ok) throw new Error();
            if (response.status !== 204) paint(await response.json());
            attempt = 0;
            status.textContent = ui('Live');
            presence();
        } catch {
            attempt = Math.min(4, attempt + 1);
            status.textContent = ui('Reconnecting…');
        } finally {
            busy = false;
            schedule(refresh ? 50 : Math.min(60000, 4000 * 2 ** attempt));
            refresh = false;
        }
    }

    function cancelReply() {
        const form = compose();
        if (!form) return;
        form.elements.reply.value = '0';
        form.querySelector('.cx-quote span').textContent = '';
        form.querySelector('.cx-quote').hidden = true;
    }
    chat.addEventListener('click', event => {
        if (event.target.closest('[data-cancel]')) {
            cancelReply();
            compose()?.elements.body.focus();
        }
        const reply = event.target.closest('.cx-reply > summary');
        const form = compose();
        if (!reply || !form) return;
        event.preventDefault();
        const row = reply.closest('.cx-message');
        form.elements.reply.value = row.dataset.mid;
        form.querySelector('.cx-quote span').textContent = row.querySelector('strong').textContent + ' · ' + row.querySelector('.cx-text').textContent.slice(0, 120);
        form.querySelector('.cx-quote').hidden = false;
        form.elements.body.focus();
    });
    chat.addEventListener('keydown', event => {
        const form = compose();
        if (event.key === 'Escape') {
            const detail = event.target.closest('details[open]');
            if (detail) { detail.open = false; detail.firstElementChild.focus(); }
            else cancelReply();
        }
        if (event.target === form?.elements.body && event.key === 'Enter' && !event.shiftKey &&
            !event.isComposing && event.keyCode !== 229 && !event.repeat && form.requestSubmit) {
            event.preventDefault();
            if (!form.hasAttribute('aria-busy')) form.requestSubmit();
        }
    });
    chat.addEventListener('input', event => {
        if (event.target !== compose()?.elements.body) return;
        enhance();
        if (active() && event.target.value.trim() && Date.now() - lastTyping >= 5000) {
            lastTyping = Date.now();
            signal('chat-typing','0').catch(() => {});
        }
    });
    chat.addEventListener('submit', async event => {
        const form = event.target;
        const action = form.elements.namedItem('action')?.value;
        if (!action || !form.closest('.cx-conversation') || action === 'chat-block') return;
        event.preventDefault();
        if (form.hasAttribute('aria-busy')) return;
        const data = new FormData(form);
        if (event.submitter?.name) data.set(event.submitter.name,event.submitter.value);
        const box = form.querySelector('textarea');
        if (box && !box.value.trim()) { notice(ui('Enter a message.')); box.focus(); return; }
        notice('');
        form.setAttribute('aria-busy','true');
        if (box) box.readOnly = true;
        try {
            await write(data);
            const details = form.closest('details');
            if (details) details.open = false;
            if (action === 'chat-send') {
                box.value = '';
                cancelReply();
                enhance();
                scrollAfterSend = true;
                compose()?.elements.body.focus();
            }
            const confirmation = {'chat-report':'Report sent', 'chat-mute':'Mute updated', 'chat-resolve':'Report resolved'}[action];
            if (confirmation) {
                clearTimeout(savedTimer);
                saved.textContent = ui(confirmation);
                saved.hidden = false;
                savedTimer = setTimeout(() => { saved.hidden = true; }, 5000);
            }
            poll();
        } catch (e) {
            notice(e instanceof TypeError || e.name === 'AbortError' ? ui('Connection lost. Check the chat before trying again.') : e.message);
        } finally {
            form.removeAttribute('aria-busy');
            if (box) box.readOnly = false;
        }
    });

    jump.addEventListener('click', () => { showEnd(); presence(); feed.focus(); });
    feed.addEventListener('scroll', () => {
        if (atBottom()) { jump.hidden = true; presence(); }
    }, {passive:true});
    chat.addEventListener('error', event => {
        if (event.target.matches?.('.avatar img')) event.target.hidden = true;
    }, true);
    function awaken() {
        const wasActive = active();
        activity = Date.now();
        if (!wasActive && active()) schedule(80);
    }
    for (const type of ['keydown','pointerdown','wheel','touchstart']) document.addEventListener(type, awaken, {passive:true});
    document.addEventListener('visibilitychange', () => {
        if (!document.hidden) activity = Date.now();
        schedule(100);
    });
    window.addEventListener('pageshow', event => { if (event.persisted) schedule(10); });
    window.addEventListener('focus', () => { awaken(); presence(); });
    read.hidden = true;
    enhance();
    showEnd();
    presence();
    schedule(1200);
})();
