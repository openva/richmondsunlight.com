// The site's own front-end widgets: tooltips, the portfolio tab, tabs, the header's date, tag
// suggestions, the password strength meter, sortable tables, and the maps. These check what
// people see and do, not which library does it, so that they pass both before and after a
// library is replaced (see docs/outdated.md, Phase 3).
const { test, expect } = require('@playwright/test');

// The tooltips and tag suggestions get their data from the API, which locally is http://api/. The
// site's Content Security Policy allows only HTTPS connections, as in production, where the API is
// HTTPS, so the browser would block them here.
test.use({ bypassCSP: true });

async function loginTestUser(page) {
  const resp = await page.request.post('/account/login/', {
    form: {
      'form_data[email]': 'testuser@example.com',
      'form_data[password]': 'password123',
      submit: 'Log In',
      'form_data[return_uri]': '/',
    },
    maxRedirects: 0,
  });
  const match = (resp.headers()['set-cookie'] || '').match(/PHPSESSID=([^;]+)/);
  if (!match) {
    throw new Error('Login did not return a PHPSESSID cookie');
  }
  await page.context().addCookies([
    { name: 'PHPSESSID', value: match[1], domain: 'rs_web', path: '/', secure: false },
  ]);
}

// Collects the page's uncaught JavaScript errors.
function collectErrors(page) {
  const errors = [];
  page.on('pageerror', (error) => errors.push(error.message));
  return errors;
}

// Moves the mouse away from anything with a tooltip, and from any tooltip (which are kept 5px from
// the window's left edge).
async function moveAway(page) {
  await page.mouse.move(1, 1);
}

test.describe('Tooltips', () => {
  test('a mention of a bill shows its sponsor and summary on hover', async ({ page }) => {
    await page.goto('/bills/');
    const link = page.locator('a.balloon[href="/bill/2025/hb41/"]').first();
    const summary = page.getByText(/Requires the Board of Education to include in the Standards of Learning/);
    await expect(summary).toHaveCount(0);

    await link.hover();
    await expect(summary).toBeVisible();
    await expect(page.locator('.tooltip').getByText(/^Del\. Chad Green \(R-/)).toBeVisible();

    await moveAway(page);
    await expect(summary).toBeHidden();
  });

  test('a mention of a legislator shows whom they represent on hover', async ({ page }) => {
    await page.goto('/bill/2025/hb41/');
    const text = page.getByText(/Represents: Counties of Gloucester/);

    await page.locator('a.legislator[href="/legislator/wcgreen/"]').first().hover();
    await expect(text).toBeVisible();
    await expect(page.getByText(/Took Office: January 2024/)).toBeVisible();

    await moveAway(page);
    await expect(text).toBeHidden();
  });

  test('a section of the Code that a bill amends shows its catch line and place on hover', async ({ page }) => {
    const errors = collectErrors(page);
    await page.goto('/bill/2025/sb1031/');
    const tip = page.locator('.tooltip');

    await page.locator('a.code[href="https://vacode.org/18.2-77/"]').hover();
    await expect(tip.getByText('§ 18.2-77. Burning or destroying dwelling house, etc')).toBeVisible();
    await expect(tip.getByText('Title 18.2, Crimes and Offenses Generally › Chapter 5, Crimes Against '
      + 'Property › Article 1, Arson and Related Crimes')).toBeVisible();
    await expect(tip.getByText(/^Cited by \d+ other sections? of the Code\.$/)).toBeVisible();

    await moveAway(page);
    await expect(tip.getByText(/Burning or destroying/)).toBeHidden();
    expect(errors).toEqual([]);
  });

  test('a section of the Code cited in the text of a bill shows its catch line and place on hover', async ({ page }) => {
    const errors = collectErrors(page);
    // The version of the bill that cites the section, which isn't the one shown first.
    await page.goto('/bill/2025/sb1031/fulltext/#SB1031');
    const tip = page.locator('.tooltip');

    await page.locator('a.code[href="https://vacode.org/18.2-77/"]:visible').first().hover();
    await expect(tip.getByText('§ 18.2-77. Burning or destroying dwelling house, etc')).toBeVisible();
    await expect(tip.getByText('Title 18.2, Crimes and Offenses Generally › Chapter 5, Crimes Against '
      + 'Property › Article 1, Arson and Related Crimes')).toBeVisible();

    await moveAway(page);
    await expect(tip.getByText(/Burning or destroying/)).toBeHidden();
    expect(errors).toEqual([]);
  });

  test('a defined term shows its definition in the section that the bill amends on hover', async ({ page }) => {
    const errors = collectErrors(page);
    // Which terms are marked depends on vacode.org, so mark one here, before the page's own scripts
    // look for them.
    await page.addInitScript(() => {
      window.section_number = '18.2-77';
      document.addEventListener('DOMContentLoaded', () => {
        document.querySelector('h1').insertAdjacentHTML('beforebegin', '<p><span class="dictionary">quibbleton</span></p>');
      });
    });
    // As vacode.org replies: JSON that browsers won't run as a script, and, without a section, a list.
    await page.route('https://vacode.org/api/dictionary/quibbleton/**', (route) => {
      const definition = { definition: '"Quibbleton" means a test.', section_number: '18.2-76', url: '/18.2-76/' };
      const section = new URL(route.request().url()).searchParams.get('section');
      return route.fulfill({
        json: section === '18.2-77' ? definition : { 0: definition, api_version: '1.0' },
        headers: { 'Access-Control-Allow-Origin': '*', 'X-Content-Type-Options': 'nosniff' },
      });
    });
    await page.goto('/bill/2025/sb1031/fulltext/');
    const tip = page.locator('.tooltip');

    await page.locator('span.dictionary', { hasText: 'quibbleton' }).hover();
    await expect(tip.getByText('"Quibbleton" means a test.')).toBeVisible();
    await expect(tip.locator('a[href="https://vacode.org/18.2-76/"]')).toBeVisible();

    await moveAway(page);
    await expect(tip.getByText(/means a test/)).toBeHidden();
    expect(errors).toEqual([]);
  });

  test('a help icon shows its help on hover, and clicking it stays on the page', async ({ page }) => {
    await page.goto('/legislator/aqaskew/');
    // The image, because the link around it, which it floats in, has no size of its own.
    const icon = page.locator('a.help-icon-link[data-help-url="/help/partisanship/"] img').first();
    const help = page.getByText(/is a measure of where a legislator is on the left-to-right/);

    await icon.hover();
    await expect(help).toBeVisible();

    await icon.click();
    await expect(page).toHaveURL(/\/legislator\/aqaskew\/$/);

    await moveAway(page);
    await expect(help).toBeHidden();
  });

  test('a tooltip stays open while the mouse is over it', async ({ page }) => {
    await page.goto('/bills/');
    const link = page.locator('a.balloon[href="/bill/2025/hb41/"]').first();
    const summary = page.getByText(/Requires the Board of Education to include in the Standards of Learning/);

    await link.hover();
    await expect(summary).toBeVisible();
    await summary.hover();
    await page.waitForTimeout(500);
    await expect(summary).toBeVisible();
  });
});

test.describe('Portfolio tab', () => {
  test('it slides out when its handle is clicked, and back when the page is', async ({ page }) => {
    await loginTestUser(page);
    await page.goto('/bill/2025/hb41/');
    const viewport = page.viewportSize();
    const list = page.locator('#portfolio-list');
    const handle = page.locator('#portfolio-sidebar a.handle');

    await expect(handle).toBeVisible();
    await page.waitForTimeout(700); // Any slide-in animation.
    expect((await list.boundingBox()).x).toBeGreaterThanOrEqual(viewport.width - 1);

    await handle.click();
    await expect(page).toHaveURL(/\/bill\/2025\/hb41\/$/);
    await expect.poll(async () => (await list.boundingBox()).x + (await list.boundingBox()).width)
      .toBeLessThanOrEqual(viewport.width + 1);

    await page.mouse.click(200, 400);
    await expect.poll(async () => (await list.boundingBox()).x)
      .toBeGreaterThanOrEqual(viewport.width - 1);
  });
});

test.describe('Tabs', () => {
  test('clicking a tab shows its section and hides the others', async ({ page }) => {
    await page.goto('/legislator/aqaskew/');
    await expect(page.locator('#bio')).toBeVisible();
    await expect(page.locator('#media')).toBeHidden();

    await page.locator('.tabs > ul a[href="#media"]').click();
    await expect(page.locator('#media')).toBeVisible();
    await expect(page.locator('#bio')).toBeHidden();
  });

  test('a section named in the URL opens first', async ({ page }) => {
    await page.goto('/legislator/aqaskew/#video');
    await expect(page.locator('#video')).toBeVisible();
    await expect(page.locator('#bio')).toBeHidden();
  });

  test('when the tabs do not fit, a menu chooses the section', async ({ page }) => {
    await page.goto('/legislator/aqaskew/');
    await page.addStyleTag({ content: '.tabs > ul { max-width: 60px; }' });
    await page.evaluate(() => window.dispatchEvent(new Event('resize')));

    const menu = page.locator('select.tabs-dropdown').first();
    await expect(menu).toBeVisible();
    await menu.selectOption({ label: 'Media' });
    await expect(page.locator('#media')).toBeVisible();
    await expect(page.locator('#bio')).toBeHidden();
  });

  test('the legislators list’s Districts tab shows its map', async ({ page }) => {
    const errors = collectErrors(page);
    await page.goto('/legislators/');
    await page.locator('.tabs > ul a[href="#districts"]').click();
    await expect(page.locator('#districts')).toBeVisible();
    await expect(page.locator('#names')).toBeHidden();
    expect(errors).toEqual([]);
  });
});

test('the header shows today’s date', async ({ page }) => {
  await page.goto('/');
  const expected = await page.evaluate(() =>
    new Date().toLocaleDateString('en-US', { weekday: 'long', month: 'long', day: '2-digit', year: 'numeric' })
  );
  await expect(page.locator('#date')).toHaveText(expected);
});

test.describe('Tag suggestions', () => {
  test('typing part of a tag suggests tags, and choosing one adds it', async ({ page }) => {
    await page.goto('/bill/2025/hb41/');
    const input = page.locator('form[action="/process-tags.php"] input:not([type="hidden"]):not([type="submit"]):visible');
    await input.click();
    await input.pressSequentially('taxa', { delay: 50 });

    const suggestion = page.getByText('taxation', { exact: true });
    await expect(suggestion).toBeVisible();
    await suggestion.click();
    await expect(page.locator('#tags')).toHaveValue(/taxation/);
  });
});

test.describe('Password strength', () => {
  test('a weak password is called weak, and a strong one strong', async ({ page }) => {
    await page.goto('/account/register/');
    const password = page.locator('#password');
    const text = page.locator('#password-strength-text');

    await password.fill('password');
    await expect(text).toContainText('Worst');
    await expect(page.locator('#password-strength-meter')).toHaveJSProperty('value', 0);

    await password.fill('vivid harbor mosaic 47 lantern quiet');
    await expect(text).toContainText('Strong');
    await expect(page.locator('#password-strength-meter')).toHaveJSProperty('value', 4);

    await password.fill('');
    await expect(text).toHaveText('');
  });
});

test.describe('Sortable tables', () => {
  test('clicking a heading sorts by that column, and clicking again reverses it', async ({ page }) => {
    await page.goto('/legislators/detailed/');
    const parties = async () => (await page.locator('#legislators tbody tr td:nth-child(3)').allInnerTexts())
      .map((s) => s.trim());
    const heading = page.locator('#legislators th', { hasText: 'Party' });

    await heading.click();
    let values = await parties();
    expect(new Set(values).size).toBeGreaterThan(1);
    expect(values).toEqual([...values].sort());

    await heading.click();
    values = await parties();
    expect(values).toEqual([...values].sort().reverse());
  });
});

test.describe('Pages run without JavaScript errors', () => {
  for (const path of [
    '/',
    '/bill/2025/hb41/',
    '/legislator/aqaskew/',
    '/legislators/',
    '/legislators/detailed/',
    '/bills/',
    '/account/register/',
  ]) {
    test(path, async ({ page }) => {
      const errors = collectErrors(page);
      await page.goto(path);
      await page.waitForLoadState('load');
      await page.waitForTimeout(500);
      expect(errors).toEqual([]);
    });
  }
});
