/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
define([], function () {
    'use strict';

    /** Give the guide the full width of a phone while keeping the native admin menu available. */
    function mobileMenu(root) {
        var menu = document.querySelector('.menu-wrapper'),
            header = document.querySelector('.page-header-hgroup'),
            button = root.querySelector('.wf-guide-menu'),
            narrow = window.matchMedia('(max-width: 760px)');

        if (!menu || !header) {
            return;
        }

        function toggle(open) {
            button.setAttribute('aria-expanded', String(open));
            document.body.classList.toggle('wf-menu-visible', open);
        }

        header.prepend(button);
        button.hidden = false;
        document.body.classList.add('wf-menu-ready');
        button.addEventListener('click', function () {
            toggle(true);
            menu.querySelector('a')?.focus();
        });
        document.addEventListener('click', function (event) {
            if (narrow.matches && !menu.contains(event.target) && !button.contains(event.target)) {
                toggle(false);
            }
        });
        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape' && button.getAttribute('aria-expanded') === 'true') {
                toggle(false);
                button.focus();
            }
        });
        narrow.addEventListener('change', function () {
            toggle(false);
        });
    }

    /** This example runs entirely on the page. It never loads an order or starts a workflow. */
    function example(root) {
        var play = root.querySelector('[data-guide-play]'),
            steps = Array.from(root.querySelectorAll('.wf-guide__steps li')),
            outcome = root.querySelector('.wf-guide__outcome'),
            size = 'large',
            playing = false;

        play.hidden = false;
        play.addEventListener('click', function () {
            var delay = window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 0 : 680;

            if (playing) {
                return;
            }
            playing = true;
            play.setAttribute('aria-disabled', 'true');
            outcome.textContent = '';
            steps.forEach(function (step, index) {
                var label = step.querySelector('strong');

                step.classList.remove('is-skipped', 'is-current');
                label.textContent = label.dataset.original;
                window.setTimeout(function () {
                    var last = index === steps.length - 1;

                    label.textContent = label.dataset[size];
                    step.classList.add(last && size === 'small' ? 'is-skipped' : 'is-current');
                    if (last) {
                        outcome.textContent = outcome.dataset[size];
                        size = size === 'large' ? 'small' : 'large';
                        play.querySelector('span').textContent = play.dataset[size];
                        play.removeAttribute('aria-disabled');
                        playing = false;
                    }
                }, index * delay);
            });
        });
        steps.forEach(function (step) {
            var label = step.querySelector('strong');

            label.dataset.original = label.textContent;
        });
    }

    /** Normalize diacritics and punctuation, including typographic quotes in the answers. */
    function words(text) {
        return text.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '')
            .replace(/[\s.,:;!?()"“”/\-]+/g, ' ').trim();
    }

    return function (config, root) {
        var links = Array.from(root.querySelectorAll('[data-guide-topic]')),
            sections = links.map(function (link) {
                return root.querySelector(link.hash);
            }),
            input = root.querySelector('#wf-help-query'),
            results = root.querySelector('.wf-guide__results'),
            empty = root.querySelector('.wf-guide__empty'),
            first = links.find(function (link) {
                return link.hash === window.location.hash;
            }) || links[0],
            current = first,
            indexes = new Map(),
            opened = new Map();

        function filter() {
            var terms = words(input.value).split(' ').filter(Boolean),
                searching = terms.length > 0,
                total = 0;

            sections.forEach(function (section, index) {
                var count = 0,
                    link = links[index];

                section.querySelectorAll('details').forEach(function (item) {
                    var matches = terms.every(function (term) {
                        return indexes.get(item).includes(term);
                    });

                    if (searching) {
                        if (!opened.has(item)) {
                            opened.set(item, item.open);
                        }
                        item.open = matches;
                    } else if (opened.has(item)) {
                        item.open = opened.get(item);
                        opened.delete(item);
                    }
                    item.hidden = !matches;
                    count += matches ? 1 : 0;
                });
                total += count;
                section.hidden = searching ? count === 0 : link !== current;
                if (!searching && link === current) {
                    link.setAttribute('aria-current', 'location');
                } else {
                    link.removeAttribute('aria-current');
                }
            });
            results.textContent = searching ? results.dataset.results.replace('%1', total) : '';
            empty.hidden = total !== 0;
        }

        sections.forEach(function (section, index) {
            var link = links[index],
                topic = section.querySelector('h2').textContent;

            section.querySelectorAll('details').forEach(function (item) {
                indexes.set(item, words(topic + ' ' + item.textContent));
            });
            section.querySelector('details').open = true;
            link.addEventListener('click', function (event) {
                if (event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) {
                    return;
                }
                event.preventDefault();
                current = link;
                input.value = '';
                filter();
                window.history.replaceState(window.history.state, '', link.hash);
                if (event.detail === 0) {
                    section.querySelector('summary').focus();
                }
            });
        });
        input.parentElement.hidden = false;
        input.addEventListener('input', filter);
        input.addEventListener('keydown', function (event) {
            if (event.key === 'Escape' && input.value) {
                event.preventDefault();
                input.value = '';
                filter();
            }
        });
        empty.querySelector('button').addEventListener('click', function () {
            input.value = '';
            filter();
            input.focus();
        });
        filter();
        example(root);
        mobileMenu(root);
    };
});
