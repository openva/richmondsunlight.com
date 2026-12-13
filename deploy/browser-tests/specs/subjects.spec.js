const { test, expect } = require('@playwright/test');

// Bills by subject (/bills/subject/), made of tags (see class.Subjects.php), and tags' pages for
// past years. In the fixtures (test-records.sql), HB2, SB2, and HB498 (2024) are tagged "firearms"
// or "gun," and there are bills about education in both 2024 and 2025, which is SESSION_YEAR.

test('/bills/subject/ lists the subjects, with how many bills each has', async ({ page }) => {
  await page.goto('/bills/subject/');
  await expect(page.locator('h1')).toHaveText('Bills by Subject');
  const guns = page.locator('table.subject-list tr', { has: page.locator('a[href="/bills/subject/guns/"]') });
  await expect(guns).toHaveCount(1);
  await expect(guns.locator('td').nth(2)).not.toHaveText('0');
});

test('the old topic page, a tag cloud, redirects to the subjects', async ({ request }) => {
  for (const path of ['/bills/topic/', '/bills/topic/2019/']) {
    const response = await request.get(path, { maxRedirects: 0 });
    expect(response.status()).toBe(301);
    expect(response.headers()['location']).toMatch(/\/bills\/subject\/$/);
  }
});

test('a subject’s page lists this session’s bills, and says what became of them', async ({ page }) => {
  await page.goto('/bills/subject/education/');
  await expect(page.locator('.subject-summary'))
    .toHaveText(/^In the 2025 session, legislators have introduced \d+ bills? about education and schools\. /);
  await expect(page.locator('table.bill-listing a[href^="/bill/2025/"]').first()).toBeVisible();
  await expect(page).toHaveTitle(/Virginia Education and Schools Bills, 2025 General Assembly/);
  await expect(page.locator('link[rel="canonical"]')).toHaveAttribute('href', 'https://www.richmondsunlight.com/bills/subject/education/');
});

test('a subject’s page for a past year lists that year’s bills, and links the other years', async ({ page }) => {
  await page.goto('/bills/subject/guns/2024/');
  await expect(page.locator('.subject-summary')).toHaveText(/^In 2024, legislators introduced 3 bills about guns\./);
  for (const number of ['hb2', 'sb2', 'hb498']) {
    await expect(page.locator(`table.bill-listing a[href="/bill/2024/${number}/"]`)).toHaveCount(1);
  }
  await expect(page.locator('.subject-years strong')).toHaveText('2024');
});

// No bill in the fixtures is about agriculture.
test('a subject with no bills yet this session says so', async ({ page }) => {
  await page.goto('/bills/subject/agriculture/');
  await expect(page.locator('.subject-summary')).toHaveText('No bills about agriculture have been introduced in the 2025 session yet.');
  await expect(page.locator('table.bill-listing')).toHaveCount(0);
});

test('this session’s page for a subject links to its past years', async ({ page }) => {
  await page.goto('/bills/subject/guns/');
  await expect(page.locator('.subject-years a[href="/bills/subject/guns/2024/"]')).toHaveCount(1);
});

test('subject URLs redirect to their one address, and unknown ones are 404s', async ({ request }) => {
  const thisYear = await request.get('/bills/subject/guns/2025/', { maxRedirects: 0 });
  expect(thisYear.status()).toBe(301);
  expect(thisYear.headers().location).toBe('https://www.richmondsunlight.com/bills/subject/guns/');

  const noSlash = await request.get('/bills/subject/guns', { maxRedirects: 0 });
  expect(noSlash.status()).toBe(301);
  expect(noSlash.headers().location).toMatch(/\/bills\/subject\/guns\/$/);

  expect((await request.get('/bills/subject/nope/')).status()).toBe(404);
  expect((await request.get('/bills/subject/guns/2010/')).status()).toBe(404);
  expect((await request.get('/bills/subject/guns/1999/')).status()).toBe(404);
});

test('a bill’s page links to its subjects', async ({ page }) => {
  await page.goto('/bill/2024/hb2/');
  await expect(page.locator('.bill-subjects a[href="/bills/subject/guns/2024/"]')).toHaveText('Guns');
});

test('this session’s list of bills links to the subjects', async ({ page }) => {
  await page.goto('/bills/');
  await expect(page.locator('#subjects a[href="/bills/subject/guns/"]')).toHaveText('Guns');
});

test.describe('Tags’ pages', () => {
  test('a past year’s bills with a tag are listed, with links to other years and its subject', async ({ page }) => {
    await page.goto('/bills/2024/tags/firearms/');
    await expect(page.locator('h1')).toContainText('2024 Bills Tagged with “Firearms”');
    await expect(page.locator('a[href="/bill/2024/hb2/"]').first()).toBeVisible();
    await expect(page.locator('.tag-years strong')).toHaveText('2024');
    await expect(page.locator('a[href="/bills/subject/guns/"]', { hasText: 'Guns' })).toHaveCount(1);
  });

  test('this session’s year redirects to the tag’s own page, and a year without it is a 404', async ({ request }) => {
    const thisYear = await request.get('/bills/2025/tags/firearms/', { maxRedirects: 0 });
    expect(thisYear.status()).toBe(301);
    expect(thisYear.headers().location).toBe('https://www.richmondsunlight.com/bills/tags/firearms/');
    expect((await request.get('/bills/2010/tags/firearms/')).status()).toBe(404);
    expect((await request.get('/bills/1990/tags/firearms/')).status()).toBe(404);
  });

  test('this session’s page for a tag links to the past years that have it', async ({ page }) => {
    await page.goto('/bills/tags/firearms/');
    await expect(page.locator('.tag-years a[href="/bills/2024/tags/firearms/"]')).toHaveCount(1);
  });
});
