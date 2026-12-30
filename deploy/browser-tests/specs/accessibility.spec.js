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
  ['a bill that created a law', '/bill/2025/sb738/'],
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

// Pages as somebody logged in sees them (users from deploy/mysql/test-users.sql): the account,
// Photosynthesis's portfolios, and a bill's page, which has more on it for somebody logged in, and
// more again for a trusted user, who can delete tags.
async function logIn(page, email) {
  const response = await page.request.post('/account/login/', {
    form: {
      'form_data[email]': email,
      'form_data[password]': 'password123',
      submit: 'Log In',
      'form_data[return_uri]': '/',
    },
    maxRedirects: 0,
  });
  const match = (response.headers()['set-cookie'] || '').match(/PHPSESSID=([^;]+)/);
  if (!match) {
    throw new Error(`Logging in as ${email} didn't return a PHPSESSID cookie`);
  }
  // secure: false, because the tests' site is HTTP.
  await page.context().addCookies([{ name: 'PHPSESSID', value: match[1], domain: 'rs_web', path: '/', secure: false }]);
}

const USER = 'testuser@example.com';
const TRUSTED = 'trusted@example.com';

// The name, who's logged in, the page, and anything to do there first.
const LOGGED_IN_PAGES = [
  ['the account', USER, '/account/'],
  ['portfolios', USER, '/portfolios/'],
  ['portfolios, with a note being written', USER, '/portfolios/', async (page) => {
    await page.locator('a.note-button').first().click();
    await expect(page.locator('tr.notes textarea').first()).toBeVisible();
  }],
  // The page that the note's button goes to without JavaScript. Its address has the bill's place
  // in the portfolio, which differs from one database to another, so it's found on the dashboard.
  ['a bill’s note', USER, '/portfolios/', async (page) => {
    const href = await page.locator('a.note-button').first().getAttribute('href');
    const response = await page.goto(href);
    expect(response.status(), `${href} should load`).toBe(200);
  }],
  ['creating a portfolio', USER, '/portfolios/create/'],
  ['editing a portfolio', USER, '/portfolios/edit/pwt01/'],
  ['one’s own public portfolio', USER, '/portfolios/pwtp1/'],
  ['a bill, logged in', USER, '/bill/2025/hb41/'],
  ['a bill, logged in as a trusted user', TRUSTED, '/bill/2025/hb41/'],
];

for (const [name, email, path, prepare] of LOGGED_IN_PAGES) {
  test(`accessibility, logged in: ${name}`, async ({ page }) => {
    await logIn(page, email);
    const response = await page.goto(path);
    expect(response.status(), `${path} should load`).toBe(200);
    await expect(page.locator('a[href="/account/logout/"]').first(), 'should be logged in').toBeAttached();
    if (prepare) {
      await prepare(page);
    }

    const results = await new AxeBuilder({ page }).withTags(WCAG).analyze();
    expect(results.violations.length, describe(results.violations)).toBe(0);
  });
}
