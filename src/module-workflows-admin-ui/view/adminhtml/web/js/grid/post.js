/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
define([
    'jquery',
    'Magento_Ui/js/modal/alert',
    'mage/translate'
], function ($, alert, $t) {
    'use strict';

    /**
     * POST to an endpoint that answers {"error": "..."} on failure, and show that error.
     *
     * @param {String} url
     * @param {Object} data
     * @returns {jQuery.Deferred}
     */
    return function (url, data) {
        $('body').trigger('processStart');

        return $.ajax({
            url: url,
            method: 'POST',
            dataType: 'json',
            // Otherwise the admin adds a second, general error message
            error: $.noop,
            data: $.extend({'form_key': window.FORM_KEY}, data)
        }).always(function () {
            $('body').trigger('processStop');
        }).fail(function (response) {
            var answer = response.responseJSON || {},
                advice = response.status === 413
                    ? $t('This is more than the server takes at once.')
                    : $t('Please reload the page and try again.');

            alert({
                title: $t('That didn\'t work'),
                content: $('<div></div>').text(answer.error || advice).html()
            });
        });
    };
});
