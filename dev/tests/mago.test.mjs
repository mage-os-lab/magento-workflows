/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

const source = new URL('../../src/module-workflows-mago/view/adminhtml/web/js/', import.meta.url);
const adminPath = '/shop/index.php/backend/';
const location = new URL(adminPath + 'dashboard/index/', 'https://store.example');
const editor = adminPath + 'mageos_workflows_canvas/canvas/edit/';

// Run the real RequireJS mixin against the pieces of the Mago widget API that it uses.
function widgets(document = {getElementById: () => null}) {
    const registered = {};
    const ui = {
        register: (name, render) => { registered[name] = render; },
        safeHref: value => value,
        sendAttr: 'data-mago-send',
        button: (label, style) => ({label, style, setAttribute(key, value) { this[key] = value; }}),
        el: (tag, style, value) => ({tag, style, value}),
        icon: name => name,
        caption: value => value,
        card: (style, children) => children
    };
    runInNewContext(readFileSync(new URL('answers.js', source), 'utf8'), {
        URL, document, window: {location, MAGO_CONFIG: {adminPath}},
        define: (_, factory) => factory(value => value)(ui)
    });
    return registered;
}

test('following a workflow in this tab uncovers the destination on phones and in full screen', () => {
    let follow, closed = 0;
    const classes = new Set(['is-open']);
    const panel = {offsetWidth: 390, classList: {contains: name => classes.has(name)}};
    const nodes = {
        'mago-messages': {addEventListener: (event, handler) => {
            assert.equal(event, 'click');
            follow = handler;
        }},
        'mago-chat': panel,
        'mago-close': {click: () => { closed++; }}
    };
    const viewport = {clientWidth: 390};
    widgets({getElementById: id => nodes[id], documentElement: viewport});
    const link = {href: editor + 'workflow_id/9/', hasAttribute: () => false};
    const event = {target: {closest: () => link}, button: 0};
    for (const changes of [{button: 1}, {ctrlKey: true}, {metaKey: true}, {shiftKey: true},
        {altKey: true}, {defaultPrevented: true}, {target: {closest: () => null}}]) {
        follow({...event, ...changes});
    }
    link.target = '_blank';
    follow(event);
    link.target = '';
    for (const href of [adminPath + 'sales/order/', 'https://other.example' + editor, adminPath + 'mageos_workflows/workflow/save/']) {
        link.href = href;
        follow(event);
    }
    assert.equal(closed, 0);
    const destinations = [
        'mageos_workflows_canvas/canvas/edit/', 'mageos_workflows/execution/view/execution_id/4/',
        'mageos_workflows/workflow/index/', 'mageos_workflows/template/index/',
        'admin/system_config/edit/section/reports/from_workflows/1/',
        'admin/system_config/edit/section/mageos_ai/from_workflows/1/'
    ];
    for (const path of destinations) {
        link.href = adminPath + path;
        follow(event);
    }
    assert.equal(closed, destinations.length);
    viewport.clientWidth = 1440;
    panel.offsetWidth = 440;
    follow(event);
    assert.equal(closed, destinations.length);
    panel.offsetWidth = 1440;
    follow(event);
    assert.equal(closed, destinations.length + 1);
    classes.add('is-embedded');
    follow(event);
    assert.equal(closed, destinations.length + 1);
});

test('show distinct run IDs even when the name and time match', () => {
    const href = adminPath + 'mageos_workflows/execution/view/execution_id/';
    const items = ['Order mail', 'Order mail', 'Run #3'].map((title, index) => ({
        title, href: href + (index + 1) + '/', detail: 'Complete'
    }));
    const rows = widgets().workflowResults({kind: 'run', items});
    const titles = Array.from(rows, row => row.value[0].value[1].value[0].value);
    assert.deepEqual(titles, ['Run #1 · Order mail', 'Run #2 · Order mail', 'Run #3']);
    assert.equal(rows[1].value[1]['data-mago-send'], 'What happened in workflow run #2?');
});

test('explain a run only on a run link and with both shop tokens', () => {
    const render = widgets().workflowRun;
    const href = adminPath + 'mageos_workflows/execution/view/execution_id/51/key/af42/';
    const answer = {href, progress: 'mago://progress_0', guidance: '[guidance_2]'};
    const result = render(answer);
    assert.equal(result[0].value, 'Run #51');
    assert.equal(result[2].href, location.origin + href);
    const history = adminPath + 'mageos_workflows/execution/index/';
    const missing = render({...answer, href: history});
    assert.equal(missing[0].value, 'Run history');
    assert.equal(missing[2].href, location.origin + history);
    assert.equal(render({...answer, href: 'https://other.example' + href}), null);
    assert.equal(render({...answer, href: editor + 'workflow_id/51/'}), null);
    assert.equal(render({...answer, href: href + 'execution_id/29/'}), null);
    assert.equal(render({...answer, guidance: 'Send the order again'}), null);
    assert.equal(render({...answer, progress: '[guidance_2]'}), null);
});

test('preserve status and local start time when the assistant uses alternate detail labels', () => {
    const meta = 'complete · 2026-12-24 10:11:20 PST';
    const items = [{title: 'Run #66', meta}, {title: 'Run #65', subtitle: meta}, {title: 'Run #50', detail: 'Dry run', meta}];
    const rows = widgets().workflowResults({kind: 'run', more: true, items});
    assert.equal(rows[0].value[1].value[1].value, meta);
    assert.equal(rows[1].value[1].value[1].value, meta);
    assert.equal(rows[2].value[1].value[1].value, 'Dry run');
    assert.equal(rows[3].value, 'More results match. Try a narrower search.');
});

test('distinguish a draft from a published rule and link only to that workflow', () => {
    const render = widgets().workflowOverview;
    const draft = 'mago://draft_1';
    const href = editor + 'workflow_id/23/';
    const draftOnly = render({state: 'off', title: 'Review', summaries: ['published_summary', draft], href});
    assert.equal(draftOnly[1].value, '#23 · Off');
    assert.equal(draftOnly[2].value[0], null);
    assert.equal(draftOnly[2].value[1].value[1].value[0], 'Draft · Not live');
    assert.equal(draftOnly[2].value[1].value[1].value[1].value, draft);
    assert.equal(draftOnly[3].value[0].href, location.origin + href);
    assert.equal(draftOnly[3].value[1]['data-mago-send'], 'Show recent live runs for workflow #23');
    const both = render({summaries: [draft, 'mago://published_2'], href: href + 'suggestion/' + 'a'.repeat(32) + '/'});
    assert.equal(both[2].value[0].value[1].value[0], 'Published version');
    assert.equal(both[2].value[1].value[1].value[0], 'Draft · Not live');
    assert.equal(both[3], null);
    assert.equal(both[2].value[0].value[1].value[1].value, 'mago://published_2');
    assert.equal(render({summaries: [draft], href: adminPath + 'mageos_workflows/template/view/code/one/'})[3], null);
    assert.equal(render({summaries: [draft], href: 'https://other.example' + href})[3], null);
    assert.equal(render({summaries: ['published_summary', 'draft_summary']}), null);
    assert.equal(render({summaries: ['mago://url_1', 'unverified text']}), null);
    assert.equal(render({summaries: ['[draft_1]']})[2].value[1].value[1].value[1].value, '[draft_1]');
    assert.equal(render({title: 'No steps', href}), null);
});

test('explain uses only the workflow ID on a verified record link', () => {
    const render = widgets().workflowResults;
    const href = editor + 'workflow_id/13/';
    const items = [href, adminPath + 'mageos_workflows_canvas/canvas/view/workflow_id/7/',
        editor + 'workflow_id/not-a-number/', 'https://other.example' + href].map(url => ({
        title: 'Private name', detail: 'Anything', href: url
    }));
    const rows = render({kind: 'workflow', items});
    assert.equal(rows[0].value[1]['data-mago-send'], 'Explain workflow #13');
    assert.equal(rows[1].value[1]['data-mago-send'], 'Explain workflow #7');
    assert.equal(rows[1].value[0].value[1].value[1].value, '#7 · Anything');
    assert.equal(rows[2].style, 'wf-answer-row');
    assert.equal(rows[3].style, 'wf-answer-row');
});

test('accept a request for this admin and only show the steps supplied', () => {
    const href = editor + 'workflow_id/9/suggestion/' + 'a'.repeat(32) + '/';
    const render = widgets().workflowRequest;
    const card = render({start: 'New order', action: 'Hold', href});
    assert.equal(card[1].value.filter(Boolean).length, 2);
    assert.equal(card[3].href, location.origin + href);
    assert.equal(render({href: editor})[3], null);
});

test('render text without a link for unrelated screens, other shops and write actions', () => {
    const screen = 'mageos_workflows/template/view/code/hold-large-orders/';
    const links = [
        adminPath + screen, '/shop/' + screen, '/other/' + screen,
        'https://elsewhere.example' + adminPath + screen, adminPath + 'mageos_workflows/workflow/save/',
        adminPath + 'catalog/product/', adminPath + screen + '?unexpected=value'
    ];
    const items = links.map(href => ({title: 'Order <b>name</b>', href}));
    const rows = widgets().workflowResults({kind: 'template', items});
    assert.equal(rows.length, links.length);
    assert.equal(rows[0].href, location.origin + links[0]);
    assert.ok(rows.slice(1).every(row => row.tag === 'div' && !row.href));
    assert.equal(rows[0].value[1].value[0].value, items[0].title);
});

test('a missing prerequisite opens only the setup pages offered by the workflow tool', () => {
    const connections = adminPath + 'mageos_workflows/connection/index/';
    const section = adminPath + 'admin/system_config/edit/section/';
    const ai = section + 'mageos_ai/';
    const reports = section + 'reports/';
    const key = 'key/' + 'a'.repeat(64) + '/';
    const ui = widgets();
    const render = href => ui.workflowCapabilities({
        items: [{kind: 'action', title: 'Workflow step', setup: 'needs_setup', href}]
    })[0];
    for (const page of [connections, ai, ai + 'from_workflows/1/', reports, reports + 'from_workflows/1/']) {
        for (const href of [page, page + key]) {
            const row = render(href);
            assert.equal(row.href, location.origin + href);
            assert.equal(row.value[1].value[2].value, 'Open setup');
        }
    }
    const links = [
        connections + 'delete/', connections + '?id=8', adminPath + 'mageos_workflows/connection/save/',
        section + 'general/', 'https://other.example' + ai, ai + 'extra/1/', ai + 'from_workflows/0/',
        reports + 'from_workflows/2/', reports + 'website/1/', reports + '?id=8',
        reports.replace('/backend/', '/other/'), 'https://other.example' + reports
    ];
    for (const href of links) {
        const row = render(href);
        assert.equal(row.tag, 'div');
        assert.equal(row.href, undefined);
        assert.equal(row.value[1].value[2].value, 'Setup required');
    }
    const item = {kind: 'action', title: 'Group Product Visits', setup: 'needs_setup', href: reports};
    for (const override of [{kind: 'trigger'}, {setup: 'ask_admin'}, {setup: 'saved_untested'}, {setup: ''}]) {
        assert.equal(ui.workflowCapabilities({items: [{...item, ...override}]})[0].tag, 'div');
    }
    assert.equal(ui.workflowResults({kind: 'template', items: [item]})[0].tag, 'div');
    assert.equal(ui.workflowRequest({start: 'Start', href: connections})[3], null);
});

test('distinguish starts from actions and make clear what was checked', () => {
    const items = [
        {title: 'Back in stock', kind: 'trigger'},
        {title: 'Send a message', kind: 'action', setup: 'saved_untested'},
        {title: 'Add a row', kind: 'action', setup: 'ask_admin', href: adminPath + 'mageos_workflows/connection/index/'},
        {title: 'Step', kind: 'action', href: editor},
        {title: 'No setup check', kind: 'action'}
    ];
    const rows = widgets().workflowCapabilities({items});
    assert.ok(rows.every(row => row.tag === 'div' && !row.href));
    assert.equal(rows[0].value[0].ariaLabel, 'Trigger');
    assert.equal(rows[1].value[0].ariaLabel, 'Action');
    assert.equal(rows[1].value[1].value[2].value, 'Settings saved. No live test was run.');
    assert.equal(rows[2].value[1].value[2].value, 'Ask your administrator to set this up.');
    assert.equal(rows[4].value[1].value[2], null);
});

test('the guide asks before sending, preserving text the merchant already entered', () => {
    let events = 0, focused = false, expanded = false;
    const input = {
        value: '', focus: () => { focused = true; },
        dispatchEvent: event => { assert.equal(event.type, 'input'); events++; }
    };
    const toggle = {
        getAttribute: () => String(expanded),
        click: () => { expanded = !expanded; }
    };
    const elements = {'mago-toggle': toggle};
    const button = {
        dataset: {prompt: 'Hold high value orders'}, hidden: true,
        setAttribute: (name, value) => { button[name] = value; },
        addEventListener: (event, handler) => { button[event] = handler; }
    };
    const init = () => runInNewContext(readFileSync(new URL('guide.js', source), 'utf8'), {
        Event, document: {getElementById: id => elements[id]},
        define: (_, factory) => factory()({}, button)
    });
    init();
    assert.equal(button.hidden, true);
    elements['mago-input'] = input;
    init();
    assert.equal(button.hidden, false);
    assert.equal(button['aria-controls'], 'mago-chat');
    input.disabled = true;
    button.click();
    assert.equal(events, 0);
    assert.equal(focused, false);
    input.disabled = false;
    button.click();
    assert.equal(focused, true);
    assert.equal(input.value, button.dataset.prompt);
    input.value = 'My own request';
    button.click();
    assert.equal(input.value, 'My own request');
    assert.equal(expanded, true);
    assert.equal(events, 1);
});
