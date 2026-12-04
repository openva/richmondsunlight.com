const { test, expect } = require('@playwright/test');

// These tests pin what search returns for the fixture bills, so that a change of search engine
// (see docs/manticore.md) shows up as a specific difference. With no `year`, search.php searches
// SESSION_YEAR (2025 locally).
//
// Ranking: each result's weight is, roughly, the sum of the weights of the fields the query
// matches (catch_line and tags 50, summary 30, full_text 20, other fields 1), with BM25 deciding
// order only within that. The ranking tests pin those tiers, and leave the order within a tier
// unchecked.

async function search(page, params) {
  const response = await page.goto('/search/?' + new URLSearchParams(params).toString());
  expect(response.status()).toBe(200);
  return response;
}

// The results on the page, in order: bill numbers as shown ("HB41"), with their year and excerpt.
async function results(page) {
  return page.locator('.results h2').evaluateAll((headings) => headings.map((h2) => {
    const link = h2.querySelector('a');
    const excerpt = h2.nextElementSibling;
    return {
      number: link.textContent.match(/\(([A-Z]+\d+)\)$/)[1],
      year: Number(link.getAttribute('href').match(/\/bill\/(\d{4})\//)[1]),
      excerpt: excerpt && excerpt.classList.contains('excerpt') ? excerpt.innerHTML.trim() : null,
    };
  }));
}

async function numbers(page) {
  return (await results(page)).map((r) => r.number);
}

// The number in "N results found."
async function totalFound(page) {
  const text = await page.locator('p', { hasText: /^[\d,]+ results found\.$/ }).textContent();
  return Number(text.replace(/[^\d]/g, ''));
}

// Asserts that the results come in these tiers, in this order, in any order within each tier.
function expectTiers(actual, tiers) {
  let start = 0;
  for (const tier of tiers) {
    expect(actual.slice(start, start + tier.length).sort()).toEqual([...tier].sort());
    start += tier.length;
  }
  expect(actual.length).toBe(start);
}

async function expectNoPhpError(page) {
  const body = await page.locator('body').textContent();
  for (const marker of ['Fatal error', 'Warning:', 'Notice:', 'Deprecated:', 'Parse error']) {
    expect(body).not.toContain(marker);
  }
}

test.describe('Search', () => {
  test('searching a known term returns relevant results', async ({ page }) => {
    await search(page, { q: 'sales tax' });

    await expect(page.locator('text=results found')).toBeVisible({ timeout: 10000 });
    // At least one result link should appear in the results div
    await expect(page.locator('.results a').first()).toBeVisible({ timeout: 10000 });
  });

  test('searching a bill number redirects to the bill page', async ({ page }) => {
    await page.goto('/search/?q=HB2049');

    await expect(page).toHaveURL(/\/bill\/2025\/hb2049\//, { timeout: 10000 });
  });

  test('empty search shows the search form gracefully', async ({ page }) => {
    await page.goto('/search/');

    await expect(page.locator('input[name="q"].search')).toBeVisible({ timeout: 10000 });
    // No Sphinx error or PHP error should appear
    await expect(page.locator('text=error')).not.toBeVisible();
  });

  test.describe('ranking', () => {
    test('a match in the catch line outranks a match only in the full text', async ({ page }) => {
      await search(page, { q: 'zoning' });
      const found = await numbers(page);

      // SB839 has "zoning" in its catch line (among others); HB2000 has it only in its full text.
      expect(found.indexOf('SB839')).toBeGreaterThanOrEqual(0);
      expect(found.indexOf('HB2000')).toBeGreaterThan(found.indexOf('SB839'));
    });

    test('"zoning" ranks in tiers by the fields that match', async ({ page }) => {
      await search(page, { q: 'zoning' });

      expectTiers(await numbers(page), [
        ['SB839'], // catch line, tags, summary, full text, and a comment
        ['SB899', 'HB900', 'SB304'], // catch line, tags, summary, full text
        ['SB1190', 'HB1601'], // tags, summary, full text
        ['SB697'], // tags, full text
        ['HB2037'], // summary, full text
        ['HB1557', 'HB2000'], // full text only
      ]);
    });

    test('"constitutional amendment" ranks the amendments first', async ({ page }) => {
      await search(page, { q: 'constitutional amendment' });

      expectTiers(await numbers(page), [
        ['HJ9', 'HJ1', 'SJ249', 'SJ247', 'SJ1'],
        ['HJ452'],
        ['HR454'],
        ['SB332'],
      ]);
    });
  });

  test.describe('result count', () => {
    test('"sales tax" finds the four bills that contain it', async ({ page }) => {
      await search(page, { q: 'sales tax' });

      expect(await totalFound(page)).toBe(4);
      expect((await numbers(page)).sort()).toEqual(['HB1557', 'HB1681', 'HB1946', 'HB2049']);
    });

    test('"zoning" finds ten bills', async ({ page }) => {
      await search(page, { q: 'zoning' });

      expect(await totalFound(page)).toBe(10);
      expect(await numbers(page)).toHaveLength(10);
    });
  });

  test.describe('year filter', () => {
    test('no year searches only the current session', async ({ page }) => {
      await search(page, { q: 'school' });

      expect(await totalFound(page)).toBe(29);
      const years = (await results(page)).map((r) => r.year);
      expect(years).toHaveLength(10);
      expect(new Set(years)).toEqual(new Set([2025]));
    });

    test('a year searches only that year', async ({ page }) => {
      await search(page, { q: 'minimum wage', year: '2024' });

      expect(await totalFound(page)).toBe(2);
      const found = (await results(page)).map((r) => `${r.year} ${r.number}`);
      expect(found.sort()).toEqual(['2024 HB1', '2024 SB1']);
    });

    test('an empty year searches every year', async ({ page }) => {
      await search(page, { q: 'minimum wage', year: '' });

      expect(await totalFound(page)).toBe(13);
      const years = new Set((await results(page)).map((r) => r.year));
      expect(years.has(2024)).toBe(true);
      expect(years.has(2026)).toBe(true);
    });
  });

  test.describe('pagination', () => {
    test('pages hold different results, and the current page is marked', async ({ page }) => {
      const pages = [];
      for (const p of [1, 2, 3]) {
        await search(page, { q: 'school', p: String(p) });
        pages.push(await numbers(page));

        const links = page.locator('ul.paging a');
        await expect(links).toHaveText(['1', '2', '3']);
        await expect(page.locator('ul.paging a.current')).toHaveText(String(p));
      }

      expect(pages.map((found) => found.length)).toEqual([10, 10, 9]);
      expect(new Set(pages.flat()).size).toBe(29);
    });

    test('ten or fewer results have no paging links', async ({ page }) => {
      await search(page, { q: 'zoning' });

      await expect(page.locator('ul.paging')).toHaveCount(0);
    });
  });

  test.describe('excerpts', () => {
    test('a result with a summary has an excerpt with the term in bold', async ({ page }) => {
      await search(page, { q: 'zoning' });

      const first = (await results(page))[0];
      expect(first.excerpt).toMatch(/<strong>zoning<\/strong>/i);
    });

    test('a summary with only some of the words has those words in bold', async ({ page }) => {
      // SB697 matches "zoning" in its tags and full text; its summary has only "solar".
      await search(page, { q: 'zoning solar' });

      const sb697 = (await results(page)).find((r) => r.number === 'SB697');
      expect(sb697.excerpt).toMatch(/<strong>solar<\/strong>/i);
    });

    test('a result with no summary has an empty excerpt', async ({ page }) => {
      // HB341 (2026) has no summary.
      await search(page, { q: 'plastic bag', year: '2026' });

      expect(await results(page)).toEqual([{ number: 'HB341', year: 2026, excerpt: '' }]);
      await expect(page.locator('p.error')).toHaveCount(0);
      await expectNoPhpError(page);
    });
  });

  test.describe('query syntax', () => {
    test('a quoted phrase finds only bills with the words together', async ({ page }) => {
      await search(page, { q: 'minimum wage', year: '2026' });
      expect(await totalFound(page)).toBe(9);
      expect(await numbers(page)).toContain('HB569'); // "prevailing wage", "minimum" elsewhere

      await search(page, { q: '"minimum wage"', year: '2026' });
      expect(await totalFound(page)).toBe(6);
      expect(await numbers(page)).not.toContain('HB569');
    });

    test('-word excludes bills with that word', async ({ page }) => {
      await search(page, { q: 'zoning -solar' });

      expect(await totalFound(page)).toBe(6);
      expect((await numbers(page)).sort()).toEqual(
        ['HB1557', 'HB1601', 'HB2000', 'HB900', 'SB304', 'SB839'].sort()
      );
    });

    test('a word under three letters is ignored, not matched', async ({ page }) => {
      // min_word_len is 3, so "to" isn't indexed.
      await search(page, { q: 'to' });
      expect(await totalFound(page)).toBe(0);
      await expect(page.locator('p.error')).toHaveCount(0);

      await search(page, { q: 'to zoning' });
      expect(await totalFound(page)).toBe(10);
    });
  });

  test('a word in no bill finds nothing, without an error', async ({ page }) => {
    await search(page, { q: 'xyzzyplugh' });

    expect(await totalFound(page)).toBe(0);
    await expect(page.locator('.results h2')).toHaveCount(0);
    await expect(page.locator('p.error')).toHaveCount(0);
    await expectNoPhpError(page);
  });

  test.describe('odd input', () => {
    // Sphinx rejects these as syntax errors today, and search.php shows the error. That's
    // recorded here as current behavior, not as what should happen.
    for (const q of ['"zoning', '!!!', '-zoning']) {
      test(`${q} shows the search engine's error`, async ({ page }) => {
        await search(page, { q });

        await expect(page.locator('p.error')).toHaveCount(1);
        await expect(page.locator('text=An error occurred, so no results could be found.')).toBeVisible();
        await expect(page.locator('input[name="q"].search')).toBeVisible();
        await expectNoPhpError(page);
      });
    }

    test('punctuation alone finds nothing, without an error', async ({ page }) => {
      await search(page, { q: '...' });

      expect(await totalFound(page)).toBe(0);
      await expect(page.locator('p.error')).toHaveCount(0);
      await expectNoPhpError(page);
    });

    test('a very long query still returns results', async ({ page }) => {
      await search(page, { q: 'zoning '.repeat(300).trim() });

      expect(await totalFound(page)).toBe(10);
      await expect(page.locator('p.error')).toHaveCount(0);
      await expectNoPhpError(page);
    });
  });
});
