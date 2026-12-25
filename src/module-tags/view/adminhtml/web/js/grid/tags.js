/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
define(['Magento_Ui/js/grid/columns/column'], function (Column) {
    'use strict';

    return Column.extend({
        defaults: {
            bodyTmpl: 'MageOS_Tags/grid/tags'
        },

        /**
         * @param {Object} row
         * @returns {String[]}
         */
        getTags: function (row) {
            const tags = row[this.index];

            return tags ? tags.split(', ') : [];
        }
    });
});
