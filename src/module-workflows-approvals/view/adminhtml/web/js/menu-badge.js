/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
define(function () {
    'use strict';

    /**
     * @param {Object} config - count, title
     */
    return function (config) {
        var entry = document.querySelector('.admin__menu a[href*="/mageos_workflows_approvals/approval/index"]'),
            group = entry && entry.closest('.level-0'),
            links = entry ? [entry, group && group.querySelector('a')] : [];

        // At the entry, and at the group that has to be opened to see it
        links.filter(Boolean).forEach(function (link) {
            var badge = document.createElement('span');

            badge.className = 'mageos-menu-badge';
            badge.textContent = config.count > 99 ? '99+' : config.count;
            badge.title = config.title;
            // Otherwise it reads "Approvals2"
            link.append(' ', badge);
        });
    };
});
