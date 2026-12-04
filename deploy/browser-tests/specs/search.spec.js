const { test, expect } = require('@playwright/test');

// These tests pin what search returns, so that a change of search engine (see docs/manticore.md)
// shows up as a specific difference. They search for invented words ("zorblat", "plonkary") found
// only in the bills of deploy/mysql/search-fixtures.sql, so their results are exact whatever else
// the database holds. With no `year`, search.php searches SESSION_YEAR (2025 locally).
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
      await search(page, { q: 'zorblat' });
      const found = await numbers(page);

      // HB9901 has "zorblat" in its catch line (among others); HB9904 has it only in its full text.
      expect(found.indexOf('HB9901')).toBe(0);
      expect(found.indexOf('HB9904')).toBeGreaterThan(0);
    });

    test('results rank in tiers by the fields that match', async ({ page }) => {
      await search(page, { q: 'zorblat' });

      expectTiers(await numbers(page), [
        ['HB9901'], // catch line, tags, summary, full text
        ['HB9902'], // tags, summary, full text
        ['HB9903'], // tags, full text
        ['HB9904', 'HB9905'], // full text only
      ]);
    });
  });

  test('the result count matches the bills that contain the word', async ({ page }) => {
    await search(page, { q: 'zorblat' });

    expect(await totalFound(page)).toBe(5);
    expect(await numbers(page)).toHaveLength(5);
  });

  test.describe('year filter', () => {
    test('no year searches only the current session', async ({ page }) => {
      await search(page, { q: 'glimmerwick' });

      expect(await results(page)).toEqual([expect.objectContaining({ number: 'HB9910', year: 2025 })]);
    });

    test('a year searches only that year', async ({ page }) => {
      await search(page, { q: 'glimmerwick', year: '2024' });

      expect(await results(page)).toEqual([expect.objectContaining({ number: 'HB9911', year: 2024 })]);
    });

    test('the sidebar’s year, with its trailing space, searches that year', async ({ page }) => {
      // The sidebar's radio buttons have values like "2026 ".
      await search(page, { q: 'glimmerwick', year: '2026 ' });

      expect(await results(page)).toEqual([expect.objectContaining({ number: 'HB9912', year: 2026 })]);
    });

    test('an empty year searches every year', async ({ page }) => {
      await search(page, { q: 'glimmerwick', year: '' });

      expect(await totalFound(page)).toBe(3);
      expect((await results(page)).map((r) => r.year).sort()).toEqual([2024, 2025, 2026]);
    });
  });

  test.describe('pagination', () => {
    test('pages hold different results, and the current page is marked', async ({ page }) => {
      const pages = [];
      for (const p of [1, 2, 3]) {
        await search(page, { q: 'plonkary', p: String(p) });
        pages.push(await numbers(page));

        await expect(page.locator('ul.paging a')).toHaveText(['1', '2', '3']);
        await expect(page.locator('ul.paging a.current')).toHaveText(String(p));
      }

      expect(pages.map((found) => found.length)).toEqual([10, 10, 3]);
      expect(new Set(pages.flat()).size).toBe(23);
    });

    test('ten or fewer results have no paging links', async ({ page }) => {
      await search(page, { q: 'zorblat' });

      await expect(page.locator('ul.paging')).toHaveCount(0);
    });
  });

  test.describe('excerpts', () => {
    test('a result with a summary has an excerpt with the word in bold', async ({ page }) => {
      await search(page, { q: 'zorblat' });

      const hb9901 = (await results(page)).find((r) => r.number === 'HB9901');
      expect(hb9901.excerpt).toMatch(/<strong>zorblat<\/strong>/i);
    });

    test('a summary with only some of the words has those words in bold', async ({ page }) => {
      // HB9906 has both words, but its summary has only "snorkum".
      await search(page, { q: 'frindle snorkum' });

      const [hb9906] = await results(page);
      expect(hb9906.number).toBe('HB9906');
      expect(hb9906.excerpt).toMatch(/<strong>snorkum<\/strong>/i);
    });

    test('a result with no summary has an empty excerpt', async ({ page }) => {
      // HB9905 has no summary.
      await search(page, { q: 'zorblat' });

      const hb9905 = (await results(page)).find((r) => r.number === 'HB9905');
      expect(hb9905.excerpt).toBe('');
      await expect(page.locator('p.error')).toHaveCount(0);
      await expectNoPhpError(page);
    });
  });

  test.describe('query syntax', () => {
    test('a quoted phrase finds only bills with the words together', async ({ page }) => {
      await search(page, { q: 'vexil plorn' });
      expect((await numbers(page)).sort()).toEqual(['HB9907', 'HB9908']);

      await search(page, { q: '"vexil plorn"' });
      expect(await numbers(page)).toEqual(['HB9907']);
    });

    test('-word excludes bills with that word', async ({ page }) => {
      await search(page, { q: 'vexil -plorn' });

      expect(await numbers(page)).toEqual(['HB9909']);
    });

    test('a word under three letters is ignored, not matched', async ({ page }) => {
      // min_word_len is 3, so "to" isn't indexed.
      await search(page, { q: 'to' });
      expect(await totalFound(page)).toBe(0);
      await expect(page.locator('p.error')).toHaveCount(0);

      await search(page, { q: 'to zorblat' });
      expect(await totalFound(page)).toBe(5);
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
    // Sphinx and Manticore reject these as syntax errors, and search.php shows the error. That's
    // recorded here as current behavior, not as what should happen.
    for (const q of ['"zorblat', '!!!', '-zorblat']) {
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
      await search(page, { q: 'zorblat '.repeat(300).trim() });

      expect(await totalFound(page)).toBe(5);
      await expect(page.locator('p.error')).toHaveCount(0);
      await expectNoPhpError(page);
    });
  });
});
