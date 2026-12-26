/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
define([
    'Magento_Ui/js/modal/alert',
    'MageOS_WorkflowsAdminUi/js/grid/post',
    'mage/translate'
], function (alert, post, $t) {
    'use strict';

    /** Makes a workflow from the chosen file and opens it. */
    return function (config, element) {
        element.addEventListener('change', function () {
            var file = element.files[0];

            // The same file can be chosen again after an error
            element.value = '';
            if (!file) {
                return;
            }
            if (file.size > config.maxBytes) {
                alert({
                    title: $t('That didn\'t work'),
                    content: $t('This file is too big for a workflow.')
                });

                return;
            }
            file.text().then(function (text) {
                post(config.url, {
                    workflow: text
                }).done(function (answer) {
                    window.location.href = answer.url;
                });
            });
        });
    };
});
