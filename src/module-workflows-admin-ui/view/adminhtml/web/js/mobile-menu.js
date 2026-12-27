/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
define([], function () {
    'use strict';

    return function (config, button) {
        var menu = document.querySelector('.menu-wrapper'),
            header = document.querySelector('.page-header-hgroup'),
            narrow = window.matchMedia('(max-width: 760px)');

        if (!menu || !header) {
            return;
        }

        function toggle(open) {
            button.setAttribute('aria-expanded', String(open));
            document.body.classList.toggle('wf-menu-visible', open);
        }

        header.prepend(button);
        button.hidden = false;
        document.body.classList.add('wf-menu-ready');
        button.addEventListener('click', function () {
            toggle(true);
            menu.querySelector('a')?.focus();
        });
        document.addEventListener('click', function (event) {
            if (narrow.matches && !menu.contains(event.target) && !button.contains(event.target)) {
                toggle(false);
            }
        });
        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape' && button.getAttribute('aria-expanded') === 'true') {
                toggle(false);
                button.focus();
            }
        });
        narrow.addEventListener('change', function () {
            toggle(false);
        });
    };
});
