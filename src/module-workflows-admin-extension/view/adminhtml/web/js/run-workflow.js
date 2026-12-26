/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
define([
    'jquery',
    'underscore',
    'MageOS_WorkflowsAdminUi/js/ask',
    'mage/dataPost',
    'mage/translate'
], function ($, _, ask, dataPost, $t) {
    'use strict';

    /**
     * Posts the chosen workflow. Handlers sit on the document: the customer and product
     * forms add the box later, and as they are forms, the box can't be one.
     */
    $(document)
        .on('change', '.mageos-record-run select', function () {
            $(this).siblings('button').prop('disabled', !this.value);
        })
        .on('click', '.mageos-record-run button', function () {
            var box = $(this).closest('.mageos-record-run'),
                workflow = box.find('select option:selected');

            ask({
                title: _.escape($t('Run "%1" now?').split('%1').join(workflow.text().trim())),
                message: $t('It does everything it always does, like sending emails or changing something in your shop.') +
                    ' ' + $t('If its conditions don\'t match, nothing happens.'),
                yes: $t('Run the workflow')
            }, function () {
                dataPost().postData({
                    action: box.data('url'),
                    data: {
                        'workflow_id': workflow.val(),
                        'entity_id': box.data('entityId')
                    }
                });
            });
        });
});
