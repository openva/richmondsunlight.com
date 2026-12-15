const { test, expect } = require('@playwright/test');

// HB 41's news articles are in deploy/mysql/news-card-fixtures.sql; the day page's, in
// day-page-fixtures.sql.
const bill = '/bill/2025/hb41/';

// What's at the middle of an element: what a click there would reach.
const elementAtMiddleOf = (locator) => locator.evaluate((element) => {
  element.scrollIntoView({ block: 'center' });
  const box = element.getBoundingClientRect();
  const found = document.elementFromPoint(box.left + box.width / 2, box.top + box.height / 2);
  return found ? found.closest('a')?.getAttribute('href') ?? found.tagName : null;
});

test.describe('News articles on a bill’s page', () => {
  test('show the most recent four as cards, and list the rest', async ({ page }) => {
    await page.goto(bill);

    const cards = page.locator('ul.news-cards > li.news-card');
    await expect(cards).toHaveCount(4);
    await expect(page.locator('ul.news-more > li')).toHaveCount(1);
    await expect(page.locator('ul.news-more a')).toHaveAttribute('href', 'https://example.com/news/hb41-preview');
  });

  test('show each card’s picture, publication, date, headline, and description', async ({ page }) => {
    await page.goto(bill);

    const first = page.locator('li.news-card').first();
    await expect(first.locator('img.news-card-image')).toHaveAttribute('src', '/images/poster.png');
    await expect(first.locator('.news-source')).toContainText('News Card Fixture Gazette');
    await expect(first.locator('time')).toHaveAttribute('datetime', '2025-02-10');
    // The feed's entity is decoded, and its markup removed.
    await expect(first.locator('.news-card-title a')).toHaveText('House passes Delegate’s bill on fees & charges');
    await expect(first.locator('.news-card-title em')).toHaveCount(0);
    await expect(first.locator('.news-card-description')).toContainText('now goes to the Senate');
  });

  test('make a card without a picture when there isn’t one to show', async ({ page }) => {
    await page.goto(bill);

    const cards = page.locator('li.news-card');
    await expect(cards.nth(2)).toHaveClass(/news-card-text-only/);
    await expect(cards.nth(2).locator('img')).toHaveCount(0);
    await expect(cards.nth(2).locator('.news-card-description')).toHaveText('An explainer on the bill, and on who supports it.');

    // Its picture is a javascript: URL, which isn't shown.
    await expect(cards.nth(3).locator('img')).toHaveCount(0);
    await expect(cards.nth(3).locator('.news-card-description')).toHaveCount(0);
  });

  test('link the whole card to the article', async ({ page }) => {
    await page.goto(bill);

    const first = page.locator('li.news-card').first();
    const href = 'https://example.com/news/hb41-passes-house';
    await expect(first.locator('a')).toHaveCount(1);
    expect(await elementAtMiddleOf(first.locator('img'))).toBe(href);
    expect(await elementAtMiddleOf(first.locator('.news-card-description'))).toBe(href);
  });

  test('fit a phone’s screen', async ({ page }) => {
    await page.setViewportSize({ width: 375, height: 800 });
    await page.goto(bill);

    const first = page.locator('li.news-card').first();
    const image = await first.locator('img').boundingBox();
    const card = await first.boundingBox();
    expect(image.width).toBeLessThan(card.width / 2);
    expect(card.x + card.width).toBeLessThanOrEqual(375);
  });
});

test.describe('News articles on a day’s page', () => {
  test('are cards, whose bills are links of their own', async ({ page }) => {
    await page.goto('/day/2026-01-26/');

    // The fixtures' story (and, locally, production's sample of others) about the day's bills.
    const news = page.locator('#in-the-news');
    await expect(news.locator('a[href="https://example.com/news/plastic-bag-tax-fails"]')).toBeVisible();
    const card = news.locator('li.news-card').first();
    await expect(card.locator('.news-card-title a')).toHaveCount(1);
    const bill = card.locator('.day-news-bills a').first();
    const href = await bill.getAttribute('href');
    expect(href).toMatch(/^\/bill\/2026\//);
    expect(await elementAtMiddleOf(bill)).toBe(href);
  });
});
