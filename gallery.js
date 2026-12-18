'use strict';

// Normal links and forms remain usable without any of these enhancements.
(() => {
    const stage = document.querySelector('[data-ga-viewer]');
    if (stage) {
        const expand = stage.querySelector('[data-ga-expand]');
        if (expand && document.fullscreenEnabled && stage.requestFullscreen) {
            expand.hidden = false;
            expand.addEventListener('click', async () => {
                try {
                    if (document.fullscreenElement === stage) await document.exitFullscreen();
                    else await stage.requestFullscreen();
                } catch {
                    // Some embedded browsers advertise fullscreen but disallow the request.
                    expand.hidden = true;
                }
            });
            document.addEventListener('fullscreenchange', () => {
                const active = document.fullscreenElement === stage;
                expand.setAttribute('aria-pressed', String(active));
                expand.title = active ? 'Exit full screen' : 'Full screen';
            });
        }

        document.addEventListener('keydown', event => {
            if (event.defaultPrevented || event.repeat || event.isComposing ||
                event.ctrlKey || event.metaKey || event.altKey || event.shiftKey) return;
            if (event.target.closest('input, textarea, select, [contenteditable], details, dialog') ||
                document.querySelector('details[open],dialog[open]') || !window.getSelection()?.isCollapsed) return;
            const direction = event.key === 'ArrowLeft' ? 'previous' : event.key === 'ArrowRight' ? 'next' : '';
            if (!direction) return;
            const link = stage.querySelector('[data-ga-nav="' + direction + '"]');
            if (link) {
                event.preventDefault();
                link.click();
            }
        });
    }

    const form = document.querySelector('[data-ga-upload]');
    if (!form) return;
    const input = form.elements.namedItem('image');
    const picker = form.querySelector('.ga-pick');
    const status = form.querySelector('#ga-file-status');
    const extensions = input.accept.toLowerCase().split(',');
    const checkFile = () => {
        const file = input.files[0];
        let problem = '';
        if (file && !extensions.some(ext => file.name.toLowerCase().endsWith(ext))) {
            problem = 'Choose one of the listed file types.';
        } else if (file && (!file.size || file.size > 5 * 1024 * 1024)) {
            problem = 'Choose a nonempty image up to 5 MiB.';
        }
        input.setCustomValidity(problem);
        status.textContent = problem || (file ? 'Selected ' + file.name + ' · ' + Math.ceil(file.size / 1024) + ' KiB' : '');
    };
    input.addEventListener('change', checkFile);
    picker.addEventListener('dragover', event => {
        if (!event.dataTransfer.types.includes('Files')) return;
        event.preventDefault();
        event.dataTransfer.dropEffect = 'copy';
        picker.classList.add('is-over');
    });
    picker.addEventListener('dragleave', event => {
        if (!picker.contains(event.relatedTarget)) picker.classList.remove('is-over');
    });
    picker.addEventListener('drop', event => {
        event.preventDefault();
        picker.classList.remove('is-over');
        const files = event.dataTransfer.files;
        input.value = '';
        if (files.length !== 1) {
            input.setCustomValidity('');
            status.textContent = 'Choose one image at a time.';
            return;
        }
        try {
            input.files = files;
            checkFile();
        } catch {
            input.setCustomValidity('');
            status.textContent = 'Use the file chooser to select an image.';
        }
    });
})();
