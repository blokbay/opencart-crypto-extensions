// Costruisce le estensioni OpenCart 4 "oltre il checkout" di Blokbay: file di lingua dai JSON in i18n/<estensione>/<lingua>.json
// (inglese originale + 15 traduzioni, stesse chiavi e stessi segnaposto) e zip installabili in dist/ (formato .ocmod.zip di OpenCart 4:
// file alla radice, nome dello zip = cartella dell'estensione).
// Uso: PATH=$HOME/.local/node/bin:$PATH node plugins/opencart-extra/tools/build.mjs [--check]
import { readFileSync, writeFileSync, mkdirSync, existsSync, rmSync, readdirSync, statSync, utimesSync } from 'node:fs';
import { join, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';
import { execFileSync } from 'node:child_process';

const base = join(dirname(fileURLToPath(import.meta.url)), '..');
export const LANGS = { en: 'en-gb', it: 'it-it', fr: 'fr-fr', de: 'de-de', es: 'es-es', pt: 'pt-br', ru: 'ru-ru', zh: 'zh-cn', ja: 'ja-jp', hi: 'hi-in', ko: 'ko-kr', tr: 'tr-tr', id: 'id-id', ar: 'ar', vi: 'vi-vn', pl: 'pl-pl' };
export const EXT = {
  subscriptions: { dir: 'blokbay_subscriptions', type: 'payment' },
  tickets: { dir: 'blokbay_tickets', type: 'module' },
  donations: { dir: 'blokbay_donations', type: 'module' }
};
const placeholders = (s) => (String(s).match(/%(\d+\$)?[sd%]/g) || []).filter((p) => p !== '%%').map((p) => p.replace(/^%\d+\$/, '%')).sort().join(',');
const php = (obj, title) => '<?php\n// ' + title + '\n' + Object.entries(obj).map(([k, v]) => `$_['${k}'] = '${String(v).replace(/\\/g, '\\\\').replace(/'/g, "\\'")}';`).join('\n') + '\n';

export function load(ext) {
  const out = {};
  for (const l of Object.keys(LANGS)) {
    const f = join(base, 'i18n', ext, l + '.json');
    if (existsSync(f)) out[l] = JSON.parse(readFileSync(f, 'utf8'));
  }
  return out;
}

export function problems(ext) {
  const all = load(ext); const en = all.en; const errs = [];
  for (const [l, t] of Object.entries(all)) {
    for (const area of ['admin', 'catalog']) {
      const a = Object.keys(en[area]).sort().join('|'); const b = Object.keys(t[area] || {}).sort().join('|');
      if (a !== b) errs.push(`${ext}/${l}/${area}: chiavi diverse dall'inglese`);
      for (const k of Object.keys(en[area])) {
        if (t[area] && k in t[area] && placeholders(en[area][k]) !== placeholders(t[area][k])) errs.push(`${ext}/${l}/${area}/${k}: segnaposto diversi`);
        if (t[area] && /\bunicorn\b/i.test(t[area][k] || '')) errs.push(`${ext}/${l}/${area}/${k}: nome vietato`);
      }
    }
  }
  return { errs, langs: Object.keys(all) };
}

function walk(d) { return readdirSync(d).flatMap((f) => { const p = join(d, f); return statSync(p).isDirectory() ? walk(p) : [p]; }); }

if (process.argv[1] === fileURLToPath(import.meta.url)) {
  const check = process.argv.includes('--check');
  let bad = 0;
  for (const [ext, cfg] of Object.entries(EXT)) {
    const { errs, langs } = problems(ext);
    for (const e of errs) { console.log('ERRORE ' + e); bad++; }
    if (check) { console.log(`${ext}: ${langs.length} lingue`); continue; }
    const root = join(base, 'oc4', cfg.dir); const all = load(ext);
    for (const area of ['admin', 'catalog']) rmSync(join(root, area, 'language'), { recursive: true, force: true });
    for (const [l, t] of Object.entries(all)) {
      for (const area of ['admin', 'catalog']) {
        const d = join(root, area, 'language', LANGS[l], cfg.type); mkdirSync(d, { recursive: true });
        writeFileSync(join(d, cfg.dir + '.php'), php(t[area], all.en.admin.heading_title || cfg.dir));
      }
    }
    mkdirSync(join(base, 'dist'), { recursive: true });
    const zip = join(base, 'dist', cfg.dir + '.ocmod.zip'); rmSync(zip, { force: true });
    const files = walk(root).map((f) => f.slice(root.length + 1)).sort();
    const t = new Date('2026-12-02T00:00:00Z');
    for (const f of files) utimesSync(join(root, f), t, t);
    execFileSync('zip', ['-X', '-q', zip, ...files], { cwd: root });
    console.log(`${cfg.dir}.ocmod.zip: ${files.length} file, ${langs.length} lingue`);
  }
  process.exit(bad ? 1 : 0);
}
