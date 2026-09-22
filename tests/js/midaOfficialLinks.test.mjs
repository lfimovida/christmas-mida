import { test } from "node:test";
import assert from "node:assert/strict";
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";

const ROOT = join(dirname(fileURLToPath(import.meta.url)), "..", "..");

test("links das respostas abrem isolados num novo separador", () => {
    const source = readFileSync(
        join(ROOT, "resources", "js", "Components", "Mida", "MidaMessage.jsx"),
        "utf8",
    );

    assert.match(source, /target="_blank"/);
    assert.match(source, /rel="noopener noreferrer"/);
});
