/* Restrict author links to this plugin's own active row. */
(function () {
    'use strict';
    var plugin = window.SBSPAMGUARDPluginRow;
    if (!plugin) return;
    var rows = document.querySelectorAll('tr[data-plugin]');
    for (var i = 0; i < rows.length; i++) {
        if (rows[i].getAttribute('data-plugin') !== plugin || !rows[i].classList.contains('active')) continue;
        var links = rows[i].querySelectorAll('.plugin-version-author-uri a');
        for (var j = 0; j < links.length; j++) {
            if (links[j].href.replace(/\/$/, '') !== 'https://socialbridge.co.kr') continue;
            links[j].target = '_blank';
            links[j].rel = 'noopener noreferrer';
        }
    }
}());
