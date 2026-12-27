/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { useEffect, useLayoutEffect, useState } from 'react';
import { ReactFlowProvider } from '@xyflow/react';
import { t } from '../i18n';
import { isReadOnly } from '../mapping';
import type { MountConfig } from '../types';
import { Contain } from './Contain';
import { Editor } from './Editor';

/**
 * Fills the page below the admin header. Who may only look, opens a run or has
 * a workflow from a newer version gets the same page without editing. The
 * controllers check the permissions again.
 */
export function CanvasApp({ config }: { config: MountConfig }): JSX.Element {
  const { place, narrow } = usePlace();
  useClosableMessages();
  const definition = config.workflow?.definition ?? null;
  if (config.workflow === null || definition === null) {
    return (
      <div className="wfe wfe-missing">
        <p>{t('This workflow doesn’t exist any more.')}</p>
        {config.endpoints.list && (
          <a className="wfe-link" href={config.endpoints.list}>
            {t('All workflows')}
          </a>
        )}
      </div>
    );
  }
  const readOnly = !config.grants.manage || config.executionId !== null || isReadOnly(definition.schema, config.knownSchemaVersion);
  return (
    <div className="wfe-page" style={place}>
      <ReactFlowProvider>
        <Contain fallback={<Crashed />}>
          <Editor config={config} workflow={config.workflow} readOnly={readOnly} narrow={narrow} />
        </Contain>
      </ReactFlowProvider>
    </div>
  );
}

function Crashed(): JSX.Element {
  return (
    <div className="wfe wfe-missing">
      <p>{t('Something went wrong, and the editor had to stop. Your changes up to a moment ago are saved.')}</p>
      <button type="button" className="wfe-button is-primary" onClick={() => window.location.reload()}>
        {t('Open it again')}
      </button>
    </div>
  );
}

/** So low that the header of the admin would take too much of it. */
const LOW = 600;
/** Below this width the step list opens over the canvas. Matches the wfe-page container query. */
const NARROW = 1180;

/** Messages of the page before, such as "This is the copy", would take room until somebody leaves. */
function useClosableMessages(): void {
  useEffect(() => {
    const buttons = [...document.querySelectorAll('#messages .message')].map((message) => {
      const button = document.createElement('button');
      button.type = 'button';
      button.className = 'wfe-closemessage';
      button.textContent = '×';
      button.setAttribute('aria-label', t('Close'));
      button.addEventListener('click', () => message.remove());
      message.append(button);
      return button;
    });
    return () => buttons.forEach((button) => button.remove());
  }, []);
}

/**
 * Below the header of the admin and its messages, wherever the theme puts
 * them, also after the page was scrolled. In low windows it covers the header.
 */
function usePlace(): { place: React.CSSProperties; narrow: boolean } {
  const [place, setPlace] = useState<React.CSSProperties>({});
  const [narrow, setNarrow] = useState(() => (document.querySelector('.page-content')?.clientWidth || window.innerWidth) <= NARROW);
  useLayoutEffect(() => {
    const measure = (): void => {
      const content = document.querySelector('.page-content')?.getBoundingClientRect();
      setNarrow((content?.width || window.innerWidth) <= NARROW);
      const messages = document.querySelector('#messages')?.getBoundingClientRect();
      if (content) {
        const top = Math.max(0, window.innerHeight < LOW ? 0 : content.top, messages?.height ? messages.bottom : 0);
        // A side panel (for example Mago) narrows the admin without resizing the browser.
        const right = Math.max(0, document.documentElement.clientWidth - Math.ceil(content.right));
        // Above the icons of the header (490) and below the menu of the admin (700)
        const zIndex = top < content.top ? 500 : undefined;
        setPlace((p) => (p.top === top && p.left === content.left && p.right === right && p.zIndex === zIndex ? p : { top, left: content.left, right, zIndex }));
      }
    };
    measure();
    window.addEventListener('resize', measure);
    window.addEventListener('scroll', measure, { passive: true });
    const observer = new ResizeObserver(measure);
    document.querySelectorAll('.page-header, .page-wrapper, .page-content, #messages').forEach((el) => observer.observe(el));
    return () => {
      window.removeEventListener('resize', measure);
      window.removeEventListener('scroll', measure);
      observer.disconnect();
    };
  }, []);
  return { place, narrow };
}
