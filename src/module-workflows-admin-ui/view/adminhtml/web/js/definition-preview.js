/**
 * "Refresh preview" in the form: describes and checks what is in the form right now,
 * without saving it.
 *
 * Never put a script into the template instead: the panel is part of the JSON of the
 * form, where a closing script tag would end the JSON, and the whole form stays empty.
 *
 * CSP-safe: no inline script, no eval, all config from data-* attributes;
 * server strings are set via text()/createTextNode, never innerHTML.
 *
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
define([
    'jquery',
    'mage/translate'
], function ($, $t) {
    'use strict';

    /**
     * @param {HTMLElement} root the panel container carrying data-* config
     */
    function init(root) {
        var $root = $(root),
            refreshUrl = $root.data('refreshUrl'),
            formKey = $root.data('formKey'),
            labels = {
                error: $t('Error'),
                warning: $t('Warning'),
                step: $t('step'),
                failed: $t('The preview could not be generated for this definition.')
            };

        /**
         * Reads a form field by name. The fields belong to the uiComponent form,
         * so they are only queried at click time, never cached.
         *
         * @param {String} name
         * @return {String}
         */
        function fieldValue(name) {
            var $el = $('[name="' + name + '"]');

            return $el.length ? ($el.val() || '') : '';
        }

        /**
         * @param {Array} messages
         */
        function renderMessages(messages) {
            var $container = $root.find('.mageos-workflows-preview-messages').empty();

            (messages || []).forEach(function (msg) {
                var isError = msg.severity === 'error',
                    cls = isError ? 'message-error error' : 'message-warning warning',
                    label = isError ? labels.error : labels.warning,
                    anchor = msg.step_key ? ' — ' + labels.step + ' "' + msg.step_key + '"' : '',
                    $msg = $('<div></div>', {'class': 'message ' + cls}),
                    $span = $('<span></span>');

                $span.append($('<strong></strong>').text(label + anchor + ':'));
                $span.append(document.createTextNode(' ' + (msg.message || '')));
                $msg.append($span);
                $container.append($msg);
            });
        }

        /**
         * @param {String} text
         */
        function setPreviewText(text) {
            $root.find('.mageos-workflows-preview-text').text(text);
        }

        $root.on('click', '.mageos-workflows-preview-refresh', function () {
            $.ajax({
                url: refreshUrl,
                type: 'POST',
                dataType: 'json',
                error: $.noop,
                showLoader: true,
                data: {
                    'form_key': formKey,
                    definition: fieldValue('definition'),
                    'conditions_serialized': fieldValue('conditions_serialized'),
                    'trigger_type': fieldValue('trigger_type'),
                    'trigger_ref': fieldValue('trigger_ref'),
                    'entity_type': fieldValue('entity_type')
                }
            }).done(function (response) {
                setPreviewText(response.plain_language || '');
                renderMessages(response.messages);
            }).fail(function (xhr) {
                setPreviewText((xhr.responseJSON || {}).error || labels.failed);
                renderMessages([]);
            });
        });
    }

    return function (config, element) {
        init(element);
    };
});
