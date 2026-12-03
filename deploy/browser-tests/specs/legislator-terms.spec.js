// Pages that show legislators as of a date, from the term they were serving then (people and
// terms), rather than the legacy representatives table, which has only each person's latest term.
// In the fixtures, Michael Jones (mjjones) was a delegate (District 77) until January 2026, and a
// senator (District 15) since.
const { test, expect } = require('@playwright/test');

test('a legislator’s page is about their current term', async ({ page }) => {
  await page.goto('/legislator/mjjones/');
  await expect(page.locator('h1')).toHaveText('Sen. Michael Jones (D-Richmond)');
  await expect(page.getByText('Left Office')).toHaveCount(0);
});

test('a vote lists each legislator as of the vote', async ({ page }) => {
  await page.goto('/bill/2025/sb1466/2519364/');
  await expect(page.getByRole('link', { name: 'Michael Jones (D-77)' })).toBeVisible();
});

test('the detailed list of legislators sorts names regardless of case', async ({ page }) => {
  await page.goto('/legislators/detailed/');
  const names = (await page.locator('#legislators tbody tr td:first-child').allInnerTexts()).map((s) => s.trim());
  const deeds = names.indexOf('Creigh Deeds');
  const desteph = names.indexOf('Bill DeSteph');
  expect(deeds).toBeGreaterThanOrEqual(0);
  expect(desteph).toBeGreaterThan(deeds);
});

test.describe('Voting records accept only a year', () => {
  for (const path of [
    '/vote-csv.php?shortname=aqaskew&year=2025%20OR%201%3D1',
    '/legislator-vote.php?shortname=aqaskew&year=2025%20OR%201%3D1',
  ]) {
    test(path, async ({ request }) => {
      const response = await request.get(path);
      expect(response.status()).toBe(404);
    });
  }

  test('a real year works', async ({ request }) => {
    const response = await request.get('/legislator/aqaskew/votes/2025.csv');
    expect(response.status()).toBe(200);
    expect(await response.text()).toContain('HB1600');
  });
});
