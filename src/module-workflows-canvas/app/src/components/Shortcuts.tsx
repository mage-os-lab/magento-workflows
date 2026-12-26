/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { useEffect, useRef } from 'react';
import { t } from '../i18n';
import { keyLabel } from '../keys';
import { Icon } from './icons';

/** Everything that works without looking for a button. */
export function Shortcuts({ onClose }: { onClose: () => void }): JSX.Element {
  const dialog = useRef<HTMLDialogElement>(null);
  useEffect(() => {
    const opener = document.activeElement as HTMLElement | null;
    dialog.current?.showModal();
    return () => opener?.focus?.({ preventScroll: true });
  }, []);
  const drag = t('Drag');
  const wheel = t('Mouse wheel');
  const groups: Array<[string, Array<[string[], string]>]> = [
    [t('Go through the workflow'), [
      [['Up', 'Down', '←', '→'], t('To the next step')],
      [['Ctrl+F'], t('Find a step')],
      [['Enter'], t('Into the form of the step')],
      [['Escape'], t('Back to the step, then close the form')],
    ]],
    [t('Build'), [
      [['+'], t('Add a step after this one')],
      [['Alt+Up', 'Alt+Down'], t('Move the step up or down, also into other paths')],
      [['Delete'], t('Delete')],
      [['Ctrl+Z', 'Ctrl+Shift+Z'], t('Undo and redo')],
    ]],
    [t('Copy'), [
      [['Ctrl+C', 'Ctrl+X'], t('Copy or cut, also into another workflow')],
      [['Ctrl+V'], t('Paste after the selected step')],
      [['Ctrl+D'], t('Duplicate')],
    ]],
    [t('Several steps'), [
      [[`Shift+${t('Click')}`], t('Add a step to the selection')],
      [[`Shift+${drag}`], t('Draw a frame around steps')],
      [['Shift+Up', 'Shift+Down'], t('Select the next step, too')],
      [['Ctrl+A'], t('Select all steps')],
    ]],
    [t('View'), [
      [[drag, wheel], t('Move the view')],
      [[`Ctrl+${wheel}`], t('Zoom')],
      [['?'], t('Show this list')],
    ]],
  ];
  return (
    <dialog
      ref={dialog}
      className="wfe wfe-dialog"
      aria-label={t('Keyboard shortcuts')}
      onClose={onClose}
      // The second click of a double click on the button that opened it isn't meant for the background
      onClick={(e) => e.target === e.currentTarget && e.detail < 2 && dialog.current?.close()}
    >
      <header>
        <h2>{t('Keyboard shortcuts')}</h2>
        <button type="button" className="wfe-iconbutton" title={t('Close')} aria-label={t('Close')} onClick={() => dialog.current?.close()}>
          <Icon name="close" />
        </button>
      </header>
      <div className="wfe-shortcuts">
        {groups.map(([title, rows]) => (
          <section key={title}>
            <h3>{title}</h3>
            <dl>
              {rows.map(([keys, text]) => (
                <div key={text}>
                  <dt>
                    {keys.map((key) => (
                      <kbd key={key}>{keyLabel(key)}</kbd>
                    ))}
                  </dt>
                  <dd>{text}</dd>
                </div>
              ))}
            </dl>
          </section>
        ))}
      </div>
    </dialog>
  );
}
