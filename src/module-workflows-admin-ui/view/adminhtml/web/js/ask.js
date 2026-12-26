/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
define([
    'jquery',
    'Magento_Ui/js/modal/confirm',
    'mage/translate'
], function ($, confirm, $t) {
    'use strict';

    /**
     * @param {Object} field - name, label, hint, type (of the input, else a large text), required (what to say
     *     when it is empty), value, min
     * @param {Number} index
     * @returns {jQuery}
     */
    function createField(field, index) {
        var id = 'mageos-ask-' + index,
            input = field.type ? $('<input class="admin__control-text"/>').attr('type', field.type)
                : $('<textarea class="admin__control-textarea" rows="2" maxlength="1000"></textarea>');

        input.attr({
            id: id,
            name: field.name,
            min: field.min,
            'aria-describedby': id + '-hint'
        }).val(field.value || '');

        return $('<div class="mageos-ask-field"></div>').append(
            $('<label></label>').attr('for', id).text(field.label).append(
                field.required ? '' : $('<span></span>').text(' ' + $t('(optional)'))
            ),
            input,
            $('<div class="mageos-ask-hint"></div>').attr('id', id + '-hint').text(field.hint || '')
        );
    }

    /**
     * @param {Object} question
     * @param {jQuery} content
     * @returns {Object|null} values by name, null when one is missing
     */
    function read(question, content) {
        var values = {},
            missing = null;

        content.find('.mage-error').remove();
        (question.fields || []).forEach(function (field) {
            var input = content.find('[name="' + field.name + '"]');

            values[field.name] = input.val().trim();

            if (field.required && !values[field.name]) {
                input.after($('<label class="mage-error"></label>').attr('for', input.attr('id')).text(field.required));
                missing = missing || input;
            }
        });

        if (missing) {
            missing.trigger('focus');
        }

        return missing ? null : values;
    }

    /**
     * A question whose buttons say what they do.
     *
     * @param {Object} question - title and message (both HTML), yes, no, danger, fields to fill in
     * @param {Function} onYes - gets what was filled in
     */
    return function (question, onYes) {
        var values = {},
            content = $('<div></div>').append(
                $('<div></div>').html(question.message || ''),
                (question.fields || []).map(createField)
            );

        // The menu that asked would stay open behind the question
        document.body.click();
        confirm({
            title: question.title || '',
            content: content,
            modalClass: 'confirm' + (question.danger ? ' mageos-ask-danger' : ''),
            buttons: [{
                text: question.no || $t('Cancel'),
                class: 'action-secondary action-dismiss',

                /** @inheritdoc */
                click: function (event) {
                    this.closeModal(event);
                }
            }, {
                text: question.yes || $t('OK'),
                class: 'action-primary action-accept',

                /** @inheritdoc */
                click: function (event) {
                    values = read(question, content);

                    if (values) {
                        this.closeModal(event, true);
                    }
                }
            }],
            actions: {
                /** @inheritdoc */
                confirm: function () {
                    onYes(values);
                }
            }
        });
    };
});
