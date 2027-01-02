/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
define([
    'underscore',
    'jquery',
    'Magento_Ui/js/grid/columns/column',
    'Magento_Ui/js/modal/prompt',
    'MageOS_WorkflowsAdminUi/js/grid/post',
    'mage/translate'
], function (_, $, Column, prompt, post, $t) {
    'use strict';

    return Column.extend({
        defaults: {
            bodyTmpl: 'MageOS_WorkflowsAdminUi/grid/cells/tags',
            canEdit: false,
            saveUrl: '',
            usedTags: ''
        },

        /**
         * @param {Object} row
         * @returns {String[]}
         */
        getTags: function (row) {
            return row[this.index] ? row[this.index].split(', ') : [];
        },

        /**
         * @param {String} action
         * @param {String} workflowId
         */
        edit: function (action, workflowId) {
            var row = _.findWhere(this.source().data.items, {'workflow_id': workflowId}),
                hint = this.usedTags ? $t('Tags in use: %1').split('%1').join(this.usedTags) : '';

            prompt({
                title: $t('Tags'),
                content: $('<div></div>').text(hint).html(),
                label: $t('Separate several tags with commas.'),
                value: row[this.index],
                actions: {
                    confirm: function (value) {
                        post(this.saveUrl, {
                            'workflow_id': workflowId,
                            tags: value
                        }).done(function (answer) {
                            this.usedTags = answer.used.join(', ');
                            this.source('reload', {refresh: true});
                        }.bind(this));
                    }.bind(this)
                }
            });
        }
    });
});
