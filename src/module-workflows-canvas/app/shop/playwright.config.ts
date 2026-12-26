/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { defineConfig, devices } from '@playwright/test';

/**
 * The whole chain in a real shop, see dev/tests/shop/README.md:
 * SHOP=<folder> npx playwright test -c shop/playwright.config.ts
 */
const url = process.env.BASE_URL ?? 'http://127.0.0.1:8082/';
const chromiumBin = process.env.PW_CHROMIUM_BIN || undefined;

export default defineConfig({
  testDir: '.',
  outputDir: '../test-results/shop',
  timeout: 300_000,
  workers: 1,
  reporter: 'line',
  reportSlowTests: null,
  webServer: process.env.SHOP_SERVER === 'false' ? undefined : {
    command: 'bash ../../../../dev/tests/shop/serve.sh "$SHOP"',
    url: `${url}rest/default/V1/directory/currency`,
    reuseExistingServer: false,
    gracefulShutdown: { signal: 'SIGTERM', timeout: 10_000 },
    timeout: 180_000,
  },
  use: {
    ...devices['Desktop Chrome'],
    viewport: { width: 1440, height: 900 },
    baseURL: url,
    actionTimeout: 20_000,
    navigationTimeout: 60_000,
    screenshot: 'only-on-failure',
    launchOptions: chromiumBin ? { executablePath: chromiumBin } : {},
  },
});
