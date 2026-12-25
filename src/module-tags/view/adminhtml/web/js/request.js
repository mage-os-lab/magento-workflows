/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
define(['mage/translate'], function ($t) {
    'use strict';

    /**
     * Sends data to an admin page that answers in JSON.
     *
     * @param {String} url
     * @param {Object} [data] sent as POST, without it the request is a GET
     * @returns {Promise<Object>} fails with a message for the user
     */
    return function (url, data) {
        const options = {credentials: 'same-origin', headers: {'X-Requested-With': 'XMLHttpRequest'}};

        if (data) {
            const body = new URLSearchParams({'form_key': window.FORM_KEY, isAjax: 'true'});

            Object.entries(data).forEach(function ([name, value]) {
                [].concat(value).forEach((one) => body.append(Array.isArray(value) ? name + '[]' : name, one));
            });
            Object.assign(options, {method: 'POST', body: body});
        }
        return fetch(url, options)
            .then(function (response) {
                return response.json().catch(() => ({}));
            }, function () {
                throw new Error($t('No connection to the shop. Try again.'));
            })
            .then(function (answer) {
                if (answer.error === true || answer.ajaxExpired) {
                    // What Magento answers for a missing permission or an expired session
                    throw new Error(answer.message || $t('You\'re no longer signed in. Reload the page.'));
                }
                if (answer.error || !Object.keys(answer).length) {
                    throw new Error(answer.error || $t('That didn\'t work. Reload the page and try again.'));
                }
                return answer;
            });
    };
});
