'use strict';

// Plan a text-only inline edit. Rich lines use these offsets to preserve the
// styles of selected runs. Source lines retain their original block prefixes.
function cxTagEdit(line,start,end,tag,label,source=false) {
    if (typeof tag!=='string' || !/^[a-z][a-z0-9]{0,19}$/.test(tag)) return;
    const insert = start===end;
    if (!insert) {
        if (source && !start) start = line.match(/^\s*(?:(?:#{1,3}|[-*+>]|\d{1,6}[.)])\s+)?/)[0].length;
        const part = line.slice(start,end);
        if (!part.trim()) return;
        start += part.length-part.trimStart().length;
        end -= part.length-part.trimEnd().length;
    }
    // Reject edits that would split another pair or exceed the renderer's
    // nesting limit. A second click unwraps the selected content.
    const stack = [];
    let parents = 0, children = 0, unwrap;
    const tokens = /\[(\/?)([a-z][a-z0-9]{0,19})\](?!\(https?:\/\/)/gi;
    for (const m of line.matchAll(tokens)) {
        const key = m[2].toLowerCase(), pos=m.index, after=pos+m[0].length;
        if (start>pos && start<after || end>pos && end<after) return;
        if (!m[1]) stack.push({key,pos,after,depth:1});
        else if (stack.at(-1)?.key===key) {
            const first=stack.pop(), parent=stack.at(-1);
            if (parent) parent.depth=Math.max(parent.depth,1+first.depth);
            if (start>=after || end<=first.pos) continue;
            if (key==='code') return;
            if (!insert && key===tag && (start===first.pos || start===first.after) && (end===pos || end===after)) {
                unwrap={left:first.pos,right:after,start:first.after,end:pos,open:'',close:'',label:''};
            } else if (start>=first.after && end<=pos) parents++;
            else if (start<=first.pos && end>=after) children=Math.max(children,first.depth);
            else return;
        }
    }
    if (unwrap) return unwrap;
    if (parents+children>=4) return;
    const placeholder=insert ? String(label || tag).replace(/[\r\n\[\]]/g,' ').trim() || tag : '';
    return {left:start,right:end,start,end,open:'['+tag+']',close:'[/'+tag+']',label:placeholder};
}

(() => {
    // The editable DOM is a view. Store lines and inline runs, never HTML, in
    // the draft and history. Untouched source lines retain their original spelling.
    const marks = {bold:'**', italic:'*', strike:'~~', underline:'++', inline:'`'};
    const tags = {bold:'strong', italic:'em', strike:'del', underline:'u', inline:'code'};
    const blocks = {heading:'h2', subhead:'h3', heading3:'h4', quote:'div', bullets:'li', numbers:'li', code:'code'};
    const groups = {quote:'blockquote', bullets:'ul', numbers:'ol', code:'pre'};
    const prefixes = {heading:'# ', subhead:'## ', heading3:'### ', quote:'> ', bullets:'- '};
    const text = line => line.runs.map(r => r.text).join('');
    const width = line => line.runs.reduce((n,r) => n + r.text.length, 0);
    const point = (row,col) => ({row,col});
    const same = (a,b) => a.row === b.row && a.col === b.col;
    const caret = a => ({a,b:a});
    const edit = (type,runs) => ({type,runs:compact(runs)});
    const stylesEqual = (a,b) => Object.keys(a).length === Object.keys(b).length && Object.keys(a).every(k => a[k] === b[k]);
    function compact(runs) {
        const result = [];
        for (const run of runs) {
            if (!run.text) continue;
            const last = result[result.length-1];
            if (last && stylesEqual(last.style,run.style)) last.text += run.text;
            else result.push({...run});
        }
        return result;
    }
    function slice(line,start,end=Infinity) {
        const result = [];
        let at = 0;
        for (const r of line.runs) {
            const part = r.text.slice(Math.max(0,start-at), Math.max(0,end-at));
            if (part) result.push({text:part,style:r.style});
            at += r.text.length;
            if (at >= end) break;
        }
        return result;
    }
    function webAddress(value) {
        if (!/^https?:\/\//i.test(value) || /[\\\s<>"`]/.test(value) || value.length > 2048) return '';
        try {
            const url = new URL(value);
            if (!url.hostname || url.username || url.password) return '';
            return value;
        } catch { return ''; }
    }

    // Match Editor.php's bounded inline grammar. Every match is turned into
    // text nodes and a small fixed set of elements, including on source reload.
    function inline(value,links,style={},depth=0) {
        if (depth >= 4 || !/[`[*_~:+]/.test(value)) return [{text:value,style}];
        const rx = /`([^`]+)`|\[([^\[\]]{1,300})\]\((https?:\/\/(?:[^\s<>"()]|\([^\s<>"()]*\))+)\)|(https?:\/\/[^\s<>"`]+)|(?<!\*)\*\*\*(?=\S)(.{1,2048}?)(?<!\s)\*\*\*(?!\*)|(?<!\*)\*\*(?=\S)(.{1,2048}?)(?<!\s)\*\*(?!\*)|(?<!\*)\*(?=[^\s*])([^*]{1,2048})(?<!\s)\*(?!\*)|(?<!\w)_(?=[^\s_])([^_]{1,2048})(?<!\s)_(?!\w)|~~(?=\S)(.{1,2048}?)(?<!\s)~~|\+\+(?=\S)(.{1,2048}?)(?<!\s)\+\+/giu;
        const runs = [];
        const plain = str => { if (str) runs.push({text:str,style}); };
        let at = 0;
        for (const m of value.matchAll(rx)) {
            plain(value.slice(at,m.index));
            at = m.index + m[0].length;
            if (m[1]) runs.push({text:m[1],style:{...style,inline:true}});
            else if (m[3] || m[4]) {
                let url = m[3] || m[4].replace(/[.,!?;:']+$/,'');
                if (m[4] && url.endsWith(')') && url.split('(').length < url.split(')').length) url = url.slice(0,-1);
                if (!links || !webAddress(url)) plain(m[0]);
                else if (m[2]) runs.push(...inline(m[2],false,{...style,link:url},depth+1));
                else {
                    runs.push({text:url,style:{...style,link:url}});
                    plain(m[4].slice(url.length));
                }
            } else {
                const next = m[5] ? {bold:true,italic:true} : m[6] ? {bold:true} :
                    m[7] || m[8] ? {italic:true} : m[9] ? {strike:true} : {underline:true};
                runs.push(...inline(m.slice(5).find(Boolean),links,{...style,...next},depth+1));
            }
        }
        plain(value.slice(at));
        return runs;
    }

    function parse(source,links) {
        const rows = [];
        const input = source.replace(/\r\n?/g,'\n').split('\n');
        const fence = /^\s*(?:```|‵‵‵)(?:[a-z0-9_+.-]{1,24})?\s*$/i;
        for (let i=0; i<input.length; i++) {
            const raw = input[i];
            if (fence.test(raw)) {
                const block = {open:raw,close:''};
                const start = rows.length;
                while (++i < input.length && !fence.test(input[i])) {
                    rows.push({type:'code',block,raw:input[i],runs:[{text:input[i],style:{}}]});
                }
                block.close = input[i] || '';
                if (start === rows.length) rows.push({type:'code',block,runs:[]});
                continue;
            }
            const m = raw.match(/^(>|[-*+]|\d{1,6}[.)]|#{1,3})\s+(.*)$/);
            let type = 'plain';
            if (m) type = ({'>':'quote','#':'heading','##':'subhead','###':'heading3'})[m[1]] ||
                (/^\d/.test(m[1]) ? 'numbers' : 'bullets');
            rows.push({type,raw,runs:compact(inline(m ? m[2] : raw,links))});
        }
        return rows;
    }

    // Keep enclosing marks open across adjacent runs with mixed formatting.
    function serializeRuns(runs) {
        const out = [];
        const stack = [];
        function close(n,next) {
            while (stack.length > n) {
                const {key,url,mark,start} = stack.pop();
                const body = out.splice(start).join('');
                if (key === 'link') {
                    const bare = body===url && (!next || /^\s/.test(next.text));
                    out.push(bare ? url : '[' + body + '](' + url + ')');
                }
                else if (!body.trim()) out.push(body);
                else {
                    const content = body.trim();
                    const offset = body.indexOf(content);
                    // Two neighboring star runs can otherwise be read back as
                    // one triple delimiter. Use the alternate emphasis syntax.
                    const adjacent = out.at(-1)?.endsWith('*') || next?.style.bold;
                    const delimiter = key==='italic' && adjacent && !stack.some(m=>m.key==='bold') ? '_' : mark;
                    out.push(body.slice(0,offset) + delimiter + content + delimiter + body.slice(offset+content.length));
                }
            }
        }
        for (const run of runs) {
            const {text,style} = run;
            const keys = ['link','underline','strike','bold','italic','inline'].filter(k=>style[k]);
            let keep = 0;
            while (keep < stack.length && stack[keep].key===keys[keep] && style[keys[keep]]===stack[keep].url) keep++;
            close(keep,run);
            for (const key of keys.slice(keep)) {
                stack.push({key,url:style[key],mark:marks[key],start:out.length});
            }
            out.push(text);
        }
        close(0);
        return out.join('');
    }
    function serialize(rows) {
        // Toolbar state on an empty line must not make an empty post valid.
        if (rows.length===1 && !width(rows[0])) return '';
        const output = [];
        let number = 0;
        rows.forEach((row,i) => {
            const prev = rows[i-1], next = rows[i+1];
            if (row.type === 'code') {
                if (prev?.type !== 'code' || prev.block !== row.block) output.push(row.block?.open || '```');
                output.push(text(row));
                if (next?.type !== 'code' || next.block !== row.block) output.push(row.block?.close || '```');
                number = 0;
            } else {
                number = row.type === 'numbers' ? number + 1 : 0;
                const prefix = number ? number + '. ' : (prefixes[row.type] || '');
                output.push(row.raw ?? prefix + serializeRuns(row.runs));
            }
        });
        return output.join('\n');
    }

    window.CommunityExRich = function(body,options={}) {
        const links = options.allowLinks !== false;
        const element = document.createElement('div');
        element.className = 'compose-rich body';
        element.contentEditable = 'true';
        element.setAttribute('role','textbox');
        element.setAttribute('aria-multiline','true');
        element.setAttribute('aria-label',body.getAttribute('aria-label') || options.messageLabel || 'Message');
        element.setAttribute('aria-placeholder',body.placeholder);
        element.setAttribute('aria-required',String(body.required));
        element.dataset.placeholder = body.placeholder;
        element.spellcheck = body.spellcheck;
        const undo = [], redo = [];
        let value = body.value, rows = parse(value,links);
        let selected = caret(point(0,0)), pending = null;
        let active = true, composing = false, typing = null, internal = false;
        let nodes = [];
        const lastPoint = () => point(rows.length-1,width(rows[rows.length-1]));
        const collapsed = () => same(selected.a,selected.b);
        const rangeEnd = () => selected.b.col === 0 && selected.b.row > selected.a.row ? selected.b.row-1 : selected.b.row;
        const report = message => { options.onError?.(message); return false; };

        function paintLine(node,row) {
            node.replaceChildren();
            for (const run of row.runs) {
                if (!run.text) continue;
                let parent = node;
                if (links && run.style.link) {
                    const link = document.createElement('a');
                    link.setAttribute('href',run.style.link);
                    link.rel = 'ugc nofollow noreferrer';
                    parent.append(link);
                    parent = link;
                }
                for (const [key,tag] of Object.entries(tags)) if (run.style[key]) {
                    const tagNode = document.createElement(tag);
                    parent.append(tagNode);
                    parent = tagNode;
                }
                parent.append(document.createTextNode(run.text));
            }
            if (!node.firstChild) node.append(document.createElement('br'));
        }
        function render(previous) {
            element.dataset.empty = String(rows.length===1 && !width(rows[0]) && rows[0].type==='plain');
            if (previous && previous.length===rows.length && rows.every((r,i)=> r.type===previous[i].type && r.block===previous[i].block)) {
                rows.forEach((r,i) => { if (r!==previous[i]) paintLine(nodes[i],r); });
                return;
            }
            const fragment = document.createDocumentFragment();
            let group;
            nodes = rows.map((row,i) => {
                const previous = rows[i-1];
                const wrapper = groups[row.type];
                if (wrapper && (previous?.type !== row.type || previous.block !== row.block)) {
                    group = document.createElement(wrapper);
                    fragment.append(group);
                }
                const line = document.createElement(blocks[row.type] || 'div');
                line.dataset.line = i;
                paintLine(line,row);
                (wrapper ? group : fragment).append(line);
                return line;
            });
            element.replaceChildren(fragment);
        }

        // Save offsets in the text model, not live DOM ranges. Toolbar dialogs
        // can move focus or replace nodes without invalidating the selection.
        function locate(node,offset) {
            const host = node.nodeType===3 ? node.parentElement : node;
            const line = host.closest?.('[data-line]');
            if (line && element.contains(line)) {
                const range = document.createRange();
                range.setStart(line,0);
                range.setEnd(node,offset);
                return point(+line.dataset.line,range.toString().length);
            }
            const child = node.childNodes[offset];
            const next = child?.matches?.('[data-line]') ? child : child?.querySelector?.('[data-line]');
            if (next) return point(+next.dataset.line,0);
            const end = node.querySelectorAll?.('[data-line]');
            if (end?.length && offset>0) {
                const id = +end[end.length-1].dataset.line;
                return point(id,width(rows[id]));
            }
            return offset ? lastPoint() : point(0,0);
        }
        function remember() {
            const selection = document.getSelection();
            if (!active || composing || !selection?.rangeCount) return false;
            const range = selection.getRangeAt(0);
            if (!element.contains(range.commonAncestorContainer)) return false;
            const a = locate(range.startContainer,range.startOffset);
            const b = range.collapsed ? a : locate(range.endContainer,range.endOffset);
            if (same(a,selected.a) && same(b,selected.b)) return false;
            selected = {a,b};
            typing = pending = null;
            return true;
        }
        function domPoint({row,col}) {
            const walker = document.createTreeWalker(nodes[row],NodeFilter.SHOW_TEXT);
            for (let n = walker.nextNode(); n; n = walker.nextNode()) {
                if (col<=n.length) return [n,col];
                col -= n.length;
            }
            return [nodes[row],0];
        }
        function focus() {
            if (!active || element.hidden) return;
            element.focus({preventScroll:true});
            const range = document.createRange();
            range.setStart(...domPoint(selected.a));
            range.setEnd(...domPoint(selected.b));
            const sel = document.getSelection();
            sel.removeAllRanges();
            sel.addRange(range);
            if (range.collapsed && element.scrollHeight > element.clientHeight) {
                const rect = range.getBoundingClientRect(), box = element.getBoundingClientRect();
                if (rect.height && rect.bottom > box.bottom-8) element.scrollTop += rect.bottom-box.bottom+8;
                else if (rect.height && rect.top < box.top+8) element.scrollTop += rect.top-box.top-8;
            }
        }
        function selectionText() {
            const {a,b} = selected;
            return rows.slice(a.row,b.row+1).map((line,i) => text(line).slice(i ? 0 : a.col,i+a.row===b.row ? b.col : undefined)).join('\n');
        }

        function currentStyle() {
            if (pending && collapsed()) return pending;
            const {a,b} = selected;
            if (collapsed()) {
                const line = rows[a.row];
                const pos = Math.max(0,a.col-1);
                const style = {...slice(line,pos,pos+1)[0]?.style};
                // Typing after a link should not extend its destination label.
                if (style.link && slice(line,a.col,a.col+1)[0]?.style.link!==style.link) delete style.link;
                return style;
            }
            let common;
            for (let i=a.row;i<=rangeEnd();i++) {
                const parts = slice(rows[i],i===a.row ? a.col : 0,i===b.row ? b.col : Infinity);
                for (const {style} of parts) {
                    common ??= {...style};
                    for (const key of Object.keys(common)) if (style[key]!==common[key]) delete common[key];
                    if (!Object.keys(common).length) return {};
                }
            }
            return common || {};
        }
        function state() {
            const enabled = Object.keys(currentStyle());
            const type = rows[selected.a.row].type;
            if (type!=='plain' && rows.slice(selected.a.row,rangeEnd()+1).every(r=>r.type===type)) enabled.push(type);
            return {active:enabled,canUndo:undo.length>0,canRedo:redo.length>0};
        }
        function notify() { if (active) options.onState?.(state()); }
        const snapshot = () => ({rows,value,selected,pending});
        function publish(previous) {
            render(previous);
            focus();
            internal = true;
            try {
                body.value = value;
                body.dispatchEvent(new Event('input',{bubbles:true}));
            } finally { internal = false; }
            notify();
        }
        function change(next,selection,group='',force=false) {
            const source = serialize(next);
            if (body.maxLength>=0 && source.length>body.maxLength && source.length>=value.length) {
                if (force) { render(); focus(); }
                return report('This would exceed the character limit. Select a shorter passage.');
            }
            const time = performance.now();
            if (!group || typing?.key!==group || time>typing.until || !collapsed() || !same(typing.at,selected.a)) {
                undo.push(snapshot());
                if (undo.length>60) undo.shift();
            }
            redo.length = 0;
            const previous = rows;
            rows = next;
            selected = selection;
            value = source;
            pending = null;
            typing = group ? {key:group,until:time+800,at:selected.b} : null;
            publish(force ? null : previous);
            return true;
        }
        function travel(back) {
            const target = (back ? undo : redo).pop();
            if (!target) return false;
            (back ? redo : undo).push(snapshot());
            typing = null;
            ({rows,value,selected,pending} = target);
            publish();
            return true;
        }

        // A replacement may span any number of paragraphs. Only the outer
        // fragments and inserted rows need to be rebuilt.
        function replace(input,kind='insert',style=null,force=false,range=selected) {
            const {a,b} = range;
            const group = kind==='typing' || kind.startsWith('delete') ? kind : '';
            if (!input && !a.row && !a.col && same(b,lastPoint())) {
                return change([edit('plain',[])],caret(a),group,force);
            }
            const before = rows[a.row], after = rows[b.row];
            const left = slice(before,0,a.col), right = slice(after,b.col);
            const typingStyle = before.type==='code' ? {} : (style || currentStyle());
            const source = input.replace(/\r\n?/g,'\n');
            if (body.maxLength>=0 && source.length>body.maxLength) {
                if (force) {render();focus();}
                return report('The inserted text exceeds the character limit.');
            }
            const markdown = kind==='markdown' && before.type!=='code';
            const inserted = markdown ? parse(source,links) : source.split('\n').map((part,i) => {
                const type = i && !groups[before.type] ? 'plain' : before.type;
                const row = edit(type,[{text:part,style:typingStyle}]);
                if (type==='code') row.block = before.block;
                return row;
            });
            if (markdown && inserted[0].type!=='plain' && left.length) inserted.unshift(edit(before.type,[]));
            const first = inserted[0];
            inserted[0] = {...first,raw:undefined,runs:compact([...left,...first.runs])};
            const i = inserted.length-1, last = inserted[i];
            const pos = point(a.row+i,width(last));
            inserted[i] = {...last,raw:undefined,runs:compact([...last.runs,...right])};
            const next = [...rows.slice(0,a.row),...inserted,...rows.slice(b.row+1)];
            const changed = change(next,caret(pos),group,force);
            // A multiline edit can rebuild every block. Only highlight the
            // inserted quote, even when there are later quotes in the draft.
            if (changed && markdown) {
                const quote = inserted.findIndex(row => row.type==='quote');
                if (quote>=0) options.onQuote?.(nodes[a.row+quote].parentElement);
            }
            return changed;
        }
        function enter() {
            const {row} = selected.a;
            const line = rows[row];
            if (collapsed() && groups[line.type] && !width(line) && (line.type!=='code' || rows[row+1]?.type!=='code')) {
                const next = rows.slice();
                next[row] = edit('plain',[]);
                return change(next,selected);
            }
            return replace('\n');
        }
        const segmenter = typeof Intl.Segmenter==='function' ? new Intl.Segmenter(undefined,{granularity:'grapheme'}) : null;
        function erase(type) {
            if (!collapsed()) return replace('');
            const {row,col} = selected.a;
            const line = rows[row], content = text(line);
            const back = !type.endsWith('Forward');
            // The range removed by Backspace is not the user's selection.
            // History must restore the original caret, including after repeats.
            let range;
            if (back && !col) {
                if (line.type!=='plain') return formatBlock(line.type);
                if (!row) return false;
                range = {a:point(row-1,width(rows[row-1])),b:selected.b};
            } else if (!back && col===content.length) {
                if (row===rows.length-1) return false;
                range = {a:selected.a,b:point(row+1,0)};
            } else {
                const part = back ? content.slice(0,col) : content.slice(col);
                let n;
                if (type.includes('Line')) n=part.length;
                else if (type.includes('Word')) n=part.match(back ? /\S*\s*$/ : /^\s*\S*/)[0].length;
                else if (segmenter) n=segmenter.segment(content).containing(back ? col-1 : col).segment.length;
                else n=(back ? Array.from(part).pop() : Array.from(part)[0]).length;
                range = {a:point(row,back ? Math.max(0,col-n) : col),b:point(row,back ? col : Math.min(content.length,col+n))};
            }
            return replace('',type,{},false,range);
        }
        function formatBlock(tool) {
            const start = selected.a.row, end = rangeEnd();
            const remove = rows.slice(start,end+1).every(r=>r.type===tool);
            const next = rows.slice();
            for (let i=start;i<=end;i++) {
                const runs = tool==='code' ? [{text:text(rows[i]),style:{}}] : rows[i].runs;
                next[i] = edit(remove ? 'plain' : tool,runs);
            }
            const changed = change(next,selected);
            if (changed && tool==='quote' && !remove) options.onQuote?.(nodes[start].parentElement);
            return changed;
        }
        function formatInline(tool) {
            const {a,b} = selected;
            const style = currentStyle();
            const apply = old => {
                if (tool==='clear') return {};
                const next = {...old};
                if (style[tool]) delete next[tool];
                else next[tool] = true;
                return next;
            };
            if (collapsed() && tool!=='clear') {
                if (rows[a.row].type==='code') return false;
                pending = apply(style);
                typing = null;
                focus();
                notify();
                return true;
            }
            const next = rows.slice();
            for (let i=a.row;i<=rangeEnd();i++) {
                const line = rows[i];
                if (line.type==='code' && tool!=='clear') continue;
                const start = i===a.row && !collapsed() ? a.col : 0;
                const end = i===b.row && !collapsed() ? b.col : width(line);
                const middle = slice(line,start,end).map(run=>({text:run.text,style:apply(run.style)}));
                next[i] = edit(tool==='clear' ? 'plain' : line.type,[...slice(line,0,start),...middle,...slice(line,end)]);
            }
            return change(next,selected);
        }
        function formatTag({tag,label}={}) {
            const {a,b}=selected;
            const next=rows.slice();
            let first,last;
            for (let i=a.row;i<=rangeEnd();i++) {
                const row=rows[i];
                const start=i===a.row ? a.col : 0, end=i===b.row ? b.col : width(row);
                if (row.type==='code' || start===end && !collapsed()) continue;
                const runs=slice(row,start,end);
                if (runs.some(run=>run.style.inline || run.style.link) ||
                    collapsed() && (currentStyle().inline || currentStyle().link)) continue;
                const plan=cxTagEdit(text(row),start,end,tag,label);
                if (!plan) continue;
                const literal=text=>({text,style:{}});
                const middle=plan.label ? [literal(plan.label)] : slice(row,plan.start,plan.end);
                next[i]=edit(row.type,[...slice(row,0,plan.left),literal(plan.open),...middle,
                    literal(plan.close),...slice(row,plan.right)]);
                const inner=plan.left+plan.open.length;
                first ??= point(i,inner);
                last=point(i,inner+(plan.label.length || plan.end-plan.start));
            }
            return first ? change(next,{a:first,b:last}) : false;
        }
        function command(tool,arg) {
            if (!active || composing) return false;
            remember();
            if (tool==='tag') return formatTag(arg);
            if (tool==='undo' || tool==='redo') return travel(tool==='undo');
            if (Object.hasOwn(marks,tool) || tool==='clear') return formatInline(tool);
            if (Object.hasOwn(blocks,tool)) return formatBlock(tool);
            if (tool==='insert' || tool==='markdown') return replace(String(arg ?? ''),tool);
            if (tool==='link' && links && rows[selected.a.row].type!=='code') {
                if (!arg) {options.onLink?.();return true;}
                const url = webAddress(String(arg.url || '').trim()).replaceAll('(','%28').replaceAll(')','%29');
                const label = String(arg.label || '').trim();
                if (!url || url.length>2048 || label.length>300 || /[\r\n[\]]/.test(label)) {
                    return report('Use a valid HTTP or HTTPS address and a short label without square brackets.');
                }
                return replace(label || url,'insert',{link:url});
            }
            return false;
        }

        // Keep IME composition native. For speech, autocorrect and other edits
        // the browser cannot cancel, import only the changed plain text.
        function importText() {
            const intact = nodes.every(node=>element.contains(node));
            const live = intact ? nodes.map(node=>node.textContent).join('\n') : element.innerText;
            const old = rows.map(text).join('\n');
            if (live===old) {render();focus();return;}
            let left = 0, right = 0;
            while (left<old.length && old[left]===live[left]) left++;
            while (right<old.length-left && right<live.length-left && old[old.length-1-right]===live[live.length-1-right]) right++;
            const toPoint = index => {
                const parts = old.slice(0,index).split('\n');
                return point(parts.length-1,parts[parts.length-1].length);
            };
            selected = {a:toPoint(left),b:toPoint(old.length-right)};
            replace(live.slice(left,live.length-right),'native',null,true);
        }
        element.addEventListener('compositionstart',()=>{remember();composing=true;});
        element.addEventListener('compositionend',()=>{composing=false;importText();});
        element.addEventListener('input',event=>{
            event.stopPropagation();
            if (!composing && !event.isComposing) importText();
        });
        const nativeTools = {
            historyUndo:'undo',historyRedo:'redo',formatBold:'bold',formatItalic:'italic',
            formatUnderline:'underline',formatStrikeThrough:'strike',formatRemove:'clear',
            insertOrderedList:'numbers',insertUnorderedList:'bullets'
        };
        element.addEventListener('beforeinput',event=>{
            if (!event.cancelable || composing || event.isComposing) return;
            const type = event.inputType;
            event.preventDefault();
            remember();
            if (type==='insertText' || type==='insertReplacementText') {
                replace(event.data ?? event.dataTransfer?.getData('text/plain') ?? '','typing');
            } else if (type==='insertParagraph' || type==='insertLineBreak') enter();
            else if (type.startsWith('delete') && type!=='deleteByDrag' && type!=='deleteByCut') erase(type);
            else if (Object.hasOwn(nativeTools,type)) command(nativeTools[type]);
        });
        element.addEventListener('keydown',event=>{
            if (composing || event.isComposing || event.altKey || (!event.ctrlKey && !event.metaKey)) return;
            const key = event.key.toLowerCase();
            const tool = event.shiftKey ? ({s:'strike',z:'redo'})[key] :
                ({b:'bold',i:'italic',u:'underline',e:'inline',k:'link',z:'undo',y:'redo'})[key];
            if (!tool || (tool==='link' && !links)) return;
            event.preventDefault();
            command(tool);
        });

        // Never let the browser's HTML clipboard importer handle pasted or
        // dropped content. The outer composer can still catch file drops.
        element.addEventListener('paste',event=>{
            event.preventDefault();
            const plain = event.clipboardData?.getData('text/plain');
            if (plain) command('insert',plain);
        });
        element.addEventListener('cut',event=>{
            event.preventDefault();
            remember();
            if (event.clipboardData && !collapsed()) {
                event.clipboardData.setData('text/plain',selectionText());
                replace('');
            }
        });
        element.addEventListener('dragover',event=>event.preventDefault());
        element.addEventListener('drop',event=>{
            event.preventDefault();
            if (event.dataTransfer?.files.length) return;
            const plain = event.dataTransfer?.getData('text/plain');
            if (!plain) return;
            const {clientX:x,clientY:y} = event;
            const pt = document.caretPositionFromPoint?.(x,y);
            const range = !pt && document.caretRangeFromPoint?.(x,y);
            const node = pt?.offsetNode || range?.startContainer;
            if (node && element.contains(node)) {
                selected = caret(locate(node,pt?.offset ?? range.startOffset));
                pending = null;
            } else remember();
            replace(plain);
        });
        element.addEventListener('click',event=>{
            if (event.target.closest('a')) event.preventDefault();
        });
        document.addEventListener('selectionchange',()=>{if (remember()) notify();},{signal:options.signal});

        function reload(force=false) {
            if (internal || (!force && body.value===value)) return;
            value = body.value;
            rows = parse(value,links);
            selected = caret(lastPoint());
            typing = pending = null;
            undo.length = redo.length = 0;
            render();
            notify();
        }
        function sync() {
            if (active && !internal && body.value!==value) reload();
            return body.value;
        }
        function setActive(show) {
            if (show) reload();
            else remember();
            active = Boolean(show);
            element.hidden = !active;
            body.hidden = active;
            typing = null;
            notify();
        }
        body.addEventListener('input',()=>{if (active && !internal) reload();});
        body.form?.addEventListener('reset',()=>setTimeout(reload,0));
        render();
        body.before(element);
        body.hidden = true;
        queueMicrotask(notify);
        return {element, command, setActive, reload, focus, selected:()=>{remember();return selectionText();}, sync, state,
            get composing() { return composing; }};
    };
})();

'use strict';

(() => {
    const editorBase = document.currentScript?.src ? new URL('./',document.currentScript.src) : null;
    const faces = [
        ['😀','Grin'], ['😄','Happy'], ['😂','Tears of joy'], ['😊','Smile'], ['😉','Wink'], ['😎','Cool'],
        ['🤔','Thinking'], ['😮','Surprised'], ['😅','Relieved'], ['😢','Sad'], ['😬','Grimace'], ['🤩','Star eyes'],
        ['👍','Thumbs up'], ['👎','Thumbs down'], ['👏','Applause'], ['🙌','Celebration'], ['👋','Wave'], ['🙏','Thanks'],
        ['❤️','Heart'], ['💡','Idea'], ['🎉','Party'], ['⭐','Star'], ['🚀','Rocket'], ['🔥','Fire'],
        ['✅','Done'], ['⚠️','Warning'], ['📌','Pin'], ['🎮','Gamepad'], ['🕹️','Joystick'], ['🏆','Trophy']
    ];

    function chunkUploader(area,form,input,count,error,size,t,lockPicker) {
        const panel = area.querySelector('.compose-transfer');
        const csrf = form.elements.namedItem('csrf');
        const piece = Number(input.dataset.chunkSize);
        const limits = [piece,Number(input.dataset.chunkCount),Number(input.dataset.chunkBytes),Number(input.dataset.chunkTotal)];
        if (!panel || !csrf || !limits.every(n => Number.isSafeInteger(n) && n>0) ||
            !window.fetch || !window.AbortController || !form.requestSubmit || !File.prototype.slice) return;
        const progress = panel.querySelector('progress');
        const status = panel.querySelector('.compose-transfer-label');
        const cancel = panel.querySelector('[data-upload-cancel]');
        const retry = panel.querySelector('[data-upload-retry]');
        const submit = form.querySelector('button[type=submit]');
        const failure = t('Upload failed. Your files and text are still here. Try again.');
        const changed = t('Your post changed during upload. Review it and submit again.');
        const digits = /^[a-f0-9]{48}$/;
        let active = null;
        function request(job,body,options) {
            body.set('csrf',job.csrf);
            body.set('batch',job.batch);
            return fetch(job.target,{method:'POST',credentials:'same-origin',mode:'same-origin',
                redirect:'error',cache:'no-store',body,...options});
        }
        function release(job) {
            if (!job.batch) return;
            const data = new FormData();
            data.set('action','attachment-cancel');
            request(job,data,{keepalive:true}).catch(() => {});
        }
        function busy(value) {
            submit.disabled = value;
            lockPicker(value);
        }
        function ready(message=null) {
            const files = Array.from(input.files);
            for (const row of area.querySelectorAll('[data-files] li')) {
                row.removeAttribute('data-transfer');
                row.querySelector('progress')?.remove();
            }
            panel.hidden = !files.length;
            cancel.hidden = progress.hidden = retry.hidden = true;
            status.textContent = message ?? (files.length ? t('Ready to attach')+' · '+size(files.reduce((n,f)=>n+f.size,0))+
                ' · '+t('Files upload when you submit.') : '');
        }
        function stop(message,failed=false) {
            const job = active;
            if (!job || job.sent) return;
            active = null;
            job.abort.abort();
            release(job);
            job.token?.remove();
            busy(false);
            // Keep the live status from announcing “Ready” alongside an upload error.
            ready(failed ? '' : message);
            retry.hidden = !failed;
            if (failed) {
                error.textContent = message;
                retry.focus({preventScroll:true});
            }
        }
        // Only the forum ID is needed for placement checks. Never copy the
        // post text or unrelated form fields into an attachment request.
        const target = () => form.getAttribute('action') || './';
        const snapshot = () => JSON.stringify(Array.from(new FormData(form)).filter(([,v]) => typeof v==='string'));
        async function send(job) {
            let done = 0, problem = failure;
            try {
                for (const [slot,file] of job.files.entries()) {
                    const row = area.querySelector('[data-files]').children[slot];
                    const meter = document.createElement('progress');
                    if (row) {
                        row.dataset.transfer = 'active';
                        meter.max = file.size;
                        meter.value = 0;
                        meter.setAttribute('aria-label',t('Uploading')+' · '+row.querySelector('bdi').textContent);
                        row.append(meter);
                    }
                    for (let start=0; start<file.size; start+=piece) {
                        const end = Math.min(start+piece,file.size);
                        const data = new FormData();
                        data.set('action','attachment-chunk');
                        if (job.board) data.set('board',job.board);
                        data.set('slot',String(slot));
                        data.set('name',file.name);
                        data.set('offset',String(start));
                        data.set('size',String(file.size));
                        data.set('piece',file.slice(start,end),'chunk.bin');
                        status.textContent = t('Uploading')+' '+(slot+1)+' / '+job.files.length+' · '+
                            size(done)+' / '+size(job.bytes)+' · '+Math.floor(100*done/job.bytes)+'%';
                        const timer = setTimeout(() => job.abort.abort(),90000);
                        let response, result;
                        try {
                            response = await request(job,data,{signal:job.abort.signal});
                            if (!response.headers.get('content-type')?.startsWith('application/json')) throw new Error();
                            result = await response.json();
                        } finally { clearTimeout(timer); }
                        if (active!==job) return;
                        if (!response.ok) {
                            if (typeof result?.error==='string') problem = result.error.slice(0,300) || failure;
                            throw new Error();
                        }
                        if (typeof result?.batch!=='string' || !digits.test(result.batch) ||
                            (job.batch && result.batch!==job.batch)) throw new Error();
                        job.batch = result.batch;
                        if (result.offset!==end || job.abort.signal.aborted) throw new Error();
                        done+=end-start;
                        if (row) meter.value = end;
                        progress.value = done;
                    }
                    if (row) row.dataset.transfer = 'staged';
                }
                // User input remains editable. Do not publish text or a changed
                // destination that the user has not explicitly submitted.
                if (active!==job || target()!==job.target || snapshot()!==job.before || !form.reportValidity()) {
                    problem = changed;
                    throw new Error();
                }
                const token = document.createElement('input');
                token.type = 'hidden';
                token.name = 'attachment_batch';
                token.value = job.batch;
                form.append(token);
                job.token = token;
                job.final = true;
                cancel.hidden = true;
                status.textContent = t('Submitting…');
                form.requestSubmit();
                // A live POST takes ownership of the batch and cancels native
                // navigation. Keep the token until that POST has an outcome.
                if (job.sent) return;
                if (!job.event || job.event.defaultPrevented) throw new Error();
                job.sent = true;
            } catch {
                if (active===job) stop(problem,true);
            }
        }
        form.addEventListener('submit',event => {
            if (active?.final && !active.event) { active.event = event; return; }
            if (active) { event.preventDefault(); return; }
            if (event.defaultPrevented || !input.files.length) return;
            const files = Array.from(input.files);
            const bytes = files.reduce((n,f)=>n+f.size,0);
            count.value = String(files.length);
            // Use one native request when a very fragmented transfer would hit
            // request throttles and the original multipart limits fit the batch.
            if (files.reduce((n,f)=>n+Math.ceil(f.size/piece),0)>50 && files.length<=Number(input.dataset.count)
                && bytes<=Number(input.dataset.total) && files.every(f=>f.size<=Number(input.dataset.bytes))) return;
            event.preventDefault();
            const board = form.querySelector('select[name=board]')?.value ?? input.dataset.attachmentBoards;
            active = {files,bytes,board,batch:'',target:target(),csrf:csrf.value,abort:new AbortController(),before:snapshot()};
            busy(true);
            error.textContent = '';
            cancel.hidden = panel.hidden = progress.hidden = false;
            retry.hidden = true;
            progress.max = bytes;
            progress.value = 0;
            send(active);
        });
        cancel.addEventListener('click',() => {
            stop(t('Upload canceled. Your files and text are still here.'));
            submit.focus({preventScroll:true});
        });
        retry.addEventListener('click',() => { if (!active) form.requestSubmit(); });
        form.addEventListener('reset',() => stop(''));
        window.addEventListener('pagehide',() => stop(''));
        form.addEventListener('cx:reply-sending',() => {
            if (active?.final) active.sent = true;
        });
        function finish(event) {
            if (!active?.sent) return;
            if (event.type==='cx:reply-failed') release(active);
            active.token.remove();
            active = null;
            busy(false);
            ready();
        }
        form.addEventListener('cx:reply-sent',finish);
        form.addEventListener('cx:reply-failed',finish);
        window.addEventListener('pageshow',event => { if (event.persisted) finish(event); });
        return {ready,stop};
    }

    function attachmentPicker(box, form, t) {
        const area = box.querySelector('.compose-attachments');
        const input = area?.querySelector('input[type=file]');
        const list = area?.querySelector('[data-files]');
        const hint = area?.querySelector('.compose-hint');
        const count = form?.querySelector('input[name=attachment_count]');
        if (!input || !list || !hint || !count) return;
        const allowed = input.accept.toLowerCase().split(',').map(type => type.trim()).filter(Boolean);
        const format = new Intl.NumberFormat(document.documentElement.lang || 'en',{maximumFractionDigits:1});
        const size = bytes => bytes < 1024 ? format.format(bytes)+' B' :
            bytes < 1048576 ? format.format(bytes/1024)+' KiB' : format.format(bytes/1048576)+' MiB';
        const label = item => item.name.replace(/[\u0000-\u001f\u007f-\u009f\u202a-\u202e\u2066-\u2069]/g,'�');
        const error = document.createElement('span');
        error.className = 'compose-file-error';
        error.setAttribute('role','alert');
        area.insertBefore(error,list);
        list.setAttribute('aria-live','polite');
        function lockPicker(value) {
            input.disabled = value;
            for (const button of list.querySelectorAll('button')) button.disabled = value;
            area.classList.toggle('is-uploading',value);
            list.setAttribute('aria-busy',String(value));
        }
        const uploader = chunkUploader(area,form,input,count,error,size,t,lockPicker);
        const max = Number(uploader ? input.dataset.chunkCount : input.dataset.count);
        const perFile = Number(uploader ? input.dataset.chunkBytes : input.dataset.bytes);
        const total = Number(uploader ? input.dataset.chunkTotal : input.dataset.total);
        if (![max,perFile,total].every(n => Number.isSafeInteger(n) && n > 0)) return;
        if (uploader) {
            area.hidden = false;
            input.multiple = max>1;
            hint.textContent = input.dataset.chunkHint;
        }
        const choose = t('Choose a permitted file.')+' ';
        const pick = t('Use “Attach a file” to choose this file.');
        function problem(files) {
            if (files.length > max) return choose + files.length+' / '+max+' · '+hint.textContent;
            let bytes = 0;
            for (const item of files) {
                if (!item.size || item.size > perFile || (allowed.length &&
                    !allowed.some(extension => item.name.toLowerCase().endsWith(extension)))) {
                    return choose + label(item)+' ('+size(item.size)+') · '+hint.textContent;
                }
                bytes += item.size;
            }
            return bytes > total ? choose + size(bytes)+' / '+size(total)+' · '+hint.textContent : '';
        }

        // The real multipart input is authoritative, including on browsers that
        // support picking several files but cannot rewrite the FileList.
        let editable = false, selected = [];
        try {
            const probe = document.createElement('input');
            probe.type = 'file';
            probe.files = new DataTransfer().files;
            editable = true;
        } catch { /* Keep the native picker visible. */ }
        function replace(files) {
            try {
                const transfer = new DataTransfer();
                for (const item of files) transfer.items.add(item);
                input.files = transfer.files;
                if (input.files.length === files.length) return true;
            } catch { /* Fall back to the browser's actual selection. */ }
            editable = false;
            return false;
        }
        function render(message = '') {
            const warning = problem(input.files);
            input.setCustomValidity(warning);
            error.textContent = warning || message;
            count.value = String(input.files.length);
            uploader?.ready();
            area.classList.toggle('has-picker',editable);
            list.replaceChildren();
            selected = editable && input.files.length <= max ? Array.from(input.files) : [];
            list.hidden = !selected.length;
            selected.forEach((item,index) => {
                const row = document.createElement('li');
                const name = document.createElement('bdi');
                const bytes = document.createElement('span');
                const remove = document.createElement('button');
                name.textContent = label(item);
                bytes.textContent = size(item.size);
                remove.type = 'button';
                remove.textContent = '×';
                remove.title = (list.dataset.removeLabel || t('Remove file'))+' · '+name.textContent;
                remove.setAttribute('aria-label',remove.title);
                remove.addEventListener('click',() => {
                    const ok = replace(selected.filter((_,i) => i !== index));
                    render(ok ? '' : pick);
                    const buttons = list.querySelectorAll('li > button');
                    (buttons[Math.min(index,buttons.length-1)] || input).focus();
                });
                row.append(cxAttachmentThumbnail(item),name,bytes,remove);
                list.append(row);
            });
        }
        function add(files, picked) {
            if (input.disabled) return;
            if (!editable) {
                if (picked) render();
                else error.textContent = pick;
                return;
            }
            // Reject the entire batch on a limit error. A native pick has
            // already replaced the selection, so restore it before submitting.
            const length = selected.length + files.length;
            const next = length > max ? null : selected.concat(Array.from(files));
            const warning = next ? problem(next) : choose + length+' / '+max+' · '+hint.textContent;
            const ok = warning ? !picked || replace(selected) : replace(next);
            render(ok ? warning : pick);
        }
        const board = form.querySelector('select[name=board]');
        const destinations = new Set(input.dataset.attachmentBoards?.split(','));
        function refreshBoard() {
            if (!board || !destinations.size) return;
            uploader?.stop('');
            const denied = !!board.value && !destinations.has(board.value);
            if (denied && input.files.length) {
                input.value = '';
                render();
            }
            input.disabled = area.hidden = denied;
        }
        board?.addEventListener('change',refreshBoard);
        refreshBoard();
        input.addEventListener('change',() => add(input.files,true));
        // Accept explicit image pastes only in the message field. A clipboard
        // containing text or a web selection follows the normal paste path.
        box.addEventListener('paste',event => {
            if (!editable || input.disabled || area.hidden ||
                !event.target.closest('.compose-rich,textarea[name=body]')) return;
            const data = event.clipboardData;
            if (!data?.files.length || data.getData('text/plain') || data.getData('text/html') ||
                !Array.from(data.files).every(f => /^image\/(png|jpeg|webp)$/i.test(f.type))) return;
            event.preventDefault();
            add(data.files,false);
        });
        box.addEventListener('dragover',event => {
            if (!Array.from(event.dataTransfer?.types || []).includes('Files')) return;
            event.preventDefault();
            if (editable && !input.disabled) box.classList.add('is-over');
        });
        box.addEventListener('dragleave',event => {
            if (!box.contains(event.relatedTarget)) box.classList.remove('is-over');
        });
        box.addEventListener('drop',event => {
            box.classList.remove('is-over');
            const files = event.dataTransfer?.files;
            if (!files?.length) return;
            event.preventDefault();
            add(files,false);
        });
        form.addEventListener('reset',event => setTimeout(() => {
            if (event.defaultPrevented) return;
            refreshBoard();
            render();
            if (!input.files.length) count.value = '';
        },0));
        // Also cover direct multipart replies. Only the file controls need
        // locking after FormData captures the selection.
        form.addEventListener('cx:reply-sending',() => lockPicker(true));
        form.addEventListener('cx:reply-failed',() => lockPicker(false));
        form.addEventListener('cx:reply-sent',() => {
            lockPicker(false);
            input.value = '';
            render();
            count.value = '';
        });
        area.classList.toggle('has-picker',editable);
        if (input.files.length) render();
    }

    // Use the editor's own labels and bindings. A disabled feature (for
    // example links in a restricted composer) should never be advertised.
    function shortcutGuide(box,actions) {
        const trigger = box.querySelector('.compose-shortcuts');
        const guide = box.querySelector('.compose-keys');
        if (!trigger || !guide?.showModal) return;
        const apple = /Mac|iPhone|iPad|iPod/.test(navigator.platform);
        const list = guide.querySelector('dl');
        for (const control of [...actions,trigger]) {
            const binding = control.getAttribute('aria-keyshortcuts');
            if (!binding || control.hidden && control!==trigger) continue;
            const keys = binding.split(' ')[apple ? 1 : 0].split('+').map(key =>
                key==='Control' ? 'Ctrl' : key==='Meta' ? '⌘' : apple && key==='Shift' ? '⇧' : key);
            const label = document.createElement('dt');
            label.textContent = control.getAttribute('aria-label');
            control.title = label.textContent+' ('+keys.join(apple?'':'+')+')';
            const shortcut = document.createElement('dd');
            for (const key of keys) {
                const cap = document.createElement('kbd');
                cap.textContent = key;
                shortcut.append(cap);
            }
            list.append(label,shortcut);
        }
        trigger.hidden = false;
        trigger.addEventListener('click',() => guide.showModal());
        guide.querySelector('button').addEventListener('click',() => guide.close());
        guide.addEventListener('click',event => {
            if (event.target!==guide) return;
            const rect = guide.getBoundingClientRect();
            if (event.clientX<rect.left || event.clientX>rect.right || event.clientY<rect.top || event.clientY>rect.bottom) guide.close();
        });
        box.addEventListener('keydown',event => {
            if (event.isComposing || event.altKey || !(event.ctrlKey || event.metaKey) || event.key!=='/') return;
            event.preventDefault();
            if (guide.open) guide.close();
            else guide.showModal();
        });
    }

    function composer(box,signal) {
        const t = typeof cxLabelsFor === 'function' ? cxLabelsFor(box) : key => key;
        const find = selector => box.querySelector(selector);
        const form = box.closest('form');
        const page = box.dataset.context === 'page';
        const body = find('textarea[name="body"]');
        const note = find('.compose-note');
        const count = find('.compose-count');
        const bar = find('.compose-bar');
        const write = find('[data-mode=write]');
        const sourceMode = find('[data-mode=source]');
        const expand = find('.compose-expand');
        const allowLinks = !box.hasAttribute('data-no-links');
        let rich = null, editing = 'write';
        const visual = () => !!rich && editing === 'write';
        const focusEdit = () => visual() ? rich.focus() : body.focus();
        const preview = find('[data-mode=preview]');
        const output = find('.compose-preview');
        const actions = Array.from(bar.querySelectorAll('[data-tool]'));
        const button = tool => actions.find(item => item.dataset.tool === tool);
        const max = body.maxLength;
        const formatCount = new Intl.NumberFormat(document.documentElement.lang || 'en');
        const selected = () => visual() ? rich.selected() : body.value.substring(body.selectionStart, body.selectionEnd);
        const motion = matchMedia('(prefers-reduced-motion: no-preference)');
        function highlightQuote(node) {
            if (!motion.matches) return;
            node.classList.add('cx-quoted');
            node.addEventListener('animationend', () => node.classList.remove('cx-quoted'), {once:true});
        }

        function status(text = '', error = false) {
            note.textContent = text;
            note.classList.toggle('is-error', error);
        }

        // Group adjacent typing, but let every toolbar action undo as one step.
        // All history stays in this editor and is discarded on navigation.
        const undo = [], redo = [];
        const snapshot = () => ({text:body.value, start:body.selectionStart, end:body.selectionEnd});
        let typingUntil = 0, typingAt = -1;
        function checkpoint() {
            undo.push(snapshot());
            if (undo.length > 60) undo.shift();
            redo.length = 0;
            typingUntil = 0;
        }
        function paintTools(state) {
            for (const item of actions) {
                if (!item.dataset.tag && !['link','emoji','undo','redo','clear'].includes(item.dataset.tool)) {
                    if (state) item.setAttribute('aria-pressed',String(state.active.includes(item.dataset.tool)));
                    else item.removeAttribute('aria-pressed');
                }
            }
            button('undo').disabled = !(state ? state.canUndo : undo.length);
            button('redo').disabled = !(state ? state.canRedo : redo.length);
            if (actions.find(a => a.tabIndex === 0)?.disabled) rove(button('bold'));
        }
        function refresh() {
            const length = body.value.length;
            const words = body.value.trim().match(/\S+/gu)?.length || 0;
            count.textContent = formatCount.format(words) + ' ' + t(words === 1 ? 'word' : 'words') + ' · ' +
                formatCount.format(length) + ' / ' + formatCount.format(max);
            count.classList.toggle('near-limit', length >= max * .95);
            body.setCustomValidity(length>max ? t('Please shorten your message.') :
                body.required && length && !body.value.trim() ? t('Enter some text.') : '');
            paintTools(visual() ? rich.state() : null);
        }
        function changed() {
            body.dispatchEvent(new Event('input', {bubbles:true}));
            focusEdit();
        }
        function travel(back) {
            const next = (back ? undo : redo).pop();
            if (!next) return;
            (back ? redo : undo).push(snapshot());
            typingUntil = 0;
            body.value = next.text;
            body.setSelectionRange(next.start, next.end);
            changed();
        }
        body.addEventListener('beforeinput', event => {
            if (event.inputType === 'historyUndo' || event.inputType === 'historyRedo') {
                if (event.cancelable) {
                    event.preventDefault();
                    travel(event.inputType === 'historyUndo');
                }
                return;
            }
            const typing = event.inputType === 'insertText' && body.selectionStart === body.selectionEnd;
            if (!typing || performance.now() >= typingUntil || typingAt !== body.selectionStart) checkpoint();
            if (typing) typingUntil = performance.now() + 800;
        });
        body.addEventListener('input', () => {
            typingAt = body.selectionEnd;
            refresh();
            status();
        });

        // All selection changes use the same length guard and preserve the rest of the draft.
        function replace(text, left = text.length, right = left, start = body.selectionStart, end = body.selectionEnd) {
            if (body.value.length - (end - start) + text.length > max) {
                status(t('This would exceed the character limit. Select a shorter passage.'), true);
                return;
            }
            checkpoint();
            body.setRangeText(text, start, end, 'end');
            body.setSelectionRange(start + left, start + right);
            changed();
            return true;
        }
        function wrap(mark, placeholder) {
            const text = selected();
            const n = mark.length;
            const a = body.selectionStart, b = body.selectionEnd;
            if (text.includes('\n')) {
                // Formatting is line-based. Leave block markers and indentation intact.
                const rows = text.split('\n').map(line => line.match(/^(\s*(?:(?:#{1,3}|[-*+>]|\d+[.)])\s+)?)(.*?)(\s*)$/s));
                const remove = rows.every(([, ,part]) => !part ||
                    (part.length > 2*n && part.startsWith(mark) && part.endsWith(mark)));
                const formatted = rows.map(([,lead,part,tail]) => {
                    const content = !part ? '' : remove ? part.slice(n,-n) : mark + part + mark;
                    return lead + content + tail;
                }).join('\n');
                replace(formatted, 0, formatted.length);
            } else if (a >= n && body.value.slice(a-n, a) === mark && body.value.slice(b, b+n) === mark) {
                replace(text, 0, text.length, a-n, b+n);
            } else if (text.length > 2*n && text.startsWith(mark) && text.endsWith(mark)) {
                replace(text.slice(n, -n), 0, text.length-2*n);
            } else {
                const trimmed = text.trim() || placeholder;
                const padding = text.indexOf(trimmed);
                const left = padding > 0 ? text.slice(0, padding) : '';
                const right = padding >= 0 ? text.slice(padding + trimmed.length) : '';
                const start = left.length + n;
                replace(left + mark + trimmed + mark + right, start, start + trimmed.length);
            }
        }
        function sourceTag(tag,label) {
            const {selectionStart:a,selectionEnd:b}=body;
            const lines=body.value.split('\n');
            let offset=0,delta=0,fenced=false,first,last;
            for (let i=0;i<lines.length && offset<=b;i++) {
                const line=lines[i], base=offset;
                offset+=line.length+1;
                if (/^\s*(?:\x60{3}|‵‵‵)(?:[a-z0-9_+.-]{1,24})?\s*$/i.test(line)) {fenced=!fenced;continue;}
                const start=Math.max(a-base,0), end=Math.min(b-base,line.length);
                if (fenced || end<start || end===start && a!==b) continue;
                // Do not insert bracket syntax into code or a link label.
                const protectedRuns=line.matchAll(/\x60[^\x60]+\x60|\[[^\[\]]{1,300}\]\(https?:\/\/[^\s]{1,2048}\)|https?:\/\/[^\s]+/gi);
                if (Array.from(protectedRuns).some(m=>m.index<end && start<m.index+m[0].length)) continue;
                const plan=cxTagEdit(line,start,end,tag,label,true);
                if (!plan) continue;
                const middle=plan.label || line.slice(plan.start,plan.end);
                lines[i]=line.slice(0,plan.left)+plan.open+middle+plan.close+line.slice(plan.right);
                const inner=base+delta+plan.left+plan.open.length;
                first ??= inner;
                last=inner+middle.length;
                delta+=lines[i].length-line.length;
            }
            if (first!==undefined) replace(lines.join('\n'),first,last,0,body.value.length);
        }
        function lines(tool) {
            const start = body.value.slice(0, body.selectionStart).lastIndexOf('\n') + 1;
            const last = Math.max(body.selectionStart, body.selectionEnd-1);
            const newline = body.value.indexOf('\n', last);
            const end = newline < 0 ? body.value.length : newline;
            const rows = body.value.slice(start, end).split('\n');
            const markers = {heading:'# ', subhead:'## ', bullets:'- ', quote:'> '};
            const pattern = {heading:/^# /, subhead:/^## /, bullets:/^[-*+] /, numbers:/^\d+[.)] /, quote:/^> /}[tool];
            const remove = rows.every(line => pattern.test(line));
            const text = rows.map((line,i) => {
                if (remove) return line.replace(pattern,'');
                const marker = tool === 'numbers' ? (i+1) + '. ' : markers[tool];
                if (tool === 'quote') return marker + line;
                return marker + line.replace(/^(?:#{1,3}|[-*+]|\d+[.)]) /,'');
            }).join('\n');
            const changed = replace(text, selected() ? 0 : text.length, text.length, start, end);
            if (changed && tool==='quote' && !remove) highlightQuote(body);
        }
        function codeBlock() {
            const fence = '```';
            const before = body.selectionStart && body.value[body.selectionStart-1] !== '\n' ? '\n' : '';
            const block = before + fence + '\n';
            const code = selected();
            replace(block + code + '\n' + fence + '\n', block.length, block.length + code.length);
        }
        function continueList(event) {
            if (selected() || event.shiftKey || event.isComposing) return;
            const pos = body.selectionStart;
            const line = body.value.slice(0, pos).split('\n').pop();
            const match = line.match(/^([-*+>]|(\d{1,6})([.)])) (.*)$/);
            if (!match || (body.value[pos] && body.value[pos] !== '\n')) return;
            if (((body.value.slice(0,pos).match(/^[ \t]*(?:```|‵‵‵)(?:[a-z0-9_+.-]{1,24})?[ \t]*$/gim) || []).length % 2) !== 0) return;
            event.preventDefault();
            if (!match[4].trim()) replace('',0,0,pos-line.length,pos);
            else replace('\n' + (match[2] ? (Number(match[2])+1)+match[3] : match[1]) + ' ');
        }

        const link = find('#compose-link'), emoji = find('#compose-emoji');
        const address = find('[data-link-url]'), caption = find('[data-link-label]');
        function closePanels() {
            link.hidden = emoji.hidden = true;
            button('link').setAttribute('aria-expanded','false');
            button('emoji').setAttribute('aria-expanded','false');
            address.value = caption.value = '';
        }
        function panel(name) {
            if (name === 'link' && !allowLinks) return;
            const target = name === 'link' ? link : emoji;
            const opening = target.hidden;
            closePanels();
            if (!opening) { focusEdit(); return; }
            target.hidden = false;
            button(name).setAttribute('aria-expanded','true');
            if (target === link) {
                const text = selected().trim();
                if (/^https?:\/\/\S+$/i.test(text)) address.value = text;
                else caption.value = text.replace(/[\r\n\[\]]/g,' ').slice(0,300);
                (address.value ? caption : address).focus();
            } else emoji.querySelector('button').focus();
        }
        function addLink() {
            const url = address.value.trim();
            const label = caption.value.trim();
            let parsed;
            try { parsed = new URL(url); } catch {}
            if (!parsed || !/^https?:\/\//i.test(url) || parsed.username || parsed.password || /[\\\s<>"`]/.test(url)) {
                status(t('Enter a full HTTP or HTTPS web address without sign-in details.'),true);
                address.focus();
                return;
            }
            if (/[\[\]]/.test(label)) {
                status(t('Remove square brackets from the link text.'),true);
                caption.focus();
                return;
            }
            const safe = parsed.href.replaceAll('(', '%28').replaceAll(')', '%29');
            if (safe.length > 2048) { status('This web address is too long.',true); return; }
            closePanels();
            if (visual()) { rich.command('link',{label,url:safe}); return; }
            replace(label ? '[' + label + '](' + safe + ')' : safe);
        }
        for (const [symbol, label] of faces) {
            const pick = document.createElement('button');
            pick.type = 'button';
            pick.dataset.emoji = symbol;
            pick.textContent = symbol;
            pick.title = t(label);
            pick.setAttribute('aria-label',pick.title);
            pick.addEventListener('click', () => { closePanels(); if (visual()) rich.command('insert',symbol); else replace(symbol); });
            emoji.append(pick);
        }
        find('[data-close]').addEventListener('click', () => {closePanels(); focusEdit();});
        find('[data-insert]').addEventListener('click', addLink);
        link.addEventListener('keydown', event => {
            if (event.key === 'Enter' && event.target.tagName === 'INPUT') {
                event.preventDefault();
                addLink();
            }
        });
        document.addEventListener('pointerdown',event => {
            if (!link.hidden || !emoji.hidden) {
                if (!box.contains(event.target) || event.target === body || rich?.element.contains(event.target)) closePanels();
            }
        },{signal});
        function command(tool) {
            if (!output.hidden) return;
            if (tool==='link' || tool==='emoji') { panel(tool); return; }
            closePanels();
            if (tool.startsWith('bb-')) {
                const control=button(tool), tag=control.dataset.tag;
                if (!tag || tool!=='bb-'+tag || control.hidden || control.disabled) return;
                const label=control.getAttribute('aria-label');
                if (visual()) rich.command('tag',{tag,label});
                else sourceTag(tag,label);
                focusEdit();
                return;
            }
            if (visual()) { rich.command(tool); return; }
            if (tool === 'clear') {
                if (!selected()) { status('Select the text to clear its formatting.'); return; }
                const plain = selected().replace(/^(?:#{1,3}|[-*+>]|\d+[.)]) /gm,'')
                    .replace(/(\*\*\*|\*\*|~~|\+\+|\*|`)([^\n]+?)\1/g,'$2');
                replace(plain,0,plain.length);
                return;
            }
            const wraps = {bold:['**','bold text'], italic:['*','italic text'], underline:['++','underlined text'], strike:['~~','struck text'], inline:['`','code']};
            if (wraps[tool]) wrap(wraps[tool][0], t(wraps[tool][1]));
            else if (tool==='code') codeBlock();
            else if (tool==='undo' || tool==='redo') travel(tool==='undo');
            else lines(tool);
        }
        function rove(active) {
            actions.forEach(item => { item.tabIndex = item === active ? 0 : -1; });
        }
        actions.forEach(item => {
            // Keep the insertion point when the pointer moves to a format control.
            item.addEventListener('mousedown', event => {if (event.button===0) event.preventDefault();});
            item.addEventListener('click', () => command(item.dataset.tool));
            item.addEventListener('focus', () => rove(item));
        });
        rove(button('bold'));
        bar.addEventListener('keydown', event => {
            const available = actions.filter(item => !item.disabled && !item.hidden);
            const here = available.indexOf(event.target);
            const n = available.length;
            const to = {Home:0, End:n-1, ArrowLeft:(here+n-1)%n, ArrowRight:(here+1)%n}[event.key];
            if (to !== undefined) { event.preventDefault(); available[to].focus(); }
        });
        box.addEventListener('keydown', event => {
            if (event.target.closest('dialog.compose-keys')) return;
            if (event.key === 'Escape' && (!link.hidden || !emoji.hidden)) {
                event.preventDefault();
                closePanels();
                focusEdit();
            } else if (event.key === 'Escape' && box.classList.contains('is-expanded')) {
                event.preventDefault();
                expand.click();
            }
        });
        body.addEventListener('keydown', event => {
            if (event.isComposing) return;
            if (event.key === 'Enter' && !event.ctrlKey && !event.metaKey) { continueList(event); return; }
            if (!(event.ctrlKey || event.metaKey) || event.altKey) return;
            const keys = event.shiftKey ? {z:'redo',s:'strike'} : {b:'bold',i:'italic',u:'underline',k:'link',e:'inline',z:'undo',y:'redo'};
            const tool = keys[event.key.toLowerCase()];
            if (tool) { event.preventDefault(); command(tool); }
        });

        let pending;
        signal?.addEventListener('abort',()=>pending?.abort(),{once:true});
        function mode(reading, editor = editing, focus = true) {
            closePanels();
            if (rich && editor !== editing) {
                // Rich history belongs to the rendered document. Source history
                // cannot safely replay an earlier document after rich edits.
                undo.length = redo.length = 0;
                editing = editor;
                rich.setActive(visual());
            }
            write.setAttribute('aria-pressed',String(!reading && editing === 'write'));
            sourceMode.setAttribute('aria-pressed',String(!reading && editing === 'source'));
            preview.setAttribute('aria-pressed',String(reading));
            bar.inert = reading;
            body.hidden = reading || visual();
            if (rich) rich.element.hidden = reading || !visual();
            output.hidden = !reading;
            box.classList.toggle('is-source',editing==='source');
            if (!reading) {
                pending?.abort();
                output.removeAttribute('aria-busy');
                output.replaceChildren();
                refresh();
                if (focus) focusEdit();
            }
        }
        write.addEventListener('click', () => mode(false,'write'));
        sourceMode.addEventListener('click', () => mode(false,'source'));
        expand.addEventListener('click', () => {
            const open = box.classList.toggle('is-expanded');
            expand.setAttribute('aria-pressed',String(open));
            expand.title = open ? t('Collapse editor') : t('Expand editor');
            expand.setAttribute('aria-label',expand.title);
            box.scrollIntoView({block:'nearest'});
            if (output.hidden) focusEdit();
        });
        body.addEventListener('invalid', event => {
            if (body.hidden) {
                event.preventDefault();
                mode(false);
                status(body.validationMessage || t('Enter a message.'),true);
            }
        });
        preview.addEventListener('click', async () => {
            if (!output.hidden) return;
            if (!body.value.trim()) { status('Write something to preview first.'); focusEdit(); return; }
            status();
            mode(true);
            output.textContent = t('Preparing preview…');
            output.setAttribute('aria-busy','true');
            const controller = new AbortController();
            pending = controller;
            const payload = new URLSearchParams({
                action:'editor-preview', csrf:form.elements.namedItem('csrf').value,
                body:body.value, context:box.dataset.context
            });
            try {
                // The hidden field named "action" shadows the form's action property.
                // A page form may have moved from the admin response into a friendly URL.
                const target = page && editorBase ? editorBase : form.getAttribute('action') || './';
                const response = await fetch(target, {
                    method:'POST', body:payload, credentials:'same-origin', mode:'same-origin',
                    redirect:'error', cache:'no-store', signal:controller.signal
                });
                if (!response.ok || !response.headers.get('content-type')?.startsWith('application/json')) throw new Error();
                const result = await response.json();
                if (typeof result.html !== 'string') throw new Error();
                if (controller.signal.aborted) return;
                // Only insert markup produced by the same-origin, escaping PHP renderer.
                output.innerHTML = result.html;
                output.focus({preventScroll:true});
            } catch {
                if (controller.signal.aborted) return;
                mode(false);
                status(t('Preview unavailable. Your text is still here. Try again in a moment.'),true);
            } finally {
                if (pending === controller) output.removeAttribute('aria-busy');
            }
        });

        // Quote a selected passage when it belongs to this post. Otherwise quote
        // the rendered text, excluding signatures, menus and attachment controls.
        const privateMessage = box.dataset.context === 'message';
        const openReply = () => box.classList.remove('is-compact-reply');
        if (!page && !privateMessage && box.closest('#reply')) {
            document.addEventListener('click',event => {
                const link = event.target.closest('a[data-reply-jump]');
                if (!link || link.hash!=='#reply' || link.origin!==location.origin || link.pathname!==location.pathname ||
                    link.search!==location.search || event.defaultPrevented || event.button!==0 ||
                    event.ctrlKey || event.metaKey || event.altKey || event.shiftKey) return;
                event.preventDefault();
                openReply();
                // Exit preview without rebuilding the draft or switching the
                // user's chosen editing surface. Keep pending files in place.
                mode(false);
                (visual() ? rich.element : body).scrollIntoView({block:'center'});
            });
        }
        const selector = privateMessage ? '[data-message-quote]' : '[data-quote]';
        if (!page && (privateMessage || box.closest('#reply'))) {
            const enabled = new WeakSet();
            function enableQuote(trigger) {
                const source = trigger.closest('article');
                const content = source?.querySelector('.body');
                if (!content || enabled.has(trigger)) return;
                enabled.add(trigger);
                // A card title can depend on the reader's permissions. Restore
                // the original posted links before constructing a public quote.
                const cards = content.querySelectorAll('[data-embed-source]');
                function quotedBody() {
                    if (!cards.length) return content.innerText.trim();
                    const copy = content.cloneNode(true);
                    copy.querySelectorAll('[data-embed-source]').forEach(node => node.replaceWith(node.dataset.embedSource));
                    return copy.textContent.trim();
                }
                function selectedExcerpt() {
                    const selection = window.getSelection();
                    if (!selection || selection.isCollapsed ||
                        !content.contains(selection.anchorNode) || !content.contains(selection.focusNode)) return '';
                    if (cards.length && Array.from(cards).some(node => selection.getRangeAt(0).intersectsNode(node))) return '';
                    return selection.toString().trim();
                }
                // Moving focus to the button can collapse an existing passage selection.
                let excerpt = '';
                trigger.addEventListener('pointerdown', () => { excerpt = selectedExcerpt(); });
                trigger.addEventListener('click', event => {
                    event.preventDefault();
                    const words = (event.detail && excerpt) || selectedExcerpt() || quotedBody();
                    excerpt = '';
                    if (!words) return;
                    openReply();
                    const author = source.querySelector('.row strong,.row b')?.textContent.trim() || t('Guest');
                    const quote = '> ' + t('{author} wrote:').replace('{author}', () => author) + '\n' + words.split(/\r?\n/).map(line => '> ' + line).join('\n');
                    mode(false,editing,false);
                    if (visual()) {
                        rich.command('markdown',(body.value.trim() ? '\n\n' : '') + quote + '\n\n');
                    } else {
                        body.focus({preventScroll:true});
                        const pos = body.selectionEnd;
                        const pad = pos && body.value[pos-1] !== '\n' ? '\n\n' : '';
                        const addition = pad + quote + '\n\n';
                        if (replace(addition, addition.length, addition.length, pos, pos)) highlightQuote(body);
                    }
                    (visual() ? rich.element : body).scrollIntoView({block:'center',behavior:motion.matches?'smooth':'instant'});
                });
            }
            document.querySelectorAll(selector).forEach(enableQuote);
            document.addEventListener('cx:discussion',event => {
                event.target.querySelectorAll(selector).forEach(enableQuote);
            });
        }
        attachmentPicker(box,form,t);

        // The user can keep editing while a reply is in flight. An IME may
        // already have new text on screen before it reaches the textarea.
        const canClearReply = event => event.detail?.unchanged && !rich?.composing;
        form.addEventListener('cx:reply-sent',event => {
            if (!canClearReply(event)) return;
            body.value = '';
            undo.length = redo.length = 0;
            typingUntil = 0;
            rich?.reload(true);
            status();
            mode(false,editing,false);
        });

        // Storage requires explicit consent on a public post. The server omits
        // these controls and the session-bound draft key from private forms.
        const keep = find('[data-keep]');
        if (keep && !privateMessage && box.dataset.saveKey) {
            const options = find('.compose-drafts'), restore = find('[data-restore]'), discard = find('[data-discard]');
            const board = form.querySelector('select[name=board]');
            const publicBoards = box.dataset.boards?.split(',') || [];
            const fields = [body,...form.querySelectorAll('input[name=title],input[name=tags]')];
            let key;
            function unavailable() {
                options.hidden = true;
                keep.checked = false;
                status(t('Tab storage is unavailable. Your message is still in the editor.'),true);
            }
            function reset() {
                keep.checked = false;
                options.hidden = !!board && !publicBoards.includes(board.value);
                key = options.hidden ? '' : 'communityex:draft:' + box.dataset.saveKey + (board ? ':' + board.value : '');
                if (!key) return;
                try {
                    const exists = !!sessionStorage.getItem(key);
                    restore.hidden = discard.hidden = !exists;
                    keep.parentElement.hidden = exists;
                } catch { options.hidden = true; key = ''; }
            }
            function clearDraft() {
                if (!key) return false;
                try { sessionStorage.removeItem(key); reset(); return true; }
                catch { unavailable(); }
            }
            function store() {
                if (!key || !keep.checked || (board && !publicBoards.includes(board.value))) return;
                const values = Object.fromEntries(fields.map(field => [field.name,field.value]));
                try {
                    sessionStorage.setItem(key,JSON.stringify(values));
                    discard.hidden = false;
                } catch { unavailable(); }
            }
            restore.addEventListener('click', () => {
                if (fields.some(field => field.value.trim())) {
                    status(t('Clear the current text before restoring a draft.'),true);
                    return;
                }
                try {
                    const values = JSON.parse(sessionStorage.getItem(key));
                    if (!values || fields.some(field => typeof values[field.name] !== 'string' ||
                        values[field.name].length > field.maxLength)) throw new Error();
                    checkpoint();
                    fields.forEach(field => { field.value=values[field.name]; });
                    keep.checked = true;
                    keep.parentElement.hidden = false;
                    restore.hidden = true;
                    changed();
                    status(t('Draft restored. Attach files again if needed.'));
                } catch { status(t('This draft could not be restored.'),true); }
            });
            discard.addEventListener('click', () => { if (clearDraft()) status(t('Saved draft removed.')); });
            keep.addEventListener('change', () => {
                if (keep.checked) { store(); if (keep.checked) status(t('Text will stay in this tab until you submit or discard.')); }
                else if (clearDraft()) status(t('Saved draft removed.'));
            });
            fields.forEach(field => field.addEventListener('input',store));
            board?.addEventListener('change', () => { status(); reset(); });
            form.addEventListener('submit',event => {
                if (!event.defaultPrevented && !form.dataset.liveReply && keep.checked) clearDraft();
            });
            form.addEventListener('cx:reply-sent',event => {
                if (canClearReply(event) && keep.checked) clearDraft();
            });
            reset();
        }

        if (!allowLinks) button('link').hidden = true;
        shortcutGuide(box,actions);
        if (typeof window.CommunityExRich === 'function' && window.getSelection && typeof InputEvent !== 'undefined') {
            try {
                rich = window.CommunityExRich(body,{
                    allowLinks,signal,
                    messageLabel:t('Message'),
                    onError:message=>status(t(message),true),
                    onQuote:highlightQuote,
                    onLink:()=>panel('link'),
                    onState:state=>{if (visual()) paintTools(state);}
                });
                sourceMode.hidden = false;
            } catch {
                find('.compose-rich')?.remove();
                body.hidden = false;
                rich = null;
                status(t('Visual editing unavailable. You can still use the text tools.'));
            }
        }
        box.classList.add('is-interactive');
        find('.compose-tools').hidden = count.hidden = false;
        refresh();

        // The browser scrolls the caret inside the editor, but cannot see
        // the fixed page controls that cover the bottom of a narrow viewport.
        if (page && box.closest('.is-inline-page')) {
            let frame;
            function showCaret() {
                if (frame || (document.activeElement!==rich?.element && document.activeElement!==body)) return;
                frame=requestAnimationFrame(()=>{
                    frame=0;
                    const field=document.activeElement;
                    if (field!==rich?.element && field!==body) return;
                    const dock=parseFloat(getComputedStyle(box).getPropertyValue('--cx-editor-dock-height'));
                    if (!(dock>0)) return;
                    const viewport=window.visualViewport;
                    const bottom=Math.min(innerHeight-dock,viewport ? viewport.offsetTop+viewport.height : innerHeight)-10;
                    let caret;
                    if (field===body) {
                        // Textareas don't expose a DOM range. Keep the whole
                        // surface clear where it fits above the controls.
                        caret=body.getBoundingClientRect();
                        if (caret.height>bottom-(viewport?.offsetTop||0)) return;
                    } else {
                        const sel=document.getSelection();
                        if (!sel?.isCollapsed || !sel.rangeCount || !field.contains(sel.anchorNode)) return;
                        caret=sel.getRangeAt(0).getBoundingClientRect();
                        if (!caret.height) caret=sel.anchorNode.closest?.('[data-line]')?.getBoundingClientRect();
                    }
                    if (caret && caret.bottom>bottom)
                        window.scrollBy({top:Math.ceil(caret.bottom-bottom),behavior:'instant'});
                });
            }
            document.addEventListener('selectionchange',showCaret,{signal});
            box.addEventListener('input',showCaret,{signal});
            box.addEventListener('focusin',showCaret,{signal});
            window.visualViewport?.addEventListener('resize',showCaret,{signal});
            signal.addEventListener('abort',()=>cancelAnimationFrame(frame),{once:true});
        }

        // Keep the real editing surface focusable. A restored text or file
        // selection, saved draft, or non-scripted reply starts fully open.
        if (box.hasAttribute('data-quick-reply') && !body.value && !box.contains(document.activeElement) &&
            !find('input[type=file]')?.files.length && !find('.compose-drafts:not([hidden]) [data-restore]:not([hidden])')) {
            box.classList.add('is-compact-reply');
            for (const type of ['focusin','input','dragenter','drop']) box.addEventListener(type,openReply,{once:true});
            box.addEventListener('click',() => {
                if (!box.classList.contains('is-compact-reply')) return;
                openReply();
                focusEdit();
            },{once:true});
        }
    }
    // A page editor can move between panels. Dispose only on permanent removal.
    const pageEditors = new WeakMap();
    window.cxPageComposer = box => {
        if (!box?.matches('[data-composer][data-context=page]') || !box.closest('form')) return () => {};
        if (!pageEditors.has(box)) {
            const mount = new AbortController();
            try { composer(box,mount.signal); }
            catch (error) { mount.abort(); throw error; }
            pageEditors.set(box,() => mount.abort());
        }
        return pageEditors.get(box);
    };
    document.querySelectorAll('[data-composer]').forEach(box => {
        if (box.dataset.context === 'page') window.cxPageComposer(box);
        else composer(box);
    });
})();
