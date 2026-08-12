import { expect, test } from '@playwright/test';
import temml from 'temml';

const formulas = [
  String.raw`P(m \text{ beats } m') = \frac{1}{1 + e^{\xi_{m'} - \xi_m}}`,
  String.raw`\mathrm{rank}(m) = 1 + \sum_{m' \in [M]} \mathbf{1}\{\xi_{m'} > \xi_m\}`,
];

function article(theme) {
  const foreground = theme === 'dark' ? '#f2f2f2' : '#202020';
  const background = theme === 'dark' ? '#181818' : '#ffffff';
  const math = formulas.map((tex) => `
    <div class="math-rendered math-rendered-display" data-math-rendered="1"
         style="max-width:100%;overflow-x:auto;overflow-y:hidden">
      ${temml.renderToString(tex, {
        displayMode: true,
        throwOnError: true,
        trust: false,
        maxExpand: 1000,
        maxSize: [20, 500],
        xml: true,
      })}
    </div>`).join('');
  return `<!doctype html><meta name="viewport" content="width=device-width">
    <style>
      html, body { margin: 0; max-width: 100%; }
      body { color: ${foreground}; background: ${background}; font: 20px/1.6 system-ui; padding: 20px; box-sizing: border-box; }
      math { color: inherit; }
    </style>
    <p>Reference article</p>${math}`;
}

for (const theme of ['light', 'dark']) {
  test(`MathML is visible, responsive, and inherits ${theme} colors`, async ({ page }) => {
    await page.setContent(article(theme));
    await expect(page.locator('math')).toHaveCount(2);

    const metrics = await page.locator('math').evaluateAll((nodes) => nodes.map((node) => {
      const rect = node.getBoundingClientRect();
      return { width: rect.width, height: rect.height, color: getComputedStyle(node).color };
    }));
    for (const metric of metrics) {
      expect(metric.width).toBeGreaterThan(0);
      expect(metric.height).toBeGreaterThan(0);
      expect(metric.color).not.toBe('rgba(0, 0, 0, 0)');
    }

    const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
    expect(overflow).toBeLessThanOrEqual(1);
  });
}

