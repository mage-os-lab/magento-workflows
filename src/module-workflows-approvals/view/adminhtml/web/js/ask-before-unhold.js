/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
define([
    'MageOS_WorkflowsAdminUi/js/ask'
], function (ask) {
    'use strict';

    /** "Unhold" on the page of an order asks first while the order waits for a decision. */
    return function (config) {
        var button = document.getElementById('order-view-unhold-button'),
            isSure = false;

        if (!button) {
            return;
        }
        // Magento listens further up and never hears about a click that is stopped here
        button.addEventListener('click', function (event) {
            if (isSure) {
                return;
            }
            event.preventDefault();
            event.stopImmediatePropagation();
            ask(config.question, function () {
                isSure = true;
                button.click();
            });
        }, true);
    };
});
