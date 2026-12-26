/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { useEffect } from 'react';
import type { MountConfig } from '../types';

const key = (id: number): string => `mageos-workflows-todo-${id}`;

/** What was left to look at when the page was closed. It isn't part of the workflow, so this browser keeps it. */
export function storedTodo(config: MountConfig): string[] {
  if (config.todo) {
    return config.todo;
  }
  try {
    const todo = JSON.parse(localStorage.getItem(key(config.workflow?.id ?? 0)) ?? '[]') as unknown;
    return Array.isArray(todo) ? todo.map(String) : [];
  } catch {
    return [];
  }
}

export function useStoredTodo(id: number, todo: readonly string[]): void {
  const text = JSON.stringify(todo);
  useEffect(() => {
    if (id > 0 && text !== '[]') {
      localStorage.setItem(key(id), text);
    } else {
      localStorage.removeItem(key(id));
    }
  }, [id, text]);
}
