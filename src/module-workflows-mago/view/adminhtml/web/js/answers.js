/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
define(['mage/translate'], function ($t) {
    'use strict';

    // Only the read and edit screens returned by the tool. A suggestion opens the editor for review.
    var route = /\/(?:mageos_workflows_canvas\/canvas\/(?:edit|view)|mageos_workflows\/(?:workflow\/(?:index|edit)|execution\/(?:index|view)|template\/(?:index|view)))(?:\/|$)/;
    var request = /\/mageos_workflows_canvas\/canvas\/edit\/(?:[^?#]*\/)?suggestion\/[a-f0-9]{32}(?:\/|$)/;

    function text(value) {
        return typeof value === 'string' ? value.trim() : '';
    }

    return function (ui) {
        var el = ui.el;

        function destination(raw, isRequest) {
            var href = ui.safeHref(text(raw)),
                adminPath = window.MAGO_CONFIG && window.MAGO_CONFIG.adminPath,
                url, match;

            if (!href || !adminPath) {
                return null;
            }
            try {
                url = new URL(href, window.location.href);
            } catch (e) {
                return null;
            }
            match = route.exec(url.pathname);
            if (url.origin !== window.location.origin || url.username || url.password || url.search || !match ||
                url.pathname.slice(0, match.index + 1) !== adminPath ||
                (isRequest && !request.test(url.pathname))) {
                return null;
            }

            return url.href;
        }

        // Two runs of the same workflow can start in the same second. Keep them distinguishable even
        // when the assistant gives both rows the same title.
        function rowTitle(title, detail, href) {
            var run = href && /\/execution\/view\/(?:[^?#]*\/)?execution_id\/(\d+)(?:\/|$)/.exec(href);

            if (run && !new RegExp('#' + run[1] + '\\b').test(title + ' ' + detail)) {
                return $t('Run #%1').replace('%1', run[1]) + ' · ' + title;
            }
            return title;
        }

        function line(label, value, style, icon) {
            return text(value) ? el('div', 'wf-answer-step', [
                el('span', 'wf-answer-symbol wf-answer-' + style, ui.icon(icon, 14)),
                el('div', 'wf-answer-content', [ui.caption(label), el('div', '', text(value))])
            ]) : null;
        }

        ui.register('workflowRequest', function (opts) {
            var href = destination(opts.href, true),
                link = href ? el('a', 'wf-answer-link', [$t('Review in editor'), ui.icon('arrowRight', 15)]) : null;

            if (link) {
                link.href = href;
            }
            return ui.card('wf-answer wf-answer-request', [
                el('div', 'wf-answer-title', $t('Proposed workflow')),
                el('div', 'wf-answer-steps', [
                    line($t('When'), opts.start, 'start', 'flag'),
                    line($t('If'), opts.condition, 'condition', 'search'),
                    line($t('Then'), opts.action, 'action', 'check')
                ]),
                el('div', 'wf-answer-help', $t('Opening the editor won’t save or activate anything.')),
                link
            ]);
        });

        ui.register('workflowResults', function (opts) {
            var rows = Array.isArray(opts.items) ? opts.items.slice(0, 8) : [],
                icon = opts.kind === 'run' ? 'barChart' : opts.kind === 'template' ? 'sparkle' : 'list',
                nodes = [];

            rows.forEach(function (item) {
                var title = item && text(item.title), detail = item && text(item.detail), href, row;

                if (!title) {
                    return;
                }
                href = destination(item.href, false);
                row = el(href ? 'a' : 'div', 'wf-answer-row', [
                    el('span', 'wf-answer-symbol wf-answer-entry', ui.icon(icon, 16)),
                    el('span', 'wf-answer-content', [
                        el('strong', '', rowTitle(title, detail, href)),
                        detail ? el('span', 'wf-answer-help', detail) : null
                    ]),
                    href ? ui.icon('chevronRight', 16) : null
                ]);
                if (href) {
                    row.href = href;
                }
                nodes.push(row);
            });

            return nodes.length ? ui.card('wf-answer wf-answer-list is-flush', nodes) : null;
        });

        return ui;
    };
});
