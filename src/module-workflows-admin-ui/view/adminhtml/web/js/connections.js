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

    /** Filter the already loaded, visible-to-this-role metadata. */
    function filters(root) {
        var search = root.querySelector('[data-role="search"]'),
            usage = root.querySelector('[data-role="usage"]'),
            matches = root.querySelector('[data-role="matches"]'),
            table = root.querySelector('.wf-connections__list'),
            empty = root.querySelector('.wf-connections__empty'),
            rows;

        function update() {
            var query = search.value.toLocaleLowerCase().trim(),
                count = 0;

            rows.forEach(function (item) {
                item.row.hidden = (usage.value && item.row.dataset.usage !== usage.value) ||
                    item.text.indexOf(query) === -1;
                if (!item.row.hidden) {
                    count++;
                }
            });
            table.hidden = count === 0;
            empty.hidden = count !== 0;
            matches.hidden = !query && !usage.value;
            matches.textContent = $t('Showing %1 of %2').replace('%1', count).replace('%2', rows.length);
        }

        if (!search) {
            return;
        }

        rows = Array.from(table.tBodies[0].rows, function (row) {
            return {
                row: row,
                text: [row.cells[0].textContent, row.cells[1].textContent].join(' ')
                    .replace(/\s+/g, ' ').toLocaleLowerCase()
            };
        });
        search.addEventListener('input', update);
        usage.addEventListener('change', update);
        root.querySelector('[data-role="clear"]').addEventListener('click', function () {
            usage.value = search.value = '';
            update();
            search.focus();
        });
        root.querySelector('.wf-connections__filters').hidden = false;
        update();
    }

    /** Only the public setup text next to this button can be copied. */
    function copy(event) {
        var box = event.currentTarget.parentElement,
            source = box.querySelector('code'),
            feedback = box.nextElementSibling;

        function select() {
            var range = document.createRange(),
                selection = window.getSelection();

            source.focus();
            range.selectNodeContents(source);
            selection.removeAllRanges();
            selection.addRange(range);
            feedback.textContent = $t('Text selected. Use your device’s Copy command.');
        }

        if (!navigator.clipboard || !navigator.clipboard.writeText) {
            select();
            return;
        }
        navigator.clipboard.writeText(source.textContent).then(function () {
            feedback.textContent = $t('Copied');
        }, select);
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
            try {
                window.sessionStorage.setItem(MESSAGE, answer.message);
            } catch (ignore) {
                // Reload the saved list even if we cannot persist the notification.
            }
            window.location.reload();
        }

        /** Give each task a fresh modal so the submit button always uses the current connection. */
        function openForm(type, replacedName) {
            var template = Array.from(root.querySelectorAll('template[data-connection-form]')).find(function (node) {
                    return node.dataset.connectionForm === type;
                }),
                form = template.content.querySelector('form').cloneNode(true),
                $form = $(form),
                $error = $form.find('[data-role="error"]'),
                setup = form.querySelector('details'),
                file = form.querySelector('[data-role="file"]'),
                value = form.elements.namedItem('value'),
                name = form.elements.namedItem('name'),
                saving = false;

            function busy(state) {
                saving = state;
                $form.attr('aria-busy', String(state)).closest('.wf-connections__modal')
                    .find('.modal-footer .action-primary').prop('disabled', state);
            }

            function fail(text) {
                busy(false);
                $error.text(text).prop('hidden', false);
                $error[0].scrollIntoView({block: 'nearest'});
            }

            function send(text) {
                if (form.isConnected && $form.closest('._show').length) {
                    post(settings.saveUrl, {
                        type: type,
                        name: replacedName || name.value,
                        value: text,
                        replace: replacedName ? 1 : 0
                    }).done(reload).fail(fail);
                }
            }

            function save() {
                var selected = file && file.files[0];

                if (saving || !form.reportValidity()) {
                    return;
                }
                $error.prop('hidden', true);
                busy(true);
                if (selected) {
                    if (selected.size > settings.maxFileBytes) {
                        fail($t('Choose a smaller key file. The limit is %1 bytes.').replace('%1', settings.maxFileBytes));
                        return;
                    }
                    selected.text().then(send, function () {
                        fail($t('Could not read the file. Choose it again or paste its contents.'));
                    });
                } else if (value.value.trim()) {
                    send(value.value);
                } else {
                    fail($t('Enter the value before saving.'));
                    value.focus();
                }
            }

            name.disabled = !!replacedName;
            if (setup) {
                setup.open = !replacedName && window.matchMedia('(min-width: 761px) and (min-height: 780px)').matches;
            }
            $form.find('[data-role="name"]').prop('hidden', name.disabled);
            $form.find('[data-role="copy"]').on('click', copy);
            if (file) {
                file.addEventListener('change', function () {
                    if (file.files.length) {
                        value.value = '';
                    }
                });
                value.addEventListener('input', function () {
                    file.value = '';
                });
            }
            $form.on('submit', function (event) {
                event.preventDefault();
                save();
            }).modal({
                type: 'popup',
                modalClass: 'wf-connections__modal',
                title: replacedName ? form.dataset.titleReplace.replace('%1', replacedName) : form.dataset.title,
                focus: setup && setup.open ? 'summary' : (file ? '[data-role="file"]' : '[name="value"]'),
                closed: function () {
                    form.reset();
                    $form.closest('.wf-connections__modal').remove();
                },
                buttons: [{
                    text: $t('Cancel'),
                    'class': 'action-secondary',
                    click: function () {
                        this.closeModal();
                    }
                }, {
                    text: replacedName ? $t('Replace') : form.dataset.save,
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
                modalClass: 'confirm wf-connections__modal wf-connections__remove',
                focus: '.action-dismiss',
                title: warning ? $t('Remove a connection in use?') : $t('Remove "%1"?').split('%1').join(name),
                content: $('<div></div>').text(warning || $t('This permanently deletes the saved access.')).html(),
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
            openForm(this.dataset.connect);
        });
        $root.on('click', '[data-action]', function () {
            var row = this.closest('tr').dataset,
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

        filters(root);
        $root.addClass('is-ready');
        try {
            if (window.sessionStorage.getItem(MESSAGE)) {
                show('success', window.sessionStorage.getItem(MESSAGE));
                window.sessionStorage.removeItem(MESSAGE);
            }
        } catch (ignore) {
            // The page still works in browsers that block session storage.
        }
    };
});
