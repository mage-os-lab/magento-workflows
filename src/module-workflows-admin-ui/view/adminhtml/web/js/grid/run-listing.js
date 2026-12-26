/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

define([
    'Magento_Ui/js/grid/listing'
], function (Listing) {
    'use strict';

    return Listing.extend({
        defaults: {
            narrow: false,
            showTable: false,
            tracks: {
                narrow: true,
                showTable: true
            }
        },

        /** Leave the embedded history and saved grid preferences alone. */
        initialize: function () {
            this._super();
            if (document.querySelector('.wf-runs-grid')) {
                this.breakpoint = window.matchMedia('(max-width: 760px)');
                this.onResize = this.updateLayout.bind(this);
                this.breakpoint.addEventListener('change', this.onResize);
                this.updateLayout();
            }

            return this;
        },

        updateLayout: function () {
            this.narrow = this.breakpoint.matches;
        },

        useCards: function () {
            this.showTable = false;
        },

        useTable: function () {
            this.showTable = true;
        },

        /** @inheritdoc */
        getTemplate: function () {
            return this.narrow ? 'MageOS_WorkflowsAdminUi/grid/run-list' : this._super();
        },

        /** @inheritdoc */
        destroy: function () {
            if (this.breakpoint) {
                this.breakpoint.removeEventListener('change', this.onResize);
            }

            return this._super();
        }
    });
});
