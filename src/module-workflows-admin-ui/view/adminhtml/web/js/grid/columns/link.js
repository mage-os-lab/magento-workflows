/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
define([
    'Magento_Ui/js/grid/columns/column'
], function (Column) {
    'use strict';

    return Column.extend({
        defaults: {
            bodyTmpl: 'MageOS_WorkflowsAdminUi/grid/cells/link',
            urlField: '',
            noteField: '',
            noteUrlField: '',
            noteClass: 'mageos-draft',
            isAlarm: false
        },

        /**
         * @param {Object} row
         * @returns {String}
         */
        getUrl: function (row) {
            return row[this.urlField || this.index + '_url'] || '';
        },

        /**
         * @param {Object} row
         * @returns {String}
         */
        getNote: function (row) {
            return this.noteField ? row[this.noteField] : '';
        },

        /**
         * @param {Object} row
         * @returns {String}
         */
        getNoteUrl: function (row) {
            return this.noteUrlField ? row[this.noteUrlField] || '' : '';
        },

        /**
         * Let the browser handle the link, so that opening it in a new tab works.
         *
         * @returns {Boolean}
         */
        followLink: function () {
            return true;
        }
    });
});
