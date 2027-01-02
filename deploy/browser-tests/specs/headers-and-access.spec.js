const { test, expect, devices } = require('@playwright/test');

// Response headers, and things that make pages easier to use: the search box's name, and the size
// of what's clicked or tapped, on a desktop and on a phone.

test('pages send one Cache-Control max-age, no unsafe-eval, and turn off X-XSS-Protection', async ({ request }) => {
  const response = await request.get('/bills/');
  const headers = response.headers();
  expect(headers['cache-control'].match(/(^|[ ,])max-age=/g)).toHaveLength(1);
  expect(headers['expires']).toBeTruthy();
  expect(headers['content-security-policy']).not.toContain('unsafe-eval');
  expect(headers['x-xss-protection']).toBe('0');
});

// How long Cloudflare may keep a page (s-maxage; see Page::display()): a week if it's about a time
// that's long over (before last year's session: SESSION_YEAR is 2025 here), or else 10 minutes.
// In the fixtures, William Mims (wcmims) left office in 2006, and Todd Gilbert (ctgilbert) in 2025.
test.describe('Cloudflare may keep', () => {
  const week = ['/legislator/wcmims/', '/video/bbpv/', '/video/2010/'];
  const tenMinutes = ['/legislator/aqaskew/', '/legislator/ctgilbert/', '/legislator/nobody-at-all/', '/video/fcmk/',
    '/video/2026/', '/video/', '/bills/subject/', '/bills/subject/guns/', '/bills/subject/guns/2024/'];
  for (const [paths, seconds, time] of [[week, 604800, 'a week'], [tenMinutes, 600, '10 minutes']]) {
    for (const path of paths) {
      test(`${path} for ${time}`, async ({ request }) => {
        const response = await request.get(path);
        expect(response.headers()['cache-control']).toContain(`s-maxage=${seconds},`);
      });
    }
  }
});

test('the search box is named', async ({ page }) => {
  await page.goto('/');
  await expect(page.getByRole('combobox', { name: 'Search' })).toHaveCount(1);
});

test('on a desktop, too, lists of links and form controls are at least 24 pixels tall', async ({ page }) => {
  const selectors = {
    '/legislators/': '.left_side li > a, .right_side li > a',
    '/places/': 'ul.place-list li > a',
    '/bills/': '#sidebar .box li > a',
    '/downloads/': 'ul.link-list li > a',
    '/search/?q=firearms': '#sidebar .search-options label, input[type="text"], input[type="submit"]',
  };
  for (const [path, selector] of Object.entries(selectors)) {
    await page.goto(path);
    const heights = await page.evaluate((s) => [...document.querySelectorAll(s)]
      .map((a) => a.getBoundingClientRect()).filter((r) => r.width > 0).map((r) => r.height), selector);
    expect(heights.length, path).toBeGreaterThan(0);
    for (const height of heights) {
      expect(height, path).toBeGreaterThanOrEqual(23.5);
    }
  }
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
