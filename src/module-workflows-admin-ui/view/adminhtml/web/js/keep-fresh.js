/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
define(['jquery'], function ($) {
    'use strict';

    /** A page left open must not keep the user signed in for days */
    var STOP_AFTER = 20 * 60 * 1000,
        BUTTONS = '.page-actions';

    /**
     * Keeps the page of a run up to date while the run goes on. The new content says when to look
     * again. What the user opened stays open, and nothing changes while they answer a question or
     * write something.
     *
     * @param {Object} config
     * @param {HTMLElement} element - with data-refresh, the seconds until the next look
     */
    return function (config, element) {
        var started = Date.now(),
            schedule;

        function isBusy() {
            return document.hidden
                || document.querySelector('.modal-popup._show, .modal-slide._show') !== null
                || element.querySelector('textarea:focus, input:focus, select:focus') !== null
                || Array.from(element.querySelectorAll('textarea, input[type=text]')).some(function (field) {
                    return field.value !== field.defaultValue;
                });
        }

        /** The first status is that of the run */
        function getStatus(parent) {
            return (parent.querySelector('.mageos-run-status') || {}).textContent;
        }

        function replace(page) {
            var fresh = page.getElementById(element.id),
                freshButtons = page.querySelector(BUTTONS),
                // The header that stays on top wraps its buttons once the page is loaded
                buttons = document.querySelector(BUTTONS + '-buttons') || document.querySelector(BUTTONS),
                opened = Array.from(element.querySelectorAll('details')).map(function (details) {
                    return details.open;
                });

            if (!fresh) {
                return false; // signed out, or the run is gone
            }
            element.dataset.refresh = fresh.dataset.refresh;
            if (fresh.innerHTML === config.html) {
                return true;
            }
            config.html = fresh.innerHTML;
            if (getStatus(element) !== getStatus(fresh)) {
                $('#messages').empty(); // like "The run goes on", next to a run that failed again
            }
            element.innerHTML = fresh.innerHTML;
            element.querySelectorAll('details').forEach(function (details, index) {
                details.open = details.open || opened[index] === true;
            });
            if (freshButtons && buttons) {
                buttons.innerHTML = freshButtons.innerHTML;
                $(buttons).trigger('contentUpdated');
            }
            $(element).trigger('contentUpdated');
            return true;
        }

        function look() {
            if (isBusy()) {
                schedule();
                return;
            }
            fetch(window.location.href, {
                credentials: 'same-origin'
            }).then(function (response) {
                return response.ok ? response.text() : '';
            }).then(function (html) {
                if (!isBusy() && !replace(new DOMParser().parseFromString(html, 'text/html'))) {
                    return;
                }
                schedule();
            }).catch(function () {
                schedule(); // no connection right now
            });
        }

        schedule = function () {
            var seconds = Number(element.dataset.refresh);

            if (seconds > 0 && Date.now() - started < STOP_AFTER) {
                setTimeout(look, seconds * 1000);
            }
        };
        schedule();
    };
});
