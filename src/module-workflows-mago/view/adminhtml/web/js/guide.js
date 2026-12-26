/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
define(['domReady!'], function () {
    'use strict';

    return function (config, button) {
        var toggle = document.getElementById('mago-toggle'),
            input = document.getElementById('mago-input');

        // Some admin themes omit the header. Never show a shortcut that cannot open the panel.
        if (!toggle || !input) {
            return;
        }

        button.setAttribute('aria-controls', 'mago-chat');
        button.hidden = false;
        button.addEventListener('click', function () {
            if (toggle.getAttribute('aria-expanded') !== 'true') {
                toggle.click();
            }
            if (toggle.getAttribute('aria-expanded') !== 'true' || input.disabled) {
                return;
            }
            if (!input.value) {
                input.value = button.dataset.prompt;
                input.dispatchEvent(new Event('input', {bubbles: true}));
            }
            input.focus();
        });
    };
});
