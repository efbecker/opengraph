// Copies/bundles third-party frontend libraries into public/assets/vendor so that
// OpenGraph works on isolated networks (no CDN at runtime).
import { build } from 'esbuild';
import { cpSync, mkdirSync, writeFileSync, readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const here = dirname(fileURLToPath(import.meta.url));
const out = resolve(here, '../../public/assets/vendor');
const nm = resolve(here, 'node_modules');
const pkgVersion = (p) => JSON.parse(readFileSync(`${nm}/${p}/package.json`, 'utf8')).version;

mkdirSync(`${out}/echarts`, { recursive: true });
mkdirSync(`${out}/gridstack`, { recursive: true });
mkdirSync(`${out}/codemirror`, { recursive: true });
mkdirSync(`${out}/qrcode`, { recursive: true });

cpSync(`${nm}/echarts/dist/echarts.min.js`, `${out}/echarts/echarts.min.js`);
cpSync(`${nm}/echarts/LICENSE`, `${out}/echarts/LICENSE`);
cpSync(`${nm}/gridstack/dist/gridstack-all.js`, `${out}/gridstack/gridstack-all.js`);
cpSync(`${nm}/gridstack/dist/gridstack.min.css`, `${out}/gridstack/gridstack.min.css`);
cpSync(`${nm}/gridstack/dist/gridstack-all.js.LICENSE.txt`, `${out}/gridstack/gridstack-all.js.LICENSE.txt`);
cpSync(`${nm}/gridstack/LICENSE`, `${out}/gridstack/LICENSE`);
// QR code for the 2FA (TOTP) enrolment screen; MIT licence header is kept in the file.
cpSync(`${nm}/qrcode-generator/dist/qrcode.mjs`, `${out}/qrcode/qrcode.mjs`);

const entry = `
import { EditorView, basicSetup } from 'codemirror';
import { EditorState } from '@codemirror/state';
import { keymap } from '@codemirror/view';
import { indentWithTab } from '@codemirror/commands';
import { html } from '@codemirror/lang-html';
import { css } from '@codemirror/lang-css';
import { javascript } from '@codemirror/lang-javascript';
import { oneDark } from '@codemirror/theme-one-dark';
export { EditorView, EditorState, basicSetup, keymap, indentWithTab, html, css, javascript, oneDark };
`;
await build({
  stdin: { contents: entry, resolveDir: here, loader: 'js' },
  bundle: true, minify: true, format: 'esm', target: 'es2020',
  outfile: `${out}/codemirror/codemirror.bundle.mjs`,
  legalComments: 'eof',
});

writeFileSync(`${out}/VERSIONS.json`, JSON.stringify({
  echarts: pkgVersion('echarts'),
  gridstack: pkgVersion('gridstack'),
  codemirror: pkgVersion('codemirror'),
  'qrcode-generator': pkgVersion('qrcode-generator'),
}, null, 2) + '\n');
console.log('vendor assets written to', out);
