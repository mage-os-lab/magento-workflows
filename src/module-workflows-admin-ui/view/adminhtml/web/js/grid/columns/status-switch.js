/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
define([
    'underscore',
    'Magento_Ui/js/grid/columns/column',
    'MageOS_WorkflowsAdminUi/js/ask',
    'MageOS_WorkflowsAdminUi/js/grid/post',
    'MageOS_WorkflowsAdminUi/js/toast',
    'mage/translate'
], function (_, Column, ask, post, toast, $t) {
    'use strict';

    return Column.extend({
        defaults: {
            bodyTmpl: 'MageOS_WorkflowsAdminUi/grid/cells/switch',
            canToggle: false,
            toggleUrl: '',
            cancelRunsUrl: '',
            applyUrl: '',
            isAllPaused: false,
            busy: null
        },

        /**
         * @returns {Object} Chainable
         */
        initObservable: function () {
            return this._super().observe(['busy']);
        },

        /**
         * A click here belongs to the switch, not to the row.
         *
         * @returns {Boolean}
         */
        hasFieldAction: function () {
            return false;
        },

        /**
         * @param {Object} row
         * @returns {Boolean}
         */
        isBusy: function (row) {
            return this.busy() === row['workflow_id'];
        },

        /**
         * On, but nothing starts because somebody paused all workflows
         *
         * @param {Object} row
         * @returns {Boolean}
         */
        isPaused: function (row) {
            return this.isAllPaused && row['is_on'];
        },

        /**
         * @param {String} action
         * @param {String} workflowId
         */
        apply: function (action, workflowId) {
            post(this.applyUrl, {
                'workflow_id': workflowId
            }).done(function (answer) {
                this.updateRow(workflowId, {
                    'draft_note': ''
                });
                toast($t('The changes of "%1" are applied.').split('%1').join(answer.workflow.name));
                this.source('reload', {
                    refresh: true
                });
            }.bind(this));
        },

        /**
         * @param {Object} row
         * @param {Object} data
         * @param {Event} event
         */
        toggle: function (row, data, event) {
            this.save(row['workflow_id'], event.target.checked);
        },

        /**
         * @param {String} action
         * @param {String} workflowId
         */
        turnOff: function (action, workflowId) {
            this.save(workflowId, false);
        },

        /**
         * @param {String} workflowId
         * @param {Boolean} enable
         */
        save: function (workflowId, enable) {
            this.busy(workflowId);
            post(this.toggleUrl, {
                'workflow_id': workflowId,
                enabled: enable ? 1 : 0
            }).done(function (answer) {
                var open = answer.openRuns ? answer.openRuns.going + answer.openRuns.retrying : 0,
                    changes = {
                        status: String(answer.workflow.status),
                        'is_on': enable,
                        'status_note': ''
                    };

                if (enable) {
                    changes['draft_note'] = '';
                }
                this.updateRow(workflowId, changes);
                if (!enable && open) {
                    this.offerCancel(workflowId, open);

                    return;
                }
                toast((enable ? $t('"%1" is on.') : $t('"%1" is off.')).split('%1').join(answer.workflow.name), {
                    label: $t('Undo'),
                    run: this.save.bind(this, workflowId, !enable)
                });
            }.bind(this)).fail(this.updateRow.bind(this, workflowId, {})).always(this.busy.bind(this, null));
        },

        /**
         * Only this row changes. A new sorting would put another workflow under the mouse.
         *
         * @param {String} workflowId
         * @param {Object} changes
         */
        updateRow: function (workflowId, changes) {
            var source = this.source(),
                items = source.data.items.map(function (row) {
                    return row['workflow_id'] === workflowId ? _.extend({}, row, changes) : row;
                });

            source.storage().updateData(items);
            source.set('data', _.extend({}, source.data, {
                items: items
            }));
        },

        /**
         * @param {String} workflowId
         * @param {Number} openRuns
         */
        offerCancel: function (workflowId, openRuns) {
            ask({
                title: $t('The workflow is off'),
                message: openRuns === 1
                    ? $t('One run is still waiting or running and will finish. Cancel it?')
                    : $t('%1 runs are still waiting or running and will finish. Cancel them?').replace('%1', openRuns),
                no: $t('Let them finish'),
                yes: openRuns === 1 ? $t('Cancel the run') : $t('Cancel the runs')
            }, function () {
                post(this.cancelRunsUrl, {
                    'workflow_id': workflowId
                }).done(function (answer) {
                    toast(answer.cancelled === 1
                        ? $t('1 run canceled.')
                        : $t('%1 runs canceled.').replace('%1', answer.cancelled));
                });
            }.bind(this));
        }
    });
});
