/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
define([
    'jquery',
    'MageOS_WorkflowsAdminUi/js/ask',
    'MageOS_WorkflowsAdminUi/js/grid/post',
    'MageOS_WorkflowsAdminUi/js/toast'
], function ($, ask, post, toast) {
    'use strict';

    var KEY = 'mageos-workflows-toast',
        message = window.sessionStorage.getItem(KEY);

    if (message) {
        window.sessionStorage.removeItem(KEY);
        toast(message);
    }

    /**
     * A button that asks if there is a question, posts to an endpoint that answers with JSON,
     * and shows the page as it is then, with the message of the answer.
     */
    return function (config, element) {
        function send(values) {
            post(config.url, $.extend({}, config.data, values)).done(function (answer) {
                if (answer.message) {
                    window.sessionStorage.setItem(KEY, answer.message);
                }
                window.location.reload();
            });
        }

        element.addEventListener('click', function (event) {
            event.preventDefault();

            if (config.question) {
                ask(config.question, send);
            } else {
                send({});
            }
        });
    };
});
