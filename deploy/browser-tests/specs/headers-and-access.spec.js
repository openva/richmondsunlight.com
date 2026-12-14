const { test, expect, devices } = require('@playwright/test');

// Response headers, and things that make pages easier to use: the search box's name, and the size
// of what's tapped on a phone.

test('pages send one Cache-Control max-age, no unsafe-eval, and turn off X-XSS-Protection', async ({ request }) => {
  const response = await request.get('/bills/');
  const headers = response.headers();
  expect(headers['cache-control'].match(/(^|[ ,])max-age=/g)).toHaveLength(1);
  expect(headers['expires']).toBeTruthy();
  expect(headers['content-security-policy']).not.toContain('unsafe-eval');
  expect(headers['x-xss-protection']).toBe('0');
});

test('the search box is named', async ({ page }) => {
  await page.goto('/');
  await expect(page.getByRole('searchbox', { name: 'Search' })).toHaveCount(1);
});

test.describe('On a phone', () => {
  const { defaultBrowserType, ...iPhone } = devices['iPhone 15'];
  test.use(iPhone);

  test('links that stand alone are at least 24 pixels tall', async ({ page }) => {
    for (const path of ['/bill/2026/hb176/', '/day/2026-01-26/']) {
      await page.goto(path);
      const heights = await page.evaluate(() => [...document.querySelectorAll(
        '#account a, #sidebar .box li > a, ul.tags li > a, #status-history td > a, ul.day-videos li > a, .day-meeting h3 > a, .video-timestamp'
      )].map((a) => a.getBoundingClientRect()).filter((r) => r.width > 0).map((r) => r.height));
      expect(heights.length).toBeGreaterThan(0);
      for (const height of heights) {
        expect(height).toBeGreaterThanOrEqual(23.5);
      }
    }
  });
});
