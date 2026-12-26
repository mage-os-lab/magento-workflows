/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
define(function () {
    'use strict';

    var KEY = 'mageos-workflows-back';

    /** Without the key of the session, which can differ for the same page */
    function getPage(url) {
        return url.split(/[?#]/)[0].replace(/\/key\/\w+/, '').replace(/\/$/, '');
    }

    /**
     * "Back" leads to the page the user came from: an order, the list with its filters, the editor.
     * A question or a button on the page loads it again, so the first visit counts.
     *
     * @param {Object} config - url: where to go without such a page
     * @param {HTMLElement} element
     */
    return function (config, element) {
        var page = getPage(window.location.href),
            stored = {};

        try {
            stored = JSON.parse(window.sessionStorage.getItem(KEY)) || {};
        } catch (e) {
            stored = {};
        }
        if (document.referrer.indexOf(window.location.origin + '/') === 0 && getPage(document.referrer) !== page) {
            stored = {
                page: page,
                url: document.referrer
            };
            window.sessionStorage.setItem(KEY, JSON.stringify(stored));
        }
        element.addEventListener('click', function () {
            window.location.href = stored.page === page ? stored.url : config.url;
        });
    };
});
