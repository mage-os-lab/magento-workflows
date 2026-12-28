/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { useCallback, useEffect, useLayoutEffect, useMemo, useRef, useState } from 'react';
import { t } from '../i18n';
import type { MountConfig, TemplateSetup, ValidationMessage, WorkflowMeta } from '../types';
import { Api, savedState, sorry, type DraftAnswer, type DraftRow } from '../flow/api';
import { addressesOf, addressPoints } from '../flow/addresses';
import { useAttention } from '../flow/attention';
import { changeRows, compare, detailsOf, isSameWorkflow, overlayOfChanges, SETTINGS } from '../flow/compare';
import { describeStep, hasScheduleText, nameForTrigger, setScheduleText } from '../flow/describe';
import { docFrom, type Doc } from '../flow/doc';
import { alignOrderLabels } from '../flow/orderLabels';
import { docOf, download, fromTemplate, toFile } from '../flow/files';
import { connectTo, findStep, incomingPoints, keepingLoops, moveSteps, type Point, pointKey, readingOrder, START, withoutConditions, withStep } from '../flow/flow';
import { focusCard, focusForm } from '../flow/focus';
import { keepNotes } from '../flow/notes';
import { addServerFindings, findIssues, hasTrigger, withTitles, type Issue } from '../flow/issues';
import { overlayOfRun, overlayOfTest } from '../flow/overlays';
import { useDocHistory } from '../flow/useDocHistory';
import { useDrafting } from '../flow/useDrafting';
import { useLive } from '../flow/useLive';
import { isOver, useRun } from '../flow/useRun';
import { storedUnsaved, useKeptUnsaved } from '../flow/unsaved';
import { useSaving, type Refusal } from '../flow/useSaving';
import { useShop } from '../flow/useShop';
import { useTesting } from '../flow/useTesting';
import { storedTodo, useStoredTodo } from '../flow/useTodo';
import { addPoints } from '../flow/todo';
import { unknownText } from '../flow/unknown';
import { enclosingLoops, loopsAt, type RecentRecord } from '../flow/variables';
import { Ask, type Question } from './Ask';
import { AssistantPanel, type Remarks } from './Assistant';
import { NewerBanner, PausedBanner, RunBanner, RunsBanners, StoppedBanner, UnsavedBanner, VersionBanner, WatchBanner } from './Banners';
import { Contain } from './Contain';
import { contextMenu } from './contextMenu';
import { CLICKS } from './doubleClick';
import { ConflictPanel } from './Conflict';
import type { Search } from './FindBar';
import { FlowCanvas, type MenuTarget } from './FlowCanvas';
import { focusField } from './FormState';
import { CommandMenu, type Anchor, type Command } from './Menu';
import { NoticeBar, useNotice } from './Notice';
import { Panel } from './Panel';
import { IssuesPanel, SettingsPanel } from './Panels';
import { verdictOf } from './Results';
import { RunPanel, StepOutcome } from './Runs';
import { SecretStored } from './SecretField';
import { SetupPanel } from './SetupPanel';
import { StepPanel } from './StepPanel';
import { StepLibrary, StepMenu } from './Steps';
import { Shortcuts } from './Shortcuts';
import { TestPanel } from './TestPanel';
import { TopBar } from './TopBar';
import { TriggerPanel } from './TriggerPanel';
import { TriggerPicker, type TriggerChoice } from './TriggerPicker';
import type { Choice } from './usePlaceChoice';
import { pointElement, useKeyboard } from './useKeyboard';
import { useSteps } from './useSteps';
import { useUndo } from './useUndo';
import { ChangeList, VersionsPanel } from './Versions';

type Side = 'step' | 'assistant' | 'test' | 'run' | 'versions' | 'settings' | 'issues' | 'conflict' | null;

const LIBRARY = 'mageos-workflows-library';
/** On a phone the list opens on request. Only the desktop remembers the choice. */
const showLibrary = (narrow: boolean): boolean => !narrow && localStorage.getItem(LIBRARY) !== 'hidden';

/** For the keyboard, once the flow is drawn. */
const focusSoon = (selector: string, frames = 30): void => {
  requestAnimationFrame(() => {
    const element = document.querySelector<HTMLElement>(selector);
    if (element && document.activeElement === document.body) {
      element.focus({ preventScroll: true });
    } else if (frames > 0) {
      focusSoon(selector, frames - 1);
    }
  });
};

export function Editor({ config: mounted, workflow, readOnly, narrow }: { config: MountConfig; workflow: WorkflowMeta; readOnly: boolean; narrow: boolean }): JSX.Element {
  const api = useMemo(() => new Api(mounted), [mounted]);
  const history = useDocHistory(() => ({ ...docFrom(mounted, workflow), todo: storedTodo(mounted) }));
  const { change } = history;
  const [template, setTemplate] = useState<TemplateSetup | null>(workflow.id === 0 ? (mounted.template ?? null) : null);
  // What couldn't be saved before the page was closed. Whether somebody changed the workflow since then is up to the first save.
  const [unsaved] = useState(() => {
    // Behind the preview of a template it would be saved as if it was a part of it
    const kept = readOnly || template !== null ? null : storedUnsaved(workflow.id);
    return kept !== null && !isSameWorkflow(kept.doc, history.doc) ? kept : null;
  });
  const [start] = useState(() => {
    const state = savedState(workflow);
    return { state: state && unsaved ? { ...state, version: unsaved.version, updatedAt: unsaved.updatedAt } : state, base: unsaved?.base, messages: mounted.messages };
  });
  const { meta: currentMeta } = history.doc;
  const renamed = workflow.id === 0 && currentMeta.name !== '' && currentMeta.name !== nameForTrigger(currentMeta, mounted.triggers);
  const saving = useSaving(api, history.doc, start, !readOnly && hasTrigger(history.doc), renamed);
  /** @see showVersion */
  const [version, setVersion] = useState<{ /** null = what somebody else saved in the meantime */ number: number | null; doc: Doc; before: Doc | null } | null>(null);
  const [stepsOnly, setStepsOnly] = useState(false);
  const [answers, setAnswers] = useState<Record<string, unknown>>(() => Object.fromEntries((mounted.template?.questions ?? []).map((q) => [q.name, q.default ?? ''])));
  const preview = useMemo(() => (template ? fromTemplate(template, answers, mounted) : null), [template, answers, mounted]);
  const [remarks, setRemarks] = useState<Remarks | null>(null);
  const [answerDoc, setProposal] = useState<Doc | null>(null);
  const [updateNames, setUpdateNames] = useState(true);
  const aligned = useMemo(() => answerDoc && alignOrderLabels(history.doc, answerDoc), [history.doc, answerDoc]);
  const proposal = updateNames ? aligned : answerDoc;
  const doc = preview ?? version?.doc ?? proposal ?? history.doc;
  const suggestion = !readOnly && mounted.endpoints.aiDraft && !template ? mounted.suggestion : undefined;
  const drafting = useDrafting(api, (answer, asked) => draft(answer, asked), () => hasTrigger(history.doc) && setSide('assistant'), suggestion);
  const shownRun = useRun(api, mounted.executionId);
  const isWatching = mounted.executionId === null && shownRun.run !== null;
  // The answer of the AI has to fit the workflow it was asked about
  const locked = readOnly || version !== null || preview !== null || proposal !== null || drafting.isRunning || isWatching;
  const { graph, meta } = doc;

  const [selected, setSelected] = useState<string[]>([]);
  const [side, setSide] = useState<Side>(suggestion && workflow.id ? 'assistant' : mounted.todo?.length ? 'issues' : null);
  const [adding, setAdding] = useState<{ point: Point; anchor: Anchor } | null>(null);
  const [choice, setChoice] = useState<Choice | null>(null);
  const [search, setSearch] = useState<Search | null>(null);
  const [choosingTrigger, setChoosingTrigger] = useState(false);
  const [library, setLibrary] = useState(() => showLibrary(narrow));
  useLayoutEffect(() => setLibrary(showLibrary(narrow)), [narrow]);
  const [menu, setMenu] = useState<{ at: { x: number; y: number }; title?: string; commands: Command[][] } | null>(null);
  const [isHelpOpen, setHelp] = useState(false);
  const [question, setQuestion] = useState<Question | null>(null);
  /** Where the keyboard goes once the page shows the change: the form, or a card. */
  const [wanted, setWanted] = useState<{ place: string; field?: string } | null>(null);
  useEffect(() => {
    if (wanted !== null && (wanted.place !== 'form' || !((wanted.field !== undefined && focusField(wanted.field)) || focusForm()))) {
      const card = wanted.place === 'form' ? (selected[0] ?? START) : wanted.place;
      // The canvas draws new cards right after this
      queueMicrotask(() => focusCard(card) || focusCard(START));
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [wanted]);
  const focusNext = useCallback((place: string): void => setWanted({ place }), []);
  const [busy, setBusy] = useState(false);

  const focus = selected.length === 1 ? selected[0] : null;
  const shop = useShop(api, mounted, workflow, doc, focus);
  const { catalog, describe, titleOf, variables, unknown, recordTypes, everywhere } = shop;
  const id = saving.saved?.id ?? 0;
  const config = useMemo<MountConfig>(() => {
    const { runs } = mounted.endpoints;
    // The page of a new workflow didn't know its number yet
    return runs && workflow.id === 0 && id > 0 ? { ...shop.config, endpoints: { ...shop.config.endpoints, runs: `${runs}${runs.includes('?') ? '&' : '?'}${encodeURIComponent('filters[workflow_id]')}=${id}` } } : shop.config;
  }, [shop.config, mounted, workflow.id, id]);

  const findings = useMemo(
    () => (locked ? [] : addServerFindings(findIssues(doc, config, (step) => recordTypes(enclosingLoops(graph, step)), Object.fromEntries(unknown.map((path) => [path, unknownText(path, catalog.variables)]))), saving.messages, doc, titleOf, saving.checked, { AI_NOT_SET_UP: mounted.endpoints.aiSetup })),
    // eslint-disable-next-line react-hooks/exhaustive-deps
    [doc, config, saving.messages, saving.checked, locked, everywhere, unknown],
  );
  const all = useMemo(() => (locked ? [] : addPoints(findings, doc.todo ?? [], doc, config, titleOf)), [findings, doc, config, titleOf, locked]);
  const attention = useAttention(side === 'step' ? focus : null);
  const issues = useMemo(() => attention.of(all), [all, attention]);
  const blocking = all.filter((i) => i.blocking);
  const [notice, setNotice] = useNotice(history, blocking.length);
  const done = (point: string): void => change((d) => ({ ...d, todo: d.todo?.filter((p) => p !== point) }));

  // ---- small helpers ------------------------------------------------------
  const select = useCallback((ids: string[], open: boolean): void => {
    setSelected(ids);
    setAdding(null);
    setChoice(null);
    setSide((s) => (ids.length === 1 && open ? 'step' : s === 'step' ? null : s));
  }, []);
  /** The step stays selected while its form closes. */
  const close = useCallback((): void => {
    if (side === null || preview !== null) {
      setSelected([]);
    }
    // A step of a version was opened from the history
    setSide(side === 'step' && version !== null && !isWatching ? 'versions' : null);
  }, [side, version, isWatching, preview]);
  // Undo can take a selected step away. The one above it gets the keyboard
  const former = useRef(graph);
  useEffect(() => {
    const gone = selected.find((id) => id !== START && !findStep(graph, id));
    if (gone !== undefined) {
      focusNext(incomingPoints(former.current, gone)[0]?.source ?? START);
      select(selected.filter((id) => id === START || findStep(graph, id)), true);
    }
    former.current = graph;
  }, [graph, selected, select, focusNext]);

  const { undo, redo } = useUndo(history, {
    titleOf: ({ graph: then, labels }, id) => labels[id]?.title || describeStep(findStep(then, id)?.data.step ?? { type: 'stop' }, config).title,
    selected,
    isFormOpen: side === 'step',
    select,
    focusNext,
    say: setNotice,
  });

  // ---- editing steps ------------------------------------------------------
  const steps = useSteps({
    doc,
    shop,
    selected,
    isFormOpen: side === 'step',
    locked,
    change,
    select,
    focusNext,
    say: setNotice,
    askAt: (id, title, choices) => {
      const card = document.querySelector(`[data-wf-card="${CSS.escape(id)}"]`)?.getBoundingClientRect();
      setMenu({ at: { x: card?.right ?? 0, y: card?.top ?? 0 }, title, commands: [choices, choices.some((c) => c.danger) ? [{ label: t('Cancel'), icon: 'close', keys: 'Esc', run: () => undefined }] : []] });
    },
    choose: (next) => {
      setAdding(null);
      setNotice(null);
      setChoice(next);
    },
  });
  const { setGraph, blockedAt } = steps;
  const searchFor = (request: Search | null): void => {
    setSearch(request);
    if (request === null) {
      focusNext(selected[0] ?? START);
    }
  };
  const showList = useCallback((): void => {
    if (!narrow) {
      localStorage.removeItem(LIBRARY);
    }
    setLibrary(true);
  }, [narrow]);
  const endChoice = useCallback((): void => setChoice(null), []);
  // The places are those of this workflow
  useEffect(endChoice, [graph, locked, endChoice]);
  /** @param field where the cursor goes, or else to the first one that needs something */
  const edit = (id: string, field?: string): void => {
    select([id], true);
    setWanted({ place: 'form', field });
  };
  const add = (key: string, point: Point): void => {
    const added = steps.add(key, point);
    select([added], true);
    attention.added(added);
    if (!matchMedia('(pointer: coarse)').matches) {
      focusNext('form'); // The keyboard on the screen would cover it
    }
  };
  const pickTrigger = (choice: TriggerChoice): void => {
    const other = meta.entityType !== '' && meta.entityType !== choice.entityType;
    const lost = other && JSON.stringify([doc.conditions, graph.nodes]).includes('conditions_serialized":"');
    change((d) => ({
      ...d,
      meta: { ...d.meta, ...choice, name: ['', nameForTrigger(d.meta, config.triggers)].includes(d.meta.name) ? nameForTrigger(choice, config.triggers) : d.meta.name },
      conditions: other ? null : d.conditions,
      startConfig: choice.triggerRef === d.meta.triggerRef ? d.startConfig : {},
      triggerSuggestion: choice.triggerRef === d.meta.triggerRef ? d.triggerSuggestion : undefined,
      graph: other ? withoutConditions(d.graph) : d.graph,
    }));
    setChoosingTrigger(false);
    drafting.cancel();
    setSide(null);
    setRemarks(null);
    // Beside the steps, there it is asked when or for which orders it runs
    select(choice.triggerType === 'schedule' || !narrow ? [START] : [], true);
    focusSoon('.wfe-add > button'); // the button that was pressed is gone
    if (lost || (other && doc.conditions !== null)) {
      setNotice({ text: t('Conditions were removed because they belong to another kind of record.'), undo: true });
    }
  };

  // ---- on, off, live ------------------------------------------------------
  const testing = useTesting(api, doc);
  const { result } = testing;
  const { saved } = saving;
  const { endpoints, grants } = mounted;
  const canTest = grants.dryRun && endpoints.test && mounted.executionId === null && version === null && preview === null && proposal === null;
  useEffect(() => {
    const openFromAssistant = (): void => {
      if (window.location.hash === '#test' && canTest && workflow.id && !locked && !suggestion) {
        setSide('test');
        window.history.replaceState(window.history.state, '', window.location.pathname + window.location.search);
      }
    };
    openFromAssistant();
    window.addEventListener('hashchange', openFromAssistant);
    return () => window.removeEventListener('hashchange', openFromAssistant);
  }, [canTest, locked, workflow.id, suggestion]);
  const { runs } = config.endpoints;
  const showRuns = runs ? { label: t('Show runs'), run: () => window.location.assign(runs) } : undefined;
  const [isPaused, setPaused] = useState(mounted.notices?.paused !== undefined);
  /** What the server found missing. */
  const [refused, setRefused] = useState<ValidationMessage[]>([]);
  const live = useLive(api, saving, workflow.openRuns ?? { going: 0, retrying: 0 }, {
    say: (text, error, isAboutRuns) => setNotice({ text, error, action: isAboutRuns ? showRuns : undefined }),
    ask: setQuestion,
    onMissing: (messages) => setRefused(messages.filter((m) => m.severity === 'error')),
    whenOn: () =>
      isPaused
        ? t('It starts nothing yet, because all workflows are paused.')
        : meta.triggerType === 'schedule'
          ? `${shop.schedule ?? ''}.`.replace(/^\.$/, '')
          : meta.triggerType === 'manual'
            ? t('Start it with “Run now” in the menu.')
            : t('It runs from now on, not for what happened before.'),
  });
  const isOn = live.state === 'on';
  const waiting = isOn && (saved?.hasDraft === true || saving.phase !== 'saved');
  const jump = (step: string | null, place?: Issue['place'], field?: string): void => {
    if (place === 'name') {
      document.querySelector<HTMLElement>('.wfe-name input')?.focus();
    } else if (place === 'settings') {
      setSide('settings');
    } else {
      edit(step ?? START, field);
    }
  };
  /** Straight to what is missing, one after the other. */
  const showMissing = (): void => {
    attention.askForAll();
    const [first] = blocking;
    if (first.quiet) {
      setSide((s) => (s === 'issues' ? null : s));
      focusSoon('.wfe-add > button', 1);
      setNotice({ text: `${first.text} ${t('Without steps, it does nothing.')}`, error: true, gaps: blocking.length });
      return;
    }
    jump(first.step, first.place, first.field);
    const text = blocking.length === 1 ? t('This is still missing before it can go live.') : t('%1 things are still missing before it can go live. This is the first one.').replace('%1', String(blocking.length));
    setNotice({
      // What isn't about one field is said below the form, where nobody looks
      text: first.field === undefined ? `${text} ${first.text}` : text,
      error: true,
      gaps: blocking.length,
      action: blocking.length > 1 ? { label: t('Show all'), run: () => setSide('issues') } : undefined,
    });
  };
  useEffect(() => {
    const [first] = refused;
    if (first && blocking.length > 0) {
      showMissing();
    } else if (first) {
      // Without the permission to edit, there is no list of gaps
      const step = first.step_key !== null && findStep(graph, first.step_key) ? first.step_key : null;
      const text = withTitles(first.message, (key) => (findStep(graph, key) ? titleOf(key) : null));
      select(step === null ? [] : [step], true);
      setNotice({ text: step === null || text.includes(titleOf(step)) ? text : `${titleOf(step)}: ${text}`, error: true });
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [refused]);
  /** A condition nobody can check would only get a guess. */
  const test = (both = false): void => {
    const wrong = all.find((i) => i.isCheck);
    if (wrong) {
      attention.askForAll();
      jump(wrong.step, wrong.place, wrong.field);
      setNotice({ text: `${t('There was no test.')} ${wrong.text}`, error: true, gaps: blocking.length });
    } else {
      void testing.run(both);
    }
  };
  /** @param isSure whatever the last test said */
  const goLive = (isSure = false): void => {
    const unchecked = all.filter((i) => i.todo !== undefined);
    const last = result !== null && typeof result !== 'string' ? verdictOf(result) : null;
    if (blocking.length > 0) {
      showMissing();
    } else if (last?.level === 'problem' && !isSure) {
      setQuestion({
        title: t('The last test found a problem'),
        text: last.headline,
        choices: [
          { label: t('Show the test'), run: () => setSide('test') },
          { label: isOn ? t('Apply the changes anyway') : t('Turn it on anyway'), look: 'primary', run: () => goLive(true) },
        ],
      });
    } else if (unchecked.length > 0) {
      setQuestion({
        title: t('Did you check these?'),
        text: (
          <ul className="wfe-points">
            {unchecked.map((i) => (
              <li key={i.todo}>{i.step ? `${titleOf(i.step)}: ${i.text}` : i.text}</li>
            ))}
          </ul>
        ),
        choices: [
          { label: t('Check them first'), run: () => setSide('issues') },
          { label: isOn ? t('Yes, apply the changes') : t('Yes, turn it on'), look: 'primary', run: () => (change((d) => ({ ...d, todo: [] })), void live.goLive(isOn)) },
        ],
      });
    } else {
      void live.goLive(isOn);
    }
  };
  const discard = async (): Promise<void> => {
    setBusy(true);
    try {
      // What was typed a moment ago would otherwise be saved after this and become a draft again
      await saving.flush();
      const answer = await saving.ask((stored, seen) => api.discardDraft(stored, seen));
      if (answer === null) {
        return;
      }
      if (!answer.ok || !answer.workflow) {
        setNotice({ text: answer.error || sorry(), error: true });
        return;
      }
      const old = await versionDoc(answer.workflow.version);
      saving.adopt(old, answer.workflow);
      change(() => old);
      setNotice({ text: t('Your changes are gone. This is what is live.'), undo: true });
    } catch {
      setNotice({ text: sorry(), error: true });
    } finally {
      setBusy(false);
    }
  };
  useStoredTodo(id, history.doc.todo ?? []);
  useKeptUnsaved(id, history.doc, saving, readOnly || template !== null);
  useEffect(() => {
    if (unsaved) {
      change(() => unsaved.doc);
      setNotice({ text: t('Your changes that weren’t saved are back.'), undo: true });
    }
  }, [unsaved, change, setNotice]);
  const { conflict } = saving;
  useEffect(() => {
    if (conflict !== null) {
      setProposal(null);
      setVersion(null);
      setNotice(null); // it may be about the last decision
      setSide('conflict');
    }
  }, [conflict, setNotice]);
  /** @param choice null takes the version of the other person */
  const decide = (choice: Doc | null, text: string): void => {
    if (conflict !== null) {
      setVersion(null);
      setSide(null);
      // First theirs, then the choice: Undo leads to what was given up
      change((d) => ({ ...conflict.theirs, todo: d.todo }));
      if (choice !== null) {
        change(() => choice);
      }
      saving.adopt(conflict.theirs, conflict.state);
      setNotice({ text, undo: true });
    }
  };
  /** The server names a step by its title or key. Otherwise it can only be about the step that changed. */
  const refusedStep = ({ step, text }: Refusal): string | null => {
    const names = [...text.matchAll(/["“„«]([^"“”„«»]+)["“”»]/g)].map(([, name]) => name);
    const named = step ?? history.doc.graph.nodes.find((n) => names.includes(n.id) || names.includes(titleOf(n.id)))?.id;
    const rows = changeRows(saving.base(), history.doc, config).filter((row) => row.kind !== 'removed');
    return named ?? (rows.length === 1 && rows[0].id !== SETTINGS ? rows[0].id : null);
  };
  useEffect(() => {
    const { edit } = mounted.endpoints;
    if (id > 0 && workflow.id !== id && edit) {
      window.history.replaceState(null, '', `${edit.replace(/\/?$/, '/')}workflow_id/${id}/`);
    }
  }, [id, workflow.id, mounted.endpoints]);

  // ---- testing and runs ---------------------------------------------------
  const { path } = shownRun;
  // Why a run did nothing is said by its start
  const isExplained = useRef(false);
  useEffect(() => {
    if (mounted.executionId !== null && path?.status === 'skipped' && !isExplained.current) {
      isExplained.current = true;
      select([START], true);
    }
  }, [mounted.executionId, path, select]);
  const startRun = async (record: RecentRecord | null): Promise<void> => {
    if ((await shownRun.start(id, record)) && waiting && saved) {
      await showVersion(saved.version); // what runs, not what somebody is working on
    }
  };
  const leaveRun = (): void => {
    shownRun.leave();
    setVersion(null);
    setSide((s) => (s === 'step' ? null : s));
  };
  const changes = useMemo(() => (proposal ? compare(history.doc, proposal) : null), [proposal, history.doc]);
  const versionRows = useMemo(() => (version?.before ? changeRows(version.before, version.doc, config) : null), [version, config]);
  const overlay = useMemo(() => {
    if (changes !== null) {
      return overlayOfChanges(changes);
    }
    if (path !== null) {
      return overlayOfRun(path, graph);
    }
    if (version?.before) {
      return overlayOfChanges(compare(version.before, version.doc));
    }
    return side === 'test' && result !== null && typeof result !== 'string' ? overlayOfTest(result, graph) : null;
  }, [changes, path, version, side, result, graph]);

  /** Addresses that come along with a workflow. @param known what the merchant wrote */
  const foreign = (made: Doc, known: string): string[] =>
    addressPoints(made, (step) => made.labels[step]?.title || describeStep(findStep(made.graph, step)?.data.step ?? { type: 'stop' }, config).title, known);

  // ---- describe it in your own words --------------------------------------
  const draft = (answer: DraftAnswer, asked: string): void => {
    try {
      const made = docOf(answer.workflow, mounted);
      made.triggerSuggestion = answer.triggerSuggestion;
      const { meta: own, labels, notes, todo = [] } = history.doc;
      const points = [...answer.openPoints, ...foreign(made, asked + JSON.stringify(history.doc.graph.nodes))];
      setVersion(null);
      if (hasTrigger(history.doc)) {
        setUpdateNames(true);
        // Own names and notes stay, unless the answer has other ones
        setProposal({ ...made, todo: [...new Set([...todo, ...points])], labels: { ...labels, ...made.labels }, notes: made.notes.length > 0 ? made.notes : keepNotes(notes, history.doc.graph, made.graph), meta: { ...made.meta, name: made.meta.name || own.name, websiteIds: own.websiteIds, status: own.status } });
        setSelected([]);
      } else {
        change((d) => ({ ...made, todo: points, meta: { ...made.meta, websiteIds: d.meta.websiteIds, status: d.meta.status } }));
      }
      setRemarks({ summary: answer.summary, openPoints: points, setupNotes: answer.setupNotes });
      setSide('assistant');
    } catch {
      setNotice({ text: sorry(), error: true });
    }
  };
  const useProposal = (): void => {
    if (proposal) {
      change(() => proposal);
      discardProposal();
      setNotice({ text: t('The suggestion is in your workflow now.'), undo: true });
    }
  };
  const discardProposal = (): void => {
    setProposal(null);
    setRemarks(null);
  };

  // ---- versions -----------------------------------------------------------
  const versionDoc = async (number: number): Promise<Doc> => {
    const old = docOf(await api.version(id, number), mounted);
    const { triggerType, triggerRef, websiteIds } = old.meta;
    if (triggerType === 'schedule' && !hasScheduleText(triggerRef)) {
      // Its schedule is said in words, too
      await api.schedule(triggerRef, websiteIds).then((answer) => setScheduleText(triggerRef, answer.description || t('On a schedule')), () => undefined);
    }
    return old;
  };
  /** The last version, to say what isn't live yet. */
  const [applied, setApplied] = useState<{ number: number; doc: Doc } | null>(null);
  const number = saved?.version ?? 0;
  const hasNews = number > 0 && (saved?.hasDraft === true || saving.phase !== 'saved');
  useEffect(() => {
    if (side === 'versions' && hasNews && applied?.number !== number) {
      versionDoc(number).then((old) => setApplied({ number, doc: old }), () => undefined);
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [side, hasNews, number]);
  const unapplied = useMemo(() => (hasNews && applied?.number === number ? changeRows(applied.doc, history.doc, config) : []), [hasNews, applied, number, history.doc, config]);
  /** Back to what somebody left there. What is there now becomes a former draft. */
  const useDraft = async (draft: DraftRow): Promise<void> => {
    setBusy(true);
    try {
      if (!(await saving.flush())) {
        return; // The page says why
      }
      const answer = await saving.ask((stored) => api.restoreDraft(stored, draft.id));
      if (answer !== null && !answer.ok) {
        setNotice({ text: answer.error || answer.messages[0]?.message || sorry(), error: true });
      } else if (answer !== null) {
        const now = await api.current(id);
        saving.adopt(now.doc, now.state);
        change(() => now.doc);
        setNotice({ text: t('The draft is back.'), undo: true });
      }
    } catch {
      setNotice({ text: sorry(), error: true });
    } finally {
      setBusy(false);
    }
  };
  const askForDraft = (draft: DraftRow): void =>
    setQuestion({
      title: t('Use this draft again?'),
      text: (
        <>
          <p>{draft.summary}</p>
          <p>{t('What you have now stays in the history as a draft.')}</p>
        </>
      ),
      choices: [{ label: t('Cancel') }, { label: t('Use it'), look: 'primary', run: () => void useDraft(draft) }],
    });
  /** @param before the version it is compared with */
  const showVersion = async (number: number | null, before: number | null = null): Promise<void> => {
    if (number === null) {
      setVersion(null);
      return;
    }
    try {
      const [shown, older] = await Promise.all([versionDoc(number), before === null ? null : versionDoc(before)]);
      setVersion({ number, doc: shown, before: older });
      setSelected([]);
    } catch {
      setNotice({ text: t('This version couldn’t be loaded.'), error: true });
    }
  };
  /** An older version goes live as soon as the page shows it. */
  const [goesLive, setGoesLive] = useState(false);
  useEffect(() => {
    if (goesLive) {
      setGoesLive(false);
      goLive();
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [goesLive]);
  const restore = (): void => {
    if (!version) {
      return;
    }
    const { doc: old, number } = version;
    const rows = changeRows(history.doc, old, config);
    const takeOver = (makeLive: boolean): void => {
      setVersion(null);
      setSide(null);
      change(() => old);
      if (makeLive) {
        setGoesLive(true);
      } else {
        setNotice({ text: isOn ? t('You’re editing version %1. It isn’t live yet.').replace('%1', String(number)) : t('You’re editing version %1.').replace('%1', String(number)), undo: true });
      }
    };
    setQuestion({
      title: t('Use version %1 again?').replace('%1', String(number)),
      text:
        rows.length === 0 ? (
          t('It’s the same as what you have now.')
        ) : (
          <>
            <p>{t('This changes, compared with now:')}</p>
            <ChangeList rows={rows} />
          </>
        ),
      choices: [
        { label: t('Cancel') },
        { label: isOn ? t('Only edit it') : t('Use it'), look: isOn ? undefined : 'primary', run: () => takeOver(false) },
        ...(isOn && grants.enable ? [{ label: t('Make it live'), look: 'primary' as const, run: () => takeOver(true) }] : []),
      ],
    });
  };

  // ---- keyboard, clipboard and the menu on a right click ------------------
  const addAt = (point: Point): void => {
    const anchor = pointElement(point);
    if (anchor) {
      setAdding({ point, anchor });
    }
  };
  useKeyboard({
    ...steps, graph, selected, locked, form: side === 'step', select, close, edit, add: addAt,
    undo, redo, find: () => setSearch({}), save: () => void saving.flush(), help: () => setHelp(true),
  });
  const help: Command = { label: t('Keyboard shortcuts'), icon: 'keyboard', keys: '?', run: () => setHelp(true) };
  const openMenu = (target: MenuTarget, at: { x: number; y: number }): void => {
    const id = 'id' in target ? target.id : START;
    const ids = selected.includes(id) ? selected.filter((s) => s !== START) : [id];
    if (id !== START && !selected.includes(id)) {
      select(ids, side === 'step');
    }
    setMenu({ at, ...contextMenu(target, ids, { graph, locked, steps, titleOf, select, edit, addAt, help }) });
  };

  // ---- the page -----------------------------------------------------------
  const copied = adding && steps.stored();
  const pasteHere = copied ? { why: steps.whyNotPaste(copied)(adding.point) } : undefined;
  const blockedHere = useCallback((key: string) => (adding ? blockedAt(key, adding.point) : undefined), [adding, blockedAt]);
  const copyWorkflow = async (): Promise<void> => {
    if (readOnly || (await saving.flush())) {
      saving.giveUp();
      api.duplicate(id);
    } else {
      setNotice({ text: t('There’s no copy, because your last changes aren’t saved.'), error: true });
    }
  };
  const saveAsFile = (): void => {
    download(meta.name, toFile(doc, workflow));
    const addresses = addressesOf(doc);
    setNotice({
      text:
        addresses.length === 0
          ? t('Saved as a file. Passwords and keys are not in it.')
          : t('Saved as a file. Whoever gets it can read these addresses: %1').replace('%1', addresses.slice(0, 3).join(', ') + (addresses.length > 3 ? ' …' : '')),
    });
  };
  const openFile = async (text: string): Promise<string> => {
    const answer = await api.importFile(text);
    if (!answer.url) {
      return answer.error || sorry();
    }
    saving.giveUp();
    window.location.assign(answer.url);
    return '';
  };
  const commands: Command[] = [];
  if (isOn && grants.run && endpoints.runNow && mounted.executionId === null && !api.testExample(doc)) {
    commands.push({ label: t('Run now'), icon: 'bolt', run: () => setSide('run') });
  }
  if (id > 0 && showRuns) {
    commands.push({ ...showRuns, icon: 'clock' });
  }
  if (id > 0 && endpoints.versions) {
    commands.push({ label: t('Version history'), icon: 'history', run: () => setSide('versions') });
  }
  if (config.workflowOptions.websites.filter((o) => Number(o.value) > 0).length > 1 || meta.websiteIds.length > 0) {
    commands.push({ label: t('Settings'), icon: 'settings', run: () => setSide('settings') });
  }
  if (grants.manage && endpoints.duplicate && id > 0) {
    commands.push({ label: t('Duplicate workflow'), icon: 'copy', run: () => void copyWorkflow() });
  }
  if (graph.nodes.length > 0) {
    commands.push({ label: t('Save as file'), icon: 'box', run: saveAsFile });
  }
  const more: Command[] = [help];
  if (endpoints.help) {
    more.push({ label: t('How workflows work'), icon: 'help', run: () => window.open(endpoints.help, '_blank') });
  }
  const drastic: Command[] = [];
  if (!locked && isOn && waiting && saved && saved.version > 0) {
    drastic.push({ label: t('Discard changes'), icon: 'undo', disabled: busy, run: () => void discard() });
  }
  if (live.state === 'trial' && grants.enable) {
    drastic.push({ label: t('Stop the trial run'), icon: 'stop', run: () => void live.turnOff() });
  }
  if (grants.manage && endpoints.delete && id > 0 && mounted.executionId === null) {
    drastic.push({
      label: t('Delete workflow'),
      icon: 'trash',
      danger: true,
      run: () =>
        setQuestion({
          title: t('Delete “%1”?').replace('%1', saved?.name || meta.name),
          text: t('Its versions are deleted, too, and runs that aren’t over are canceled. What it did stays in the list of runs. You can’t undo this.'),
          choices: [
            { label: t('Keep it') },
            {
              label: t('Delete workflow'),
              look: 'danger',
              run: () => {
                saving.giveUp();
                api.remove(id);
              },
            },
          ],
        }),
    });
  }

  const allWorkflows = endpoints.list ? { url: endpoints.list, label: t('All workflows') } : undefined;
  const setupOpen = preview !== null && side === null && !stepsOnly;
  const back = mounted.executionId !== null && endpoints.runDetails
    ? { url: endpoints.runDetails, label: t('Back to the run') }
    : preview && endpoints.templates
      ? { url: endpoints.templates, label: t('Back to templates') }
      : allWorkflows;
  if (!readOnly && (!hasTrigger(doc) || choosingTrigger)) {
    return (
      <div className="wfe wfe-editor" {...CLICKS}>
        <TopBar name={meta.name || t('New workflow')} back={allWorkflows} readOnly state={null} waiting={false} saving={null} issues={{ missing: 0, open: 0 }} commands={[]} testing={false} assisting={false} onRename={() => undefined} onIssues={() => undefined} />
        <div className="wfe-scroll">
          <TriggerPicker config={config} api={api} drafting={drafting} onPick={pickTrigger} onFile={openFile} onCancel={choosingTrigger ? () => setChoosingTrigger(false) : undefined} />
        </div>
      </div>
    );
  }

  const node = focus === null ? undefined : findStep(graph, focus);
  const ran = path !== null && overlay !== null && focus !== null ? <StepOutcome id={focus} path={path} overlay={overlay} /> : undefined;
  const changed = versionRows?.filter((row) => row.id === focus) ?? [];
  const outcome = ran ?? (changed.length > 0 ? <ChangeList rows={changed} /> : undefined);
  return (
    <div className={`wfe wfe-editor${side !== null || setupOpen ? ' has-panel' : ''}`} {...CLICKS}>
      <TopBar
        name={doc.meta.name}
        back={back}
        readOnly={locked}
        state={mounted.executionId === null && preview === null ? live.state : null}
        waiting={waiting}
        openRuns={live.state !== 'on' && live.state !== 'trial' && mounted.executionId === null && grants.enable ? { count: live.openRuns, ask: live.askAboutRuns } : undefined}
        saving={readOnly || preview || proposal ? null : saving}
        reviewing={proposal !== null}
        history={locked ? undefined : { ...history, undo, redo }}
        issues={{ missing: issues.filter((i) => i.blocking && !i.quiet).length, open: issues.filter((i) => !i.blocking && !i.quiet).length }}
        commands={preview || proposal ? [] : [commands, more, drastic]}
        testing={side === 'test'}
        onRename={(name) => change((d) => ({ ...d, meta: { ...d.meta, name } }))}
        onIssues={() => setSide('issues')}
        onAssist={endpoints.aiDraft && !readOnly && version === null && preview === null ? () => (side === 'assistant' ? close() : setSide('assistant')) : undefined}
        assisting={side === 'assistant'}
        first={
          // On the far side, so that no other button slides under the pointer when it goes
          !locked && isOn && waiting && grants.manage ? (
            <button type="button" className="wfe-button is-primary" disabled={busy || live.isBusy || saving.conflict !== null} onClick={() => goLive()}>
              {t('Apply changes')}
            </button>
          ) : undefined
        }
        onTest={canTest ? () => (side === 'test' ? close() : setSide('test')) : undefined}
      >
        {preview && (
          <button type="button" className="wfe-button" aria-expanded={setupOpen} onClick={() => {
            close();
            setStepsOnly(setupOpen);
          }}>
            {setupOpen ? t('View steps') : t('Show setup')}
          </button>
        )}
        {/* Always the same place. Turning off works whatever else is going on. */}
        {grants.enable && mounted.executionId === null && preview === null && (isOn || !locked || (readOnly && id > 0)) && (
          <button type="button" className={`wfe-button${isOn ? '' : ' is-primary'}`} disabled={live.isBusy || (!isOn && saving.conflict !== null)} onClick={() => (isOn ? void live.turnOff() : goLive())}>
            {isOn ? t('Turn off') : t('Turn on')}
          </button>
        )}
      </TopBar>
      {mounted.executionId === null && <PausedBanner config={mounted} api={api} isPaused={isPaused} onStart={() => setPaused(false)} />}
      {mounted.executionId === null && live.state === 'stopped' && <StoppedBanner config={mounted} />}
      {mounted.executionId === null && <RunsBanners live={live} config={mounted} />}
      {!readOnly && side !== 'conflict' && (
        <UnsavedBanner
          saving={saving}
          user={config.user}
          titleOf={(step) => (step === START ? t('Start') : titleOf(step))}
          stepOf={refusedStep}
          onCompare={() => setSide('conflict')}
          onShowStep={(step) => edit(step)}
          onBack={() => {
            change((d) => ({ ...saving.base(), todo: d.todo }));
            setNotice({ text: t('This is what was saved last.'), undo: true });
          }}
          onFile={saveAsFile}
        />
      )}
      {version !== null && !isWatching && <VersionBanner version={version.number} onLeave={() => setVersion(null)} />}
      {isWatching && (
        <WatchBanner
          id={shownRun.run?.id ?? 0}
          isWithoutChanges={version !== null}
          onShow={side === 'run' ? undefined : () => setSide('run')}
          onLeave={() => {
            leaveRun();
            setSide(null);
          }}
        />
      )}
      <RunBanner config={mounted} result={path?.result?.text} />
      {doc.graph.readOnly && <NewerBanner />}
      {proposal && side !== 'assistant' && (
        <div className="wfe-banner">
          <span>{t('You’re looking at a suggestion. Your workflow hasn’t changed yet.')}</span>
          <button type="button" className="wfe-link" onClick={() => setSide('assistant')}>
            {t('Show the changes')}
          </button>
          <button type="button" className="wfe-button is-primary" onClick={useProposal}>
            {t('Use this')}
          </button>
          <button type="button" className="wfe-button" onClick={discardProposal}>
            {t('Discard')}
          </button>
        </div>
      )}
      {drafting.isRunning && side !== 'assistant' && (
        <div className="wfe-banner">
          <span role="status">{t('The AI is working on your change. You can look around until it’s done.')}</span>
          <button type="button" className="wfe-button" onClick={drafting.cancel}>
            {t('Cancel')}
          </button>
        </div>
      )}
      <div className="wfe-main">
        {!locked && library && (
          <StepLibrary
            config={config}
            recordTypes={everywhere}
            blocked={blockedAt}
            onAdd={(key) => {
              steps.findPlace(key, (point) => add(key, point));
              setLibrary(!narrow);
            }}
            onDrop={(key, point) => {
              add(key, point);
              setLibrary(!narrow);
            }}
            onFind={(text) => setSearch({ text })}
            onHide={() => {
              if (!narrow) {
                localStorage.setItem(LIBRARY, 'hidden');
              }
              setLibrary(false);
            }}
          />
        )}
        <FlowCanvas
          key={version === null ? 'draft' : (version.number ?? 'other')}
          config={config}
          doc={doc}
          issues={issues}
          selected={selected}
          active={adding ? pointKey(adding.point) : null}
          overlay={overlay}
          readOnly={locked}
          templateView={preview && side === null ? (stepsOnly ? 'steps' : 'setup') : null}
          onSelect={select}
          onAdd={(point, anchor) => setAdding((a) => (a && pointKey(a.point) === pointKey(point) ? null : { point, anchor }))}
          whyNotMove={steps.whyNotMove}
          onMoveInto={(ids, point) => {
            const moved = moveSteps(graph, ids, point);
            if (moved) {
              setGraph(moved);
              if (!ids.every((id) => selected.includes(id))) {
                select(ids, side === 'step');
              }
            }
          }}
          onConnect={(point, target) => {
            const connected = keepingLoops(graph, connectTo(graph, point, target));
            if (connected) {
              setGraph(connected);
              select([target], side === 'step');
            }
          }}
          onMenu={openMenu}
          onDuplicate={(step) => steps.duplicate([step])}
          onRemove={(step) => steps.remove([step])}
          onNotes={(notes) => change((d) => ({ ...d, notes }))}
          onShowList={locked || library ? undefined : showList}
          choice={choice}
          onChoiceEnd={endChoice}
          search={search}
          onSearch={searchFor}
          onGoTo={(step) => select([step], side === 'step')}
        />
        <SecretStored.Provider value={shop.addSecret}>
          <Contain
            key={side === 'step' ? focus : side}
            fallback={
              <Panel title={t('This can’t be shown')} onClose={close}>
                <p className="wfe-panel__intro">{t('Something in this form doesn’t work. Your workflow is safe, and the other steps still open. The browser console tells developers more.')}</p>
              </Panel>
            }
          >
            {preview && template && setupOpen && (
              <SetupPanel
                template={template}
                answers={answers}
                config={config}
                onAnswer={(name, value) => setAnswers((a) => ({ ...a, [name]: value }))}
                onUse={() => {
                  api.template = { code: template.code, version: template.version, parameters: answers };
                  const todo = preview ? foreign(preview, JSON.stringify(answers)) : [];
                  change(() => preview && { ...preview, todo });
                  setSide(todo.length > 0 ? 'issues' : null);
                  setTemplate(null);
                  setNotice({ text: t('Here’s your workflow. Check the steps, test it, then turn it on.') });
                }}
              />
            )}
            {side === 'step' && focus === START && (
              <TriggerPanel
                doc={doc}
                config={config}
                api={api}
                variables={variables}
                issues={issues.filter((i) => i.step === null)}
                attention={attention}
                readOnly={locked}
                outcome={outcome}
                onRef={(ref) => change((d) => ({ ...d, meta: { ...d.meta, triggerRef: ref } }), 'schedule')}
                onConditions={(conditions) => change((d) => ({ ...d, conditions }), 'conditions')}
                onConfig={(startConfig, field) => change((d) => ({ ...d, startConfig, triggerSuggestion: undefined }), `start.${field}`)}
                onChangeTrigger={() => setChoosingTrigger(true)}
                onClose={close}
              />
            )}
            {side === 'step' && node && (
              <StepPanel
                key={node.id}
                doc={doc}
                node={node}
                described={describeStep(node.data.step, config)}
                config={config}
                variables={variables}
                issues={issues.filter((i) => i.step === node.id)}
                attention={attention}
                email={{ api, recent: catalog.recent, record: testing.record, onRecord: testing.setRecord }}
                readOnly={locked}
                outcome={outcome}
                titleOf={titleOf}
                onStep={(step, field) => change((d) => ({ ...d, graph: withStep(d.graph, node.id, step) }), `${node.id}.${field}`)}
                onGraph={(next) => setGraph(next)}
                onLabel={(label, field) => change((d) => ({ ...d, labels: { ...d.labels, [node.id]: label } }), `${node.id}.${field}`)}
                onRemove={() => steps.remove([node.id])}
                onDuplicate={() => steps.duplicate([node.id])}
                onDone={done}
                onClose={close}
              />
            )}
            {side === 'assistant' && (
              <AssistantPanel
                rename={aligned && aligned !== answerDoc ? {
                  enabled: updateNames,
                  set: setUpdateNames,
                  name: aligned.meta.name !== history.doc.meta.name ? aligned.meta.name : null,
                } : null}
                drafting={drafting}
                doc={history.doc}
                remarks={remarks}
                changes={changes}
                titleOf={(step) => (step === null || step === START ? t('Start') : titleOf(step))}
                oldTitleOf={(step) => {
                  const old = findStep(history.doc.graph, step)?.data.step;
                  return history.doc.labels[step]?.title || (old ? describeStep(old, config).title : step);
                }}
                issues={proposal === null && (remarks !== null || (doc.todo ?? []).length > 0) ? issues : []}
                detailsOf={(step) => (proposal ? detailsOf(history.doc, proposal, step, config) : [])}
                onShow={(step) => setSelected([step])}
                onJump={(step) => select([step ?? START], true)}
                onDone={done}
                onUse={useProposal}
                onDiscard={discardProposal}
                onClose={() => {
                  if (proposal === null) {
                    setRemarks(null);
                  }
                  close();
                }}
              />
            )}
            {side === 'test' && (
              <TestPanel workflowId={id} doc={doc} api={api} recent={catalog.recent} variables={catalog.variables} describe={describe} testing={testing} onRun={test} onSelect={(step) => setSelected([step])} onClose={close} />
            )}
            {side === 'run' && (
              <RunPanel
                doc={doc}
                api={api}
                recent={catalog.recent}
                tested={testing.record}
                waiting={waiting}
                shown={{ ...shownRun, leave: leaveRun }}
                overlay={overlay}
                order={readingOrder(graph)}
                describe={describe}
                onRun={(record) => void startRun(record)}
                onSelect={(step) => setSelected([step])}
                onClose={() => {
                  if (path === null || isOver(path.status)) {
                    leaveRun();
                  }
                  setSide(null);
                }}
              />
            )}
            {side === 'conflict' && conflict && (
              <ConflictPanel
                conflict={conflict}
                doc={history.doc}
                config={config}
                isShown={version !== null}
                onShow={(isShown) => setVersion(isShown ? { number: null, doc: conflict.theirs, before: conflict.base } : null)}
                onSelect={(step) => setSelected([step])}
                onDecide={decide}
                onClose={() => {
                  setVersion(null);
                  close();
                }}
              />
            )}
            {side === 'versions' && (
              <VersionsPanel
                api={api}
                workflowId={id}
                saved={saved}
                unapplied={unapplied}
                shown={version?.number ?? null}
                readOnly={readOnly}
                rows={versionRows}
                onShow={(number, before) => void showVersion(number, before)}
                onSelect={(step) => setSelected([step])}
                onRestore={restore}
                onDraft={endpoints.restore ? askForDraft : undefined}
                onClose={() => {
                  setVersion(null);
                  close();
                }}
              />
            )}
            {side === 'settings' && (
              <SettingsPanel doc={doc} config={config} readOnly={locked} onWebsites={(websiteIds) => change((d) => ({ ...d, meta: { ...d.meta, websiteIds } }))} onClose={close} />
            )}
            {side === 'issues' && (
              <IssuesPanel issues={all} isLive={isOn} fromElsewhere={mounted.todo !== undefined} titleOf={(step) => (step === null ? t('Start') : titleOf(step))} onJump={jump} onDone={done} onClose={close} />
            )}
          </Contain>
        </SecretStored.Provider>
        <NoticeBar notice={notice} onUndo={undo} onClose={() => setNotice(null)} />
      </div>
      {adding && (
        <StepMenu
          anchor={adding.anchor}
          config={config}
          recordTypes={recordTypes(loopsAt(graph, adding.point))}
          blocked={blockedHere}
          paste={pasteHere}
          onPick={(key) => add(key, adding.point)}
          onPaste={() => {
            setAdding(null);
            steps.paste(steps.stored(), adding.point);
          }}
          onClose={() => setAdding(null)}
        />
      )}
      {menu && <CommandMenu anchor={menu.at} label={t('Actions')} title={menu.title} commands={menu.commands} onClose={() => setMenu(null)} />}
      {isHelpOpen && <Shortcuts onClose={() => setHelp(false)} />}
      {question && <Ask key={question.title} question={question} onClose={() => setQuestion(null)} />}
    </div>
  );
}
