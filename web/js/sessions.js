/* Online RADIUS sessions, read after the tab has opened: a line under each device's service, a Session column in
   Services, the session IP where the service has none, and a "Session" window like Splynx Statistics → Actions. */
(function () {
    'use strict';
    var data = JSON.parse(document.getElementById('cn-data').textContent);
    var devCells = document.querySelectorAll('.cn-session');
    var svcCells = document.querySelectorAll('.cn-svc-session');
    if (!devCells.length && !svcCells.length) { return; }

    var when = function (since) {
        // "2026-12-10 02:13:27" -> "02:13" today, else "10.12 02:13"
        var m = /^(\d{4})-(\d\d)-(\d\d) (\d\d):(\d\d)/.exec(since || '');
        if (!m) { return since || ''; }
        var now = new Date();
        var today = now.getFullYear() === +m[1] && now.getMonth() + 1 === +m[2] && now.getDate() === +m[3];
        return (today ? '' : m[3] + '.' + m[2] + ' ') + m[4] + ':' + m[5];
    };
    var mb = function (b) { return (b / 1000000).toFixed(2) + ' MB'; }; // as Splynx shows it
    var dur = function (s) { var h = Math.floor(s / 3600), m = Math.floor(s % 3600 / 60); return (h ? h + ' h ' : '') + m + ' min (' + s + ' s)'; };
    var el = function (tag, cls, text) { var e = document.createElement(tag); if (cls) { e.className = cls; } e.textContent = text; return e; };
    var fill = function (cell, nodes) { cell.textContent = ''; nodes.forEach(function (n) { cell.appendChild(n); }); };
    var all = function (text, title) {
        devCells.forEach(function (c) { c.textContent = text; if (title) { c.title = title; } });
        svcCells.forEach(function (c) { fill(c, [el('span', 'cn-src', text)]); if (title) { c.title = title; } });
    };

    var modal = document.getElementById('cn-sess-modal');
    var close = function () { modal.hidden = true; };
    document.getElementById('cn-sess-close').addEventListener('click', close);
    modal.addEventListener('click', function (e) { if (e.target === modal) { close(); } });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') { close(); } });
    var show = function (s) {
        var rows = [
            ['Service', '#' + s.serviceId], ['Login', s.login], ['User name real', s.usernameReal],
            ['Download', mb(s.inBytes)], ['Upload', mb(s.outBytes)], ['Start session', s.since],
            ['IP', s.ipv4], ['MAC', s.rawMac], ['Called-Station-Id', s.calledStation], ['NAS-Port-Id', s.port],
            ['Time online', dur(s.timeOn)], ['Last update', s.lastChange], ['Type', s.type], ['Login is', s.loginIs],
            ['Blocked', s.blocked === '1' ? 'yes' : 'no'], ['Router', (s.nas || '') + (s.routerId ? ' (Router #' + s.routerId + ')' : '')], ['IPv6', s.ipv6 || '—']
        ];
        var t = document.getElementById('cn-sess-table');
        t.textContent = '';
        rows.forEach(function (r) { var tr = document.createElement('tr'); tr.appendChild(el('td', '', r[0])); tr.appendChild(el('td', 'cn-mono', String(r[1] === '' ? '—' : r[1]))); t.appendChild(tr); });
        document.getElementById('cn-sess-stats').href = '/admin/customers/view?id=' + encodeURIComponent(s.account) + '#statistics';
        modal.hidden = false;
        document.getElementById('cn-sess-close').focus();
    };
    var button = function (s) {
        var b = el('button', 'cn-sess-btn', 'Session');
        b.type = 'button';
        b.title = 'View the online session (as Splynx Statistics → Actions)';
        b.addEventListener('click', function () { show(s); });
        return b;
    };
    var statsLink = function (s, text) {
        var a = el('a', '', text);
        a.href = '/admin/customers/view?id=' + encodeURIComponent(s.account) + '#statistics';
        a.target = '_top';
        a.title = 'Open Statistics of this account (online sessions, traffic)';
        return a;
    };

    fetch('/customer-network/network/sessions?customer_id=' + encodeURIComponent(data.customerId), {credentials: 'same-origin'})
        .then(function (r) { return r.json(); })
        .then(function (r) {
            if (!r.ok) { all('session not checked', r.error || ''); return; }
            devCells.forEach(function (c) {
                var s = r.devices[c.getAttribute('data-dev')];
                if (!s) { c.textContent = 'no online session'; return; }
                fill(c, [el('span', 'cn-on', '● '), statsLink(s, 'online'), document.createTextNode(' · ' + s.login + ' · since ' + when(s.since) + ' (by ' + s.by + ')'), button(s)]);
                c.title = 'Session ' + s.login + ', ' + s.ipv4 + (s.nas ? ', NAS ' + s.nas : '') + ', started ' + s.since;
                var none = c.parentNode.querySelector('.cn-nosvc');
                if (none) {
                    fill(none, [document.createTextNode(s.login), el('span', 'cn-src', 'service from the online session')]);
                }
            });
            svcCells.forEach(function (c) {
                var s = r.services[c.getAttribute('data-svc')];
                if (!s) { fill(c, [el('span', 'cn-off', 'Offline')]); return; }
                fill(c, [el('span', 'cn-on', '● '), statsLink(s, 'Online'), button(s), el('span', 'cn-src', 'since ' + when(s.since))]);
                c.title = 'Started ' + s.since + (s.nas ? ', NAS ' + s.nas : '');
            });
            // A service with no IP of its own (RADIUS gives it): show the session's address, marked as such.
            document.querySelectorAll('.cn-svc-ip[data-empty="1"]').forEach(function (c) {
                var s = r.services[c.getAttribute('data-svc')];
                if (s && s.ipv4) { fill(c, [document.createTextNode(s.ipv4), el('span', 'cn-src', 'from the online session')]); }
            });
        })
        .catch(function () { all('session not checked', 'Splynx could not be read just now.'); });
})();
