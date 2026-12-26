/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
define([
    'underscore',
    'mageUtils',
    'Magento_Ui/js/grid/columns/actions',
    'MageOS_WorkflowsAdminUi/js/ask',
    'MageOS_WorkflowsAdminUi/js/grid/post',
    'MageOS_WorkflowsAdminUi/js/toast'
], function (_, utils, Actions, ask, post, toast) {
    'use strict';

    return Actions.extend({
        /** @inheritdoc */
        _confirm: function (action, callback) {
            ask(action.confirm, function (answers) {
                if (_.isEmpty(answers)) {
                    callback();
                } else {
                    utils.submit({
                        url: action.href,
                        data: answers
                    });
                }
            });
        },

        /**
         * Tries all failed runs of a workflow again.
         *
         * @param {String} index
         * @param {String} workflowId
         * @param {Object} action
         */
        retryRuns: function (index, workflowId, action) {
            post(action.href, {
                'workflow_id': workflowId,
                failed: 1
            }).done(function (answer) {
                toast(answer.message);
                this.source('reload', {
                    refresh: true
                });
            }.bind(this));
        }
    });
});
