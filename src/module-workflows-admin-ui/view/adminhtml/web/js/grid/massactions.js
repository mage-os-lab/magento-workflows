/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
define([
    'underscore',
    'Magento_Ui/js/grid/tree-massactions',
    'MageOS_WorkflowsAdminUi/js/ask'
], function (_, Massactions, ask) {
    'use strict';

    return Massactions.extend({
        /** @inheritdoc */
        _confirm: function (action, callback) {
            var total = this.getSelections().total;

            /** "titleOne" is the title for one selected row */
            function pick(name) {
                return total === 1 && action.confirm[name + 'One'] || action.confirm[name];
            }

            ask(_.extend({}, action.confirm, {
                title: pick('title').replace('%1', total),
                message: pick('message'),
                no: pick('no'),
                yes: pick('yes'),
                fields: _.values(action.confirm.fields || {})
            }), function (values) {
                this.answers = values;
                callback();
            }.bind(this));
        },

        /** @inheritdoc */
        defaultCallback: function (action, data) {
            this._super(action, _.extend({}, data, {
                params: _.extend({}, data.params, this.answers)
            }));
        }
    });
});
