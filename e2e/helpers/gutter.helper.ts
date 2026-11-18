import { Locator, Page, expect } from '@playwright/test';

/**
 * LF-100999 (#1205, LF-100865): num telemóvel o conteúdo não encosta às margens
 * do ecrã. Mede cada elemento visível de `items`: começa a ≥ `min` px da
 * esquerda e acaba a ≥ `min` px da direita. Mede SEM scrollIntoView (que faria
 * deslizar uma linha que transborda e a leria como dentro).
 */
export async function expectSideGutter(page: Page, items: Locator, min = 16): Promise<void> {
  const width = page.viewportSize()?.width ?? 0;
  expect(width, 'viewport conhecida').toBeGreaterThan(0);
  const boxes = await items.evaluateAll((els) =>
    els
      .map((el) => {
        const r = el.getBoundingClientRect();
        return { left: r.left, right: r.right, w: r.width, h: r.height, tag: el.tagName, cls: String(el.className).slice(0, 60) };
      })
      .filter((b) => b.w > 0 && b.h > 0),
  );
  expect(boxes.length, 'há conteúdo para medir').toBeGreaterThan(0);
  for (const b of boxes) {
    expect(b.left, `margem esquerda de <${b.tag} class="${b.cls}">`).toBeGreaterThanOrEqual(min - 0.5);
    expect(width - b.right, `margem direita de <${b.tag} class="${b.cls}">`).toBeGreaterThanOrEqual(min - 0.5);
  }
}
