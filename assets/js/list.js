/**
 * [nextcloud-list] loader — vanilla JS, no jQuery.
 *
 * Replaces each [data-wpnc-list] placeholder with the list HTML returned by
 * the `wpnc_list` AJAX action. Loading after the page has appeared keeps
 * download links fresh even when the page itself is served from a cache.
 */
(function () {
    'use strict';

    var CFG = window.wpncList || {};

    function showError(el) {
        var p = document.createElement('p');
        p.className = 'wpnc-noaccess';
        p.textContent = CFG.error || 'Error';
        el.replaceChildren(p);
    }

    function load(el) {
        var fd = new FormData();
        fd.append('action', 'wpnc_list');
        fd.append('config', el.dataset.config || '');
        fd.append('sig', el.dataset.sig || '');

        fetch(CFG.ajaxUrl, { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (res) { return res.json(); })
            .then(function (json) {
                if (!json || !json.success) {
                    throw new Error();
                }
                // HTML is built and escaped server-side by NC_List.
                el.innerHTML = json.data.html;
            })
            .catch(function () {
                showError(el);
            });
    }

    function init() {
        document.querySelectorAll('[data-wpnc-list]').forEach(load);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
