const { test, expect } = require('@playwright/test');
const { serveBlankFrames } = require('../video-stubs');

// These tests pin what search returns, so that a change of search engine (see docs/manticore.md)
// shows up as a specific difference. They search for invented words ("zorblat", "plonkary") found
// only in the bills of deploy/mysql/search-fixtures.sql, so their results are exact whatever else
// the database holds. With no `year`, search.php searches SESSION_YEAR (2025 locally).
//
// Ranking: each result's weight is, roughly, the sum of the weights of the fields the query
// matches (catch_line and tags 50, summary 30, full_text 20, fiscal_summaries 10, other fields 1),
// with BM25 deciding order only within that. The ranking tests pin those tiers, and leave the order within a tier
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
    // No search engine error or PHP error should appear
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

    test('a year with a trailing space searches that year', async ({ page }) => {
      // The sidebar's radio buttons once had values like "2026 ", and links made with them should
      // still work.
      await search(page, { q: 'glimmerwick', year: '2026 ' });

      expect(await results(page)).toEqual([expect.objectContaining({ number: 'HB9912', year: 2026 })]);
    });

    test('an empty year searches every year', async ({ page }) => {
      await search(page, { q: 'glimmerwick', year: '' });

      expect(await totalFound(page)).toBe(3);
      expect((await results(page)).map((r) => r.year).sort()).toEqual([2024, 2025, 2026]);
    });
  });

  // The sidebar's menus, which narrow the bills. Each choice has how many bills it would find, given
  // the other filters. The bills are listed in deploy/mysql/search-fixtures.sql.
  test.describe('filters', () => {
    // A menu's choices, but for "Any".
    const choices = (page, name) => page.locator(`#filter-${name} option:not([value=""])`).allTextContents();

    test('each filter counts the bills that it would find', async ({ page }) => {
      await search(page, { q: 'skrellwort' });

      expect(await totalFound(page)).toBe(5);
      expect(await choices(page, 'outcome')).toEqual(['Passed (2)', 'Failed (2)', 'No final outcome (1)']);
      expect(await choices(page, 'chamber')).toEqual(['House (4)', 'Senate (1)']);
      // HB9961 has two of the tags that mean guns, but is counted once.
      expect(await choices(page, 'subject')).toEqual(['Guns (3)', 'Taxes (2)']);
      expect((await choices(page, 'patron')).map((name) => name.replace(/^(Sen|Del)\. (.*) \(.*\) (\(\d+\))$/, '$2 $3')))
        .toEqual(['Charniele Herring (2)', 'Kannan Srinivasan (2)', 'Scott Surovell (1)']);
      expect(await choices(page, 'committee')).toEqual(['House Courts of Justice (2)', 'House Education (1)',
        'Senate Courts of Justice, until 2026 (1)']);
      await expect(page.locator('label[for="year-2024"]')).toHaveText('2024 (1)');
      await expect(page.locator('label[for="year-2025"]')).toHaveText('2025 (5)');
      await expect(page.locator('label[for="year-2023"]')).toHaveText('2023');
      await expectNoPhpError(page);
    });

    for (const [name, value, expected] of [
      ['outcome', 'passed', ['HB9961', 'SB9965']],
      ['outcome', 'failed', ['HB9962', 'HB9963']],
      ['outcome', 'pending', ['HB9964']],
      ['chamber', 'senate', ['SB9965']],
      ['subject', 'guns', ['HB9961', 'HB9962', 'SB9965']],
      ['patron', 'ksrinivasan', ['HB9961', 'HB9962']],
      ['committee', '6', ['HB9963']],
    ]) {
      test(`${name}=${value} finds only its bills`, async ({ page }) => {
        await search(page, { q: 'skrellwort', [name]: value });

        expect((await numbers(page)).sort()).toEqual(expected);
        expect(await totalFound(page)).toBe(expected.length);
        await expect(page.locator(`#filter-${name}`)).toHaveValue(value);
      });
    }

    test('a filter narrows the other filters\' counts, but not its own', async ({ page }) => {
      await search(page, { q: 'skrellwort', outcome: 'failed' });

      expect(await choices(page, 'outcome')).toEqual(['Passed (2)', 'Failed (2)', 'No final outcome (1)']);
      expect(await choices(page, 'subject')).toEqual(['Guns (1)', 'Taxes (1)']);
      await expect(page.locator('label[for="year-2024"]')).toHaveText('2024');
    });

    test('filters combine, with each other and with every year', async ({ page }) => {
      await search(page, { q: 'skrellwort', year: '', subject: 'taxes', outcome: 'passed' });

      expect((await numbers(page)).sort()).toEqual(['HB9966', 'SB9965']);
    });

    test('a choice that finds nothing is still shown as chosen', async ({ page }) => {
      await search(page, { q: 'skrellwort', chamber: 'senate', outcome: 'failed' });

      expect(await totalFound(page)).toBe(0);
      await expect(page.locator('#filter-chamber option:checked')).toHaveText('Senate (0)');
    });

    test('the sidebar applies filters, and clears them', async ({ page }) => {
      await search(page, { q: 'skrellwort' });
      await page.locator('#filter-subject').selectOption('taxes');
      await page.locator('.search-options input[type="submit"]').click();

      await expect(page).toHaveURL(/subject=taxes/);
      expect((await numbers(page)).sort()).toEqual(['HB9963', 'SB9965']);

      await page.locator('.search-filters a').click();
      await expect(page).not.toHaveURL(/subject=/);
      expect(await totalFound(page)).toBe(5);
    });

    test('paging keeps the filters', async ({ page }) => {
      await search(page, { q: 'plonkary', chamber: 'house', patron: 'ksrinivasan' });

      await expect(page.locator('ul.paging a').first()).toHaveAttribute('href', /chamber=house&patron=ksrinivasan/);
    });

    test('invalid filters are ignored', async ({ page }) => {
      await search(page, 'q=skrellwort&outcome=maybe&chamber[]=house&subject=nope&patron=nobody-here&committee=5x');

      expect(await totalFound(page)).toBe(5);
      await expect(page.locator('p.error')).toHaveCount(0);
      await expectNoPhpError(page);
    });

    test('a search of video alone has none of the bills\' filters', async ({ page }) => {
      await search(page, { q: 'flibbertine', type: 'video', chamber: 'house' });

      await expect(page.locator('.search-filters')).toHaveCount(0);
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

    test('a word finds its other forms, in bold', async ({ page }) => {
      // HB9960 says "geese" and "farms", never "goose" or "farm". (Words next to each other are in
      // bold together: "<strong>geese on quibbleton</strong>".)
      await search(page, { q: 'quibbleton goose' });
      const [hb9960] = await results(page);
      expect(await numbers(page)).toEqual(['HB9960']);
      expect(hb9960.excerpt).toMatch(/<strong>[^<]*\bgeese\b/i);

      await search(page, { q: 'quibbleton farm' });
      expect(await numbers(page)).toEqual(['HB9960']);
    });

    test('=word finds only that form of it', async ({ page }) => {
      await search(page, { q: 'quibbleton =goose' });
      expect(await totalFound(page)).toBe(0);

      await search(page, { q: 'quibbleton =geese' });
      const [hb9960] = await results(page);
      expect(hb9960.number).toBe('HB9960');
      expect(hb9960.excerpt).toMatch(/<strong>[^<]*\bgeese\b/i);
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

  // A bill's document includes the summaries of its fiscal impact statements, as text (see
  // deploy/manticore.conf). "brumblefee" is in HB9950's summary of one of its statements, and in
  // HB9951's full text.
  test.describe('fiscal impact summaries', () => {
    test('a word in a fiscal impact summary finds the bill, below a match in the full text', async ({ page }) => {
      await search(page, { q: 'brumblefee' });

      expect(await numbers(page)).toEqual(['HB9951', 'HB9950']);
      expect(await totalFound(page)).toBe(2);
    });

    test('a summary’s HTML, entities, and disclaimer are not searched', async ({ page }) => {
      // "quorblink" is only in the URL of a summary's link, and "rsquo" in its "&rsquo;". The
      // disclaimers that end the summaries name OpenAI, one ("automatically summarized") as
      // rs-machine words it now, and the other ("generated automatically") as it once did. Each
      // word is paired with "brumblefee", so that only HB9950 could match, whatever else the
      // database holds.
      const words = ['quorblink', 'rsquo', 'openai', 'automatically', 'summarized', 'generated'];
      for (const q of ['quorblink', ...words.map((word) => `${word} brumblefee`)]) {
        await search(page, { q });
        expect(await totalFound(page), q).toBe(0);
      }
    });

    test('the excerpt is still from the bill’s own summary', async ({ page }) => {
      // "dinglewort" is in both HB9950's summary and its fiscal impact summary.
      await search(page, { q: 'dinglewort' });

      const [hb9950] = await results(page);
      expect(hb9950.number).toBe('HB9950');
      expect(hb9950.excerpt).toMatch(/^Requires signs at each wombat crossing, paid for from the <strong>dinglewort<\/strong> account\.$/);
    });
  });

  // Legislators and committees are listed above the bills (see docs/search.md), from their own
  // indexes. These tests use real legislators and committees, from deploy/mysql/basic-contents.sql,
  // which CI and local databases share (unlike bills), so they check only those lists, not bills,
  // whose real matches differ between the two. They choose people and committees whose status
  // won't change: a former legislator stays former, and an ended committee stays ended. Only
  // Charniele Herring, the one current legislator, could, by leaving office.
  test.describe('legislators and committees', () => {
    // The links in a section ("legislators" or "committees"), in order.
    async function listed(page, section) {
      return page.locator(`#search-${section} li`).evaluateAll((items) => items.map((li) => ({
        name: li.querySelector('a').textContent,
        url: li.querySelector('a').getAttribute('href'),
        note: li.querySelector('.note') ? li.querySelector('.note').textContent : null,
      })));
    }

    test('matching legislators are listed above the bills, current ones first', async ({ page }) => {
      // The two Herrings match equally, so without current legislators first, Mark Herring (the
      // lower ID) would be.
      await search(page, { q: 'herring' });

      const legislators = await listed(page, 'legislators');
      expect(legislators.map((l) => l.url)).toEqual(['/legislator/clherring/', '/legislator/mrherring/']);
      expect(legislators[0].note).toBeNull();
      expect(legislators[1].note).toBe('Served until 2014');

      // Each is a card, as on the Places page, with their photo, and their chamber and district.
      const mark = page.locator('#search-legislators li').nth(1);
      await expect(mark).toHaveClass('senate');
      await expect(mark.locator('img')).toHaveAttribute('src', '/images/legislators/thumbnails/mrherring.jpg');
      await expect(mark.locator('.legislator-card-detail')).toHaveText('Senate District 33 · Served until 2014');
      await expect(page.locator('#search-legislators li').first()).toHaveClass('house');

      // The legislators come before the bills.
      await expect(page.locator('#search-legislators + h2')).toHaveText('Bills');
      await expect(page.locator('#search-legislators ~ .results')).toHaveCount(1);
      await expectNoPhpError(page);
    });

    test('a link lists all of the matching legislators', async ({ page }) => {
      // Four former legislators named Bell, of whom three are listed above the bills.
      await search(page, { q: 'bell' });
      expect(await listed(page, 'legislators')).toHaveLength(3);
      const more = page.locator('#search-legislators .more a');
      await expect(more).toHaveText('All 4 legislators');

      await more.click();
      await expect(page).toHaveURL(/[?&]type=legislators/);
      expect((await listed(page, 'legislators')).map((l) => l.url).sort()).toEqual([
        '/legislator/jbbell/',
        '/legislator/jjbell/',
        '/legislator/rbbell/',
        '/legislator/rpbell/',
      ]);
      await expect(page.locator('#search-legislators .found')).toHaveText('4 found.');
      // Only legislators: no bills, and no committees.
      await expect(page.locator('.results')).toHaveCount(0);
      await expect(page.locator('#search-committees')).toHaveCount(0);
      await expectNoPhpError(page);
    });

    test('the start of a name finds the legislator', async ({ page }) => {
      await search(page, { q: 'Surov' });

      expect((await listed(page, 'legislators')).map((l) => l.url)).toEqual(['/legislator/sasurovell/']);
    });

    test('"senator" and "delegate" find legislators of that chamber', async ({ page }) => {
      // Mark Herring was a senator; Charniele Herring is a delegate.
      await search(page, { q: 'senator herring' });
      expect((await listed(page, 'legislators')).map((l) => l.url)).toEqual(['/legislator/mrherring/']);

      await search(page, { q: 'delegate herring' });
      expect((await listed(page, 'legislators')).map((l) => l.url)).toEqual(['/legislator/clherring/']);
    });

    test('committees come before their subcommittees, which link to their pages', async ({ page }) => {
      await search(page, { q: 'Courts of Justice' });

      const committees = await listed(page, 'committees');
      expect(committees).toHaveLength(3);
      expect(committees.slice(0, 2).map((c) => c.name).sort()).toEqual([
        'House Courts of Justice Committee',
        'Senate Courts of Justice Committee',
      ]);
      expect(committees.slice(0, 2).map((c) => c.url).sort()).toEqual([
        '/committee/house/courts/',
        '/committee/senate/courts/',
      ]);

      // Then a subcommittee, which has no page of its own, and so links to its committee's.
      const [, , subcommittee] = committees;
      expect(subcommittee.name).toMatch(/ Subcommittee$/);
      expect(subcommittee.note).toMatch(/^Of the (House|Senate) Courts of Justice Committee$/);
      expect(subcommittee.url).toBe(subcommittee.note.includes('House')
        ? '/committee/house/courts/'
        : '/committee/senate/courts/');

      await expect(page.locator('#search-committees .more a')).toHaveText(/^All \d+ committees$/);
      await expectNoPhpError(page);
    });

    test('a committee that has ended is not found', async ({ page }) => {
      // Only the Senate's Commending, Memorial and Memorializing Resolution Review Subcommittee,
      // which ended in 2026, has this word.
      await search(page, { q: 'memorializing' });

      await expect(page.locator('#search-committees')).toHaveCount(0);
      await expectNoPhpError(page);
    });

    test('a search that finds only bills lists no legislators or committees', async ({ page }) => {
      await search(page, { q: 'zorblat' });

      await expect(page.locator('.search-section')).toHaveCount(0);
      await expect(page.locator('h2', { hasText: /^Bills$/ })).toHaveCount(0);
    });
  });

  // Videos, and the passages of their transcripts, are listed below the bills (see VideoSearch),
  // one result for each video. "flibbertine", "gromwell", and "wombat" are in
  // deploy/mysql/search-fixtures.sql's videos 9901 to 9903 (slugs bsv2 to bsv4).
  test.describe('video', () => {
    // Results' pictures are frames on the production video server, which the fixture videos
    // don't have there. A picture that fails to load removes itself (onerror), so whether a test
    // saw it would depend on whether the 404 came back first. Serve every frame as a 1x1 GIF.
    test.beforeEach(async ({ page }) => {
      await serveBlankFrames(page);
    });

    async function videos(page) {
      return page.locator('#search-video .video-results li').evaluateAll((items) => items.map((li) => ({
        url: li.querySelector('.video-result-title').getAttribute('href'),
        title: li.querySelector('.video-result-title').textContent,
        note: li.querySelector('.note').textContent,
        excerpt: li.querySelector('.excerpt') ? li.querySelector('.excerpt').innerHTML : null,
        // The picture, which links to the same place.
        image: li.querySelector('.video-result-picture img') ? li.querySelector('.video-result-picture img').getAttribute('src') : null,
        pictureUrl: li.querySelector('.video-result-picture').getAttribute('href'),
      })));
    }

    test('a moment in a transcript is listed below the bills, linked to when it starts', async ({ page }) => {
      await search(page, { q: 'flibbertine' });

      // One result for each video, though video 9901 has the word twice. The newer comes first,
      // since they match equally.
      expect(await videos(page)).toEqual([
        {
          url: '/video/bsv3/?t=340',
          title: 'Senate Courts of Justice',
          note: 'January 20, 2026, at 5:40',
          excerpt: 'The <strong>flibbertine</strong> question is next.',
          // The screenshot indexed nearest to 5:40, at 5:39.
          image: 'https://video.richmondsunlight.com/senate/committee/courts/20260120-9902/00000339.jpg',
          pictureUrl: '/video/bsv3/?t=340',
        },
        {
          url: expect.stringMatching(/^\/video\/bsv2\/\?t=(600|1203)$/),
          title: 'House floor session',
          note: expect.stringMatching(/^February 10, 2025, at (10:00|20:03), Del\. Charniele Herring \(D-Alexandria\)$/),
          excerpt: expect.stringContaining('<strong>flibbertine</strong> program'),
          image: expect.stringMatching(/^https:\/\/video\.richmondsunlight\.com\/house\/floor\/20250210-9901\/0000(0598|1201)\.jpg$/),
          pictureUrl: expect.stringMatching(/^\/video\/bsv2\/\?t=(600|1203)$/),
        },
      ]);

      // Below the bills, with a word about transcripts' errors.
      await expect(page.locator('.results ~ #search-video')).toHaveCount(1);
      await expect(page.locator('#search-video .disclaimer')).toHaveText(/may contain errors/);
      await expectNoPhpError(page);
    });

    test('rolling captions are searched without their repeats', async ({ page }) => {
      // Video 9902's captions repeat themselves, so the phrase is found only once they don't.
      await search(page, { q: '"gromwell tariff act"' });

      const [result] = await videos(page);
      expect(result.url).toBe('/video/bsv3/?t=300');
      expect(result.image).toBe('https://video.richmondsunlight.com/senate/committee/courts/20260120-9902/00000298.jpg');
      expect(result.excerpt).toBe('We now take up the <strong>gromwell tariff act</strong> of 2026.');
    });

    test('a moment in a transcript is linked to when the word is said', async ({ page }) => {
      // Said at 10:20, in the passage that starts at 10:00; linked to three seconds before.
      await search(page, { q: 'quillfeather' });

      const [result] = await videos(page);
      expect(result.url).toBe('/video/bsv2/?t=617');
      expect(result.note).toBe('February 10, 2025, at 10:17, Del. Charniele Herring (D-Alexandria)');
      expect(result.image).toBe('https://video.richmondsunlight.com/house/floor/20250210-9901/00000598.jpg');
    });

    test('a video without a transcript is found by what its chyrons name, and linked to it', async ({ page }) => {
      // Video 9903's chyrons name HB9950 ("Wombat crossings; signage.") at 1:00, which is also
      // found. The video links to three seconds before that chyron, with the bill as its excerpt.
      await search(page, { q: 'wombat' });

      expect(await videos(page)).toEqual([{
        url: '/video/bsv4/?t=57',
        title: 'House Agriculture Subcommittee',
        note: 'March 1, 2025, at 0:57',
        excerpt: 'HB9950: <strong>Wombat</strong> crossings; signage.',
        image: 'https://video.richmondsunlight.com/house/committee/agriculture/20250301-9903/00000060.jpg',
        pictureUrl: '/video/bsv4/?t=57',
      }]);
      expect(await numbers(page)).toEqual(['HB9950']);
    });

    test('a video found by a legislator its chyrons name is linked to their chyron', async ({ page }) => {
      // Video 9903 names Charniele Herring at 2:00.
      await search(page, { q: 'herring', type: 'video', from: '2025-03-01', to: '2025-03-01' });

      expect(await videos(page)).toEqual([{
        url: '/video/bsv4/?t=117',
        title: 'House Agriculture Subcommittee',
        note: 'March 1, 2025, at 1:57',
        excerpt: 'Del. Charniele <strong>Herring</strong> (D-Alexandria)',
        image: 'https://video.richmondsunlight.com/house/committee/agriculture/20250301-9903/00000120.jpg',
        pictureUrl: '/video/bsv4/?t=117',
      }]);
    });

    test('all of the videos can be narrowed by chamber, dates, committee, and speaker', async ({ page }) => {
      const urls = async (params) => {
        await search(page, { q: 'flibbertine', type: 'video', ...params });
        await expectNoPhpError(page);
        return (await videos(page)).map((v) => v.url.replace(/\?.*/, ''));
      };

      expect(await urls({})).toEqual(['/video/bsv3/', '/video/bsv2/']);
      await expect(page.locator('#search-video .found')).toHaveText('2 found.');
      await expect(page.locator('.results')).toHaveCount(0);

      expect(await urls({ chamber: 'senate' })).toEqual(['/video/bsv3/']);
      expect(await urls({ chamber: 'house' })).toEqual(['/video/bsv2/']);
      expect(await urls({ from: '2026-01-01' })).toEqual(['/video/bsv3/']);
      expect(await urls({ to: '2025-02-10' })).toEqual(['/video/bsv2/']);
      expect(await urls({ from: '2025-02-11', to: '2026-01-19' })).toEqual([]);
      expect(await urls({ committee: '168' })).toEqual(['/video/bsv3/']);
      expect(await urls({ speaker: 'clherring' })).toEqual(['/video/bsv2/']);

      // The form keeps what was chosen.
      await expect(page.locator('select[name="speaker"]')).toHaveValue('clherring');
    });

    // Video 9904 is a House floor session whose transcript names nobody, with a speaker list that
    // names Del. Cole, then Del. Pope Adams, then Del. Herring (see search-fixtures.sql).
    test('all of the videos list who said the words, each linked to what they said', async ({ page }) => {
      await search(page, { q: 'gribbleton', type: 'video' });
      await expectNoPhpError(page);

      const speakers = page.locator('#search-video .video-speakers li');
      expect(await speakers.evaluateAll((items) => items.map((li) => ({
        name: li.querySelector('a').textContent,
        url: li.querySelector('a').getAttribute('href'),
        note: li.querySelector('.note').textContent,
      }))).then((list) => list.sort((a, b) => a.name.localeCompare(b.name)))).toEqual([
        {
          name: 'Del. Kimberly Pope Adams (D-Dinwiddie)',
          url: '/search/?q=gribbleton&type=video&speaker=kppopeadams',
          note: 'in 1 video',
        },
        {
          name: 'Del. Nicole Cole (D-Spotsylvania)',
          url: '/search/?q=gribbleton&type=video&speaker=ntcole',
          note: 'in 1 video',
        },
      ]);

      // Following one lists only when that legislator said it, and no longer lists who said it.
      await page.locator('#search-video .video-speakers a', { hasText: 'Pope Adams' }).click();
      await page.waitForURL(/speaker=kppopeadams/);
      expect((await videos(page)).map((v) => [v.url, v.note])).toEqual([
        ['/video/bsv5/?t=117', 'January 21, 2026, at 1:57, Del. Kimberly Pope Adams (D-Dinwiddie)'],
      ]);
      await expect(page.locator('#search-video .video-speakers')).toHaveCount(0);
    });

    test('who said the words is narrowed by the other filters', async ({ page }) => {
      await search(page, { q: 'gribbleton', type: 'video', chamber: 'senate' });

      await expect(page.locator('#search-video .video-speakers')).toHaveCount(0);
    });

    test('a speaker, without any words, lists every video they speak in, newest first', async ({ page }) => {
      // From before video 15141, whose speakers come from elsewhere in the fixtures.
      await search(page, { q: '', type: 'video', speaker: 'clherring', to: '2026-01-25' });
      await expectNoPhpError(page);

      expect((await videos(page)).map((v) => [v.url, v.note, v.excerpt])).toEqual([
        // A video in which her turn has no transcript is linked to where the list first names her.
        ['/video/bsv5/?t=477', 'January 21, 2026, at 7:57, Del. Charniele Herring (D-Alexandria)', null],
        // As is a video without any transcript, from its name plate.
        ['/video/bsv4/?t=117', 'March 1, 2025, at 1:57, Del. Charniele Herring (D-Alexandria)', null],
        // A transcribed one is linked to the first passage she's credited with, excerpted from its start.
        [
          '/video/bsv2/?t=600',
          'February 10, 2025, at 10:00, Del. Charniele Herring (D-Alexandria)',
          'Thank you, Madam Speaker. The flibbertine program has served our schools well. The quillfeather fund is next.',
        ],
      ]);
      await expect(page.locator('#search-video .found')).toHaveText('3 found.');

      // The form has a place for words, to find when she said them.
      await expect(page.locator('#search-video input[name="q"]')).toHaveValue('');
      await page.locator('#search-video input[name="q"]').fill('quillfeather');
      await page.locator('#search-video input[type="submit"]').click();
      await page.waitForURL(/q=quillfeather/);
      expect((await videos(page)).map((v) => v.url)).toEqual(['/video/bsv2/?t=617']);
    });

    test('a search of video that fails still has a search box', async ({ page }) => {
      await search(page, { q: '"zorblat', type: 'video' });

      await expect(page.locator('p.error')).toHaveCount(1);
      await expect(page.locator('input[name="q"].search')).toBeVisible();
    });

    test('a search that finds no video lists none', async ({ page }) => {
      await search(page, { q: 'zorblat' });

      await expect(page.locator('#search-video')).toHaveCount(0);
    });
  });

  // The sidebar's checkboxes (in[]) limit the search to some kinds of material, all of which are
  // searched by default. Fiscal impact statements are part of bills' index, so choosing bills,
  // statements, or both chooses which of the bills' fields are searched.
  test.describe('limiting the kinds of material searched', () => {
    test('every kind is checked by default', async ({ page }) => {
      await search(page, { q: 'zorblat' });

      for (const kind of ['bills', 'fiscal', 'legislators', 'committees', 'video']) {
        await expect(page.locator(`#in-${kind}`)).toBeChecked();
      }
    });

    test('bills alone leave out a match only in a fiscal impact summary', async ({ page }) => {
      await search(page, 'q=brumblefee&in[]=bills');

      expect(await numbers(page)).toEqual(['HB9951']);
      await expect(page.locator('#in-bills')).toBeChecked();
      await expect(page.locator('#in-fiscal')).not.toBeChecked();
    });

    test('fiscal impact statements alone find only a match in them, excerpted from them', async ({ page }) => {
      await search(page, 'q=dinglewort&in[]=fiscal');

      const found = await results(page);
      expect(found.map((r) => r.number)).toEqual(['HB9950']);
      expect(found[0].excerpt).toContain('from the <strong>dinglewort</strong> account');
      expect(found[0].excerpt).toMatch(/^According to the fiscal impact statement/);
      expect(found[0].excerpt).not.toMatch(/OpenAI/);
    });

    test('without bills, only the other kinds chosen are listed', async ({ page }) => {
      await search(page, 'q=flibbertine&in[]=video&in[]=committees');

      await expect(page.locator('#search-video')).toHaveCount(1);
      await expect(page.locator('.results')).toHaveCount(0);
      await expectNoPhpError(page);
    });

    test('one kind other than bills lists all of it', async ({ page }) => {
      await search(page, 'q=herring&in[]=legislators');

      await expect(page.locator('#search-legislators p.found')).toBeVisible();
      await expect(page.locator('#search-video')).toHaveCount(0);
      await expect(page.locator('.results')).toHaveCount(0);
    });

    test('a kind left out is not listed with the bills', async ({ page }) => {
      await search(page, 'q=flibbertine&in[]=bills&in[]=fiscal');

      await expect(page.locator('#search-video')).toHaveCount(0);
    });

    test('nothing found says so', async ({ page }) => {
      await search(page, 'q=xyzzyplugh&in[]=video&in[]=committees');

      await expect(page.locator('text=Nothing was found.')).toBeVisible();
      await expect(page.locator('p.error')).toHaveCount(0);
    });

    test('paging keeps the choice', async ({ page }) => {
      await search(page, 'q=plonkary&in[]=bills');

      await expect(page.locator('ul.paging a').first()).toHaveAttribute('href', /in%5B%5D=bills/);
    });

    test('the sidebar searches again for the same words', async ({ page }) => {
      await search(page, { q: 'brumblefee' });
      await page.locator('#in-bills').uncheck();
      await page.locator('.box input[type="submit"]').click();

      await expect(page).toHaveURL(/q=brumblefee/);
      expect(await numbers(page)).toEqual(['HB9950']);
      await expect(page.locator('#in-bills')).not.toBeChecked();
    });
  });

  test.describe('odd input', () => {
    // Manticore rejects these as syntax errors, and search.php shows the error. That's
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
