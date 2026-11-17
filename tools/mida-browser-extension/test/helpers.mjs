import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';
import { fileURLToPath } from 'node:url';

export const DIR = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
export const src = (f) => fs.readFileSync(path.join(DIR, f), 'utf8');

/** Load lib.js the way the browser does (a classic script setting globalThis.MidaLib). */
export function loadLib() {
  const ctx = { URL, console };
  vm.createContext(ctx);
  vm.runInContext(src('lib.js'), ctx, { filename: 'lib.js' });
  return ctx.MidaLib;
}

/** Element-like object: tagName, getAttribute, parentElement. */
export function el(tag, attrs = {}, parent = null) {
  return {
    tagName: tag.toUpperCase(),
    parentElement: parent,
    getAttribute: (k) => (Object.prototype.hasOwnProperty.call(attrs, k) ? attrs[k] : null),
  };
}

export const RV = 'online.realvidaseguros.pt';
export const PAGE = `https://${RV}/Agentes/Apolices.aspx`;
export const CTX = { pageUrl: PAGE, builtIn: [RV], hosts: [RV] };
