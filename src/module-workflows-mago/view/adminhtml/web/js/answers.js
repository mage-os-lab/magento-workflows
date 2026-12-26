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

        function workflowId(href) {
            var path = href && new URL(href).pathname,
                match = path && /\/(?:canvas\/(?:edit|view)|workflow\/edit)\/(?:[^?#]*\/)?workflow_id\/([1-9]\d*)(?:\/|$)/
                    .exec(path);

            return match && !request.test(path) ? match[1] : '';
        }

        // Only a workflow ID from a verified admin link can enter the follow-up.
        function followUp(label, question, id) {
            var button = ui.button(label, 'wf-answer-follow'),
                prompt = question.replace('%1', id);

            button.setAttribute('aria-label', prompt);
            button.setAttribute(ui.sendAttr, prompt);
            return button;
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

        ui.register('workflowOverview', function (opts) {
            var href = destination(opts.href, false),
                id = workflowId(href),
                state = {
                    on: $t('On'),
                    off: $t('Off'),
                    trial: $t('Trial'),
                    suspended: $t('Off after errors')
                },
                published, draft, link;

            // MAGO replaces these tokens in text nodes after rendering. Only the server
            // decides which revision is published, even if a model reverses the order.
            (Array.isArray(opts.summaries) ? opts.summaries : []).slice(0, 2).forEach(function (value) {
                var token = text(value).replace(/\\/g, '');

                if (/^(?:mago:\/\/published_\d+|\[published_\d+\])$/.test(token)) {
                    published = token;
                } else if (/^(?:mago:\/\/draft_\d+|\[draft_\d+\])$/.test(token)) {
                    draft = token;
                }
            });
            if (!published && !draft) {
                return null;
            }
            if (id) {
                link = el('a', 'wf-answer-link', [$t('Open workflow'), ui.icon('arrowRight', 15)]);
                link.href = href;
            }
            return ui.card('wf-answer wf-answer-overview', [
                el('div', 'wf-answer-title', text(opts.title) || $t('Workflow')),
                el('div', 'wf-answer-help', [
                    id ? '#' + id : '',
                    Object.prototype.hasOwnProperty.call(state, opts.state) ? state[opts.state] : ''
                ].filter(Boolean).join(' · ')),
                el('div', 'wf-answer-versions', [
                    line($t('Published version'), published, 'start', 'flag'),
                    line($t('Draft · Not live'), draft, 'action', 'list')
                ]),
                link ? el('div', 'wf-answer-actions', [
                    link,
                    followUp($t('Recent runs'), $t('Show recent live runs for workflow #%1'), id)
                ]) : null
            ]);
        });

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
                var title = item && text(item.title),
                    detail = item && (text(item.detail) || text(item.meta) || text(item.subtitle)),
                    href, id, row;

                if (!title) {
                    return;
                }
                href = destination(item.href, false);
                id = workflowId(href);
                if (id && !new RegExp('#' + id + '\\b').test(title + ' ' + detail)) {
                    detail = '#' + id + (detail ? ' · ' + detail : '');
                }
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
                nodes.push(id ? el('div', 'wf-answer-choice', [
                    row,
                    followUp($t('Explain'), $t('Explain workflow #%1'), id)
                ]) : row);
            });

            if (nodes.length && opts.more === true) {
                nodes.push(el('div', 'wf-answer-more wf-answer-help', $t('More results match. Try a narrower search.')));
            }
            return nodes.length ? ui.card('wf-answer wf-answer-list is-flush', nodes) : null;
        });

        return ui;
    };
});
