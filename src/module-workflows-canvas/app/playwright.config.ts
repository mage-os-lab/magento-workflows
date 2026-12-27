/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { defineConfig, devices } from '@playwright/test';

/**
 * The editor in a real browser, without a shop: see e2e/page.ts.
 *
 * CI uses the installed Chromium and never runs `playwright install`. If its
 * version differs from the one @playwright/test wants, PW_CHROMIUM_BIN names
 * the executable.
 */
const address = `http://127.0.0.1:${process.env.PORT || 4173}`;
const chromiumBin = process.env.PW_CHROMIUM_BIN || undefined;

export default defineConfig({
  testDir: './e2e',
  timeout: 20_000,
  fullyParallel: true,
  workers: 4,
  reporter: 'line',
  webServer: {
    command: 'node e2e/server.mjs',
    url: `${address}/view/adminhtml/web/js/dist/canvas.js`,
    reuseExistingServer: !process.env.CI,
    timeout: 20_000,
  },
  use: {
    baseURL: address,
    actionTimeout: 5_000,
  },
  projects: [
    {
      name: 'chromium',
      use: {
        ...devices['Desktop Chrome'],
        launchOptions: chromiumBin ? { executablePath: chromiumBin } : {},
      },
    },
  ],
});
