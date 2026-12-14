const { test, expect } = require('@playwright/test');

// The structured data (https://schema.org/) in pages' heads, as JSON-LD.

async function structuredData(page, path) {
  await page.goto(path);
  const blocks = await page.locator('script[type="application/ld+json"]').allTextContents();
  return blocks.map((block) => JSON.parse(block));
}

test('the home page says who publishes the site, and how to search it', async ({ page }) => {
  const [data] = await structuredData(page, '/');
  const node = (type) => data['@graph'].find((item) => item['@type'] === type);
  const organization = node('Organization');
  const website = node('WebSite');
  expect(organization.name).toBe('Richmond Sunlight');
  expect(organization.parentOrganization.name).toBe('Open Virginia');
  // Waldo Jaquith created it, and pays for it.
  expect(organization.founder['@id']).toBe(node('Person')['@id']);
  expect(organization.funder['@id']).toBe(node('Person')['@id']);
  expect(organization.publishingPrinciples).toBe('https://www.richmondsunlight.com/about/site/');
  expect(website['@type']).toBe('WebSite');
  expect(website.publisher['@id']).toBe(organization['@id']);
  expect(website.potentialAction.target).toContain('/search/?q={search_term_string}');
});

test('a bill page describes the bill as legislation', async ({ page }) => {
  const [data] = await structuredData(page, '/bill/2024/hj14/');
  expect(data['@type']).toBe('Legislation');
  expect(data.legislationIdentifier).toBe('HJ14');
  expect(data.legislationType).toBe('Joint Resolution');
  expect(data.legislationJurisdiction.name).toBe('Virginia');
  expect(data.legislationDate).toMatch(/^\d{4}-\d{2}-\d{2}$/);
  expect(data.creator).toEqual({
    '@type': 'Person',
    name: 'Delores McQuinn',
    url: 'https://www.richmondsunlight.com/legislator/dlmcquinn/',
  });
  expect(data.legislationLegalForce).toBeUndefined();
});

test('a bill that passed says the General Assembly passed it', async ({ page }) => {
  const [data] = await structuredData(page, '/bill/2024/hb342/');
  expect(data.legislationPassedBy.name).toBe('Virginia General Assembly');
});

test('a bill that failed does not say it passed', async ({ page }) => {
  const [data] = await structuredData(page, '/bill/2025/hb41/');
  expect(data.legislationPassedBy).toBeUndefined();
});

// In the fixtures, Creigh Deeds is the legislator with a Bluesky handle (as in legislator-social.spec.js).
test('a current legislator’s page gives their job, party, and Bluesky profile', async ({ page }) => {
  const [data] = await structuredData(page, '/legislator/rcdeeds/');
  expect(data['@type']).toBe('Person');
  expect(data.name).toBe('Creigh Deeds');
  expect(data.jobTitle).toMatch(/^Senator, District \d+$/);
  expect(data.worksFor.name).toBe('Senate of Virginia');
  expect(data.affiliation.name).toBe('Democratic Party');
  expect(data.sameAs).toContain('https://bsky.app/profile/senatordeeds.bsky.social');
});

test('a former legislator’s page gives no job', async ({ page }) => {
  const [data] = await structuredData(page, '/legislator/wmabbitt/');
  expect(data['@type']).toBe('Person');
  expect(data.jobTitle).toBeUndefined();
  expect(data.worksFor).toBeUndefined();
});

test('a video page lists each bill’s part of the video', async ({ page }) => {
  const [data] = await structuredData(page, '/video/bkdd/');
  expect(data['@type']).toBe('VideoObject');
  const clip = data.hasPart.find((part) => part.name.startsWith('SB738'));
  expect(clip['@type']).toBe('Clip');
  expect(clip.startOffset).toBe(811);
  expect(clip.endOffset).toBeGreaterThan(clip.startOffset);
  expect(clip.url).toBe(`${data.url}?t=811`);
});
