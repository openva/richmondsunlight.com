const { test, expect } = require('@playwright/test');

// How a bill becomes law (/about/how-a-bill-becomes-law/), with real bills at each step, from the
// most recent session that's over: 2025, in the fixtures (basic-contents.sql's sessions), whose
// SB839 (test-records.sql) was prefiled and failed in committee.

test('explains each step, with real bills', async ({ page }) => {
  await page.goto('/about/how-a-bill-becomes-law/');
  await expect(page.locator('h1')).toHaveText('How a Bill Becomes Law in Virginia');
  for (const id of ['introduced', 'committee', 'floor', 'other-chamber', 'governor', 'reconvened', 'law']) {
    await expect(page.locator(`h2#${id}`)).toHaveCount(1);
    await expect(page.locator(`.process-steps a[href="#${id}"]`)).toHaveCount(1);
  }
  await expect(page.locator('.process-tally')).toHaveText(/^Most bills don’t make it\. In 2025, legislators introduced \d+ bills\./);
  await expect(page.getByText('In 2025, the session ran from January 8 to February 22, and crossover was on February 4.')).toBeVisible();

  const examples = page.locator('.process-examples a');
  expect(await examples.count()).toBeGreaterThan(0);
  for (const href of await examples.evaluateAll((links) => links.map((a) => a.getAttribute('href')))) {
    expect(href).toMatch(/^\/bill\/2025\/[hs]b[0-9]+\/$/);
  }
  await expect(page.locator('.process-examples li', { hasText: '“Prefiled and ordered printed”' }).first()).toBeVisible();

  await expect(page.locator('link[rel="canonical"]')).toHaveAttribute('href', 'https://www.richmondsunlight.com/about/how-a-bill-becomes-law/');
  await expect(page.locator('a[href="https://law.lis.virginia.gov/constitution/article5/section6/"]')).toHaveCount(1);
});

test('is linked from the menu and the General Assembly page, and redirects without its slash', async ({ page, request }) => {
  await page.goto('/about/');
  await expect(page.locator('#nav a[href="/about/how-a-bill-becomes-law/"]')).toHaveCount(1);
  await expect(page.locator('#sidebar a[href="/about/how-a-bill-becomes-law/"], aside a[href="/about/how-a-bill-becomes-law/"]').first()).toBeAttached();

  const response = await request.get('/about/how-a-bill-becomes-law', { maxRedirects: 0 });
  expect(response.status()).toBe(301);
  expect(response.headers()['location']).toMatch(/\/about\/how-a-bill-becomes-law\/$/);
});
