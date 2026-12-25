/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
define(['mage/translate', 'MageOS_Tags/js/request'], function ($t, request) {
    'use strict';

    const SEARCH_DELAY = 200;
    let editors = 0;

    /**
     * @param {String} tag
     * @param {String} [name]
     * @param {Object} [attributes]
     * @param {String} [text]
     * @returns {HTMLElement}
     */
    function create(tag, name, attributes, text) {
        const element = document.createElement(tag);

        if (name) {
            element.className = 'mageos-tags__' + name;
        }
        Object.entries(attributes || {}).forEach(([key, value]) => element.setAttribute(key, value));
        if (text !== undefined) {
            element.textContent = text;
        }
        return element;
    }

    const same = (a, b) => a.toLowerCase() === b.toLowerCase();

    /**
     * Tags as chips with a field to add more.
     *
     * config:
     *  tags        what is there already
     *  canChange   false only shows the tags
     *  suggestUrl  answers {"tags": [...]} for ?q=
     *  saveUrl     stores every change at once, together with "params"
     *  formField   instead of saveUrl: name of a hidden field with all tags, for the form "formPart"
     *  onlyKnown   only tags that exist can be chosen
     *  label       replaces "Tags"
     *
     * @param {Object} config
     * @param {HTMLElement} root
     * @returns {{getTags: function(): String[], focus: function()}}
     */
    return function (config, root) {
        const id = 'mageos-tags-' + ++editors;
        let tags = (config.tags || []).slice(),
            options = [],
            active = -1,
            timer = null,
            asked = 0,
            saving = Promise.resolve(),
            open = 0;

        const label = create('span', 'label', {id: id + '-label'}, config.label || $t('Tags')),
            list = create('ul', 'list', {'aria-labelledby': id + '-label'}),
            box = create('div', 'add'),
            input = create('input', 'input admin__control-text', {
                type: 'text', role: 'combobox', autocomplete: 'off', placeholder: $t('Add a tag'),
                'aria-label': $t('Add a tag'), 'aria-autocomplete': 'list', 'aria-expanded': 'false',
                'aria-controls': id + '-options', 'aria-describedby': id + '-status'
            }),
            menu = create('ul', 'options', {id: id + '-options', role: 'listbox', 'aria-label': $t('Tags'), hidden: ''}),
            status = create('span', 'status', {id: id + '-status', role: 'status'}),
            field = config.formField
                ? create('input', '', {type: 'hidden', name: config.formField, 'data-form-part': config.formPart || ''})
                : null;

        function say(text, isError) {
            status.textContent = text;
            status.classList.toggle('is-error', Boolean(isError));
        }

        function render(focusIndex) {
            list.replaceChildren(...tags.map(function (tag, index) {
                const chip = create('li', 'tag');

                chip.append(create('span', '', {}, tag));
                if (config.canChange) {
                    const button = create('button', 'remove', {
                        type: 'button', title: $t('Remove'), 'aria-label': $t('Remove %1').replace('%1', tag)
                    }, '×');

                    button.addEventListener('click', () => remove(index));
                    button.addEventListener('keydown', (event) => moveBetweenTags(event, index));
                    chip.append(button);
                }
                return chip;
            }));
            list.hidden = !tags.length;
            if (field) {
                field.value = tags.join(',');
            }
            if (focusIndex !== undefined) {
                const buttons = list.querySelectorAll('button');

                (buttons[Math.min(focusIndex, buttons.length - 1)] || input).focus();
            }
        }

        function moveBetweenTags(event, index) {
            const step = {ArrowLeft: -1, ArrowRight: 1}[event.key];

            if (step) {
                event.preventDefault();
                (list.querySelectorAll('button')[index + step] || (step > 0 ? input : event.target)).focus();
            } else if (event.key === 'Backspace' || event.key === 'Delete') {
                event.preventDefault();
                remove(index);
            }
        }

        /** One after the other, so that the last answer is the current state */
        function save(change, message) {
            if (!config.saveUrl) {
                say(message);
                return;
            }
            open++;
            say($t('Saving…'));
            saving = saving
                .then(() => request(config.saveUrl, Object.assign({}, config.params, change)))
                .then(function (answer) {
                    open--;
                    if (!open) {
                        const focused = Array.from(list.querySelectorAll('button')).indexOf(document.activeElement);

                        tags = answer.tags;
                        render(focused < 0 ? undefined : focused);
                        say(message);
                    }
                })
                .catch(function (error) {
                    open--;
                    // Take only this change back, others may have worked
                    tags = change.add
                        ? tags.filter((tag) => !change.add.some((added) => same(tag, added)))
                        : tags.concat(change.remove);
                    render();
                    say(error.message, true);
                });
        }

        function add(text) {
            const names = text.split(',').map((name) => name.replace(/\s+/g, ' ').trim())
                .filter((name, index, all) => name && all.findIndex((other) => same(other, name)) === index);
            const added = names.filter((name) => !tags.some((tag) => same(tag, name)));

            input.value = '';
            close();
            if (added.length) {
                tags = tags.concat(added);
                render();
                save({add: added}, $t('Added: %1').replace('%1', added.join(', ')));
            } else if (names.length) {
                say($t('This tag is already there.'));
            }
        }

        function remove(index) {
            const removed = tags[index];

            tags = tags.filter((tag, position) => position !== index);
            render(index);
            save({remove: [removed]}, $t('Removed: %1').replace('%1', removed));
        }

        function close() {
            clearTimeout(timer);
            asked++;
            options = [];
            active = -1;
            menu.hidden = true;
            input.setAttribute('aria-expanded', 'false');
            input.removeAttribute('aria-activedescendant');
        }

        function mark(index) {
            active = index;
            Array.from(menu.children).forEach(function (item, position) {
                item.setAttribute('aria-selected', String(position === index));
                if (position === index) {
                    input.setAttribute('aria-activedescendant', item.id);
                    item.scrollIntoView({block: 'nearest'});
                }
            });
            if (index < 0) {
                input.removeAttribute('aria-activedescendant');
            }
        }

        function showOptions(found) {
            const text = input.value.trim();

            options = found.filter((name) => !tags.some((tag) => same(tag, name))).map((name) => [name, name]);
            if (text && !config.onlyKnown && !found.concat(tags).some((name) => same(name, text))) {
                options.push([text, $t('Add "%1"').replace('%1', text)]);
            }
            menu.replaceChildren(...options.map(function ([name, title], index) {
                const item = create('li', 'option', {id: id + '-option-' + index, role: 'option'}, title);

                item.addEventListener('mousedown', function (event) {
                    event.preventDefault();
                    add(name);
                });
                return item;
            }));
            menu.hidden = !options.length;
            input.setAttribute('aria-expanded', String(Boolean(options.length)));
            mark(-1);
        }

        function search(delay) {
            const number = ++asked;

            clearTimeout(timer);
            timer = setTimeout(function () {
                request(config.suggestUrl + (config.suggestUrl.includes('?') ? '&' : '?') + 'q='
                    + encodeURIComponent(input.value.trim()))
                    .then((answer) => answer.tags, () => [])
                    .then((found) => number === asked && document.activeElement === input && showOptions(found));
            }, delay);
        }

        function onKey(event) {
            if (event.isComposing) {
                return;
            }
            switch (event.key) {
                case 'Enter':
                    event.preventDefault();
                    if (active >= 0) {
                        add(options[active][0]);
                    } else if (input.value.trim()) {
                        add(input.value);
                    }
                    break;
                case 'ArrowDown':
                case 'ArrowUp':
                    event.preventDefault();
                    if (menu.hidden) {
                        search(0);
                    } else {
                        mark(event.key === 'ArrowDown'
                            ? (active + 1) % options.length
                            : (active > 0 ? active : options.length) - 1);
                    }
                    break;
                case 'Escape':
                    if (!menu.hidden) {
                        event.stopPropagation();
                        close();
                    }
                    break;
                case 'Backspace':
                case 'ArrowLeft':
                    if (!input.value && tags.length) {
                        event.preventDefault();
                        list.querySelector('li:last-child button').focus();
                    }
                    break;
            }
        }

        input.maxLength = 1000;
        input.addEventListener('keydown', onKey);
        input.addEventListener('input', function () {
            if (input.value.includes(',')) {
                add(input.value);
            } else {
                say(input.value.trim() ? $t('Press Enter to add') : '');
                search(SEARCH_DELAY);
            }
        });
        input.addEventListener('focus', () => search(0));
        input.addEventListener('blur', function () {
            // Whoever saves the form expects that a typed tag is saved too
            if (field && input.value.trim()) {
                add(input.value);
            }
            close();
        });

        root.classList.add('mageos-tags');
        box.append(input, menu);
        root.replaceChildren(label, list, ...config.canChange ? [box, status] : [], ...field ? [field] : []);
        render();

        return {
            /** Includes what is typed but not added yet */
            getTags: function () {
                if (input.value.trim()) {
                    add(input.value);
                }
                return tags.slice();
            },
            focus: () => input.focus()
        };
    };
});
