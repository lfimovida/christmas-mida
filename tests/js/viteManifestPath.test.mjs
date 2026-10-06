// LF-100263 — o manifesto do Vite tem de ficar em public/build/manifest.json (onde o Laravel o lê).
import { test } from "node:test";
import assert from "node:assert/strict";
import { readFileSync, mkdtempSync, mkdirSync, writeFileSync } from "node:fs";
import { spawnSync } from "node:child_process";
import { tmpdir } from "node:os";
import { join } from "node:path";

const check = (dir) => spawnSync(process.execPath, ["scripts/check-vite-manifest.mjs", dir]);

test("vite.config.js não usa manifest: true (escreveria em .vite/manifest.json)", () => {
    const cfg = readFileSync("vite.config.js", "utf8");
    assert.doesNotMatch(cfg, /manifest:\s*true/);
    assert.match(cfg, /manifest:\s*['"]manifest\.json['"]/);
});

test("o script build corre a verificação do manifesto", () => {
    const pkg = JSON.parse(readFileSync("package.json", "utf8"));
    assert.match(pkg.scripts.build, /check-vite-manifest/);
});

test("a verificação falha numa pasta de build sem manifest.json (só .vite/)", () => {
    const dir = mkdtempSync(join(tmpdir(), "vb-"));
    mkdirSync(join(dir, ".vite"));
    writeFileSync(join(dir, ".vite", "manifest.json"), "{}");
    assert.equal(check(dir).status, 1);
});

test("a verificação passa com o manifest.json presente", () => {
    const dir = mkdtempSync(join(tmpdir(), "vb-"));
    writeFileSync(join(dir, "manifest.json"), "{}");
    assert.equal(check(dir).status, 0);
});
