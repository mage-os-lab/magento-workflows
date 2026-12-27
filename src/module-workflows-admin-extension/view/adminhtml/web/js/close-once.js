/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
define(function () {
    'use strict';

    /** A message with a button that closes it for good, in this browser. */
    return function (config, element) {
        if (window.localStorage.getItem(config.key)) {
            element.remove();

            return;
        }
        element.querySelector('button').addEventListener('click', function () {
            window.localStorage.setItem(config.key, '1');
            element.remove();
        });
    };
});
