/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
define([], function () {
    'use strict';

    return function (config, menu) {
        function close() {
            menu.open = false;
        }

        menu.addEventListener('keydown', function (event) {
            if (event.key === 'Escape' && menu.open) {
                event.preventDefault();
                close();
                menu.querySelector('summary').focus();
            }
        });
        menu.addEventListener('change', close);
        // A dialog gives the focus back to where it was. That can't be an entry of a closed menu.
        menu.addEventListener('click', function (event) {
            if (event.target.closest('button')) {
                menu.querySelector('summary').focus();
                close();
            }
        }, true);
        menu.addEventListener('focusout', function (event) {
            if (event.relatedTarget && !menu.contains(event.relatedTarget)) {
                close();
            }
        });
        document.addEventListener('click', function (event) {
            if (menu.open && !menu.contains(event.target)) {
                close();
            }
        });
    };
});
