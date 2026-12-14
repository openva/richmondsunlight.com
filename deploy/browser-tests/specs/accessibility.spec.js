const { test, expect } = require('@playwright/test');
const { AxeBuilder } = require('@axe-core/playwright');

// Each kind of page passes axe-core's checks of WCAG 2.2, levels A and AA: contrast, names and
// labels, ARIA, the size of what's clicked, and so on. They find about a third of the ways a page
// can fail people; a keyboard and a screen reader find the rest. A page that fails lists each
// rule it broke, and where.

const WCAG = ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22a', 'wcag22aa'];

// The pages, and the tab to open on any that has tabs.
const PAGES = [
  ['the home page', '/'],
  ['bills', '/bills/'],
  ['a bill, with its poll, tags, and comment form', '/bill/2025/hb41/'],
  ['a subject', '/bills/subject/'],
  ['a tag', '/bills/tags/firearms/'],
  ['legislators: Names', '/legislators/'],
  ['legislators: Districts', '/legislators/', 'Districts'],
  ['a legislator: Bio', '/legislator/rcdeeds/'],
  ['a legislator: Media', '/legislator/rcdeeds/', 'Media'],
  ['a legislator: News', '/legislator/rcdeeds/', 'News'],
  ['a legislator: Social', '/legislator/rcdeeds/', 'Social'],
  ['a legislator: Video', '/legislator/rcdeeds/', 'Video'],
  ['your legislators', '/your-legislators/'],
  ['committees', '/committees/'],
  ['a committee', '/committee/senate/local-government/'],
  ['places', '/places/'],
  ['a place', '/places/richmond/'],
  ['days', '/day/'],
  ['a day', '/day/2026-01-26/'],
  ['videos', '/video/'],
  ['a video', '/video/b334/'],
  ['search results', '/search/?q=firearms'],
  ['Photosynthesis', '/portfolios/'],
  ['registering', '/account/register/'],
  ['about the site', '/about/'],
  ['about the API', '/about/api/'],
  ['downloads', '/downloads/'],
];

// The Social tab's posts come from Bluesky; these stand in for them. Its images have no
// description, as many don't, so that the links to them still need names.
const FEED = /^https:\/\/public\.api\.bsky\.app\/xrpc\/app\.bsky\.feed\.getAuthorFeed\?/;
const feed = {
  feed: [{
    post: {
      uri: 'at://did:plc:deeds/app.bsky.feed.post/a11y',
      author: { did: 'did:plc:deeds', handle: 'senatordeeds.bsky.social', displayName: 'Creigh Deeds' },
      record: { $type: 'app.bsky.feed.post', text: 'A post with pictures.', createdAt: '2026-01-26T12:00:00Z' },
      embed: {
        $type: 'app.bsky.embed.images#view',
        images: [
          { thumb: 'https://cdn.bsky.app/img/feed_thumbnail/plain/a.jpg', fullsize: 'https://cdn.bsky.app/img/feed_fullsize/plain/a.jpg', alt: '' },
          { thumb: 'https://cdn.bsky.app/img/feed_thumbnail/plain/b.jpg', fullsize: 'https://cdn.bsky.app/img/feed_fullsize/plain/b.jpg', alt: '' },
        ],
      },
      indexedAt: '2026-01-26T12:00:00Z',
    },
  }],
};

// What broke, in a form that's easy to read in a test's failure.
function describe(violations) {
  return violations.map((v) => `${v.id} (${v.impact}): ${v.help}\n`
    + v.nodes.slice(0, 5).map((n) => `    ${n.target.join(' ')}\n      ${n.failureSummary.split('\n').slice(1).join(' ').trim()}`).join('\n')
    + (v.nodes.length > 5 ? `\n    …and ${v.nodes.length - 5} more` : '')).join('\n');
}

for (const [name, path, tab] of PAGES) {
  test(`accessibility: ${name}`, async ({ page }) => {
    await page.route(FEED, (route) => route.fulfill({ json: feed, headers: { 'Access-Control-Allow-Origin': '*' } }));
    const response = await page.goto(path);
    expect(response.status(), `${path} should load`).toBe(200);
    if (tab) {
      await page.getByRole('tab', { name: tab }).click();
      await expect(page.getByRole('tab', { name: tab })).toHaveAttribute('aria-selected', 'true');
    }
    if (tab === 'Social') {
      await expect(page.locator('.bluesky-post-images a').first()).toBeVisible();
    }

    const results = await new AxeBuilder({ page }).withTags(WCAG).analyze();
    expect(results.violations.length, describe(results.violations)).toBe(0);
  });
}
