// A title may be sensitive. Send nothing until the author asks for suggestions.
(() => {
    const panel = document.querySelector('[data-similar-picker]');
    const form = panel?.closest('form');
    if (!form || !window.fetch || !window.AbortController) return;
    const button = panel.querySelector('button');
    const results = panel.querySelector('[role="status"]');
    const fields = ['board', 'title', 'tags'].map(name => form.elements.namedItem(name));
    const csrf = form.elements.namedItem('csrf');
    if (!csrf || fields.some(field => !field)) return;
    // The hidden input named "action" shadows the form's action property.
    const endpoint = new URL(form.getAttribute('action') || './', document.baseURI);
    if (endpoint.origin !== location.origin) return;
    let pending;
    const clear = () => {
        pending?.abort();
        pending = null;
        button.disabled = false;
        results.replaceChildren();
    };
    for (const field of fields) {
        field.addEventListener('input', clear);
        field.addEventListener('change', clear);
    }
    panel.hidden = false;
    button.addEventListener('click', async () => {
        clear();
        if (!fields[0].value || !fields[1].value.trim()) {
            results.textContent = panel.dataset.prompt;
            return;
        }
        const body = new URLSearchParams({action: 'similar-topics', csrf: csrf.value});
        for (const field of fields) body.set(field.name, field.value);
        const controller = pending = new AbortController();
        button.disabled = true;
        results.textContent = panel.dataset.busy;
        try {
            const response = await fetch(endpoint, {
                method: 'POST', mode: 'same-origin', redirect: 'error',
                body, signal: controller.signal
            });
            if (pending !== controller) return;
            if (!response.ok) {
                results.textContent = response.status === 429 ? panel.dataset.limit : panel.dataset.error;
                return;
            }
            const {topics} = await response.json();
            if (pending !== controller) return;
            const list = document.createElement('ul');
            for (const topic of topics) {
                if (!/^[1-9][0-9]{0,18}$/.test(topic.id)) continue;
                const item = document.createElement('li');
                const link = document.createElement('a');
                const url = new URL(endpoint);
                url.search = '?p=topic&id=' + topic.id;
                link.href = url.href;
                link.target = '_blank';
                link.rel = 'noopener';
                link.textContent = topic.title;
                item.append(link);
                list.append(item);
            }
            results.replaceChildren(list.childElementCount ? list : panel.dataset.empty);
        } catch {
            if (pending === controller) results.textContent = panel.dataset.error;
        } finally {
            if (pending === controller) {
                pending = null;
                button.disabled = false;
            }
        }
    });
})();
