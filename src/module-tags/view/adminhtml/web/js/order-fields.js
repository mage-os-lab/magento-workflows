/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
define([
    'underscore', 'mage/translate', 'Magento_Ui/js/modal/confirm', 'MageOS_Tags/js/request'
], function (_, $t, confirm, request) {
    'use strict';

    /**
     * @param {String} tag
     * @param {Object} [attributes]
     * @param {...(String|Node)} children
     * @returns {HTMLElement}
     */
    function create(tag, attributes, ...children) {
        const element = document.createElement(tag);

        Object.entries(attributes || {}).forEach(([key, value]) => element.setAttribute(key, value));
        element.append(...children);
        return element;
    }

    /**
     * The custom fields of an order: a list, where every row can be changed or removed at once.
     *
     * @param {Object} config see MageOS\Tags\Block\Adminhtml\OrderFields
     * @param {HTMLElement} root
     */
    return function (config, root) {
        let fields = config.fields,
            editing = null; // code of a field, or '' for a new one

        const status = create('p', {role: 'status', 'class': 'mageos-fields__status'}),
            rows = create('tbody'),
            table = create('table', {'class': 'admin__table-secondary mageos-fields__table'}, rows),
            names = create('datalist', {id: 'mageos-field-names'},
                ...config.names.map((name) => create('option', {value: name}))),
            addButton = create('button', {type: 'button', 'class': 'action-secondary'}, $t('Add a field'));

        function say(text, isError) {
            status.textContent = text;
            status.classList.toggle('is-error', Boolean(isError));
        }

        function button(text, label, onClick) {
            const element = create('button', {type: 'button', 'class': 'action-link', 'aria-label': label}, text);

            element.addEventListener('click', onClick);
            return element;
        }

        function edit(code) {
            editing = code;
            say('');
            render();
            const input = rows.querySelector('input, textarea');

            if (input) {
                input.focus();
            }
        }

        function save(name, value) {
            say($t('Saving…'));
            return request(config.saveUrl, {'order_id': config.orderId, name: name, value: value})
                .then(function (saved) {
                    fields = fields.filter((field) => field.code !== saved.code).concat(saved)
                        .sort((a, b) => a.name.localeCompare(b.name));
                    editing = null;
                    render();
                    say($t('Saved: %1').replace('%1', saved.name));
                    addButton.focus();
                })
                .catch((error) => say(error.message, true));
        }

        function remove(field) {
            confirm({
                // Magento prints it as HTML
                title: _.escape($t('Remove "%1"?').replace('%1', field.name)),
                content: $t('The value is lost.'),
                actions: {
                    confirm: function () {
                        request(config.deleteUrl, {'order_id': config.orderId, code: field.code})
                            .then(function () {
                                fields = fields.filter((other) => other !== field);
                                render();
                                say($t('Removed: %1').replace('%1', field.name));
                                addButton.focus();
                            })
                            .catch((error) => say(error.message, true));
                    }
                }
            });
        }

        function formRow(field) {
            const name = field ? null : create('input', {
                    type: 'text', 'class': 'admin__control-text', list: names.id, maxlength: config.maxNameLength,
                    'aria-label': $t('Name'), placeholder: $t('Name, for example Invoice number')
                }),
                value = create('textarea', {
                    'class': 'admin__control-textarea', rows: 1, maxlength: config.maxValueLength,
                    'aria-label': $t('Value'), placeholder: $t('Value')
                }),
                submit = create('button', {type: 'button', 'class': 'action-secondary'}, $t('Save'));

            value.value = field ? field.value : '';
            submit.addEventListener('click', function () {
                const missing = [name, value].find((input) => input && !input.value.trim());

                if (missing) {
                    say(missing === name ? $t('Enter a name for the field.') : $t('Enter a value.'), true);
                    missing.focus();
                    return;
                }
                submit.disabled = true;
                save(field ? field.code : name.value, value.value).then(() => (submit.disabled = false));
            });
            const row = create('tr', {},
                create('th', {scope: 'row'}, name || field.name),
                create('td', {}, value),
                create('td', {'class': 'mageos-fields__actions'}, submit,
                    button($t('Cancel'), $t('Cancel'), () => edit(null))));

            row.addEventListener('keydown', function (event) {
                if (event.key === 'Escape') {
                    edit(null);
                    addButton.focus();
                } else if (event.key === 'Enter' && !event.shiftKey && !event.isComposing
                    && event.target.tagName !== 'BUTTON') {
                    event.preventDefault();
                    submit.click();
                }
            });
            return row;
        }

        function fieldRow(field) {
            const actions = create('td', {'class': 'mageos-fields__actions'});

            if (config.canChange) {
                actions.append(
                    button($t('Edit'), $t('Edit %1').replace('%1', field.name), () => edit(field.code)),
                    button($t('Remove'), $t('Remove %1').replace('%1', field.name), () => remove(field))
                );
            }
            return create('tr', {},
                create('th', {scope: 'row'}, field.name),
                create('td', {'class': 'mageos-fields__value'}, field.value),
                actions);
        }

        function render() {
            rows.replaceChildren(
                ...fields.map((field) => field.code === editing ? formRow(field) : fieldRow(field)),
                ...editing === '' ? [formRow(null)] : []
            );
            table.hidden = !rows.children.length;
            addButton.hidden = !config.canChange || editing === '';
        }

        addButton.addEventListener('click', () => edit(''));
        root.replaceChildren(table, names, addButton, status);
        render();
    };
});
