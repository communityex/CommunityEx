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
document.querySelectorAll('.avatar img,.thumbnail img').forEach(image => {
    image.addEventListener('error', () => { image.hidden = true; });
    if (image.complete && !image.naturalWidth) image.hidden = true;
});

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
