import { rm, writeFile } from 'node:fs/promises';
import { build } from 'esbuild';

// esbuild's JS API in the pinned toolchain has no emptyOutdir option.
// Empty the generated-only outdir before every split build for the same contract.
await rm('assets/build', { recursive: true, force: true });

const result = await build({
  entryPoints: {
    'point-picker': 'assets/src/index.js',
    checkout: 'assets/src/checkout/runtime/index.js',
    admin: 'assets/src/admin/runtime/index.js',
    'warehouse-setup': 'assets/src/admin/onboarding/warehouse/index.js',
    'merchant-dropoff': 'assets/src/point-picker/merchant/dropoff-widget.js',
  },
  bundle: true,
  format: 'esm',
  splitting: true,
  minify: true,
  target: ['es2019'],
  outdir: 'assets/build',
  entryNames: '[name]',
  chunkNames: 'chunks/[name]-[hash]',
  metafile: true,
});

// The merchant order screen must also work on WordPress 6.2, whose script
// loader cannot reliably preserve module attributes supplied as script data.
// Bundle that entry as one classic IIFE so it has no runtime chunk imports.
const merchantResult = await build({
  entryPoints: {
    merchant: 'assets/src/merchant/runtime/index.js',
  },
  bundle: true,
  format: 'iife',
  minify: true,
  target: ['es2019'],
  outdir: 'assets/build',
  entryNames: '[name]',
  metafile: true,
});

const files = Object.entries({ ...result.metafile.outputs, ...merchantResult.metafile.outputs })
  .filter(([file, output]) => output.entryPoint || file.endsWith('.css'))
  .map(([file, output]) => ({
    file: file.replace(/^assets\/build\//, ''),
    entry: output.entryPoint || null,
    bytes: output.bytes,
  }))
  .sort((left, right) => left.file.localeCompare(right.file));

await writeFile(
  'assets/build/manifest.json',
  `${JSON.stringify({ schema_version: 1, files }, null, 2)}\n`,
  { mode: 0o644 },
);
