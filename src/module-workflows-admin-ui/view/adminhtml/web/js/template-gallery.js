/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
define([], function () {
    'use strict';

    // Match word starts so "tag" won't match "stage". Ignore punctuation and accents.
    function plain(text) {
        return ' ' + text.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '')
            .split(/[\s.,:;!?()"“”/–—-]+/).filter(Boolean).join(' ');
    }

    return function (config, element) {
        var search = element.querySelector('[data-role="search"]'),
            start = element.querySelector('[data-role="start"]'),
            ready = element.querySelector('[data-role="ready"]'),
            topic = element.querySelector('[data-role="topic"]'),
            count = element.querySelector('[data-role="count"]'),
            clear = element.querySelector('[data-role="clear"]'),
            none = element.querySelector('[data-role="none"]'),
            topics = Array.from(element.querySelectorAll('button[data-topic]')),
            sections;

        if (!search) {
            return;
        }

        // Read and normalize the text once. Filtering needs no requests or layout measurements.
        sections = Array.from(element.querySelectorAll('section[data-topic]'), function (section) {
            var name = section.dataset.topic + ' ' + section.querySelector('h2').textContent;

            return {
                section: section,
                topic: section.dataset.topic,
                cards: Array.from(section.querySelectorAll('li'), function (card) {
                    return {
                        element: card,
                        text: plain([name, card.textContent, card.dataset.words].join(' '))
                    };
                })
            };
        });

        function show() {
            var words = plain(search.value).split(' ').filter(Boolean),
                found = new Map([['', 0]]),
                total;

            sections.forEach(function (group) {
                var fits = 0;

                group.cards.forEach(function (card) {
                    var data = card.element.dataset;

                    card.element.hidden = ready && ready.checked && data.ready !== 'yes' ||
                        start.value !== '' && data.start !== start.value ||
                        !words.every(function (word) {
                            return card.text.includes(' ' + word);
                        });
                    if (!card.element.hidden) {
                        fits++;
                    }
                });
                group.section.hidden = !fits || topic.value !== '' && group.topic !== topic.value;
                found.set(group.topic, fits);
                found.set('', found.get('') + fits);
            });
            topics.forEach(function (button) {
                var name = button.dataset.topic;

                button.querySelector('span').textContent = found.get(name);
                button.classList.toggle('is-empty', !found.get(name));
                button.setAttribute('aria-pressed', String(topic.value === name));
            });
            total = found.get(topic.value) || 0;
            count.textContent = total === 1 ? count.dataset.one : count.dataset.many.replace('%1', String(total));
            none.hidden = total !== 0;
            clear.hidden = !search.value && !topic.value && !start.value && !(ready && ready.checked);
        }

        function reset() {
            search.value = topic.value = start.value = '';
            if (ready) {
                ready.checked = false;
            }
            show();
            search.focus();
        }

        topics.forEach(function (button) {
            button.addEventListener('click', function () {
                topic.value = button.dataset.topic;
                show();
                if (count.getBoundingClientRect().top < 0) {
                    element.querySelector('.wf-gallery__find').scrollIntoView({block: 'start'});
                }
            });
        });
        clear.addEventListener('click', reset);
        element.querySelector('[data-role="reset"]').addEventListener('click', reset);
        search.addEventListener('input', show);
        search.addEventListener('keydown', function (event) {
            if (event.key === 'Escape' && search.value) {
                event.preventDefault();
                search.value = '';
                show();
            }
        });
        [start, ready, topic].forEach(function (control) {
            if (control) {
                control.addEventListener('change', show);
            }
        });
        // Include input typed before RequireJS finished, and selections restored by the Back button.
        window.addEventListener('pageshow', show);
        show();
        element.classList.add('is-ready');
    };
});
