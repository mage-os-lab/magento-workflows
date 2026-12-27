/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

define([], function () {
    'use strict';

    // Magento appends /website/.../ and /store/.../ to the path when switching scope.
    function keepSetupLayout(group) {
        var path = '/system_config/edit/section/mageos_ai/';

        group.querySelectorAll('a[href*="' + path + '"]').forEach(function (link) {
            if (link.origin === window.location.origin && !link.pathname.includes('/from_workflows/')) {
                link.pathname = link.pathname.replace(path, path + 'from_workflows/1/');
            }
        });
    }

    return function (config, group) {
        var inherit = group.querySelector('#mageos_ai_services_configuration_inherit');

        if (group.id === 'mago_api') {
            keepSetupLayout(group);
            return;
        }

        // Some AI Base versions use clickable list items. Keep their provider and credential handling.
        group.querySelectorAll('li.add-ai-service[data-ai-service]:not(.ai-service-unavailable)').forEach(function (item) {
            function reflectScope() {
                var disabled = inherit && inherit.checked;
                item.tabIndex = disabled ? -1 : 0;
                item.setAttribute('aria-disabled', disabled ? 'true' : 'false');
            }

            if (item.hasAttribute('role') || item.hasAttribute('tabindex') || item.querySelector('button, a')) {
                return;
            }
            item.setAttribute('role', 'button');
            reflectScope();
            if (inherit) {
                inherit.addEventListener('change', reflectScope);
            }
            item.addEventListener('keydown', function (event) {
                if (event.key === 'Enter' || event.key === ' ') {
                    event.preventDefault();
                    if (!event.repeat && item.getAttribute('aria-disabled') !== 'true') {
                        item.click();
                    }
                }
            });
        });
    };
});
