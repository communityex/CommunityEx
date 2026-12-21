'use strict';

(() => {
    const hex = /^#[a-f0-9]{6}$/i;
    const channels = color => [1,3,5].map(i => parseInt(color.slice(i,i+2),16));
    const luminance = color => channels(color).reduce((total,v,i) => {
        const n = v/255;
        const linear = n <= 0.04045 ? n/12.92 : ((n+0.055)/1.055)**2.4;
        return total + linear * [0.2126,0.7152,0.0722][i];
    },0);
    function contrast(a,b) {
        const x = luminance(a), y = luminance(b);
        return (Math.max(x,y)+0.05)/(Math.min(x,y)+0.05);
    }
    function mix(a,b,percent) {
        const second = channels(b);
        return '#' + channels(a).map((value,i) =>
            Math.round((value*(100-percent)+second[i]*percent)/100).toString(16).padStart(2,'0')
        ).join('');
    }
    // Match the derived tints in ThemePalette.php, including threshold fallbacks.
    function surfaces(c) {
        for (const [key,other,amount] of [['shade','ink',3],['soft','accent',9]]) {
            for (let step=amount;step>=0;step--) {
                c[key]=mix(c.paper,c[other],step);
                if (Math.min(contrast(c.ink,c[key]),contrast(c.accent,c[key]))>=4.5) break;
            }
        }
        for (let step=68;step<=100;step+=2) {
            c.dim=mix(c.paper,c.ink,step);
            if ([c.paper,c.base,c.shade,c.soft].every(bg => contrast(c.dim,bg)>=4.5)) break;
        }
        c.line=mix(c.paper,c.ink,15);
        c['button-ink']=contrast('#000000',c.button)>contrast('#ffffff',c.button)?'#000000':'#ffffff';
    }
    function init(editor) {
        const find=selector => editor.querySelector(selector);
        const all=selector => Array.from(editor.querySelectorAll(selector));
        const enable=find('[data-palette-enable]'), body=find('.palette-body');
        const sample=find('[data-palette-preview]'), status=find('[data-palette-status]');
        const form=editor.closest('form'), undo=find('[data-palette-undo]'), redo=find('[data-palette-redo]');
        const fields=all('[data-color]'), presets=all('[data-palette-preset]');
        const modes=all('[data-palette-mode]'), buttons=all('.palette-switches button');
        const sizes=all('.palette-dimension').map(group => ({
            key:group.dataset.dimension,number:group.querySelector('[type=number]'),slider:group.querySelector('[type=range]')
        }));
        const setting=name => form?.elements.namedItem(name);
        const image=form?.querySelector('.art-preview[src*="slot=logo"]');
        const mark=find('.palette-mark');
        if (image && new URL(image.src).origin===location.origin) {
            const logo=image.cloneNode(false);
            logo.className=''; logo.alt='';
            logo.addEventListener('error',() => { logo.remove(); brand(); });
            mark.append(logo);
        }
        function brand() {
            find('[data-sample-title]').textContent=setting('theme_name')?.value.trim() || 'CommunityEx';
            const logo=mark.querySelector('img');
            if (logo) logo.hidden=!!setting('clear_logo')?.checked;
            mark.querySelector('svg').toggleAttribute('hidden',!!logo && !logo.hidden);
        }
        // Store only the appearance fields. Artwork and the form's other settings are independent.
        const controls=all('.palette-body [name]');
        const snapshot=() => controls.map(field => field.value);
        const saved=controls.map(field => field.tagName==='SELECT' ?
            (Array.from(field.options).find(option => option.defaultSelected) || field.options[0]).value :
            field.defaultValue);
        const same=(a,b) => a.every((value,i) => value===b[i]);
        // Compare the same starting palette that Restore saved uses. The saved
        // view is read-only: it never replaces inputs, validity or undo history.
        const initial=new Map(controls.map((field,i) => [field,saved[i]]));
        const compare=document.createElement('div');
        compare.className='palette-compare';
        compare.setAttribute('role','group');
        compare.setAttribute('aria-label','Compare colors and typography');
        const details=document.createElement('details');
        details.className='palette-differences';
        const summary=document.createElement('summary'), differences=document.createElement('ul');
        details.append(summary,differences);
        find('.palette-canvas').before(compare);
        find('.palette-canvas').after(details);
        let before=false;
        function versionButton(label,isBefore) {
            const button=document.createElement('button');
            button.type='button';
            button.dataset.compare=isBefore?'saved':'edited';
            const colors=document.createElement('span');
            colors.setAttribute('aria-hidden','true');
            for (let i=0;i<5;i++) colors.append(document.createElement('i'));
            button.append(colors,label);
            button.addEventListener('click',() => {before=isBefore;refresh();});
            compare.append(button);
            return button;
        }
        const original=versionButton(enable.defaultChecked?'Saved':'Starting',true);
        const edited=versionButton('Edited',false);
        const chipKeys=['base','paper','ink','accent','button'];
        function comparison(mode,colors) {
            const prior={};
            for (const input of mode.querySelectorAll('[data-color]')) prior[input.dataset.color]=initial.get(input);
            surfaces(prior);
            for (const [button,palette] of [[original,prior],[edited,colors]]) {
                button.setAttribute('aria-pressed',String(before===(button===original)));
                button.querySelectorAll('i').forEach((chip,index) => {
                    chip.style.backgroundColor=palette?.[chipKeys[index]] || 'transparent';
                });
            }
            differences.replaceChildren();
            for (const field of controls) {
                const old=initial.get(field);
                if (old===field.value) continue;
                const item=document.createElement('li'), label=document.createElement('strong');
                const group=field.closest('[data-palette-mode]');
                const name=field.labels[0].firstChild.textContent.trim();
                label.textContent=group?group.querySelector('legend').textContent+' · '+name:name;
                const text=value => field.tagName==='SELECT' ?
                    Array.from(field.options).find(o => o.value===value)?.textContent : value || 'Default';
                item.append(label,text(old)+' → '+text(field.value));
                differences.append(item);
            }
            const count=differences.childElementCount;
            details.hidden=!count;
            summary.textContent=count===1?'1 palette change':count+' palette changes';
            return before?prior:colors;
        }
        const history=[saved];
        let cursor=0, editing=null;
        function record(target=null) {
            before=false;
            const data=snapshot();
            if (!same(data,history[cursor])) {
                history.length=cursor+1;
                // A field edit, including a continuous slider drag, is one undo step.
                if (target && editing===target && cursor>0) history[cursor]=data;
                else {
                    history.push(data);
                    if (history.length>81) history.shift();
                    cursor=history.length-1;
                }
                editing=target;
            }
            refresh();
        }
        function restore(index) {
            before=false;
            editing=null;
            cursor=index;
            controls.forEach((field,i) => { field.value=history[cursor][i]; });
            refresh();
        }
        function colors(mode) {
            const inputs=Array.from(mode.querySelectorAll('[data-color]'));
            const report=mode.querySelector('.palette-report');
            const c={};
            inputs.forEach(input => {
                input.setCustomValidity('');
                const value=input.value.toLowerCase();
                if (!hex.test(value)) return;
                const picker=input.parentElement.querySelector('[type=color]');
                if (picker.value!==value) picker.value=value;
                c[input.dataset.color]=value;
            });
            report.hidden=false;
            if (Object.keys(c).length!==inputs.length) {
                report.textContent='Use six digits after # for each color.';
                report.dataset.error='true';
                return null;
            }
            surfaces(c);
            const ratio=value => (Math.floor(value*10)/10).toFixed(1)+':1';
            const scores=[], help=[];
            for (const [key,label] of [['ink','Text'],['accent','Links']]) {
                const page=contrast(c[key],c.base), card=contrast(c[key],c.paper);
                scores.push(label+' '+ratio(Math.min(page,card)));
                if (Math.min(page,card)>=4.5) continue;
                const surface=page<4.5 && card<4.5?'page and cards':page<4.5?'page':'cards';
                const message=label+(key==='ink'?' needs':' need')+' 4.5:1 contrast on the '+surface+'.';
                mode.querySelector('[data-color='+key+']').setCustomValidity(message);
                help.push(message);
            }
            scores.push('Buttons '+ratio(contrast(c.button,c['button-ink'])));
            report.dataset.error=String(!!help.length);
            report.textContent=scores.join(' · ')+(help.length?' '+help.join(' '):'');
            return c;
        }
        function layout() {
            const midnight=setting('layout')?.value==='midnight';
            const values={font_size:15,line_height:155,radius:midnight?14:15,width:midnight?1460:1230,avatar_radius:50};
            const valid=input => input.value!=='' && input.validity.valid;
            const previous={...values};
            for (const {number,slider,key} of sizes) {
                // Match the server's integer format, including a valid zero radius.
                number.setCustomValidity(number.value && !/^(?:0|[1-9][0-9]{0,3})$/.test(number.value)?'Use a whole number without leading zeros.':'');
                if (key==='button_radius') values[key]=valid(find('[data-palette-radius]'))?Math.min(values.radius,12):9;
                if (valid(number)) values[key]=number.valueAsNumber;
                const originalValue=initial.get(number);
                if (originalValue!=='') previous[key]=Number(originalValue);
                else if (key==='button_radius') previous[key]=initial.get(find('[data-palette-radius]'))!==''?Math.min(previous.radius,12):9;
                slider.value=values[key];
                slider.setAttribute('aria-valuetext',(valid(number)?'':'Default, ')+values[key]+(key.endsWith('height') || key==='avatar_radius'?' percent':' pixels'));
            }
            if (before) Object.assign(values,previous);
            const style=sample.style;
            style.fontSize=values.font_size/16+'rem';
            style.lineHeight=String(values.line_height/100);
            style.setProperty('--sample-radius',values.radius+'px');
            style.setProperty('--sample-button-radius',values.button_radius+'px');
            style.setProperty('--sample-avatar-radius',values.avatar_radius+'%');
            // Represent the desktop content width proportionally inside the smaller canvas.
            style.setProperty('--sample-width',(74+20*(values.width-1060)/860)+'%');
            for (const key of ['font','density']) {
                const input=find('[data-palette-'+key+']');
                sample.dataset[key]=before?initial.get(input):input.value;
            }
        }
        function refresh() {
            body.hidden=body.disabled=!enable.checked;
            if (!enable.checked) return;
            let ready=true;
            for (const mode of modes) {
                const c=colors(mode);
                const selected=mode.dataset.paletteMode===sample.dataset.mode;
                mode.dataset.active=String(selected);
                if (!c || mode.querySelector('.palette-report').dataset.error==='true') ready=false;
                if (!selected) continue;
                // Never show another mode's colors under the selected label.
                const shown=comparison(mode,c);
                sample.hidden=!shown;
                find('.palette-empty').hidden=!!shown;
                if (shown) for (const [key,value] of Object.entries(shown)) sample.style.setProperty('--sample-'+key,value);
            }
            layout();
            brand();
            const swatches=fields.map(input => input.value.toLowerCase()).join(',');
            presets.forEach(button => button.setAttribute('aria-pressed',String(swatches===button.dataset.palettePreset)));
            buttons.forEach(button => {
                const active=['mode','view','device'].some(key => button.getAttribute('data-preview-'+key)===sample.dataset[key]);
                button.setAttribute('aria-pressed',String(active));
            });
            all('[data-sample-view]').forEach(page => { page.hidden=page.dataset.sampleView!==sample.dataset.view; });
            undo.disabled=cursor===0;
            redo.disabled=cursor===history.length-1;
            const changed=!same(saved,history[cursor]);
            status.textContent=before?(enable.defaultChecked?'Saved palette':'Starting palette'):!ready?'Check colors':sizes.some(({number}) => !number.validity.valid)?'Check sizes':
                changed?'Unsaved changes':'';
        }
        for (const key of ['mode','view','device']) {
            const attr='data-preview-'+key;
            all('['+attr+']').forEach(button => button.addEventListener('click',() => {
                sample.dataset[key]=button.getAttribute(attr);
                refresh();
            }));
        }
        fields.forEach(input => {
            const picker=input.parentElement.querySelector('[type=color]');
            // Unsupported color inputs become duplicate text fields beside the hex value.
            picker.hidden=picker.type!=='color';
            for (const event of ['input','change']) picker.addEventListener(event,() => { input.value=picker.value; });
            input.addEventListener('change',() => {
                if (/^[0-9a-f]{6}$/i.test(input.value)) input.value='#'+input.value;
            });
        });
        sizes.forEach(({number,slider}) => {
            slider.parentElement.hidden=false;
            for (const event of ['input','change']) slider.addEventListener(event,() => { number.value=slider.value; });
        });
        presets.forEach(button => button.addEventListener('click',() => {
            const values=button.dataset.palettePreset.split(',');
            if (values.length!==fields.length || !values.every(color => hex.test(color))) return;
            fields.forEach((field,i) => { field.value=values[i]; });
            record();
        }));
        undo.addEventListener('click',() => restore(cursor-1));
        redo.addEventListener('click',() => restore(cursor+1));
        find('[data-palette-reset]').addEventListener('click',() => {
            controls.forEach((field,i) => { field.value=saved[i]; });
            record();
        });
        for (const name of ['theme_name','clear_logo','layout']) setting(name)?.addEventListener('input',refresh);
        for (const event of ['input','change']) editor.addEventListener(event,e => {
            const mode=e.target.closest('[data-palette-mode]');
            if (mode) sample.dataset.mode=mode.dataset.paletteMode;
            record(e.target);
            if (event==='change') editing=null;
        });
        editor.addEventListener('focusout',() => { editing=null; });
        form?.addEventListener('reset',() => requestAnimationFrame(() => record()));
        find('.palette-stage').hidden=find('.palette-tools').hidden=false;
        record();
    }
    document.querySelectorAll('[data-palette-editor]').forEach(init);
})();
