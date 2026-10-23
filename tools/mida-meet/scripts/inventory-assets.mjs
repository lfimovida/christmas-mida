#!/usr/bin/env node
// Inventory only; approval and copying of real assets remain separate operational decisions.
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { inventoryAssets } from '../lib/assets.js';

const worker = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const root = process.argv[2];
if (!root) throw Error('usage: inventory-assets.mjs APPROVED_ASSETS_DIR');
console.log(JSON.stringify(inventoryAssets(root, path.join(worker, 'node_modules/three')), null, 2));
