/* Customer Network tab: add / edit / paste. Talks only to this add-on (same origin), never to Splynx directly. */
(function () {
    'use strict';
    var data = JSON.parse(document.getElementById('cn-data').textContent);
    var $ = function (id) { return document.getElementById(id); };
    var editing = null; // row being edited ({item, description, mac, parent, ping, hw}), null while adding

    function post(action, body) {
        var form = new URLSearchParams();
        form.append(data.csrfParam, data.csrfToken);
        form.append('customer_id', data.customerId);
        flatten(body, '', form);
        return fetch('/customer-network/network/' + action, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {'Content-Type': 'application/x-www-form-urlencoded', 'X-Requested-With': 'XMLHttpRequest'},
            body: form.toString()
        }).then(function (r) {
            return r.json().catch(function () { return {ok: false, error: 'HTTP ' + r.status}; });
        }).catch(function () { return {ok: false, error: 'Network error'}; });
    }

    function flatten(obj, prefix, form) {
        Object.keys(obj).forEach(function (k) {
            var key = prefix ? prefix + '[' + k + ']' : k;
            var v = obj[k];
            if (v !== null && typeof v === 'object') { flatten(v, key, form); }
            else { form.append(key, v === true ? '1' : v === false ? '0' : String(v)); }
        });
    }

    function lines(target, items, cls) {
        (items || []).forEach(function (t) {
            var d = document.createElement('div');
            d.className = cls;
            d.textContent = t;
            target.appendChild(d);
        });
    }

    function showForm(mode, row) {
        editing = mode === 'edit' ? row : null;
        $('cn-form-title').textContent = mode === 'edit' ? 'Edit device' : 'Add device';
        document.querySelectorAll('.cn-add-only').forEach(function (el) { el.hidden = mode === 'edit'; });
        $('f-description').value = row ? row.description : '';
        $('f-mac').value = row ? row.mac : '';
        // A possible match has no inventory item: its MAC lives on the item, so the field is hidden.
        $('f-mac').closest('div').hidden = !!(row && row.item === '0');
        $('f-ip').value = '';
        $('f-parent').value = row ? row.parent : '0';
        if (row && $('f-parent').value !== String(row.parent)) {
            // Current upstream is not in the list (e.g. a tower device): add it so an edit never silently changes it.
            var o = document.createElement('option');
            o.value = row.parent; o.textContent = 'Hardware #' + row.parent + ' (current)';
            $('f-parent').appendChild(o);
            $('f-parent').value = row.parent;
        }
        $('f-ping').checked = row ? row.ping === '1' : true;
        $('f-access').value = row ? (row.access || '') : '';
        $('f-item').value = '0';
        if (mode !== 'edit') { loadNetworks(); }
        $('f-product-box').hidden = mode === 'edit';
        $('cn-form-msg').textContent = '';
        $('cn-paste').hidden = true;
        $('cn-form').hidden = false;
        $('f-description').focus();
    }

    function save(confirm) {
        var msg = $('cn-form-msg');
        msg.textContent = '';
        var device;
        var action = 'edit';
        if (editing) {
            // Send only what the person changed; the server re-reads and compares before writing.
            device = {itemId: editing.item, hardwareId: editing.hw};
            if ($('f-description').value !== editing.description) { device.description = $('f-description').value; }
            if ($('f-mac').value !== editing.mac) { device.mac = $('f-mac').value; }
            if ($('f-parent').value !== String(editing.parent)) { device.parent_id = $('f-parent').value; }
            if ($('f-ping').checked !== (editing.ping === '1')) { device.ping = $('f-ping').checked; }
            if ($('f-access').value !== (editing.access || '')) { device.access = $('f-access').value; }
        } else {
            device = {
                description: $('f-description').value,
                mac: $('f-mac').value,
                parent_id: $('f-parent').value,
                ping: $('f-ping').checked,
                access: $('f-access').value
            };
            action = 'add';
            device.ip = $('f-ip').value;
            device.product_id = $('f-product').value;
            device.item_id = $('f-item').value;
            device.account = $('f-account') ? $('f-account').value : data.customerId;
            if (confirm) { device.confirm = 1; }
        }
        $('cn-save').disabled = true;
        post(action, {device: device}).then(function (r) {
            $('cn-save').disabled = false;
            lines(msg, r.errors, 'err');
            lines(msg, r.warnings, 'warn');
            lines(msg, r.steps, 'ok');
            if (r.error) { lines(msg, [r.error], 'err'); }
            if (!r.ok && r.error === 'Confirm the warnings to save.') {
                var b = document.createElement('button');
                b.className = 'btn btn-warning btn-xs';
                b.textContent = 'Save anyway';
                b.onclick = function () { save(true); };
                msg.appendChild(b);
            }
            if (r.ok) { setTimeout(function () { window.location.reload(); }, 1200); }
        });
    }

    // ---- IP from any IPAM network: the list of networks once per page, the free addresses per picked network ----
    var routedOptions = $('cn-free').innerHTML;
    var networksLoaded = false;
    var GROUPS = [['own', 'This customer'], ['static', 'Static'], ['management', 'Management'],
        ['pool', 'Dynamic pools (RADIUS)'], ['other', 'Other']];

    function get(action, params) {
        var q = new URLSearchParams(params);
        q.set('customer_id', data.customerId);
        return fetch('/customer-network/network/' + action + '?' + q.toString(), {credentials: 'same-origin'})
            .then(function (r) { return r.json().catch(function () { return {ok: false, error: 'HTTP ' + r.status}; }); })
            .catch(function () { return {ok: false, error: 'Network error'}; });
    }

    function note(text, cls) {
        $('f-ip-note').textContent = text;
        $('f-ip-note').className = 'cn-src' + (cls ? ' ' + cls : '');
    }

    function loadNetworks() {
        if (networksLoaded) { return; }
        networksLoaded = true;
        get('ip-networks', {}).then(function (r) {
            if (!r.ok) { networksLoaded = false; note('IPAM networks: ' + (r.error || 'error'), 'warn'); return; }
            GROUPS.forEach(function (g) {
                var list = r.networks.filter(function (n) {
                    var kind = n.own ? 'own' : (['static', 'management', 'pool'].indexOf(n.usage) >= 0 ? n.usage : 'other');
                    return kind === g[0];
                });
                if (!list.length) { return; }
                var og = document.createElement('optgroup');
                og.label = g[1];
                list.forEach(function (n) {
                    var o = document.createElement('option');
                    o.value = n.id;
                    o.dataset.usage = n.usage;
                    o.textContent = n.cidr + (n.title ? ' — ' + n.title : '');
                    og.appendChild(o);
                });
                $('f-net').appendChild(og);
            });
        });
    }

    $('f-net').addEventListener('change', function () {
        var id = this.value;
        $('f-ip').value = '';
        if (!id) { $('cn-free').innerHTML = routedOptions; note($('f-ip-note').dataset.default, ''); return; }
        $('cn-free').innerHTML = '';
        note('Reading free addresses…', '');
        get('free-ips', {network_id: id}).then(function (r) {
            if ($('f-net').value !== id) { return; }
            if (!r.ok) { note(r.error || 'error', 'warn'); return; }
            r.free.forEach(function (ip) {
                var o = document.createElement('option');
                o.value = ip; o.textContent = r.cidr;
                $('cn-free').appendChild(o);
            });
            var text = r.free.length + (r.free.length === 100 ? '+' : '') + ' free in ' + r.cidr + ' (IPAM lists ' + r.rows + ').';
            if (r.rows === 0) { text = 'IPAM lists no addresses for ' + r.cidr + ': type one.'; }
            if (r.usage === 'pool') {
                note(text + ' Dynamic pool: RADIUS may give the same address to a PPPoE/DHCP subscriber unless the router excludes it.', 'warn');
            } else if ($('f-net').selectedOptions[0].parentNode.label === 'This customer') {
                note(text + ' Routed to this customer. The gateway is not known to Splynx: do not pick it.', '');
            } else {
                note(text + ' Reachable only where this network is routed.', '');
            }
        });
    });

    // A stock item brings its own product (and MAC, when its barcode holds one).
    $('f-item').addEventListener('change', function () {
        var opt = this.options[this.selectedIndex];
        $('f-product-box').hidden = this.value !== '0';
        if (opt && opt.dataset.mac && !$('f-mac').value) { $('f-mac').value = opt.dataset.mac; }
    });

    // ---- paste many ----
    var parsed = [];

    function parse(text) {
        return text.split(/\r?\n/).map(function (l) { return l.trim(); }).filter(Boolean).map(function (l) {
            var c = l.indexOf('\t') >= 0 ? l.split('\t') : l.split(',');
            c = c.map(function (x) { return x.trim(); });
            return {description: c[0] || '', mac: c[1] || '', ip: c[2] || '', upstream: c[3] || ''};
        });
    }

    function upstreamId(ref, created) {
        if (!ref) { return 0; }
        var key = ref.toLowerCase();
        for (var i = 0; i < created.length; i++) {
            if (created[i].description.toLowerCase() === key || created[i].ip === ref) { return created[i].hardwareId; }
        }
        for (var j = 0; j < data.upstream.length; j++) {
            var u = data.upstream[j];
            if (String(u.title).toLowerCase() === key || u.ip === ref) { return u.id; }
        }
        return null;
    }

    function renderPaste(results) {
        var box = $('cn-paste-result');
        box.textContent = '';
        var table = document.createElement('table');
        table.className = 'table table-bordered splynx-table';
        table.style.marginTop = '8px';
        var head = table.createTHead().insertRow();
        var body = table.createTBody();
        ['#', 'Description', 'MAC', 'IP', 'Upstream', 'Check / result'].forEach(function (h) {
            var th = document.createElement('th'); th.textContent = h; head.appendChild(th);
        });
        parsed.forEach(function (p, i) {
            var tr = body.insertRow();
            [String(i + 1), p.description, p.mac, p.ip, p.upstream || '—'].forEach(function (v) { tr.insertCell().textContent = v; });
            var cell = tr.insertCell();
            var r = results[i] || {};
            lines(cell, r.errors, 'err');
            lines(cell, r.warnings, 'warn');
            lines(cell, r.steps, 'ok');
            if (r.error) { lines(cell, [r.error], 'err'); }
            if (!r.errors || (!r.errors.length && !r.warnings.length && !r.steps)) {
                if (r.errors && !r.errors.length && !(r.warnings || []).length) { lines(cell, ['OK'], 'ok'); }
            }
            cell.className = 'cn-msg';
        });
        box.appendChild(table);
    }

    function check() {
        parsed = parse($('cn-paste-text').value);
        if (!parsed.length) { return; }
        if (parsed.length > 50) { renderPaste([]); lines($('cn-paste-result'), ['At most 50 lines.'], 'err'); return; }
        var rows = parsed.map(function (p) { return {description: p.description, mac: p.mac, ip: p.ip, account: data.customerId}; });
        $('cn-check').disabled = true;
        post('check', {rows: rows}).then(function (r) {
            $('cn-check').disabled = false;
            if (!r.ok) { $('cn-paste-result').textContent = r.error || 'Check failed'; return; }
            parsed.forEach(function (p, i) { p.check = r.rows[i]; });
            renderPaste(r.rows);
            var valid = r.rows.filter(function (x) { return !x.errors.length; }).length;
            $('cn-create').disabled = valid === 0;
            $('cn-create').textContent = 'Create ' + valid + ' valid row' + (valid === 1 ? '' : 's');
        });
    }

    // One row at a time, in order, so an upstream created earlier in the paste can be referenced.
    function createAll() {
        $('cn-create').disabled = true;
        $('cn-check').disabled = true;
        var created = [];
        var results = parsed.map(function (p) { return p.check; });
        var i = 0;
        (function next() {
            if (i >= parsed.length) {
                renderPaste(results);
                var done = document.createElement('p');
                done.className = 'cn-note';
                done.textContent = created.length + ' created. Ping status appears after ~3 minutes. Reload the tab to see them in the grid.';
                $('cn-paste-result').appendChild(done);
                $('cn-check').disabled = false;
                return;
            }
            var p = parsed[i];
            var idx = i++;
            if (!p.check || p.check.errors.length) { next(); return; }
            var parent = upstreamId(p.upstream, created);
            if (parent === null) {
                results[idx] = {errors: ['Upstream "' + p.upstream + '" not found here or earlier in the paste.'], warnings: []};
                next();
                return;
            }
            post('add', {device: {description: p.description, mac: p.mac, ip: p.ip, parent_id: parent,
                account: data.customerId, ping: true, confirm: 1}}).then(function (r) {
                results[idx] = r;
                if (r.ok) { created.push({description: p.description, ip: p.ip, hardwareId: r.hardwareId}); }
                renderPaste(results);
                next();
            });
        })();
    }

    $('cn-add-btn').onclick = function () { showForm('add', null); };
    $('cn-cancel').onclick = function () { $('cn-form').hidden = true; };
    $('cn-save').onclick = function () { save(false); };
    $('cn-paste-btn').onclick = function () { $('cn-form').hidden = true; $('cn-paste').hidden = false; $('cn-paste-text').focus(); };
    $('cn-paste-cancel').onclick = function () { $('cn-paste').hidden = true; };
    $('cn-check').onclick = check;
    $('cn-create').onclick = createAll;
    document.querySelectorAll('.cn-edit').forEach(function (a) {
        a.onclick = function (e) {
            e.preventDefault();
            showForm('edit', {item: a.dataset.item, description: a.dataset.description, mac: a.dataset.mac,
                parent: a.dataset.parent, ping: a.dataset.ping, hw: a.dataset.hw,
                access: a.dataset.access});
        };
    });

    // ---- "Addresses without a device": the IPAM title of an address, edited in place ----
    document.querySelectorAll('.cn-title-btn').forEach(function (pen) {
        pen.addEventListener('click', function (e) {
            e.preventDefault();
            var td = pen.closest('tr').querySelector('.cn-title');
            if (td.querySelector('.cn-title-edit')) { return; }
            var box = document.createElement('span');
            box.className = 'cn-title-edit';
            var input = document.createElement('input');
            input.className = 'form-control input-sm';
            input.maxLength = 64;
            input.value = td.dataset.title;
            input.placeholder = 'e.g. Customer router';
            var ok = document.createElement('button');
            ok.type = 'button'; ok.className = 'btn btn-primary btn-xs'; ok.textContent = 'Save'; ok.style.marginLeft = '4px';
            var no = document.createElement('button');
            no.type = 'button'; no.className = 'btn btn-default btn-xs'; no.textContent = 'Cancel'; no.style.marginLeft = '4px';
            var msg = document.createElement('span');
            msg.className = 'cn-src';
            box.appendChild(input); box.appendChild(ok); box.appendChild(no); box.appendChild(msg);
            td.querySelector('.cn-title-text').hidden = true;
            pen.hidden = true;
            td.appendChild(box);
            input.focus();
            var close = function () { box.remove(); td.querySelector('.cn-title-text').hidden = false; pen.hidden = false; };
            no.onclick = close;
            input.addEventListener('keydown', function (e) {
                if (e.key === 'Enter') { ok.click(); }
                if (e.key === 'Escape') { close(); }
            });
            ok.onclick = function () {
                ok.disabled = true;
                msg.textContent = 'Saving…';
                post('ipam-title', {ip: td.dataset.ip, title: input.value}).then(function (r) {
                    ok.disabled = false;
                    if (!r.ok) { msg.textContent = r.error || 'error'; msg.className = 'cn-src text-danger'; return; }
                    td.dataset.title = r.title;
                    td.querySelector('.cn-title-text').textContent = r.title || '—';
                    close();
                });
            };
        });
    });
})();
