const { test, expect } = require('@playwright/test');

// Who runs the site, how current its data is, and what's made by software (see docs/seo.md).

test('the About page says who runs the site, and how it’s paid for', async ({ page }) => {
  await page.goto('/about/site/');
  const content = page.locator('#content');
  await expect(content).toContainText('a program of Open Virginia, a not-for-profit organization');
  await expect(content).toContainText('pays for it out of his own pocket');
  await expect(content).toContainText('every ten minutes');
});

test('the About page explains what’s made by software', async ({ page }) => {
  await page.goto('/about/site/#how-its-made');
  const section = page.locator('#how-its-made');
  await expect(section).toHaveText('What’s Made by Software');
  const list = page.locator('#how-its-made ~ ul').first();
  for (const part of ['Transcripts', 'A day’s highlights', 'The account of each day', 'The summary of a bill’s progress']) {
    await expect(list).toContainText(part);
  }
});

test('the home page says what the site is', async ({ page }) => {
  await page.goto('/');
  const introduction = page.locator('.site-introduction');
  await expect(introduction).toContainText('Richmond Sunlight is a free, non-partisan record of the Virginia General Assembly');
  await expect(introduction.locator('a[href="/about/site/"]')).toBeVisible();
});

// SB839 (2025) is the bill with a narrative in the fixtures (test-records.sql).
test('a bill’s model-written summary says so, and how current its history is', async ({ page }) => {
  await page.goto('/bill/2025/sb839/');
  const notes = page.locator('.status-narrative-note');
  await expect(notes.filter({ hasText: 'Written automatically, by a language model' })).toHaveCount(1);
  await expect(notes.filter({ hasText: 'every ten minutes' })).toHaveCount(1);
  await expect(notes.first().locator('a[href="/about/site/#how-its-made"]')).toBeVisible();
});

test('a bill from a past session doesn’t say its history is checked every ten minutes', async ({ page }) => {
  await page.goto('/bill/2024/hj14/');
  await expect(page.locator('.status-narrative-note', { hasText: 'every ten minutes' })).toHaveCount(0);
});

test('a video’s transcript says where it came from', async ({ page }) => {
  await page.goto('/video/bkdd/');
  await expect(page.locator('#transcript .video-player-note')).toContainText('comes from the closed captions');
  await expect(page.locator('#transcript .video-player-note a[href="/about/site/#how-its-made"]')).toHaveCount(1);
});
