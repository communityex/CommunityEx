'use strict';

(() => {
    const check = condition => { if (!condition) throw new Error('Invalid voice transport.'); };
    function options(config) {
        const direct = config.direct === true;
        check(Array.isArray(config.iceServers));
        const common = {bundlePolicy:'max-bundle', rtcpMuxPolicy:'require', iceCandidatePoolSize:0};
        if (direct) {
            check(config.iceTransportPolicy === 'all' && !config.iceServers.length);
            return {...common, iceServers:[], iceTransportPolicy:'all'};
        }
        check(config.iceTransportPolicy === 'relay' && config.iceServers.length === 1);
        const {urls, username, credential} = config.iceServers[0];
        check(typeof urls === 'string' && /^(turns?):[a-z0-9.-]+:[1-9]\d{0,4}\?transport=(udp|tcp)$/.test(urls));
        check(typeof username === 'string' && username && typeof credential === 'string' && credential);
        check(Array.isArray(config.relayAddresses) && config.relayAddresses.length && config.expires * 1000 > Date.now());
        return {...common, iceServers:[{urls,username,credential}], iceTransportPolicy:'relay'};
    }

    function candidate(line, config) {
        const match = /^a=candidate:[a-zA-Z0-9+/]{1,32} 1 (udp|UDP|tcp|TCP) \d{1,10} ([a-zA-Z0-9.:-]{1,253}) ([1-9]\d{0,4}) typ (host|relay)(.*)$/.exec(line);
        check(match && Number(match[3]) <= 65535);
        const [, protocol, ip, port, type, attributes] = match;
        if (config.direct === true) {
            const ipv4 = ip.split('.');
            const valid = ipv4.length === 4 && ipv4.every(n => /^(0|[1-9]\d{0,2})$/.test(n) && Number(n) <= 255);
            check(type === 'host' && (valid || /^[a-zA-Z0-9-]{1,63}\.local$/.test(ip) ||
                (/^[a-fA-F0-9:]+$/.test(ip) && ip.includes(':') && new URL('https://[' + ip + ']/').hostname)));
            check(/^(?: tcptype (?:active|passive|so))?(?: (?:generation|network-id|network-cost) \d{1,10}| ufrag [a-zA-Z0-9+/]{1,256})*$/.test(attributes));
        } else {
            check(type === 'relay' && protocol.toLowerCase() === 'udp' && config.relayAddresses.includes(ip));
            check(/^(?: raddr 0\.0\.0\.0 rport 0)?(?: (?:generation|network-id|network-cost) \d{1,10}| ufrag [a-zA-Z0-9+/]{1,256})*$/.test(attributes));
        }
        return ip + ':' + port;
    }

    // Exchange a single, complete audio description. A relay candidate may
    // include a related address. Redact it before leaving this browser.
    function describe(text, config, local) {
        check(typeof text === 'string' && text.length <= 24576 && !/[^\x20-\x7e\r\n]/.test(text));
        let lines = text.replace(/\r\n/g,'\n').split('\n');
        if (lines.at(-1) === '') lines.pop();
        check(lines.length <= 256 && lines[0] === 'v=0');
        if (local && config.direct !== true) lines = lines.map(line => line.startsWith('a=candidate:') ?
            line.replace(/ raddr [^ ]+ rport \d+(?= |$)/,' raddr 0.0.0.0 rport 0') : line);
        const candidates = new Set();
        const once = new Set();
        let address, port, rtcp;
        for (const line of lines) {
            check(line.length <= 2048 && !line.includes('\r'));
            const key = line.startsWith('a=') ? line.split(':',1)[0] : line.slice(0,2);
            if (['v=','o=','s=','t=','c=','m=','a=rtcp','a=ice-ufrag','a=ice-pwd','a=mid','a=fingerprint','a=rtcp-mux','a=setup'].includes(key)) {
                check(!once.has(key));
                once.add(key);
            }
            if (line.startsWith('a=candidate:')) {
                check(port && candidates.size < 32);
                candidates.add(candidate(line,config));
            } else if (/^m=audio [1-9]\d{0,4} UDP\/TLS\/RTP\/SAVPF(?: \d{1,3})+$/.test(line)) port = line.split(' ')[1];
            else if (/^c=IN IP[46] [a-zA-Z0-9.:-]+$/.test(line)) {
                check(config.direct === true || line.startsWith('c=IN IP4 '));
                address = line.split(' ')[2];
            } else if (/^a=rtcp:\d{1,5} IN IP[46] [a-zA-Z0-9.:-]+$/.test(line)) rtcp = line.split(' ')[3] + ':' + line.split(' ')[0].slice(7);
            else check(/^(?:v=0|s=-|t=0 0|o=[a-zA-Z0-9_./-]+ \d+ \d+ IN IP4 (?:127\.0\.0\.1|0\.0\.0\.0)|a=(?:setup:(?:actpass|active|passive)|fingerprint:sha-256 (?:[\da-fA-F]{2}:){31}[\da-fA-F]{2}|ice-ufrag:[a-zA-Z0-9+/]{4,256}|ice-pwd:[a-zA-Z0-9+/]{22,256}|rtcp-mux|rtcp-rsize|extmap-allow-mixed|end-of-candidates|sendrecv|ice-options:trickle(?: renomination)?|group:BUNDLE [a-zA-Z0-9_-]+)|a=(?:msid-semantic|mid|msid|ssrc|ssrc-group|extmap|rtpmap|fmtp|rtcp-fb|rtcp-xr|ptime|maxptime):[\x20-\x7e]+|b=(?:AS|TIAS):\d+)$/.test(line));
        }
        for (const key of ['o=','s=','t=','a=setup','a=fingerprint','a=ice-ufrag','a=ice-pwd','a=rtcp-mux']) check(once.has(key));
        check(candidates.size && ((address === '0.0.0.0' && port === '9') || candidates.has(address + ':' + port)));
        check(!rtcp || rtcp === '0.0.0.0:9' || candidates.has(rtcp));
        return lines.join('\r\n') + '\r\n';
    }

    window.cxTurnConnect = async ({stream,initiator,configuration,exchange,audio,failed,signal}) => {
        check(!signal.aborted && stream.getTracks().length === 1 && stream.getAudioTracks().length === 1);
        const config = options(configuration);
        const peer = new RTCPeerConnection(config);
        let active = false, closed = false, received = false, rejectSetup;
        const stop = new Promise((_, reject) => { rejectSetup = reject; });
        const deadline = setTimeout(() => close(true),45000);
        function close(broken = false) {
            if (closed) return;
            closed = true;
            signal.removeEventListener('abort',abort);
            clearTimeout(deadline);
            peer.close();
            audio.srcObject = null;
            if (!active) rejectSetup(new Error('Voice connection unavailable.'));
            else if (broken && !signal.aborted) failed();
        }
        const abort = () => close();
        signal.addEventListener('abort',abort,{once:true});
        const guard = () => check(!closed && !signal.aborted);
        const wait = async ms => {
            await new Promise(resolve => setTimeout(resolve,ms));
            guard();
        };
        function state() {
            if (['failed','disconnected','closed'].includes(peer.connectionState) ||
                ['failed','disconnected','closed'].includes(peer.iceConnectionState)) close(true);
        }
        peer.onconnectionstatechange = state;
        peer.oniceconnectionstatechange = state;
        peer.ontrack = event => {
            if (closed) return;
            if (received || event.track.kind !== 'audio') return close(true);
            received = true;
            event.track.onended = () => close(true);
            audio.srcObject = new MediaStream([event.track]);
            audio.play().catch(() => close(true));
        };
        peer.onicecandidate = event => {
            const ice = event.candidate;
            if (!ice?.candidate) return;
            if (configuration.direct === true) {
                if (ice.type && ice.type !== 'host') close(true);
            } else if ((ice.type && ice.type !== 'relay') ||
                (ice.address && !configuration.relayAddresses.includes(ice.address)) ||
                (ice.url && ice.url !== config.iceServers[0].urls)) close(true);
        };
        async function remote(sdp) {
            while (!sdp) {
                await wait(2000);
                sdp = await exchange('');
                guard();
            }
            await peer.setRemoteDescription({type:initiator?'answer':'offer',sdp:describe(sdp,configuration,false)});
            guard();
        }
        async function setup() {
            check(peer.getConfiguration().iceTransportPolicy === config.iceTransportPolicy);
            peer.addTrack(stream.getAudioTracks()[0],stream);
            if (!initiator) await remote(await exchange(''));
            guard();
            const local = initiator ? await peer.createOffer() : await peer.createAnswer();
            guard();
            await peer.setLocalDescription(local);
            guard();
            while (peer.iceGatheringState !== 'complete') await wait(80);
            const reply = await exchange(describe(peer.localDescription.sdp,configuration,true));
            guard();
            if (initiator) await remote(reply);
            while (!received || peer.connectionState !== 'connected') await wait(100);
            active = true;
            clearTimeout(deadline);
        }
        try { await Promise.race([setup(),stop]); }
        catch (error) { close(); throw error; }
        return () => close();
    };
})();
