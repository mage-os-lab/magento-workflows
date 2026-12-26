/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
define([
    'Magento_Ui/js/grid/columns/date'
], function (DateColumn) {
    'use strict';

    /** A date with a note below it, like who did it */
    return DateColumn.extend({
        defaults: {
            bodyTmpl: 'MageOS_WorkflowsAdminUi/grid/cells/date',
            noteField: ''
        }
    });
});
