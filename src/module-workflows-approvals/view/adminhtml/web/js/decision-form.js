/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
define([
    'mage/translate'
], function ($t) {
    'use strict';

    /** Some rejections need a note. Without it, the form stays and says so. */
    return function (config, form) {
        var reject = form.querySelector('[value=rejected]'),
            note = form.querySelector('[data-needed-to-reject]');

        if (!note) {
            return;
        }
        reject.addEventListener('click', function (event) {
            var isMissing = note.value.trim() === '',
                error = note.parentNode.querySelector('.mage-error');

            if (error) {
                error.remove();
            }
            if (isMissing) {
                event.preventDefault();
                error = document.createElement('label');
                error.className = 'mage-error';
                error.htmlFor = note.id;
                error.textContent = $t('Say why you reject this.');
                note.after(error);
                note.focus();
            }
        });
    };
});
