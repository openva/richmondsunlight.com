const { test, expect } = require('@playwright/test');

// Your legislators (/your-legislators/). Looking up an address needs Open States, which the tests
// don't have (see page-checks.spec.js), so these are of the page around the form.

test('explains what delegates and senators are, and links to the official lookup', async ({ page }) => {
  await page.goto('/your-legislators/');
  await expect(page.locator('h1')).toHaveText('Your Legislators');
  for (const heading of ['Your delegate', 'Your state senator']) {
    await expect(page.locator('#content h2', { hasText: heading })).toHaveCount(1);
  }
  await expect(page.getByText(/the next election is on November \d+, \d{4}\./).first()).toBeVisible();
  await expect(page.locator('a[href="https://whosmy.vga.virginia.gov/"]').first()).toBeVisible();
  await expect(page.locator('meta[name="robots"]')).toHaveCount(0);
});

test('labels the address form for screen readers', async ({ page }) => {
  await page.goto('/your-legislators/');
  await expect(page.getByLabel('Street Address')).toBeVisible();
  await expect(page.getByLabel('City')).toBeVisible();
  await expect(page.getByLabel('ZIP')).toBeVisible();
});

test('keeps a lookup, with its address in the URL, out of search engines', async ({ page }) => {
  await page.goto('/your-legislators/?latitude=37.5407&longitude=-77.4360');
  await expect(page.locator('meta[name="robots"]')).toHaveAttribute('content', 'noindex');
  await expect(page.locator('link[rel="canonical"]')).toHaveAttribute('href', 'https://www.richmondsunlight.com/your-legislators/');
});
