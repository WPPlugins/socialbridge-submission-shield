/* SocialBridge Submission Shield: local list editing tools. No network or storage requests. */
(function () {
    'use strict';
    var text = window.SBSPAMGUARDWordText || {"enter": "Enter a search term.", "none": "No matching blocked words.", "result": "Result %1$s / %2$s · Line %3$s", "count": "Matches: %s · Use Search to jump to a match.", "changed": "List changed. Save after searching or sorting.", "reset": "Search reset.", "sorted": "Sorted %s items in ascending order. Save the list to confirm."};
    var words = document.getElementById('sbspamguard_words');
    var tools = document.getElementById('sbspamguard-word-tools');
    if (!words || !tools) return;
    var query = document.getElementById('sbspamguard-word-query');
    var status = document.getElementById('sbspamguard-word-status');
    var prev = document.getElementById('sbspamguard-word-prev');
    var next = document.getElementById('sbspamguard-word-next');
    var hits = [], index = -1, lastText = null, lastQuery = null;

    function invalidate() {
        hits = []; index = -1; lastText = null; lastQuery = null;
        prev.disabled = next.disabled = true;
    }
    function refresh() {
        var text = words.value, term = query.value.trim();
        if (text === lastText && term === lastQuery) return;
        invalidate(); lastText = text; lastQuery = term;
        if (!term) return;
        var escaped = term.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
        var pattern = new RegExp(escaped, 'giu'), match;
        while ((match = pattern.exec(text)) !== null) {
            hits.push({start: match.index, end: match.index + match[0].length});
        }
        prev.disabled = next.disabled = hits.length === 0;
    }
    // Measure the wrapped text with a temporary mirror of the textarea's content box.
    function reveal(hit) {
        var style = window.getComputedStyle(words);
        var mirror = document.createElement('div');
        var props = ['fontFamily','fontSize','fontWeight','fontStyle','fontVariant','fontStretch',
            'lineHeight','letterSpacing','wordSpacing','textIndent','textTransform','tabSize',
            'paddingTop','paddingRight','paddingBottom','paddingLeft','direction','textAlign',
            'overflowWrap','wordBreak'];
        props.forEach(function (p) { mirror.style[p] = style[p]; });
        mirror.style.position = 'absolute';
        mirror.style.top = '0'; mirror.style.left = '0';
        mirror.style.visibility = 'hidden'; mirror.style.pointerEvents = 'none';
        mirror.style.boxSizing = 'border-box'; mirror.style.width = words.clientWidth + 'px';
        mirror.style.whiteSpace = words.wrap === 'off' ? 'pre' : 'pre-wrap';
        mirror.style.overflowWrap = words.wrap === 'off' ? 'normal' : 'break-word';
        mirror.style.border = '0';
        mirror.textContent = words.value.slice(0, hit.start);
        var marker = document.createElement('span');
        marker.textContent = words.value.slice(hit.start, hit.end);
        mirror.appendChild(marker);
        // Include rest of the same line so word wrapping matches the textarea.
        var end = words.value.indexOf('\n', hit.end);
        mirror.appendChild(document.createTextNode(words.value.slice(hit.end, end < 0 ? words.value.length : end)));
        document.body.appendChild(mirror);
        var y = marker.getBoundingClientRect().top - mirror.getBoundingClientRect().top;
        var x = marker.getBoundingClientRect().left - mirror.getBoundingClientRect().left;
        document.body.removeChild(mirror);
        try { words.focus({preventScroll: true}); } catch (e) { words.focus(); }
        words.setSelectionRange(hit.start, hit.end, 'forward');
        words.scrollTop = Math.max(0, y - words.clientHeight / 2);
        if (words.scrollWidth > words.clientWidth) words.scrollLeft = Math.max(0, x - words.clientWidth / 2);
        words.scrollIntoView({block: 'nearest', inline: 'nearest'});
    }
    function find(step, restart) {
        if (restart) invalidate();
        refresh();
        if (!lastQuery) { status.textContent = text.enter; query.focus(); return; }
        if (!hits.length) { status.textContent = text.none; query.focus(); return; }
        index = index < 0 ? (step < 0 ? hits.length - 1 : 0) : (index + step + hits.length) % hits.length;
        var hit = hits[index];
        var line = words.value.slice(0, hit.start).split('\n').length;
        status.textContent = text.result.replace(/%([123])\$s/g, function (_, n) { return [index + 1, hits.length, line][Number(n)-1]; });
        reveal(hit);
    }
    document.getElementById('sbspamguard-word-find').addEventListener('click', function () { find(1, true); });
    prev.addEventListener('click', function () { find(-1, false); });
    next.addEventListener('click', function () { find(1, false); });
    query.addEventListener('keydown', function (e) {
        if (e.key === 'Enter' && !e.isComposing && e.keyCode !== 229) { e.preventDefault(); find(e.shiftKey ? -1 : 1, false); }
    });
    // Prevent implicit settings submission even during Korean IME composition.
    query.addEventListener('keypress', function (e) { if (e.key === 'Enter') e.preventDefault(); });
    query.addEventListener('input', function () {
        invalidate(); refresh();
        status.textContent = lastQuery ? text.count.replace('%s', hits.length) : text.enter;
    });
    words.addEventListener('input', function () {
        invalidate(); status.textContent = text.changed;
    });
    document.getElementById('sbspamguard-word-clear').addEventListener('click', function () {
        query.value = ''; invalidate(); status.textContent = text.reset;
        words.setSelectionRange(words.selectionEnd, words.selectionEnd); query.focus();
    });
    document.getElementById('sbspamguard-word-sort').addEventListener('click', function () {
        // Same delimiters as the server; do not change case, remove duplicates, or coerce numbers.
        var list = words.value.split(/[,\r\n]+/).map(function (s) { return s.trim(); }).filter(Boolean);
        var compare;
        try { compare = new Intl.Collator(document.documentElement.lang || 'en', {numeric: false, sensitivity: 'variant'}).compare; }
        catch (e) { compare = function (a, b) { return a < b ? -1 : a > b ? 1 : 0; }; }
        list.sort(compare);
        words.value = list.join('\n');
        words.dispatchEvent(new Event('input', {bubbles: true}));
        words.setSelectionRange(0, 0); words.scrollTop = 0; words.scrollLeft = 0;
        refresh();
        status.textContent = text.sorted.replace('%s', list.length);
    });
    invalidate(); tools.hidden = false;
}());
