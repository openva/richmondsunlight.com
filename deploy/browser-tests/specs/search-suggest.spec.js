const { test, expect } = require('@playwright/test');
const { AxeBuilder } = require('@axe-core/playwright');

// Suggestions as you type in a search box (js/search-suggest.js), and "Did you mean" on the search
// page. The bills are from search-fixtures.sql, and the legislators from basic-contents.sql.

test.describe('Search suggestions', () => {
  const box = (page) => page.locator('#search-box');
  const options = (page) => page.locator('#search').getByRole('option');

  test('a legislator is suggested in the header, and choosing one goes to their page', async ({ page }) => {
    await page.goto('/about/');
    await box(page).pressSequentially('deeds');
    await expect(options(page).first()).toHaveText(/^Sen\. Creigh Deeds .*Legislator$/);
    await expect(box(page)).toHaveAttribute('aria-expanded', 'true');

    await options(page).first().click();
    await expect(page).toHaveURL(/\/legislator\/rcdeeds\/$/);
  });

  test('the arrow keys and Enter choose one, and Escape closes the list', async ({ page }) => {
    await page.goto('/about/');
    await box(page).pressSequentially('hb990');
    await expect(options(page)).toHaveCount(5);
    await page.keyboard.press('ArrowUp');
    await expect(options(page).last()).toHaveAttribute('aria-selected', 'true');
    await page.keyboard.press('ArrowDown');
    await page.keyboard.press('ArrowDown');
    await expect(options(page).nth(1)).toHaveAttribute('aria-selected', 'true');
    await expect(box(page)).toHaveAttribute('aria-activedescendant', await options(page).nth(1).getAttribute('id'));

    await page.keyboard.press('Escape');
    await expect(options(page)).toHaveCount(0);
    await expect(box(page)).toHaveValue('hb990');

    await box(page).pressSequentially('1');
    await expect(options(page)).toHaveCount(1);
    await page.keyboard.press('ArrowDown');
    await page.keyboard.press('Enter');
    await expect(page).toHaveURL(/\/bill\/2025\/hb9901\/$/);
  });

  test('choosing a tag searches for it', async ({ page }) => {
    await page.goto('/about/');
    await box(page).pressSequentially('educ');
    await options(page).filter({ hasText: 'Search' }).first().click();
    await expect(page).toHaveURL(/\/search\/\?q=education/);
  });

  test('with none chosen, Enter searches for what was typed', async ({ page }) => {
    await page.goto('/about/');
    await box(page).pressSequentially('deeds');
    await expect(options(page).first()).toBeVisible();
    await page.keyboard.press('Enter');
    await expect(page).toHaveURL(/\/search\/\?q=deeds/);
  });

  test('the search page\'s own box has them too', async ({ page }) => {
    await page.goto('/search/');
    await page.locator('#content input.search').pressSequentially('surov');
    await expect(page.locator('#content').getByRole('option').first()).toContainText('Surovell');
  });

  test('the list, while open, is accessible', async ({ page }) => {
    await page.goto('/about/');
    await box(page).pressSequentially('educ');
    await expect(options(page).first()).toBeVisible();
    await page.keyboard.press('ArrowDown');
    const results = await new AxeBuilder({ page }).include('#search')
      .withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa']).analyze();
    expect(results.violations).toEqual([]);
  });

  test('they may be cached for an hour', async ({ request }) => {
    const response = await request.get('/search/suggest/?q=deeds');
    expect(response.headers()['cache-control']).toBe('public, max-age=3600');
    expect(response.headers()['set-cookie']).toBeUndefined();
  });
});

test.describe('Did you mean', () => {
  test('offers the same search, spelled correctly', async ({ page }) => {
    await page.goto('/search/?q=zorblatt&year=2025&in[]=bills');
    const link = page.locator('.did-you-mean a');
    await expect(link).toHaveText('zorblat');
    await link.click();
    await expect(page).toHaveURL(/q=zorblat&year=2025&in(%5B%5D|\[\])=bills/);
    await expect(page.locator('.results')).toContainText('HB9901');
    await expect(page.locator('.did-you-mean')).toHaveCount(0);
  });

  test('says nothing of a search that found nothing, but isn\'t like any word', async ({ page }) => {
    await page.goto('/search/?q=xylophonist');
    await expect(page.locator('.did-you-mean')).toHaveCount(0);
  });
});
