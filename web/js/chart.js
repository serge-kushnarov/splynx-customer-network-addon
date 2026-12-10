/* Devices tab: "Chart" under the availability bar opens the device's ping chart for the last 7 days (hour by hour,
 * from the add-on's ping history) in a row under the device. Splynx keeps no ping latency, so it shows answered checks. */
(function () {
    'use strict';
    var data = JSON.parse(document.getElementById('cn-data').textContent);
    var NS = 'http://www.w3.org/2000/svg';

    function el(name, attrs, parent) {
        var e = document.createElementNS(NS, name);
        Object.keys(attrs).forEach(function (k) { e.setAttribute(k, attrs[k]); });
        if (parent) { parent.appendChild(e); }
        return e;
    }

    function pad(n) { return (n < 10 ? '0' : '') + n; }

    function draw(box, hours) {
        var W = 980, H = 160, L = 34, B = 22, T = 6, plotW = W - L - 4, plotH = H - B - T;
        var svg = el('svg', {viewBox: '0 0 ' + W + ' ' + H, preserveAspectRatio: 'none'});
        [0, 50, 100].forEach(function (p) {
            var y = T + plotH * (1 - p / 100);
            el('line', {x1: L, x2: W - 4, y1: y, y2: y, stroke: '#e5e7e9'}, svg);
            el('text', {x: L - 4, y: y + 3, 'text-anchor': 'end', 'font-size': 10, fill: '#8a8f98'}, svg).textContent = p + '%';
        });
        var bw = plotW / hours.length;
        var total = 0, good = 0;
        hours.forEach(function (h, i) {
            var x = L + i * bw, n = h.up + h.down;
            var d = new Date(h.from * 1000);
            var label = pad(d.getDate()) + '.' + pad(d.getMonth() + 1) + ' ' + pad(d.getHours()) + ':00–' + pad((d.getHours() + 1) % 24) + ':00';
            var g = el('g', {'data-tip': label + '\n' + (n ? h.up + ' of ' + n + ' checks good (' + Math.round(100 * h.up / n) + '%)' : 'no checks')}, svg);
            el('rect', {x: x, y: T, width: bw, height: plotH, fill: 'transparent'}, g);
            if (!n) {
                el('rect', {x: x + 0.5, y: T + plotH - 2, width: Math.max(bw - 1, 0.5), height: 2, fill: '#d5d8dc'}, g);
            } else {
                total += n; good += h.up;
                var upH = plotH * h.up / n;
                if (h.down) { el('rect', {x: x + 0.5, y: T, width: Math.max(bw - 1, 0.5), height: plotH - upH, fill: '#c0392b'}, g); }
                if (h.up) { el('rect', {x: x + 0.5, y: T + plotH - upH, width: Math.max(bw - 1, 0.5), height: upH, fill: h.down ? '#e67e22' : '#27ae60'}, g); }
            }
            if (d.getHours() === 0) {
                el('line', {x1: x, x2: x, y1: T, y2: T + plotH + 4, stroke: '#b3b6b7'}, svg);
                el('text', {x: x + 3, y: H - 6, 'font-size': 10, fill: '#8a8f98'}, svg).textContent = pad(d.getDate()) + '.' + pad(d.getMonth() + 1);
            }
        });
        box.innerHTML = '';
        box.appendChild(svg);
        var p = document.createElement('div');
        p.className = 'cn-src';
        p.textContent = (total ? Math.round(1000 * good / total) / 10 + '% of ' + total + ' checks good in 7 days. ' : 'No checks in 7 days. ')
            + 'Each bar is one hour: green = every ping answered, orange = some lost (answered share), red = lost share, grey = no checks. '
            + 'Splynx stores no ping latency, so the chart shows answered checks, not milliseconds.';
        box.appendChild(p);
    }

    document.addEventListener('click', function (e) {
        var btn = e.target.closest ? e.target.closest('.cn-chart-btn') : null;
        if (!btn) { return; }
        var tr = btn.closest('tr');
        var next = tr.nextElementSibling;
        if (next && next.classList.contains('cn-chart-row')) { next.remove(); btn.classList.remove('on'); return; }
        btn.classList.add('on');
        var row = document.createElement('tr');
        row.className = 'cn-chart-row';
        var td = document.createElement('td');
        td.colSpan = tr.children.length;
        td.innerHTML = '<div class="cn-chart"><span class="cn-src">Reading the ping history…</span></div>'
            + '<a class="cn-src" target="_blank" rel="noopener" href="/admin/networking/monitoring/view?id='
            + encodeURIComponent(btn.dataset.device) + '#graphs">SNMP graphs of this device in Splynx (Hardware → Graphs)</a>';
        row.appendChild(td);
        tr.parentNode.insertBefore(row, tr.nextSibling);
        var box = td.querySelector('.cn-chart');
        fetch('/customer-network/network/chart?customer_id=' + encodeURIComponent(data.customerId) + '&device_id=' + encodeURIComponent(btn.dataset.device),
            {credentials: 'same-origin'})
            .then(function (r) { return r.json(); })
            .then(function (r) {
                if (!r.ok) { box.innerHTML = ''; var s = document.createElement('span'); s.className = 'cn-src text-warning'; s.textContent = r.error || 'error'; box.appendChild(s); return; }
                draw(box, r.hours);
            })
            .catch(function () { box.innerHTML = '<span class="cn-src text-warning">The ping history could not be read.</span>'; });
    });
})();
