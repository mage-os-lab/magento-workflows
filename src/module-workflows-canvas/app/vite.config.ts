/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';
import { resolve } from 'node:path';

/**
 * One script and one style sheet with everything in them, in the folder Magento
 * serves files from. The admin loads nothing from other hosts, and nothing in
 * it needs eval, so it works with a strict Content Security Policy.
 */

/** The licenses of the libraries ask for it. After changes to package-lock.json run `npm run notices`. */
const banner = [
  '/*!',
  ' * Mage-OS Workflows canvas. Copyright (c) Mage-OS. Licensed under OSL-3.0.',
  ' * Bundles third-party libraries under MIT and ISC terms, including React',
  ' * and @xyflow/react. Attribution and full license texts:',
  ' * THIRD-PARTY-NOTICES.txt in the',
  ' * mage-os/workflows-canvas package root.',
  ' */',
].join('\n');

export default defineConfig({
  plugins: [react()],
  define: {
    'process.env.NODE_ENV': JSON.stringify('production'),
  },
  build: {
    outDir: resolve(__dirname, '../view/adminhtml/web/js/dist'),
    emptyOutDir: true,
    // The styles need newer browsers than this
    target: 'es2020',
    minify: 'esbuild',
    cssCodeSplit: false,
    lib: {
      entry: resolve(__dirname, 'src/index.tsx'),
      name: 'MageosWorkflowsCanvas',
      formats: ['iife'],
      fileName: () => 'canvas.js',
    },
    rollupOptions: {
      output: {
        banner,
        inlineDynamicImports: true,
        assetFileNames: 'canvas.[ext]',
      },
    },
  },
});
