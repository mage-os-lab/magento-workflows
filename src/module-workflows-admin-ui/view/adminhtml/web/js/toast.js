/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
define(function () {
    'use strict';

    var box, timer;

    function hide() {
        box.classList.remove('_show');
    }

    /**
     * A short message at the bottom that goes away by itself.
     *
     * @param {String} text
     * @param {Object} [action] - label and run(), like "Undo"
     */
    return function (text, action) {
        var button;

        if (!box) {
            box = document.createElement('div');
            box.className = 'mageos-toast';
            box.setAttribute('role', 'status');
            document.body.appendChild(box);
        }
        box.textContent = text;
        if (action) {
            button = document.createElement('button');
            button.type = 'button';
            button.textContent = action.label;
            button.addEventListener('click', function () {
                hide();
                action.run();
            });
            box.appendChild(button);
        }
        box.classList.add('_show');
        clearTimeout(timer);
        timer = setTimeout(hide, 10000);
    };
});
