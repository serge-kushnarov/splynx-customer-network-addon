/* Devices tab opened from the saved copy: ask the add-on to read Splynx again; reload only when something changed. */
(function () {
    'use strict';
    var data = JSON.parse(document.getElementById('cn-data').textContent);
    var note = document.getElementById('cn-fresh');
    if (!data.fromCache || !note) { return; }
    fetch('/customer-network/network/refresh?customer_id=' + encodeURIComponent(data.customerId), {credentials: 'same-origin'})
        .then(function (r) { return r.json(); })
        .then(function (r) {
            if (!r.ok) { note.textContent = 'Saved view; Splynx could not be read just now: ' + (r.error || 'error') + '.'; return; }
            if (r.version === data.version) { note.textContent = 'Up to date with Splynx.'; return; }
            var editing = document.getElementById('cn-form') && !document.getElementById('cn-form').hidden;
            var pasting = document.getElementById('cn-paste') && !document.getElementById('cn-paste').hidden;
            if (editing || pasting) { note.textContent = 'Splynx has changes: reload the tab to see them.'; return; }
            var q = new URLSearchParams(window.location.search);
            q.set('customer_id', data.customerId);
            window.location.replace(window.location.pathname + '?' + q.toString());
        })
        .catch(function () { note.textContent = 'Saved view; Splynx could not be read just now.'; });
})();
