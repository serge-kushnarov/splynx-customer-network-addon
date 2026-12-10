/* No saved copy of the tab yet: build it in the background, then open the tab from it. */
(function () {
    'use strict';
    var note = document.getElementById('cn-loading');
    var id = note.getAttribute('data-customer');
    var open = function (builtAt) {
        var q = new URLSearchParams(window.location.search);
        q.set('customer_id', id);
        q.set('built', String(builtAt));
        window.location.replace(window.location.pathname + '?' + q.toString());
    };
    fetch('/customer-network/network/refresh?customer_id=' + encodeURIComponent(id), {credentials: 'same-origin'})
        .then(function (r) { return r.json(); })
        .then(function (r) {
            if (r.ok) { open(r.builtAt); return; }
            note.textContent = r.error || 'Splynx could not be read just now.';
        })
        .catch(function () { note.textContent = 'Splynx could not be read just now. Reload the tab to try again.'; });
})();
