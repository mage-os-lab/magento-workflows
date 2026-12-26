/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
define([], function () {
    'use strict';

    /** Search and topics of the template gallery. */
    return function (config, element) {
        var search = element.querySelector('[data-role="search"]'),
            none = element.querySelector('[data-role="none"]'),
            topics = Array.from(element.querySelectorAll('button[data-topic]')),
            sections = Array.from(element.querySelectorAll('section[data-topic]')),
            topic = '';

        /** " large orders": "tag" must not find "stage", so a search matches the start of words */
        function plain(text) {
            return ' ' + text.toLowerCase().split(/[\s.,:;!?()"“”/-]+/).filter(Boolean).join(' ');
        }

        function show() {
            var words = plain(search.value).split(' ').filter(Boolean),
                found = {
                    '': 0
                };

            sections.forEach(function (section) {
                var name = section.dataset.topic + ' ' + section.querySelector('h2').textContent,
                    fits = 0;

                section.querySelectorAll('li').forEach(function (card) {
                    var text = plain([name, card.textContent, card.dataset.words].join(' '));

                    card.hidden = !words.every(function (word) {
                        return text.includes(' ' + word);
                    });
                    fits += card.hidden ? 0 : 1;
                });
                section.hidden = !fits || topic !== '' && section.dataset.topic !== topic;
                found[section.dataset.topic] = fits;
                found[''] += fits;
            });
            topics.forEach(function (button) {
                button.querySelector('span').textContent = found[button.dataset.topic];
                button.classList.toggle('is-empty', !found[button.dataset.topic]);
            });
            none.hidden = found[topic] > 0;
        }

        topics.forEach(function (button) {
            button.addEventListener('click', function () {
                topic = button.dataset.topic;
                topics.forEach(function (other) {
                    other.setAttribute('aria-pressed', String(other === button));
                });
                show();
            });
        });
        search.addEventListener('input', show);
        // People type before this script is there, and "back" brings their text back
        show();
    };
});
