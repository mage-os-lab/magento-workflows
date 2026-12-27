/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { useState, type ReactNode } from 'react';
import { plural, t } from '../i18n';
import type { MountConfig } from '../types';
import { sorry, type Api } from '../flow/api';
import { withTitles } from '../flow/issues';
import type { Live } from '../flow/useLive';
import type { Refusal, Saving } from '../flow/useSaving';
import { conflictText } from './Conflict';

function Banner({ isWarning = false, text, children }: { isWarning?: boolean; text: ReactNode; children?: ReactNode }): JSX.Element {
  return (
    <div className={`wfe-banner${isWarning ? ' is-warning' : ''}`} role={isWarning ? 'alert' : 'status'}>
      <span>{text}</span>
      {children}
    </div>
  );
}

const Button = ({ children, onClick }: { children: string; onClick: () => void }): JSX.Element => (
  <button type="button" className="wfe-button" onClick={onClick}>
    {children}
  </button>
);

/** Nothing starts at the moment, whatever this workflow says about itself. */
export function PausedBanner({ config, api, isPaused, onStart }: { config: MountConfig; api: Api; isPaused: boolean; onStart: () => void }): JSX.Element | null {
  const [text, setText] = useState(config.notices?.paused ?? '');
  if (text === '') {
    return null;
  }
  const start = async (): Promise<void> => {
    try {
      const answer = await api.pauseAll(false);
      if (answer.ok) {
        onStart();
      }
      setText(answer.message ?? answer.error ?? sorry());
    } catch {
      setText(sorry());
    }
  };
  return (
    <Banner isWarning={isPaused} text={text}>
      {isPaused ? config.grants.enable && config.endpoints.pauseAll && <Button onClick={() => void start()}>{t('Start them again')}</Button> : <Button onClick={() => setText('')}>{t('Close')}</Button>}
    </Banner>
  );
}

/** It turned itself off. */
export function StoppedBanner({ config }: { config: MountConfig }): JSX.Element {
  return (
    <Banner isWarning text={t('This workflow was turned off because its runs kept failing. Fix the cause, then turn it on again.')}>
      {config.endpoints.runs && (
        <a className="wfe-button" href={config.endpoints.runs}>
          {t('Show runs')}
        </a>
      )}
    </Banner>
  );
}

/** After new changes went live: what about the runs that started before? Stays until somebody decided. */
export function RunsBanners({ live, config }: { live: Live; config: MountConfig }): JSX.Element | null {
  const { left } = live;
  if (left === null) {
    return null;
  }
  const { going, retrying, following = 0, failed = 0, version } = left;
  return (
    <>
      {going > 0 && (
        <Banner text={following > 0
          ? plural(following, t('1 waiting run will check your published changes before continuing.'), t('%1 waiting runs will check your published changes before continuing.'))
            + ' ' + t('Changes before a wait cancel affected runs.')
            + (going > following ? ' ' + t('Other runs keep their original steps.') : '')
          : plural(going, t('Your changes are live for new runs. 1 run that already started goes on without them.'), t('Your changes are live for new runs. %1 runs that already started go on without them.'))}>
          {config.endpoints.runs && (
            <a className="wfe-link" href={config.endpoints.runs}>
              {going === 1 ? t('Show it') : t('Show them')}
            </a>
          )}
          <Button onClick={live.settle}>{going === 1 ? t('Let it finish') : t('Let them finish')}</Button>
          {config.grants.enable && <Button onClick={() => void live.cancelRuns(version)}>{going === 1 ? t('Cancel the run') : t('Cancel the runs')}</Button>}
        </Banner>
      )}
      {retrying + failed > 0 && config.grants.run && config.endpoints.retryNow && (
        <Banner text={failed > 0 ? plural(retrying + failed, t('1 run stopped with an error. Try it again right now, with your changes?'), t('%1 runs stopped with an error. Try them again right now, with your changes?')) : plural(retrying, t('1 run waits after an error. Try it again right now, with your changes?'), t('%1 runs wait after an error. Try them again right now, with your changes?'))}>
          <Button onClick={() => void live.retryRuns()}>{t('Try again now')}</Button>
          {going === 0 && <Button onClick={live.settle}>{t('Not now')}</Button>}
        </Banner>
      )}
    </>
  );
}

/** Changes the server doesn't have, and won't get by just trying again. */
export function UnsavedBanner({ saving, user, titleOf, stepOf, onCompare, onShowStep, onBack, onFile }: {
  saving: Saving;
  user?: string;
  titleOf: (id: string) => string;
  /** The step an answer of the server is about */
  stepOf: (refusal: Refusal) => string | null;
  onCompare: () => void;
  onShowStep: (id: string) => void;
  /** Back to what is saved */
  onBack: () => void;
  onFile: () => void;
}): JSX.Element | null {
  const { phase, conflict, refusal } = saving;
  if (conflict !== null) {
    return (
      <Banner isWarning text={`${conflictText(conflict, user)} ${t('Until you decide, nothing of yours is saved.')}`}>
        <Button onClick={onCompare}>{t('Compare and decide')}</Button>
      </Banner>
    );
  }
  if (phase === 'signedOut') {
    return (
      <Banner isWarning text={t('You were signed out. This window keeps your changes and saves them when you’re back.')}>
        <Button
          onClick={() => {
            saving.giveUp();
            window.location.reload();
          }}
        >
          {t('Sign in again')}
        </Button>
      </Banner>
    );
  }
  if (refusal === null) {
    return null;
  }
  if (refusal.status === 404) {
    return (
      <Banner isWarning text={t('This workflow was deleted in the meantime. If you still need it, save it as a file and open that again.')}>
        <Button onClick={onFile}>{t('Save as file')}</Button>
      </Banner>
    );
  }
  const step = stepOf(refusal);
  const text = withTitles(refusal.text, (key) => (key === step ? titleOf(key) : null));
  return (
    <Banner isWarning text={`${t('Not saved.')} ${step === null || text.includes(titleOf(step)) ? '' : `${titleOf(step)}: `}${text}`}>
      {step !== null && <Button onClick={() => onShowStep(step)}>{t('Go to the step')}</Button>}
      <Button onClick={onBack}>{t('Back to what is saved')}</Button>
    </Banner>
  );
}

/** @param version null for the version of somebody else */
export function VersionBanner({ version, onLeave }: { version: number | null; onLeave: () => void }): JSX.Element {
  return (
    <Banner text={version === null ? t('You’re looking at the other version.') : `${t('You’re looking at version')} ${version}.`}>
      <Button onClick={onLeave}>{t('Back to editing')}</Button>
    </Banner>
  );
}

/** A run that was started here goes on, and the picture shows its path. */
export function WatchBanner({ id, isWithoutChanges, onShow, onLeave }: { id: number; isWithoutChanges: boolean; onShow?: () => void; onLeave: () => void }): JSX.Element {
  return (
    <Banner text={`${t('You’re watching run #%1.').replace('%1', String(id))}${isWithoutChanges ? ` ${t('Your changes that aren’t live yet are not part of it.')}` : ''}`}>
      {onShow && <Button onClick={onShow}>{t('Show the run')}</Button>}
      <Button onClick={onLeave}>{t('Back to editing')}</Button>
    </Banner>
  );
}

/** Which run the picture shows, and what came out of it. */
export function RunBanner({ config, result }: { config: MountConfig; result?: string }): JSX.Element | null {
  const { run, endpoints } = config;
  if (!run) {
    return null;
  }
  const { label, url } = run.record;
  return (
    <Banner
      text={
        <>
          <strong>
            {t('Run')} #{run.id}
          </strong>
          {label !== '' && ' · '}
          {url === '' ? label : <a href={url}>{label}</a>}
          {[run.startedAt, result || run.status].filter(Boolean).map((part) => ` · ${part}`)}
        </>
      }
    >
      {endpoints.runDetails && (
        <a className="wfe-button" href={endpoints.runDetails}>
          {t('Show every detail')}
        </a>
      )}
    </Banner>
  );
}

export function NewerBanner(): JSX.Element {
  return <Banner isWarning text={t('This workflow was made with a newer version of the extension. Update the extension to edit it.')} />;
}
