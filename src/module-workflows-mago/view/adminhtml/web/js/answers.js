/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
define(['mage/translate'], function ($t) {
    'use strict';

    // Only the read and edit screens returned by the tool. A suggestion opens the editor for review.
    var route = /\/(?:mageos_workflows_canvas\/canvas\/(?:edit|view)|mageos_workflows\/(?:workflow\/(?:index|edit)|execution\/(?:index|view)|template\/(?:index|view)))(?:\/|$)/;
    var request = /\/mageos_workflows_canvas\/canvas\/edit\/(?:[^?#]*\/)?suggestion\/[a-f0-9]{32}(?:\/|$)/;
    // Match the setup pages in Capabilities, including their compact views and earlier chat links.
    var setup = /\/(?:mageos_workflows\/connection\/index|admin\/system_config\/edit\/section\/(?:reports|mageos_ai)(?:\/from_workflows\/1)?)(?:\/key\/[a-z0-9]+)?\/?$/;

    function text(value) {
        return typeof value === 'string' ? value.trim() : '';
    }

    return function (ui) {
        var el = ui.el,
            messages = document.getElementById('mago-messages');

        // MAGO restores the panel after navigation. Leave it alongside the workflow only
        // when there is room for the editor and its controls outside the panel.
        if (messages) {
            messages.addEventListener('click', function (event) {
                var link = event.target.closest('a[href]'),
                    panel, close;

                if (!link || event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey ||
                    event.shiftKey || event.altKey || link.hasAttribute('download') ||
                    (link.target && link.target !== '_self') || !destination(link.href, false, true)) {
                    return;
                }
                panel = document.getElementById('mago-chat');
                close = document.getElementById('mago-close');
                if (panel && close && panel.classList.contains('is-open') && !panel.classList.contains('is-embedded') &&
                    document.documentElement.clientWidth - panel.offsetWidth < 480) {
                    close.click();
                }
            });
        }

        function destination(raw, isRequest, allowSetup) {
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
            match = route.exec(url.pathname) || (allowSetup && setup.exec(url.pathname));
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

        function runId(href) {
            var path = href && new URL(href).pathname.slice(window.MAGO_CONFIG.adminPath.length),
                match = path && /^mageos_workflows\/execution\/view\/(?:key\/[a-z0-9]+\/)?execution_id\/([1-9]\d*)(?:\/key\/[a-z0-9]+)?\/?$/
                    .exec(path);

            return match ? match[1] : '';
        }

        // Only an ID from a verified admin link can enter the follow-up.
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

        ui.register('workflowRun', function (opts) {
            var href = destination(opts.href, false),
                id = runId(href),
                history = href && /^mageos_workflows\/execution\/index(?:\/key\/[a-z0-9]+)?\/?$/
                    .test(new URL(href).pathname.slice(window.MAGO_CONFIG.adminPath.length)),
                progress = text(opts.progress).replace(/\\/g, ''),
                guidance = text(opts.guidance).replace(/\\/g, ''),
                link;

            // Both the status and the advice come from the shop. Never show invented instructions as a run result.
            if ((!id && !history) || !/^(?:mago:\/\/progress_\d+|\[progress_\d+\])$/.test(progress) ||
                !/^(?:mago:\/\/guidance_\d+|\[guidance_\d+\])$/.test(guidance)) {
                return null;
            }
            link = el('a', 'wf-answer-link', [history ? $t('Open history') : $t('Open run'), ui.icon('arrowRight', 15)]);
            link.href = href;
            return ui.card('wf-answer wf-answer-run', [
                el('div', 'wf-answer-title', history ? $t('Run history') : $t('Run #%1').replace('%1', id)),
                el('div', 'wf-answer-versions', [
                    line($t('What happened'), progress, 'start', 'barChart'),
                    line($t('What to do next'), guidance, 'action', 'list')
                ]),
                link
            ]);
        });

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

        function entryIcon(kind, fallback) {
            var trigger = kind === 'trigger', symbol;

            if (!trigger && kind !== 'action') {
                return el('span', 'wf-answer-symbol wf-answer-entry', ui.icon(fallback, 16));
            }
            symbol = el('span', 'wf-answer-symbol ' + (trigger ? 'wf-answer-start' : 'wf-answer-action'),
                ui.icon(trigger ? 'flag' : 'wrench', 16));
            symbol.role = 'img';
            symbol.ariaLabel = symbol.title = trigger ? $t('Trigger') : $t('Action');
            return symbol;
        }

        function setupLabel(value, href) {
            if (value === 'saved_untested') {
                return $t('Settings saved. No live test was run.');
            }
            if (value === 'needs_setup') {
                return href ? $t('Open setup') : $t('Setup required');
            }
            return value === 'ask_admin' ? $t('Ask your administrator to set this up.') : '';
        }

        function results(opts, capabilities) {
            var rows = Array.isArray(opts.items) ? opts.items.slice(0, 8) : [],
                icon = opts.kind === 'run' ? 'barChart' : opts.kind === 'template' ? 'sparkle' : 'list',
                nodes = [];

            rows.forEach(function (item) {
                var title = item && text(item.title),
                    detail = item && (text(item.detail) || text(item.meta) || text(item.subtitle)),
                    href, id, run, row, status;

                if (!title) {
                    return;
                }
                href = destination(item.href, false, capabilities && item.kind === 'action' && item.setup === 'needs_setup');
                if (capabilities && href && !setup.test(new URL(href).pathname)) {
                    href = null;
                }
                status = capabilities && item.kind === 'action' && setupLabel(item.setup, href);
                id = workflowId(href);
                run = runId(href);
                if (id && !new RegExp('#' + id + '\\b').test(title + ' ' + detail)) {
                    detail = '#' + id + (detail ? ' · ' + detail : '');
                }
                row = el(href ? 'a' : 'div', 'wf-answer-row', [
                    entryIcon(capabilities && item.kind, icon),
                    el('span', 'wf-answer-content', [
                        el('strong', '', rowTitle(title, detail, href)),
                        detail ? el('span', 'wf-answer-help', detail) : null,
                        status ? el('strong', 'wf-answer-help', status) : null
                    ]),
                    href ? ui.icon('chevronRight', 16) : null
                ]);
                if (href) {
                    row.href = href;
                }
                nodes.push(id || run ? el('div', 'wf-answer-choice', [
                    row,
                    run ? followUp($t('Explain'), $t('What happened in workflow run #%1?'), run) :
                        followUp($t('Explain'), $t('Explain workflow #%1'), id)
                ]) : row);
            });

            if (nodes.length && opts.more === true) {
                nodes.push(el('div', 'wf-answer-more wf-answer-help', $t('More results match. Try a narrower search.')));
            }
            return nodes.length ? ui.card('wf-answer wf-answer-list is-flush', nodes) : null;
        }

        ui.register('workflowCapabilities', function (opts) {
            return results(opts, true);
        });

        ui.register('workflowResults', function (opts) {
            return results(opts, false);
        });

        return ui;
    };
});
