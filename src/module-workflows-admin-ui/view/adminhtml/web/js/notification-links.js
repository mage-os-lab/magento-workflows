/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
define(['mage/translate'], function ($t) {
    'use strict';

    /**
     * @param {String} url
     * @param {String} text
     * @returns {HTMLElement}
     */
    function createLink(url, text) {
        var link = document.createElement('a');

        link.href = url;
        link.textContent = text;
        link.className = 'mageos-notification-link';
        // A click on the message itself folds and unfolds it
        link.addEventListener('click', function (event) {
            event.stopPropagation();
        });
        return link;
    }

    /**
     * @param {Object} config - links: address by ID of the message
     */
    return function (config) {
        Object.keys(config.links).forEach(function (id) {
            var message = document.querySelector('[data-notification-id="' + id + '"]'),
                title = message && message.querySelector('.notifications-entry-title'),
                time = message && message.querySelector('.notifications-entry-time');

            if (title && time) {
                title.replaceChildren(createLink(config.links[id], title.textContent.trim()));
                time.before(createLink(config.links[id], $t('Open')));
            }
        });
    };
});
