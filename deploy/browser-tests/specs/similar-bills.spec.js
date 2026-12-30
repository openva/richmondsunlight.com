const { test, expect } = require('@playwright/test');

// The bills are from similar-bills-fixtures.sql.
test.describe('Similar bills from past years', () => {
  test('are listed on a bill\'s page, with what became of them', async ({ page }) => {
    await page.goto('/bill/2025/sb738/');

    const box = page.locator('#similar-bills');
    await expect(box.getByRole('heading', { name: 'Similar Bills from Past Years' })).toBeVisible();
    await expect(box.getByRole('listitem')).toHaveCount(1);
    await expect(box.getByRole('listitem')).toContainText('2024: SB28: School boards; powers and duties');
    await expect(box.getByRole('listitem')).toContainText('(Failed');
    await expect(box.getByRole('link', { name: 'SB28' })).toHaveAttribute('href', '/bill/2024/sb28/');
  });

  test('aren\'t mentioned on the page of a bill without any', async ({ page }) => {
    await page.goto('/bill/2025/hb41/');

    await expect(page.locator('#similar-bills')).toHaveCount(0);
  });
});
