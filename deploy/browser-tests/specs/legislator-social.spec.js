// A legislator's Social tab: their latest Bluesky posts, which the browser gets from Bluesky only
// when the tab is opened (see htdocs/js/bluesky-feed.js). In the fixtures, Creigh Deeds (rcdeeds)
// has a Bluesky handle, and Michael Jones (mjjones) doesn't. Bluesky is stood in for here, so that the
// tests don't depend on it, or on what anybody has posted lately.
const { test, expect } = require('@playwright/test');

const FEED = /^https:\/\/public\.api\.bsky\.app\/xrpc\/app\.bsky\.feed\.getAuthorFeed\?/;

function post(rkey, createdAt, text, extra = {}) {
  return {
    uri: `at://did:plc:deeds/app.bsky.feed.post/${rkey}`,
    author: { did: 'did:plc:deeds', handle: 'senatordeeds.bsky.social', displayName: 'senatordeeds.bsky.social' },
    record: { $type: 'app.bsky.feed.post', text, createdAt, ...extra },
    indexedAt: createdAt,
  };
}

const feed = {
  feed: [
    // A repost of somebody else's post, which isn't theirs, so isn't shown.
    {
      post: { ...post('repost', '2026-12-10T12:00:00Z', 'Somebody else said this.'),
        author: { did: 'did:plc:other', handle: 'other.bsky.social' } },
      reason: { $type: 'app.bsky.feed.defs#reasonRepost' },
    },
    { post: post('three', '2026-12-09T12:00:00Z', 'Third newest.') },
    {
      post: post('one', '2026-12-11T12:00:00Z', 'Newest, about SB 1 — read it.', {
        // "read it" is bytes 23–30 of the UTF-8, not characters 21–28, because the dash is three bytes.
        facets: [{ index: { byteStart: 23, byteEnd: 30 },
          features: [{ $type: 'app.bsky.richtext.facet#link', uri: 'https://lis.virginia.gov/' }] }],
      }),
    },
    // A link to anything but a web address stays text.
    { post: post('two', '2026-12-10T09:00:00Z', 'Second newest.', {
      facets: [{ index: { byteStart: 0, byteEnd: 6 },
        features: [{ $type: 'app.bsky.richtext.facet#link', uri: 'javascript:alert(1)' }] }],
    }) },
    { post: post('four', '2026-12-01T12:00:00Z', 'Too old to show.') },
  ],
};

test('the Social tab shows a legislator’s three latest posts, once it’s opened', async ({ page }) => {
  const requests = [];
  await page.route(FEED, (route) => {
    requests.push(route.request().url());
    return route.fulfill({ json: feed, headers: { 'Access-Control-Allow-Origin': '*' } });
  });

  await page.goto('/legislator/rcdeeds/');
  await page.waitForLoadState('load');
  expect(requests).toHaveLength(0);

  await page.getByRole('tab', { name: 'Social' }).click();
  const posts = page.locator('#social .bluesky-post');
  await expect(posts).toHaveCount(3);
  expect(requests).toHaveLength(1);
  expect(requests[0]).toContain('actor=senatordeeds.bsky.social');

  await expect(posts.nth(0).locator('.bluesky-post-text')).toHaveText('Newest, about SB 1 — read it.');
  await expect(posts.nth(0).getByRole('link', { name: 'read it' })).toHaveAttribute('href', 'https://lis.virginia.gov/');
  await expect(posts.nth(0).locator('time')).toHaveText('December 11, 2026');
  await expect(posts.nth(0).locator('.bluesky-post-meta a'))
    .toHaveAttribute('href', 'https://bsky.app/profile/senatordeeds.bsky.social/post/one');
  await expect(posts.nth(1).locator('.bluesky-post-text')).toHaveText('Second newest.');
  await expect(posts.nth(1).locator('.bluesky-post-text a')).toHaveCount(0);
  await expect(posts.nth(2).locator('.bluesky-post-text')).toHaveText('Third newest.');
  await expect(page.locator('#social')).not.toContainText('Somebody else');

  // Going back to the tab doesn't ask again.
  await page.getByRole('tab', { name: 'Bio' }).click();
  await page.getByRole('tab', { name: 'Social' }).click();
  await expect(posts).toHaveCount(3);
  expect(requests).toHaveLength(1);
});

test('a page opened at #social loads the posts straightaway', async ({ page }) => {
  await page.route(FEED, (route) => route.fulfill({ json: feed, headers: { 'Access-Control-Allow-Origin': '*' } }));
  await page.goto('/legislator/rcdeeds/#social');
  await expect(page.locator('#social .bluesky-post')).toHaveCount(3);
});

test('if Bluesky fails, the tab says so, and links to the profile', async ({ page }) => {
  await page.route(FEED, (route) => route.fulfill({ status: 500, body: '', headers: { 'Access-Control-Allow-Origin': '*' } }));
  await page.goto('/legislator/rcdeeds/#social');
  await expect(page.locator('#social .bluesky-status')).toContainText('couldn’t be loaded');
  await expect(page.locator('#social .bluesky-status a'))
    .toHaveAttribute('href', 'https://bsky.app/profile/senatordeeds.bsky.social');
});

test('a legislator with no Bluesky handle has no Social tab', async ({ page }) => {
  await page.goto('/legislator/mjjones/');
  await expect(page.locator('h1')).toBeVisible();
  await expect(page.getByRole('tab', { name: 'Social' })).toHaveCount(0);
});
