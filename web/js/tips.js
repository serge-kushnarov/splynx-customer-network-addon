/* Devices tab hints and copy buttons.
 * Any element with data-tip shows its text: next to the pointer on hover, and on click/tap (phones have no hover)
 * pinned under the element until the next click elsewhere. Buttons with data-copy copy their value. */
(function () {
    'use strict';
    var tip = document.getElementById('cn-tip');
    if (!tip) { return; }
    var current = null;
    var pinned = null;

    function place(x, y) {
        var w = tip.offsetWidth, h = tip.offsetHeight;
        if (x + w > window.innerWidth - 4) { x = Math.max(4, window.innerWidth - w - 4); }
        if (y + h > window.innerHeight - 4) { y = Math.max(4, y - h - 30); }
        tip.style.left = x + 'px';
        tip.style.top = y + 'px';
    }

    function show(el) {
        tip.textContent = el.getAttribute('data-tip');
        tip.style.display = 'block';
    }

    function hide() { tip.style.display = 'none'; current = null; pinned = null; }

    document.addEventListener('mouseover', function (e) {
        if (pinned) { return; }
        var el = e.target.closest ? e.target.closest('[data-tip]') : null;
        current = el;
        if (!el) { tip.style.display = 'none'; return; }
        show(el);
    });
    document.addEventListener('mousemove', function (e) {
        if (!current || pinned) { return; }
        place(e.clientX + 12, e.clientY + 14);
    });
    document.addEventListener('mouseleave', function () { if (!pinned) { hide(); } });

    document.addEventListener('click', function (e) {
        var copy = e.target.closest ? e.target.closest('[data-copy]') : null;
        if (copy) { e.preventDefault(); doCopy(copy); return; }
        var el = e.target.closest ? e.target.closest('[data-tip]') : null;
        if (!el || el.closest('a, button, select, input')) { if (pinned) { hide(); } return; }
        if (pinned === el) { hide(); return; }
        pinned = el;
        show(el);
        var r = el.getBoundingClientRect();
        place(r.left, r.bottom + 6);
    });
    window.addEventListener('scroll', function () { if (pinned) { hide(); } }, true);

    function doCopy(btn) {
        var value = btn.getAttribute('data-copy');
        var done = function () {
            btn.classList.add('done');
            var was = btn.textContent;
            btn.textContent = '✓';
            setTimeout(function () { btn.classList.remove('done'); btn.textContent = was; }, 1200);
        };
        if (navigator.clipboard && window.isSecureContext) {
            navigator.clipboard.writeText(value).then(done, function () { fallback(value) && done(); });
        } else if (fallback(value)) { done(); }
    }

    function fallback(value) {
        var t = document.createElement('textarea');
        t.value = value;
        t.style.position = 'fixed'; t.style.opacity = '0';
        document.body.appendChild(t);
        t.select();
        var ok = false;
        try { ok = document.execCommand('copy'); } catch (err) { ok = false; }
        document.body.removeChild(t);
        return ok;
    }
})();
