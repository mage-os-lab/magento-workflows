/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
define([
    'uiElement',
    'underscore',
    'mage/translate'
], function (Element, _, $t) {
    'use strict';

    /**
     * Buttons for the filters people need most, and a line that says how many skipped runs are missing.
     */
    return Element.extend({
        defaults: {
            template: 'MageOS_WorkflowsAdminUi/grid/quick-filters',
            choices: [],
            applied: {},
            skippedHidden: 0,
            tracks: {
                applied: true,
                skippedHidden: true
            },
            imports: {
                applied: 'ns = ${ $.ns }, componentType = filters:applied',
                skippedHidden: '${ $.provider }:data.skippedHidden'
            },
            modules: {
                filters: 'ns = ${ $.ns }, componentType = filters'
            }
        },

        /**
         * @param {Object} choice - filter, value
         * @returns {Boolean}
         */
        isOn: function (choice) {
            var value = this.applied && this.applied[choice.filter];

            return value !== undefined && _.isEqual([].concat(value).sort(), [].concat(choice.value).sort());
        },

        /**
         * @param {Object} choice
         */
        toggle: function (choice) {
            this.apply(choice.filter, this.isOn(choice) ? undefined : choice.value);
        },

        showSkipped: function () {
            this.apply('skipped', 'shown');
        },

        /**
         * @returns {String}
         */
        getSkippedText: function () {
            return this.skippedHidden === 1
                ? $t('1 skipped run is hidden.')
                : $t('%1 skipped runs are hidden.').replace('%1', this.skippedHidden);
        },

        /**
         * @param {String} filter
         * @param {String|String[]|undefined} value
         */
        apply: function (filter, value) {
            var applied = _.omit(this.filters().get('applied'), filter);

            if (value !== undefined) {
                applied[filter] = value;
            }
            this.filters().set('applied', applied);
        }
    });
});
