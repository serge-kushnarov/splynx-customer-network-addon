/* Follow the Splynx theme while the tab is open: Splynx changes data-bs-theme on its <html> without an event, and the
 * helper's theme-sync.js reads it only once, on load. */
(function () {
    'use strict';
    var apply = function (theme) {
        if (theme === 'dark' || theme === 'light') { document.documentElement.setAttribute('data-bs-theme', theme); }
    };
    if (window.parent === window) { return; }
    try {
        var root = window.parent.document.documentElement;
        var read = function () { apply(root.getAttribute('data-bs-theme')); };
        read();
        new MutationObserver(read).observe(root, {attributes: true, attributeFilter: ['data-bs-theme']});
    } catch (e) { /* not a same-origin parent: keep the theme the page has */ }
})();
