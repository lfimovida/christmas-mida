// LF-100263 — o manifesto do Vite tem de ficar em public/build/manifest.json (onde o Laravel o lê).
// A verificação está inline no script `build` porque o stage `assets` do Dockerfile não copia scripts/.
import { test } from "node:test";
import assert from "node:assert/strict";
import { readFileSync, mkdirSync, writeFileSync } from "node:fs";
import { spawnSync } from "node:child_process";
import { join } from "node:path";
import { bundleDir } from "./bundleDir.mjs";

const pkg = JSON.parse(readFileSync("package.json", "utf8"));
const guard = pkg.scripts.build.split(" && ").slice(1).join(" && ");
const tmp = () => {
    const d = bundleDir("vb-"); // apaga-se sozinha à saída (bundleDir.mjs)
    mkdirSync(join(d, "public", "build", ".vite"), { recursive: true });
    return d;
};
const run = (cwd) => spawnSync(guard, { cwd, shell: true, encoding: "utf8" });

test("vite.config.js não usa manifest: true (escreveria em .vite/manifest.json)", () => {
    const cfg = readFileSync("vite.config.js", "utf8");
    assert.doesNotMatch(cfg, /manifest:\s*true/);
    assert.match(cfg, /manifest:\s*['"]manifest\.json['"]/);
});

test("o script build corre a verificação inline, sem ficheiros em scripts/", () => {
    assert.match(pkg.scripts.build, /^vite build && node -e /);
    assert.match(pkg.scripts.build, /public\/build\/manifest\.json/);
    assert.doesNotMatch(pkg.scripts.build, /scripts\//);
});

test("a verificação falha numa pasta de build sem manifest.json (só .vite/)", () => {
    const d = tmp();
    writeFileSync(join(d, "public", "build", ".vite", "manifest.json"), "{}");
    const r = run(d);
    assert.equal(r.status, 1);
    assert.match(r.stderr, /manifest\.json/);
});

test("a verificação passa com o manifest.json presente", () => {
    const d = tmp();
    writeFileSync(join(d, "public", "build", "manifest.json"), "{}");
    assert.equal(run(d).status, 0);
});
