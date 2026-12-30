const { test, expect } = require('@playwright/test');
const { serveBlankVideo, serveBlankFrames } = require('../video-stubs');

// Fixtures for these bills are in deploy/mysql/video-bill-fixtures.sql.
const multiClipBill = '/bill/2025/sb738/';
const singleClipBill = '/bill/2025/sb805/';
// Its patron speaks in the last two of its three clips, the second of which is the longer.
const patronClipBill = '/bill/2025/sb793/';

test.describe('Bill video', () => {
  // The clips are on archive.org, and their posters on the production video server; a slow answer
  // from either kept a page from finishing loading.
  test.beforeEach(async ({ page }) => {
    await serveBlankVideo(page);
    await serveBlankFrames(page);
  });
  test('lists each clip with where and when it was recorded', async ({ page }) => {
    await page.goto(multiClipBill);

    const section = page.locator('#video');
    await expect(section.locator('video')).toHaveCount(1);
    await expect(page.locator('script[src*="flowplayer"]')).toHaveCount(0);

    const clips = section.locator('.clip-player-clip');
    await expect(clips).toHaveCount(2);
    await expect(clips.nth(0).locator('.clip-player-meeting')).toHaveText('Senate floor session');
    await expect(clips.nth(0).locator('time')).toHaveText('April 2, 2025');
    await expect(clips.nth(1).locator('.clip-player-meeting')).toHaveText(
      'Senate School Health Services Subcommittee to Study SB1303'
    );
  });

  test('shows only the current clip’s transcript, with speakers', async ({ page }) => {
    await page.goto(multiClipBill);

    const clips = page.locator('#video .clip-player-clip');
    const first = clips.nth(0).locator('.clip-player-transcript');
    const second = clips.nth(1).locator('.clip-player-transcript');

    await expect(first).toBeVisible();
    await expect(second).toBeHidden();
    await expect(first).toContainText('cell phone usage policy');
    await expect(first.locator('a.video-speaker').first()).toHaveAttribute(
      'href',
      '/legislator/sgpekarsky/'
    );
    await expect(page.locator('#video .clip-player-now')).toHaveText(
      'Clip 1 of 2: Senate floor session, April 2, 2025'
    );
  });

  test('switches clips from the list and from the previous/next buttons', async ({ page }) => {
    await page.goto(multiClipBill);

    const section = page.locator('#video');
    const clips = section.locator('.clip-player-clip');
    const video = section.locator('video');
    const prev = section.locator('.clip-player-prev');
    const next = section.locator('.clip-player-next');

    await expect(prev).toBeDisabled();
    await expect(next).toBeEnabled();

    await clips.nth(1).locator('.clip-player-select').click();
    await expect(clips.nth(1)).toHaveClass(/is-active/);
    await expect(clips.nth(1).locator('.clip-player-select')).toHaveAttribute('aria-expanded', 'true');
    await expect(clips.nth(0).locator('.clip-player-select')).toHaveAttribute('aria-expanded', 'false');
    await expect(clips.nth(1).locator('.clip-player-transcript')).toBeVisible();
    await expect(clips.nth(0).locator('.clip-player-transcript')).toBeHidden();
    await expect(section.locator('.clip-player-now')).toHaveText(/^Clip 2 of 2: /);
    await expect(video).toHaveAttribute('src', /rs-senate-20250915/);
    await expect(next).toBeDisabled();

    await prev.click();
    await expect(clips.nth(0)).toHaveClass(/is-active/);
    await expect(video).toHaveAttribute('src', /rs-senate-20250402/);
  });

  test('opens the clip named in the URL fragment', async ({ page }) => {
    await page.goto(multiClipBill + '#video-clip-2');
    await expect(page.locator('#video-clip-2')).toHaveClass(/is-active/);
    await expect(page.locator('#video .clip-player-now')).toHaveText(/^Clip 2 of 2: /);
  });

  test('starts with the longest clip of the patron speaking, leaving the clips in order', async ({ page }) => {
    await page.goto(patronClipBill);

    const section = page.locator('#video');
    const clips = section.locator('.clip-player-clip');
    await expect(clips).toHaveCount(3);
    await expect(clips.locator('time')).toHaveText(['February 10, 2025', 'March 1, 2025', 'March 1, 2025']);

    await expect(section.locator('.clip-player-clip.is-active')).toHaveCount(1);
    await expect(clips.nth(1)).toHaveClass(/is-active/);
    await expect(section.locator('.clip-player-now')).toHaveText(/^Clip 2 of 3: /);
    await expect(section.locator('video source')).toHaveAttribute('src', /9903\.mp4#t=1790,1930$/);
    await expect(section.locator('.clip-player-prev')).toBeEnabled();

    await section.locator('.clip-player-prev').click();
    await expect(clips.nth(0)).toHaveClass(/is-active/);
    await expect(section.locator('video')).toHaveAttribute('src', /9901\.mp4/);
  });

  test('opens the first clip when the URL names it, though the patron speaks in another', async ({ page }) => {
    await page.goto(patronClipBill + '#video-clip-1');
    await expect(page.locator('#video-clip-1')).toHaveClass(/is-active/);
    await expect(page.locator('#video .clip-player-now')).toHaveText(/^Clip 1 of 3: /);
    await expect(page.locator('#video video')).toHaveAttribute('src', /9901\.mp4/);
  });

  test('omits clip navigation when there is only one clip', async ({ page }) => {
    await page.goto(singleClipBill);

    const section = page.locator('#video');
    await expect(section.locator('.clip-player-clip')).toHaveCount(1);
    await expect(section.locator('.clip-player-prev')).toBeHidden();
    await expect(section.locator('.clip-player-next')).toBeHidden();
    await expect(section.locator('.clip-player-now')).toHaveText('Senate floor session, April 2, 2025');
    await expect(section.locator('.clip-player-transcript')).toContainText('child support');
  });

  test('offers captions for each clip, and remembers whether they are on', async ({ page }) => {
    await page.goto(multiClipBill);

    const video = page.locator('#video video');
    const button = page.locator('#video .clip-player-captions');
    const track = () => page.evaluate(() => {
      const v = document.querySelector('#video video');
      const t = v.textTracks[0];
      return { src: v.querySelector('track').getAttribute('src'), mode: t.mode, cues: t.cues ? t.cues.length : 0 };
    });

    await expect(button).toHaveAttribute('aria-pressed', 'false');
    await expect.poll(async () => (await track()).cues).toBeGreaterThan(0);
    expect(await track()).toMatchObject({ mode: 'hidden', src: expect.stringContaining('file=5175') });

    await button.click();
    await expect(button).toHaveAttribute('aria-pressed', 'true');
    expect((await track()).mode).toBe('showing');

    // Each clip has its own captions.
    await page.locator('#video-clip-2 .clip-player-select').click();
    await expect.poll(async () => (await track()).src).toContain('file=5159');
    expect((await track()).mode).toBe('showing');

    await page.reload();
    await expect(button).toHaveAttribute('aria-pressed', 'true');
    await expect(video).toHaveCount(1);
  });
});
