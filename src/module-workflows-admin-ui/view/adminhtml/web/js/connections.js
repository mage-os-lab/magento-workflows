/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

/** The page "Workflow Connections": connect, test, replace and remove. */
define([
    'jquery',
    'Magento_Ui/js/modal/confirm',
    'mage/translate',
    'Magento_Ui/js/modal/modal'
], function ($, confirm, $t) {
    'use strict';

    var MESSAGE = 'mageos-workflow-connection';

    /**
     * @param {String} url
     * @param {Object} data
     * @returns {jQuery.Deferred} fails with the text to show and the status
     */
    function post(url, data) {
        $('body').trigger('processStart');

        return $.ajax({
            url: url,
            method: 'POST',
            dataType: 'json',
            // The admin would add a second, general error message (mage/backend/bootstrap)
            error: $.noop,
            data: $.extend({'form_key': window.FORM_KEY}, data)
        }).always(function () {
            $('body').trigger('processStop');
        }).then(null, function (response) {
            var answer = response.responseJSON || {};

            return $.Deferred().reject(
                answer.error || $t('That didn\'t work. Please reload the page and try again.'),
                response.status
            );
        });
    }

    return function (settings, root) {
        var $root = $(root),
            $message = $root.find('[data-role="message"]');

        /**
         * @param {String} type success or error
         * @param {String} text
         */
        function show(type, text) {
            $message.empty().append(
                $('<div></div>').addClass('message message-' + type + ' ' + type).append($('<div></div>').text(text))
            );
            $message[0].scrollIntoView({block: 'nearest'});
        }

        /**
         * @param {Object} answer
         */
        function reload(answer) {
            window.sessionStorage.setItem(MESSAGE, answer.message);
            window.location.reload();
        }

        /**
         * @param {String} type
         * @param {String} [replacedName]
         */
        function openForm(type, replacedName) {
            var $form = $root.add('.modals-wrapper').find('[data-form]').filter(function () {
                    return $(this).data('form') === type;
                }),
                $error = $form.find('[data-role="error"]');

            function save() {
                $error.prop('hidden', true);
                post(settings.saveUrl, {
                    type: type,
                    name: replacedName || $form.find('[name="name"]').val(),
                    value: $form.find('[name="value"]').val(),
                    replace: replacedName ? 1 : 0
                }).done(reload).fail(function (text) {
                    $error.text(text).prop('hidden', false);
                });
            }

            $form.find('[name="value"], [data-role="file"]').val('');
            $form.find('[data-role="name"]').toggle(!replacedName);
            $error.prop('hidden', true);
            $form.off('submit').on('submit', function (event) {
                event.preventDefault();
                save();
            });
            $form.prop('hidden', false).modal({
                type: 'popup',
                modalClass: 'wf-connections__modal',
                title: replacedName ? $form.data('titleReplace') + ': ' + replacedName : $form.data('title'),
                buttons: [{
                    text: $t('Cancel'),
                    click: function () {
                        this.closeModal();
                    }
                }, {
                    text: replacedName ? $t('Replace') : $form.data('save'),
                    'class': 'action-primary',
                    click: save
                }]
            }).modal('openModal');
        }

        /**
         * @param {String} name
         * @param {String} [warning] which workflows need it
         */
        function remove(name, warning) {
            confirm({
                title: warning ? $t('Remove it although workflows use it?') : $t('Remove "%1"?').split('%1').join(name),
                content: $('<div></div>').text(warning || $t('The stored access is deleted for good.')).html(),
                buttons: [{
                    text: $t('Cancel'),
                    'class': 'action-secondary action-dismiss',
                    click: function (event) {
                        this.closeModal(event);
                    }
                }, {
                    text: $t('Remove'),
                    'class': 'action-primary action-accept',
                    click: function (event) {
                        this.closeModal(event, true);
                    }
                }],
                actions: {
                    confirm: function () {
                        post(settings.deleteUrl, {
                            name: name,
                            confirmed: warning ? 1 : 0
                        }).done(reload).fail(function (text, status) {
                            // Someone started to use it since this page was loaded
                            if (status === 409) {
                                remove(name, text);
                            } else {
                                show('error', text);
                            }
                        });
                    }
                }
            });
        }

        $root.on('click', '[data-connect]', function () {
            openForm($(this).data('connect'));
        });
        $root.on('click', '[data-action]', function () {
            var row = $(this).closest('tr').data(),
                name = String(row.name);

            switch ($(this).data('action')) {
                case 'test':
                    post(settings.testUrl, {name: name}).done(function (answer) {
                        show('success', answer.message);
                    }).fail(function (text) {
                        show('error', text);
                    });
                    break;
                case 'replace':
                    openForm(row.type, name);
                    break;
                case 'remove':
                    remove(name, row.warning);
                    break;
            }
        });
        $root.find('[data-role="file"]').on('change', function () {
            var $value = $(this).closest('form').find('[name="value"]'),
                file = this.files[0];

            if (file) {
                file.text().then(function (text) {
                    $value.val(text);
                });
            }
        });

        if (window.sessionStorage.getItem(MESSAGE)) {
            show('success', window.sessionStorage.getItem(MESSAGE));
            window.sessionStorage.removeItem(MESSAGE);
        }
    };
});
