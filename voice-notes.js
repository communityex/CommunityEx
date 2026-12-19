'use strict';

// The same origin script is also the audio worklet. Transfer short blocks to
// the page, never the network. The worklet has no output signal or mic echo.
if (typeof AudioWorkletProcessor !== 'undefined') {
    registerProcessor('community-voice', class extends AudioWorkletProcessor {
        constructor() {
            super();
            this.buffer = new Float32Array(1024);
            this.filled = 0;
            this.remaining = sampleRate * 30;
        }
        process(inputs) {
            const channel = inputs[0]?.[0];
            if (!channel) return true;
            let start = 0;
            while (this.remaining && start < channel.length) {
                const count = Math.min(channel.length - start, this.buffer.length - this.filled, this.remaining);
                this.buffer.set(channel.subarray(start, start + count), this.filled);
                this.filled += count;
                this.remaining -= count;
                start += count;
                if (this.filled === this.buffer.length || !this.remaining) {
                    const part = this.buffer.subarray(0, this.filled);
                    this.port.postMessage(part, [part.buffer]);
                    this.buffer = new Float32Array(1024);
                    this.filled = 0;
                }
            }
            return this.remaining > 0;
        }
    });
} else (() => {
    const root = document.querySelector('[data-voice]');
    if (!root || !window.isSecureContext || !navigator.mediaDevices?.getUserMedia ||
        !window.AudioContext || !window.OfflineAudioContext || !window.AudioWorkletNode) return;
    const moduleUrl = document.currentScript.src;
    const form = root.matches('form') ? root : root.querySelector('form');
    const find = key => root.querySelector('[data-' + key + ']');
    const record = find('record'), stop = find('stop'), cancel = find('discard');
    const send = find('send'), preview = find('playback'), status = find('status');
    const field = form.elements.namedItem('audio');
    const ui = typeof cxUi === 'function' ? cxUi : label => label;
    let session = null, url = '', busy = false;

    function controls(state, text) {
        record.hidden = state !== 'idle';
        stop.hidden = state !== 'recording';
        cancel.hidden = state === 'idle' || state === 'sending';
        send.hidden = state !== 'preview';
        preview.hidden = state !== 'preview';
        status.textContent = text;
    }

    function release(take) {
        if (take.released) return;
        take.released = true;
        clearTimeout(take.timer);
        take.stream?.getTracks().forEach(track => track.stop());
        take.node?.port.close();
        take.node?.disconnect();
        take.source?.disconnect();
        if (take.context && take.context.state !== 'closed') take.context.close().catch(() => {});
    }

    function discard(text = '') {
        if (session) release(session);
        session = null;
        preview.pause();
        preview.removeAttribute('src');
        preview.load();
        if (url) URL.revokeObjectURL(url);
        url = '';
        field.value = '';
        controls('idle', text);
    }

    // Resample through the browser's audio engine. A fixed, metadata-free
    // PCM header lets the server validate the entire layout before storage.
    async function wave(take) {
        const size = Math.min(480000, Math.floor(take.samples * 16000 / take.rate));
        const offline = new OfflineAudioContext(1, size, 16000);
        const source = offline.createBufferSource();
        source.buffer = offline.createBuffer(1, take.samples, take.rate);
        let offset = 0;
        for (const part of take.blocks) {
            source.buffer.copyToChannel(part, 0, offset);
            offset += part.length;
        }
        take.blocks = [];
        source.connect(offline.destination);
        source.start();
        const audio = (await offline.startRendering()).getChannelData(0);
        const bytes = new Uint8Array(44 + 2 * size);
        const view = new DataView(bytes.buffer);
        const write = (at, value) => view.setUint32(at, value, true);
        const label = (at, text) => bytes.set(new TextEncoder().encode(text), at);
        label(0, 'RIFF'); write(4, bytes.length - 8); label(8, 'WAVEfmt '); write(16, 16);
        view.setUint16(20, 1, true); view.setUint16(22, 1, true);
        write(24, 16000); write(28, 32000);
        view.setUint16(32, 2, true); view.setUint16(34, 16, true);
        label(36, 'data'); write(40, 2 * size);
        for (let i = 0; i < size; i++) {
            const sample = Math.min(1, Math.max(-1, audio[i]));
            view.setInt16(44 + 2 * i, Math.round(sample * 32767), true);
        }
        return bytes;
    }

    async function finish() {
        const take = session;
        if (!take?.recording) return;
        take.recording = false;
        release(take);
        if (take.samples < take.rate / 4) return discard(ui('Record a little longer.'));
        controls('working', ui('Preparing preview…'));
        try {
            const bytes = await wave(take);
            if (session !== take) return;
            let binary = '';
            for (let i = 0; i < bytes.length; i += 8192)
                binary += String.fromCharCode(...bytes.subarray(i, i + 8192));
            field.value = btoa(binary);
            url = URL.createObjectURL(new Blob([bytes], {type: 'audio/wav'}));
            preview.src = url;
            controls('preview', ui('Listen before sending. Only you can hear this preview.'));
        } catch {
            if (session === take) discard(ui('Could not prepare your recording.'));
        }
    }

    record.addEventListener('click', async () => {
        if (session || busy || document.hidden) return;
        const take = session = {blocks: [], samples: 0, recording: false};
        controls('working', ui('Waiting for microphone access…'));
        try {
            const context = take.context = new AudioContext();
            await context.resume();
            if (session !== take) return;
            await context.audioWorklet.addModule(moduleUrl);
            if (session !== take) return;
            const stream = await navigator.mediaDevices.getUserMedia({audio: {channelCount: 1}, video: false});
            if (session !== take || document.hidden || !root.isConnected) {
                stream.getTracks().forEach(track => track.stop());
                if (session === take) discard();
                return;
            }
            take.stream = stream;
            take.rate = context.sampleRate;
            take.source = context.createMediaStreamSource(stream);
            take.node = new AudioWorkletNode(context, 'community-voice', {channelCount: 1, channelCountMode: 'explicit'});
            take.node.port.onmessage = event => {
                if (session !== take || !take.recording) return;
                take.blocks.push(event.data);
                take.samples += event.data.length;
                const second = Math.floor(take.samples / take.rate);
                if (second !== take.second) {
                    take.second = second;
                    status.textContent = ui('Recording') + ' · ' + second + ' / 30 s';
                }
                if (take.samples >= take.rate * 30) finish();
            };
            take.recording = true;
            take.node.onprocessorerror = () => {
                if (session === take) discard(ui('Recording stopped.'));
            };
            for (const track of stream.getAudioTracks()) track.onended = () => {
                if (session === take && take.recording) finish();
            };
            controls('recording', ui('Recording'));
            take.source.connect(take.node).connect(context.destination);
            take.timer = setTimeout(finish, 30000);
        } catch {
            if (session === take) discard(ui('Microphone unavailable. Check your browser permissions.'));
        }
    });

    stop.addEventListener('click', finish);
    cancel.addEventListener('click', () => discard(ui('Recording discarded.')));
    // Never retry a submission automatically. A lost reply can mean the
    // message already arrived. The normal room poll displays saved notes.
    form.addEventListener('submit', async event => {
        event.preventDefault();
        event.stopPropagation();
        if (busy || !url || !field.value) return;
        const take = session;
        const abort = new AbortController();
        const timeout = setTimeout(() => abort.abort(), 30000);
        busy = true;
        preview.pause();
        controls('sending', ui('Sending…'));
        try {
            const result = await fetch(form.getAttribute('action'), {
                method: 'POST', body: new FormData(form), signal: abort.signal, redirect: 'error',
                credentials: 'same-origin', mode: 'same-origin', cache: 'no-store',
                headers: {'X-CommunityEx-Chat': '1'}
            });
            if (session !== take) return;
            if (result.status === 204) discard(ui('Voice note sent.'));
            else if ([401, 403, 404].includes(result.status)) discard(ui('Voice notes unavailable. Refresh chat.'));
            else {
                const page = new DOMParser().parseFromString(await result.text(), 'text/html');
                controls('preview', page.querySelector('main h1')?.textContent || ui('Could not send this voice note.'));
            }
        } catch {
            if (session === take) controls('preview', ui('Delivery uncertain. Check the conversation before trying again.'));
        } finally {
            clearTimeout(timeout);
            busy = false;
        }
    });
    document.addEventListener('visibilitychange', () => {
        if (document.hidden && session && !url) discard(ui('Recording discarded when you left chat.'));
    });
    window.addEventListener('pagehide', () => discard());
    const chat = root.closest('[data-chat]');
    if (chat) new MutationObserver((changes, observer) => {
        if (!root.isConnected) { observer.disconnect(); discard(); }
        else if (!chat.querySelector('.cx-compose')) {
            if (!root.hidden) discard();
            root.hidden = true;
        } else root.hidden = false;
    }).observe(chat, {childList: true, subtree: true});
    root.hidden = false;
})();
