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
        const find = selector => editor.querySelector(selector);
        const enable=find('[data-palette-enable]'), body=find('.palette-body');
        const font=find('[data-palette-font]'), density=find('[data-palette-density]');
        const radius=find('[data-palette-radius]');
        const fields=Array.from(body.querySelectorAll('[data-color]'));
        const presets=Array.from(body.querySelectorAll('[data-palette-preset]'));
        const modes=Array.from(body.querySelectorAll('[data-palette-mode]'));
        const keyList=['base','paper','ink','accent','button'];
        function preview(mode) {
            const inputs=keyList.map(key => mode.querySelector('[data-color='+key+']'));
            const sample=mode.querySelector('.palette-sample');
            const report=mode.querySelector('.palette-report');
            const c={};
            inputs.forEach((input,i) => {
                input.setCustomValidity('');
                const value=input.value.toLowerCase();
                if (!hex.test(value)) return;
                const picker=input.parentElement.querySelector('input[type=color]');
                if (picker.value!==value) picker.value=value;
                c[keyList[i]]=value;
            });
            report.hidden=false;
            if (Object.keys(c).length!==keyList.length) {
                report.textContent='Use six digits after # for each color.';
                report.dataset.error='true';
                return;
            }
            surfaces(c);
            // Set only the validated preview colors. The active site palette stays intact.
            for (const [key,value] of Object.entries(c)) sample.style.setProperty('--sample-'+key,value);
            sample.style.setProperty('--sample-radius',radius.value!=='' && radius.validity.valid ? radius.valueAsNumber+'px':'12px');
            sample.dataset.font=font.value;
            sample.dataset.density=density.value;
            sample.hidden=false;

            const score = key => Math.min(contrast(c[key],c.base),contrast(c[key],c.paper));
            const ratio = value => (Math.floor(value*10)/10).toFixed(1)+':1';
            const text=score('ink'), links=score('accent');
            const help=[];
            for (const [index,name,value] of [[2,'Text',text],[3,'Links',links]]) {
                if (value>=4.5) continue;
                const message=name+' need'+(index===2?'s':'')+' 4.5:1 contrast on the page and cards.';
                inputs[index].setCustomValidity(message);
                help.push(message);
            }
            report.dataset.error=String(!!help.length);
            report.textContent=['Text '+ratio(text),'Links '+ratio(links),'Buttons '+ratio(contrast(c.button,c['button-ink']))].join(' · ')
                +(help.length?' '+help.join(' '):'');
        }
        function refresh() {
            body.hidden=body.disabled=!enable.checked;
            if (!enable.checked) return;
            modes.forEach(preview);
            const colors=fields.map(input => input.value.toLowerCase()).join(',');
            presets.forEach(button => button.setAttribute('aria-pressed',String(colors===button.dataset.palettePreset)));
        }
        fields.forEach(input => {
            const picker=input.parentElement.querySelector('input[type=color]');
            picker.hidden=false;
            picker.addEventListener('input', () => {input.value=picker.value;});
            input.addEventListener('change', () => {
                if (/^[0-9a-f]{6}$/i.test(input.value)) input.value='#'+input.value;
            });
        });
        presets.forEach(button => button.addEventListener('click', () => {
            const values=button.dataset.palettePreset.split(',');
            if (values.length!==fields.length || !values.every(color => hex.test(color))) return;
            fields.forEach((field,i) => {field.value=values[i];});
            refresh();
        }));
        find('[data-palette-reset]').addEventListener('click', () => {
            body.querySelectorAll('input').forEach(input => {input.value=input.defaultValue;});
            body.querySelectorAll('select').forEach(select => {
                select.selectedIndex=Math.max(0,Array.from(select.options).findIndex(option => option.defaultSelected));
            });
            refresh();
        });
        find('.palette-presets').hidden=false;
        editor.addEventListener('input',refresh);
        editor.addEventListener('change',refresh);
        editor.closest('form')?.addEventListener('reset',() => requestAnimationFrame(refresh));
        refresh();
    }
    document.querySelectorAll('[data-palette-editor]').forEach(init);
})();
