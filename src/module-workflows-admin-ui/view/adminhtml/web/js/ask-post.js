/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
define([
    'MageOS_WorkflowsAdminUi/js/ask',
    'mage/dataPost'
], function (ask, dataPost) {
    'use strict';

    /** A button that asks, and then sends a POST. */
    return function (config, element) {
        element.addEventListener('click', function (event) {
            event.preventDefault();
            ask(config.question, function () {
                dataPost().postData({
                    action: config.url,
                    data: config.data || {}
                });
            });
        });
    };
});
