/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import '@xyflow/react/dist/style.css';
import './styles.css';
import { CanvasApp } from './components/CanvasApp';
import { setShopFormat } from './flow/formats';
import { setTimezone, setTranslations } from './i18n';
import { MOUNT_SELECTOR, readMountConfig } from './mountConfig';
import { setNumberStyle } from './numbers';

function mount(): void {
  const el = document.querySelector<HTMLElement>(MOUNT_SELECTOR);
  const config = readMountConfig(el);
  if (!el || !config) {
    return;
  }
  setTranslations(config.i18n);
  setTimezone(config.shop?.timezone);
  setShopFormat(config.shop);
  setNumberStyle(config.numbers, config.shop);
  // The editor has no scrollbar. The header of the admin keeps the room for one, so its icons don't jump.
  const root = document.documentElement;
  root.style.setProperty('--wfe-scrollbar', `${Math.max(0, window.innerWidth - root.getBoundingClientRect().width)}px`);
  createRoot(el).render(
    <StrictMode>
      <CanvasApp config={config} />
    </StrictMode>,
  );
}

if (document.readyState === 'loading') {
  document.addEventListener('DOMContentLoaded', mount, { once: true });
} else {
  mount();
}
