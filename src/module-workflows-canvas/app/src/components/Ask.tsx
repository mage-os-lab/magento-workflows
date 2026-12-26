/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { useEffect, useRef, type ReactNode } from 'react';

export interface Choice {
  label: string;
  look?: 'primary' | 'danger';
  /** Without it, the question just closes. */
  run?: () => void;
}

export interface Question {
  title: string;
  text: ReactNode;
  /** The harmless one first. */
  choices: Choice[];
}

/** A question whose buttons say what they do, like those of the workflow list. */
export function Ask({ question, onClose }: { question: Question; onClose: () => void }): JSX.Element {
  const dialog = useRef<HTMLDialogElement>(null);
  useEffect(() => dialog.current?.showModal(), []);
  return (
    <dialog ref={dialog} className="wfe wfe-dialog wfe-ask" aria-label={question.title} onClose={onClose}>
      <h2>{question.title}</h2>
      <div>{question.text}</div>
      <div className="wfe-foot">
        {question.choices.map(({ label, look, run }) => (
          <button
            key={label}
            type="button"
            className={`wfe-button${look ? ` is-${look}` : ''}`}
            onClick={() => {
              dialog.current?.close();
              run?.();
            }}
          >
            {label}
          </button>
        ))}
      </div>
    </dialog>
  );
}
