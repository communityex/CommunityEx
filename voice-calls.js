'use strict';

// This processor produces mono speech packets. A muted track contributes
// silence and the browser stops sending as soon as the call is closed.
if (typeof AudioWorkletProcessor !== 'undefined') {
    registerProcessor('cx-call',class extends AudioWorkletProcessor {
        constructor() {
            super();
            this.samples = new Int16Array(24000);
            this.phase = this.at = 0;
        }
        process(inputs) {
            const input = inputs[0]?.[0];
            if (input) for (const x of input) {
                this.phase += 16000;
                if (this.phase < sampleRate) continue;
                this.phase -= sampleRate;
                this.samples[this.at++] = Math.round(Math.max(-1,Math.min(1,x))*32767);
                if (this.at === this.samples.length) {
                    this.port.postMessage(this.samples.buffer,[this.samples.buffer]);
                    this.samples = new Int16Array(24000);
                    this.at = 0;
                }
            }
            return true;
        }
    });
} else (() => {
    const root = document.querySelector('[data-call]');
    if (!root || !window.isSecureContext || !navigator.mediaDevices?.getUserMedia) return;
    const mode = root.dataset.mode, moduleUrl = document.currentScript.src;
    const form = document.querySelector('.cx-read');
    if (!form || (mode === 'host' && !window.AudioWorkletNode)) return;
    const key = Array.from(crypto.getRandomValues(new Uint8Array(24)), x => x.toString(16).padStart(2,'0')).join('');
    const get = name => root.querySelector('[data-'+name+']');
    const invite=get('invite'), accept=get('accept'), end=get('end'), mute=get('mute'), label=get('state');
    const audio=root.querySelector('audio');
    let tag='', local=null, timer, state='idle', generation=0;
    function display(next,message) {
        state=next; label.textContent=message;
        invite.hidden=next!=='idle';
        accept.hidden=next!=='incoming';
        mute.hidden=next!=='active';
        end.hidden=['idle','busy'].includes(next);
        end.textContent=next==='incoming'?'Decline':'End call';
    }
    async function exchange(command,fields={},closing=false) {
        const body = new FormData(form);
        for (const [name,value] of Object.entries({action:'chat-call',id:root.dataset.id,key,tag,command,mode,...fields})) body.set(name,value);
        const response = await fetch(form.getAttribute('action'), {
            method:'POST', credentials:'same-origin', mode:'same-origin', redirect:'error', cache:'no-store', body,
            keepalive:closing, signal:AbortSignal.timeout(10000)
        });
        if (!response.ok) throw new Error('Call unavailable');
        return response.json();
    }
    function later(ms=5000) {
        clearTimeout(timer);
        timer=setTimeout(update,ms);
    }
    function leave(message,notify=true) {
        generation++;
        if (tag && notify) exchange(state==='incoming'?'decline':'end',{},true).catch(()=>{});
        tag='';
        const previous=local;
        local=null;
        previous?.abort.abort();
        previous?.stream?.getTracks().forEach(track=>track.stop());
        previous?.close?.();
        previous?.context?.close().catch(()=>{});
        audio.srcObject=null;
        mute.textContent='Mute';
        display('idle',message);
        later();
    }
    function play(call,packet) {
        if (!packet || local!==call) return;
        const samples=new Int16Array(Uint8Array.from(atob(packet),c=>c.charCodeAt(0)).buffer);
        const ctx=call.context, buffer=ctx.createBuffer(1,samples.length,16000);
        const floats=buffer.getChannelData(0);
        for (let i=0;i<samples.length;i++) floats[i]=samples[i]/32768;
        if (call.next>ctx.currentTime+3) return;
        const source=ctx.createBufferSource();
        source.buffer=buffer;
        source.connect(ctx.destination);
        call.next=Math.max(ctx.currentTime+0.04,call.next||0);
        source.start(call.next);
        call.next+=buffer.duration;
        root.dataset.received='1';
    }
    async function relay(call) {
        const ctx=call.context;
        await ctx.audioWorklet.addModule(moduleUrl);
        if (local!==call) return;
        const node=new AudioWorkletNode(ctx,'cx-call',{numberOfInputs:1,numberOfOutputs:0});
        const source=ctx.createMediaStreamSource(call.stream);
        source.connect(node);
        call.close=()=>{node.port.close();source.disconnect();};
        let busy=false;
        node.port.onmessage=async event=>{
            if (busy || local!==call) return;
            busy=true;
            try {
                const bytes=new Uint8Array(event.data);
                let raw='';
                for (let i=0;i<bytes.length;i+=4096) raw+=String.fromCharCode(...bytes.subarray(i,i+4096));
                const reply=await exchange('media',{packet:btoa(raw)});
                if (local!==call) return;
                if (reply.state!=='active' || reply.tag!==tag) return leave('Call ended',false);
                call.last=Date.now();
                for (const packet of reply.audio) play(call,packet);
            } catch { if (local===call) leave('Call disconnected'); }
            finally {busy=false;}
        };
    }
    async function connect(data) {
        const call=local;
        if (!call || call.connecting || data.mode!==mode) return;
        call.connecting=true; call.last=Date.now();
        display('active','Connecting…');
        if (mode==='host') await relay(call);
        else {
            const stop=await window.cxTurnConnect({stream:call.stream,initiator:data.caller,
                configuration:data.configuration,audio,signal:call.abort.signal,
                failed:()=>{if (local===call) leave('Call disconnected');},
                exchange:async sdp=>{
                    if (local!==call) throw new Error('Call closed');
                    const response=await exchange('sdp',{sdp});
                    if (response.tag!==tag || response.state!=='active') throw new Error('Call ended');
                    return response.sdp;
                }});
            if (local!==call) return stop();
            call.close=stop;
        }
        if (local===call) {
            display('active',mode==='host'?'Connected · HTTPS relay':mode==='turn'?'Connected · TURN':'Connected · Direct');
            later(4000);
        }
    }
    async function update() {
        if (state==='starting' || (!local && document.hidden)) return later();
        if (state==='active' && mode==='host') {
            if (Date.now()-local.last>13000) return leave('Audio stopped');
            return later(3000);
        }
        const serial=generation;
        try {
            const data=await exchange('status');
            if (serial!==generation) return;
            if (data.mode && mode!==data.mode) return leave('Connection mode changed. Reload chat.',false);
            if (data.state==='active' && local) {
                await connect(data);
                if (serial===generation) later(4000);
                return;
            }
            if (data.state==='ringing' && local) return later(2200);
            if (local) return leave('Call ended',false);
            tag=data.tag||'';
            if (data.state==='incoming') display('incoming','Incoming voice call');
            else if (data.state==='busy') display('busy','Call in another window');
            else if (state!=='idle') display('idle','');
            later(5000);
        } catch {
            if (serial!==generation) return;
            if (local) leave('Call disconnected');
            else later(15000);
        }
    }
    async function begin(command) {
        if (local) return;
        if (mode==='direct' && !confirm('This direct call can reveal your network address to the other person. Continue?')) return;
        clearTimeout(timer);generation++;
        const call=local={abort:new AbortController()};
        display('starting','Waiting for microphone permission…');
        try {
            if (mode==='host') {
                call.context=new AudioContext({latencyHint:'interactive'});
                await call.context.resume();
            }
            const stream=await navigator.mediaDevices.getUserMedia({video:false,audio:{echoCancellation:true,noiseSuppression:true,channelCount:1}});
            if (local!==call) return stream.getTracks().forEach(t=>t.stop());
            call.stream=stream;
            stream.getAudioTracks()[0].onended=()=>{if (local===call) leave('Microphone stopped');};
            const data=await exchange(command,{consent:mode==='direct'?'yes':'no'});
            if (local!==call) return;
            if (!data.tag || data.mode!==mode) return leave('Call unavailable',false);
            tag=data.tag;
            if (data.state==='active') await connect(data);
            else if (data.state==='ringing') {display('ringing','Calling…');later(2000);}
            else leave('Call unavailable',false);
        } catch { if (local===call) leave('Unable to start the call. Check the microphone and connection.'); }
    }
    invite.onclick=()=>begin('invite');
    accept.onclick=()=>begin('accept');
    end.onclick=()=>leave('Call ended');
    mute.onclick=()=>{
        const track=local?.stream?.getAudioTracks()[0];
        if (!track) return;
        track.enabled=!track.enabled;
        mute.textContent=track.enabled?'Mute':'Unmute';
    };
    window.addEventListener('pagehide',()=>{if (local) leave('Call ended'); clearTimeout(timer);});
    window.addEventListener('pageshow',event=>{if(event.persisted) later(100);});
    root.hidden=false;
    display('idle','');
    update();
})();

