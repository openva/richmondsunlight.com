const { test, expect } = require('@playwright/test');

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

  const setCookie = resp.headers()['set-cookie'] || '';
  const match = setCookie.match(/PHPSESSID=([^;]+)/);
  if (!match) {
    throw new Error('Login did not return a PHPSESSID cookie');
  }

  await page.context().addCookies([
    // secure: false so the cookie is sent over HTTP in the test environment
    { name: 'PHPSESSID', value: match[1], domain: 'rs_web', path: '/', secure: false },
  ]);
}

// Log in as any test user (see deploy/mysql/test-users.sql).
async function loginAs(page, email) {
  const resp = await page.request.post('/account/login/', {
    form: {
      'form_data[email]': email,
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

// Post to process-actions.php as a script does, with the session's CSRF token.
async function act(page, form) {
  await page.goto('/portfolios/');
  const token = await page.locator('input[name="csrf_token"]').first().inputValue();
  const resp = await page.request.post('/photosynthesis/process-actions.php', {
    form: { ...form, csrf_token: token },
    headers: { 'X-Requested-With': 'XMLHttpRequest' },
  });
  return resp.json();
}

// Open the dialog for creating a portfolio, on /portfolios/.
async function openCreate(page) {
  await page.locator('p.create-portfolio a').click();
  await expect(page.locator('dialog#create-portfolio')).toBeVisible();
}

// The hash of the newest of the logged-in user's portfolios with this name.
async function hashOf(page, name) {
  await page.goto('/portfolios/');
  const portfolio = page.locator('.portfolio', { has: page.locator('h1', { hasText: name }) }).last();
  return (await portfolio.getAttribute('id')).replace('portfolio-', '');
}

test.describe('Photosynthesis', () => {
  test('/portfolios/ loads for logged-in user and shows portfolio', async ({ page }) => {
    await loginTestUser(page);
    await page.goto('/portfolios/');

    await expect(page.getByLabel('Bill #')).toBeVisible({ timeout: 10000 });
    // Use exact heading match to avoid matching "Public Test Portfolio" as a substring
    await expect(page.getByRole('heading', { name: 'Test Portfolio', exact: true })).toBeVisible({ timeout: 10000 });
    await expect(page.getByRole('cell', { name: 'HB2049' }).first()).toBeVisible({ timeout: 10000 });
  });

  test('logged-in user can add a bill to a portfolio', async ({ page }) => {
    await loginTestUser(page);
    await page.goto('/portfolios/');

    // Fill the bill number and select the portfolio, then submit the form
    await page.getByLabel('Bill #').fill('HB41');
    // Test user has 2 portfolios, so a <select> is rendered
    await page.selectOption('select[name="portfolio"]', 'pwt01');
    await Promise.all([
      page.waitForNavigation({ timeout: 10000 }),
      page.click('input[type="submit"][value="Add"]'),
    ]);

    // HB41 should now appear in the Test Portfolio table
    await expect(page.locator('#listing-pwt01').getByRole('cell', { name: 'HB41' })).toBeVisible({ timeout: 15000 });
  });

  test('logged-in user can create a new portfolio', async ({ page }) => {
    await loginTestUser(page);
    await page.goto('/portfolios/');
    await openCreate(page);

    const portfolioName = `Playwright Portfolio ${Date.now()}`;
    const createForm = page.locator('form:has(input[name="add-portfolio"])');
    await createForm.locator('input[name="form_data[name]"]').fill(portfolioName);
    await createForm.locator('input[type="submit"][value="Create"]').click();

    // It goes to the new portfolio, which has its name as a heading.
    await expect(page).toHaveURL(/\/portfolios\/#[a-z0-9]{5}$/, { timeout: 10000 });
    await expect(page.locator('h1').filter({ hasText: portfolioName })).toBeVisible({ timeout: 15000 });
  });

  test('a bill can’t be added to another user’s portfolio', async ({ page }) => {
    await loginTestUser(page);
    await page.goto('/portfolios/');
    const token = await page.locator('input[name="csrf_token"]').first().inputValue();
    // pwt04 is tester@example.com's.
    const resp = await page.request.post('/photosynthesis/process-actions.php', {
      form: { 'add-bill': 'HB41', portfolio: 'pwt04', csrf_token: token },
      headers: { 'X-Requested-With': 'XMLHttpRequest' },
    });
    expect(resp.status()).toBe(422);
    expect((await resp.json()).success).toBe(false);
  });

  test('a bill or a portfolio can’t be deleted without the page’s token, or by a link', async ({ page }) => {
    await loginTestUser(page);
    await page.goto('/portfolios/');
    const record = await page.locator('#listing-pwt01 form.delete-bill input[name="delete-bill"]').first().inputValue();

    const ajax = { 'X-Requested-With': 'XMLHttpRequest' };
    for (const form of [{ 'delete-bill': record }, { 'delete-bill': record, csrf_token: 'wrong' }, { 'delete-portfolio': 'pwt01' }]) {
      const resp = await page.request.post('/photosynthesis/process-actions.php', { form, headers: ajax });
      expect(resp.status(), JSON.stringify(form)).toBe(403);
    }
    // The old links, which a page elsewhere could have sent people to, are gone.
    for (const path of [`/photosynthesis/delete/${record}/`, '/photosynthesis/portfolios/delete/pwt01/']) {
      expect([404, 405], path).toContain((await page.request.get(path, { maxRedirects: 0 })).status());
    }

    await page.goto('/portfolios/');
    await expect(page.locator(`#listing-pwt01 input[value="${record}"]`)).toHaveCount(1);
  });

  test('a portfolio’s name is shown as text, and the portfolio can be deleted', async ({ page }) => {
    await loginTestUser(page);
    await page.goto('/portfolios/');
    const name = `<script>window.portfolioXss = 1</script><b>Bold</b> ${Date.now()}`;
    await openCreate(page);
    const createForm = page.locator('form:has(input[name="add-portfolio"])');
    await createForm.locator('input[name="form_data[name]"]').fill(name);
    await createForm.locator('input[name="form_data[notes]"], textarea[name="form_data[notes]"]').fill('<img src=x onerror="window.notesXss = 1">Notes');
    await Promise.all([page.waitForNavigation(), createForm.locator('input[type="submit"][value="Create"]').click()]);

    const heading = page.locator('h1').filter({ hasText: name });
    await expect(heading).toBeVisible({ timeout: 15000 });
    expect(await page.evaluate(() => window.portfolioXss)).toBeUndefined();
    expect(await page.evaluate(() => window.notesXss)).toBeUndefined();
    const portfolio = page.locator('.portfolio', { has: heading });
    await expect(portfolio.locator('h1 b')).toHaveCount(0);

    page.once('dialog', dialog => dialog.accept());
    await Promise.all([page.waitForNavigation(), portfolio.locator('form.delete-portfolio button').click()]);
    await expect(page.locator('h1').filter({ hasText: name })).toHaveCount(0);
  });

  test('a user with no organization can make a second portfolio, and a smart portfolio', async ({ page }) => {
    await loginAs(page, 'tester@example.com');
    await page.goto('/portfolios/');
    const stamp = Date.now();

    await openCreate(page);
    const normal = page.locator('form:has(input[name="add-portfolio"])');
    await normal.locator('input[name="form_data[name]"]').fill(`Second ${stamp}`);
    await Promise.all([page.waitForNavigation(), normal.locator('input[type="submit"]').click()]);
    await expect(page.locator('h1', { hasText: `Second ${stamp}` })).toBeVisible();
    // Bills can now be added to either.
    await expect(page.locator('#add-bill-form select[name="portfolio"] option[value="pwt04"]')).toHaveCount(1);

    await openCreate(page);
    await page.locator('a[href="#create-smart-portfolio"]').click();
    const smart = page.locator('form:has(input[name="add-smart-portfolio"])');
    await smart.locator('input[name="form_data[name]"]').fill(`Dogs ${stamp}`);
    await smart.locator('#new-smart-tag-1').fill('police dogs');
    await Promise.all([page.waitForNavigation(), smart.locator('input[type="submit"]').click()]);

    const dogs = page.locator('.portfolio', { has: page.locator('h1', { hasText: `Dogs ${stamp}` }) });
    await expect(dogs.locator('.type')).toHaveText('Smart Portfolio');
    await expect(dogs.locator('.criteria')).toContainText('Bills tagged police dogs');
    await expect(dogs.getByRole('cell', { name: 'HB1591' })).toBeVisible();
    await expect(dogs.locator('.visibility')).toContainText('Public');

    for (const name of [`Second ${stamp}`, `Dogs ${stamp}`]) {
      expect((await act(page, { 'delete-portfolio': await hashOf(page, name) })).success).toBe(true);
    }
  });

  test('a bill page has a checkbox for each portfolio, each adding or removing the bill', async ({ page }) => {
    await loginAs(page, 'testuser@example.com');
    const bill = '/bill/2025/hb1561/';
    const box = (hash) => page.locator(`#track-bill input.track-portfolio[data-portfolio="${hash}"]`);
    const posted = () => page.waitForResponse(r => r.url().includes('/photosynthesis/process-actions.php'));

    await page.goto(bill);
    for (const hash of ['pwt01', 'pwtp1']) {
      if (await box(hash).isChecked()) {
        await Promise.all([posted(), box(hash).uncheck()]);
      }
    }

    // Checking two puts it in both.
    for (const hash of ['pwt01', 'pwtp1']) {
      const [resp] = await Promise.all([posted(), box(hash).check()]);
      expect(resp.status(), hash).toBe(200);
    }
    await page.reload();
    await expect(box('pwt01')).toBeChecked();
    await expect(box('pwtp1')).toBeChecked();
    await page.goto('/portfolios/');
    await expect(page.locator('#listing-pwt01').getByRole('cell', { name: 'HB1561' })).toBeVisible();
    await expect(page.locator('#listing-pwtp1').getByRole('cell', { name: 'HB1561' })).toBeVisible();

    // Unchecking one takes it out of that one only.
    await page.goto(bill);
    const [resp] = await Promise.all([posted(), box('pwt01').uncheck()]);
    expect(resp.status()).toBe(200);
    await page.reload();
    await expect(box('pwt01')).not.toBeChecked();
    await expect(box('pwtp1')).toBeChecked();

    await Promise.all([posted(), box('pwtp1').uncheck()]);
  });

  test('a bill in a smart portfolio is listed with it, with no checkbox for it', async ({ page }) => {
    await loginAs(page, 'testuser@example.com');
    const name = `Police dog bills ${Date.now()}`;
    expect((await act(page, { 'add-smart-portfolio': 'y', 'form_data[name]': name, 'form_data[tag]': 'police dogs' })).success).toBe(true);
    const hash = await hashOf(page, name);

    await page.goto('/bill/2025/hb1591/');
    const tracker = page.locator('#track-bill');
    await expect(tracker.locator('.track-smart', { hasText: name })).toContainText('tagged police dogs');
    await expect(tracker.locator(`input[data-portfolio="${hash}"]`)).toHaveCount(0);
    await expect(tracker.locator('input[data-portfolio="pwt01"]')).toHaveCount(1);

    expect((await act(page, { 'delete-portfolio': hash })).success).toBe(true);
  });

  test('the portfolio tab lists a private portfolio’s bills', async ({ page }) => {
    await loginAs(page, 'testuser@example.com');
    await page.goto('/bill/2025/hb41/');
    const list = page.locator('#portfolio-list');
    // pwt01, "Test Portfolio," is private, and has HB2049.
    const heading = list.locator('h6', { hasText: /^Test Portfolio/ });
    await expect(heading).toContainText('(private)');
    await expect(list.locator('a[href="/bill/2025/hb2049/"]').first()).toHaveText('HB2049');
    await expect(page.locator('#portfolio-sidebar')).toBeVisible();
  });

  test('a bill’s page lists each person tracking it once', async ({ page, request }) => {
    await loginAs(page, 'testuser@example.com');
    // A second public portfolio with HB2049, which pwtp1 has too.
    const name = `Also public ${Date.now()}`;
    expect((await act(page, { 'add-portfolio': 'y', 'form_data[name]': name, 'form_data[public]': 'y' })).success).toBe(true);
    const hash = await hashOf(page, name);
    expect((await act(page, { 'add-bill': 'HB2049', portfolio: hash })).success).toBe(true);

    // As somebody who isn't logged in.
    const html = await (await request.get('/bill/2025/hb2049/')).text();
    const tracked = html.match(/This bill is being tracked by (.*?)<\/p>/s);
    expect(tracked).not.toBeNull();
    expect(tracked[1].match(/Test Organization/g)).toHaveLength(1);

    expect((await act(page, { 'delete-portfolio': hash })).success).toBe(true);
  });

  test('a smart portfolio made by tag lists its bills, privately and publicly', async ({ page }) => {
    await loginAs(page, 'testuser@example.com');
    await page.goto('/portfolios/');
    const name = `By tag ${Date.now()}`;
    await openCreate(page);
    await page.locator('a[href="#create-smart-portfolio"]').click();
    const form = page.locator('form:has(input[name="add-smart-portfolio"])');
    await form.locator('input[name="form_data[name]"]').fill(name);
    // The tag box suggests tags.
    await expect(form.locator('datalist option[value="police dogs"]')).toHaveCount(1);
    // Two tags, both of which a bill must have: of the bills tagged "tax credit," only HB1591 is
    // also tagged "police dogs."
    await form.locator('#new-smart-tag-1').fill('Police Dogs');
    await form.locator('#new-smart-tag-2').fill('tax credit');
    await Promise.all([page.waitForNavigation(), form.locator('input[type="submit"]').click()]);

    const portfolio = page.locator('.portfolio', { has: page.locator('h1', { hasText: name }) });
    await expect(portfolio.locator('.criteria')).toHaveText('Bills tagged police dogs and tax credit.');
    await expect(portfolio.getByRole('cell', { name: 'HB1591' })).toBeVisible();
    // (Each bill has a row, and a row for its notes.)
    await expect(portfolio.locator(`#listing-${await hashOf(page, name)} tbody tr:not(.notes)`)).toHaveCount(1);
    const hash = await hashOf(page, name);

    await page.goto(`/portfolios/${hash}/`);
    await expect(page.locator('#public-portfolio')).toContainText('HB1591');

    expect((await act(page, { 'delete-portfolio': hash })).success).toBe(true);
  });

  // The bills are deploy/mysql/search-fixtures.sql's.
  test('a smart portfolio made by keywords lists the bills that mention them, and its form shows them', async ({ page }) => {
    await loginAs(page, 'testuser@example.com');
    await page.goto('/portfolios/');
    const name = `By keyword ${Date.now()}`;
    await openCreate(page);
    await page.locator('a[href="#create-smart-portfolio"]').click();
    const form = page.locator('form:has(input[name="add-smart-portfolio"])');
    await form.locator('input[name="form_data[name]"]').fill(name);
    await form.locator('#new-smart-keywords').fill('“vexil plorn”');
    await Promise.all([page.waitForNavigation(), form.locator('input[type="submit"]').click()]);

    // HB9907 has the phrase; HB9908 has both words, but apart.
    const hash = await hashOf(page, name);
    const portfolio = page.locator('.portfolio', { has: page.locator('h1', { hasText: name }) });
    await expect(portfolio.locator('.criteria')).toHaveText('Bills mentioning "vexil plorn".');
    await expect(portfolio.locator(`#listing-${hash} tbody tr:not(.notes)`)).toHaveCount(1);
    await expect(portfolio.getByRole('cell', { name: 'HB9907' })).toBeVisible();

    // Changing them changes its bills.
    await page.goto(`/portfolios/edit/${hash}/`);
    await expect(page.locator('#keywords')).toHaveValue('"vexil plorn"');
    await page.locator('#keywords').fill('vexil permit');
    await Promise.all([page.waitForNavigation(), page.locator('#submit').click()]);
    await expect(portfolio.getByRole('cell', { name: 'HB9909' })).toBeVisible();
    await expect(portfolio.locator(`#listing-${hash} tbody tr:not(.notes)`)).toHaveCount(1);

    // Keywords too short to be found are refused.
    await page.goto(`/portfolios/edit/${hash}/`);
    await page.locator('#keywords').fill('AI');
    await Promise.all([page.waitForNavigation(), page.locator('#submit').click()]);
    await expect(page.locator('#messages')).toContainText('at least three letters');

    await page.goto('/portfolios/');
    expect((await act(page, { 'delete-portfolio': hash })).success).toBe(true);
  });

  test('a smart portfolio’s form shows what’s saved, and needs a criterion', async ({ page }) => {
    await loginAs(page, 'testuser@example.com');
    const name = `Saved ${Date.now()}`;
    // Chad Green (506), and House Education (6).
    expect((await act(page, { 'add-smart-portfolio': 'y', 'form_data[name]': name, 'form_data[patron_id]': '506', 'form_data[committee_id]': '6' })).success).toBe(true);
    const hash = await hashOf(page, name);

    await page.goto(`/portfolios/edit/${hash}/`);
    await expect(page.locator('#patron')).toHaveValue('506');
    await expect(page.locator('#committee')).toHaveValue('6');
    await expect(page.locator('input[name="form_data[tags][]"]')).toHaveCount(3);
    await expect(page.locator('#tag-1')).toHaveValue('');
    await expect(page.locator('.warning')).toContainText('except those you’ve written notes on');

    // Taking every criterion away is refused, before the form is sent.
    await page.locator('#patron').selectOption('');
    await page.locator('#committee').selectOption('');
    await page.locator('#submit').click();
    await expect(page).toHaveURL(new RegExp(`/portfolios/edit/${hash}/$`));
    expect(await page.locator('#keywords').evaluate((input) => input.validationMessage)).toContain('Enter a keyword or a tag, or choose a patron or a committee');
    await expect(page.locator('#messages')).toHaveCount(0);

    // And when it's saved, if it's sent anyway, as without the script. (The button, named "submit,"
    // hides the form's submit(), which doesn't send the button, which the page looks for.)
    await Promise.all([page.waitForNavigation(), page.locator('#submit').evaluate((button) => {
      const pressed = Object.assign(document.createElement('input'), { type: 'hidden', name: 'submit', value: 'Save Changes' });
      button.form.append(pressed);
      HTMLFormElement.prototype.submit.call(button.form);
    })]);
    await expect(page.locator('#messages')).toContainText('needs a keyword, a tag, a patron, or a committee');

    // Without a criterion, it can't be made, either.
    expect((await act(page, { 'add-smart-portfolio': 'y', 'form_data[name]': name })).success).toBe(false);
    await page.goto('/portfolios/');
    expect((await act(page, { 'delete-portfolio': hash })).success).toBe(true);
  });

  test('a smart portfolio’s form is checked before it’s sent', async ({ page }) => {
    await loginAs(page, 'testuser@example.com');
    await page.goto('/portfolios/');
    await openCreate(page);
    await page.locator('a[href="#create-smart-portfolio"]').click();
    const form = page.locator('form:has(input[name="add-smart-portfolio"])');
    const name = form.locator('input[name="form_data[name]"]');
    const tag = form.locator('#new-smart-tag-1');
    const keywords = form.locator('#new-smart-keywords');
    const sent = [];
    page.on('request', (request) => {
      if (request.method() === 'POST') {
        sent.push(request.url());
      }
    });
    const message = (locator) => locator.evaluate((input) => input.validationMessage);

    // A name of only spaces.
    await name.fill('   ');
    await tag.fill('education');
    await form.locator('input[type="submit"]').click();
    expect(await message(name)).toContain('Give this portfolio a name');

    // No keyword, tag, patron, or committee.
    const title = `Checked ${Date.now()}`;
    await name.fill(title);
    await tag.fill('  ');
    await form.locator('input[type="submit"]').click();
    expect(await message(keywords)).toContain('Enter a keyword or a tag, or choose a patron or a committee');
    // Trying again, unchanged, still isn't sent.
    await form.locator('input[type="submit"]').click();
    expect(sent).toEqual([]);
    await expect(page.locator('#messages')).toHaveCount(0);

    // Choosing one clears the message, and it's sent.
    await form.locator('#new-smart-committee').selectOption('6');
    expect(await message(keywords)).toBe('');
    await Promise.all([page.waitForNavigation(), form.locator('input[type="submit"]').click()]);
    await expect(page.locator('h1', { hasText: title })).toBeVisible();
    expect((await act(page, { 'delete-portfolio': await hashOf(page, title) })).success).toBe(true);
  });

  test('a smart portfolio’s dialog is checked before it’s sent, and can still be canceled', async ({ page }) => {
    await loginAs(page, 'testuser@example.com');
    const name = `Dialog ${Date.now()}`;
    expect((await act(page, { 'add-smart-portfolio': 'y', 'form_data[name]': name, 'form_data[tag]': 'education' })).success).toBe(true);
    const hash = await hashOf(page, name);
    await page.goto('/portfolios/');
    await page.locator(`#portfolio-${hash} a.edit-portfolio`).click();
    const dialog = page.locator(`#edit-${hash}`);
    await expect(dialog).toBeVisible();

    await dialog.locator(`#edit-${hash}-tag-1`).fill('');
    await dialog.locator('input[type="submit"]').click();
    await expect(dialog).toBeVisible();
    expect(await dialog.locator(`#edit-${hash}-keywords`).evaluate((input) => input.validationMessage)).toContain('Enter a keyword or a tag');

    // Cancel closes it, checking nothing, and forgets the change.
    await dialog.locator('button.cancel').click();
    await expect(dialog).toBeHidden();
    await expect(dialog.locator(`#edit-${hash}-tag-1`)).toHaveValue('education');
    expect((await act(page, { 'delete-portfolio': hash })).success).toBe(true);
  });

  test('a bill can be hidden from a smart portfolio, and shown again', async ({ page }) => {
    await loginAs(page, 'testuser@example.com');
    const name = `Hiding ${Date.now()}`;
    expect((await act(page, { 'add-smart-portfolio': 'y', 'form_data[name]': name, 'form_data[tag]': 'police dogs' })).success).toBe(true);
    const hash = await hashOf(page, name);

    // From the bill's page.
    await page.goto('/bill/2025/hb1591/');
    const line = page.locator('#track-bill .track-smart', { hasText: name });
    await expect(line).toContainText('In');
    await Promise.all([page.waitForNavigation(), line.locator('button').click()]);
    await expect(page.locator('#track-bill .track-smart', { hasText: name })).toContainText('Hidden from');

    // It's listed as hidden, and isn't on the public page.
    await page.goto('/portfolios/');
    await expect(page.locator(`#listing-${hash}`)).toHaveCount(0);
    const hidden = page.locator(`#hidden-${hash}`);
    await expect(hidden).toContainText('HB1591');
    let html = await (await page.request.get(`/portfolios/${hash}/`)).text();
    expect(html).not.toContain('HB1591');

    // Shown again, from the private page.
    await Promise.all([page.waitForNavigation(), hidden.locator('button', { hasText: 'Show again' }).click()]);
    await expect(page.locator(`#listing-${hash}`).getByRole('cell', { name: 'HB1591' })).toBeVisible();
    html = await (await page.request.get(`/portfolios/${hash}/`)).text();
    expect(html).toContain('HB1591');

    // And hidden from the private page.
    await Promise.all([page.waitForNavigation(), page.locator(`#listing-${hash} form.hide-bill button`).first().click()]);
    await expect(page.locator(`#hidden-${hash}`)).toContainText('HB1591');

    expect((await act(page, { 'delete-portfolio': hash })).success).toBe(true);
  });

  test('a portfolio is created in a dialog over the page, which can be closed', async ({ page }) => {
    await loginTestUser(page);
    await page.goto('/portfolios/');
    const dialog = page.locator('dialog#create-portfolio');
    await expect(dialog).toBeHidden();
    // Nothing for creating one is on the page itself.
    await expect(page.locator('form:has(input[name="add-portfolio"])').first()).toBeHidden();

    await openCreate(page);
    // The name is ready to type in.
    await expect(dialog.locator('#new-name')).toBeFocused();
    await dialog.locator('#new-name').fill('Not made');
    await dialog.locator('#create-normal-portfolio button.cancel').click();
    await expect(dialog).toBeHidden();
    // Closing it forgets what was typed.
    await openCreate(page);
    await expect(dialog.locator('#new-name')).toHaveValue('');
    await page.keyboard.press('Escape');
    await expect(dialog).toBeHidden();
    await openCreate(page);
    await dialog.locator('header button[aria-label="Close"]').click();
    await expect(dialog).toBeHidden();
    await expect(page.locator('h1', { hasText: 'Not made' })).toHaveCount(0);
  });

  test('a portfolio is edited in a dialog over the page', async ({ page }) => {
    await loginAs(page, 'testuser@example.com');
    const name = `Dialog ${Date.now()}`;
    // Chad Green (506).
    expect((await act(page, { 'add-smart-portfolio': 'y', 'form_data[name]': name, 'form_data[patron_id]': '506' })).success).toBe(true);
    const hash = await hashOf(page, name);
    await page.goto('/portfolios/');

    // The link opens the dialog, with the portfolio's name in it, and what's saved.
    const link = page.locator(`a.edit-portfolio[data-dialog="edit-${hash}"]`);
    await expect(link).toHaveAttribute('href', `/portfolios/edit/${hash}/`);
    const dialog = page.locator(`dialog#edit-${hash}`);
    await expect(dialog).toBeHidden();
    await link.click();
    await expect(dialog).toBeVisible();
    await expect(dialog.locator('h2')).toHaveText(`Edit ${name}`);
    await expect(dialog.locator(`#edit-${hash}-name`)).toBeFocused();
    await expect(dialog.locator(`#edit-${hash}-patron`)).toHaveValue('506');
    expect(page.url()).toMatch(/\/portfolios\/$/);

    // Esc closes it, and Cancel does too, forgetting what was typed.
    await page.keyboard.press('Escape');
    await expect(dialog).toBeHidden();
    await link.click();
    await dialog.locator(`#edit-${hash}-name`).fill('Not saved');
    await dialog.locator('button.cancel').click();
    await expect(dialog).toBeHidden();
    await link.click();
    await expect(dialog.locator(`#edit-${hash}-name`)).toHaveValue(name);

    // A portfolio needs a name, which the browser asks for, without leaving the page.
    await dialog.locator(`#edit-${hash}-name`).fill('');
    await dialog.locator('input.submit').click();
    await expect(dialog).toBeVisible();
    expect(page.url()).toMatch(/\/portfolios\/$/);

    // Saving changes the portfolio, and comes back to the list.
    await dialog.locator(`#edit-${hash}-name`).fill(`${name} renamed`);
    await dialog.locator(`#edit-${hash}-public-n`).check();
    await Promise.all([page.waitForNavigation(), dialog.locator('input.submit').click()]);
    expect(page.url()).toMatch(new RegExp(`/portfolios/#${hash}$`));
    const portfolio = page.locator(`#portfolio-${hash}`);
    await expect(portfolio.locator('h1')).toHaveText(`${name} renamed`);
    await expect(portfolio.locator('.visibility')).toContainText('Private');

    // Each form's IDs are its own.
    const ids = await page.locator('[id]').evaluateAll((elements) => elements.map((element) => element.id));
    expect(ids.filter((id, i) => ids.indexOf(id) !== i)).toEqual([]);

    expect((await act(page, { 'delete-portfolio': hash })).success).toBe(true);
  });

  test('a note can be added to a bill, and is shown on its page only from a public portfolio', async ({ page, request }) => {
    await loginAs(page, 'testuser@example.com');
    const notes = {};
    const hashes = [];
    for (const visibility of ['y', 'n']) {
      const name = `Notes ${visibility} ${Date.now()}`;
      expect((await act(page, { 'add-portfolio': 'y', 'form_data[name]': name, 'form_data[public]': visibility })).success).toBe(true);
      const hash = await hashOf(page, name);
      hashes.push(hash);
      expect((await act(page, { 'add-bill': 'HB2049', portfolio: hash })).success).toBe(true);

      // A bill with no note has no notes row, just a button.
      await page.goto('/portfolios/');
      const listing = page.locator(`#listing-${hash}`);
      await expect(listing.locator('tr.notes')).toBeHidden();
      await expect(listing).not.toContainText('Add your comments');
      const button = listing.locator('a.note-button');
      await expect(button).toHaveText('Add a note');

      // The button opens a form, empty, under the bill, which saves the note.
      await button.click();
      const textarea = listing.locator('.note-form textarea');
      await expect(textarea).toBeVisible();
      await expect(textarea).toHaveValue('');
      notes[visibility] = `Note from a ${visibility === 'y' ? 'public' : 'private'} portfolio ${Date.now()}`;
      await textarea.fill(notes[visibility]);
      await listing.locator('.note-form button[type="submit"]').click();
      await expect(listing.locator('.note-text')).toHaveText(notes[visibility]);
      await expect(listing.locator('.note-form')).toBeHidden();
      await expect(button).toHaveText('Edit note');

      // It's saved.
      await page.reload();
      await expect(listing.locator('tr.notes .note-text')).toHaveText(notes[visibility]);
      await expect(listing.locator('a.note-button')).toHaveText('Edit note');
    }

    // As somebody who isn't logged in.
    const html = await (await request.get('/bill/2025/hb2049/')).text();
    expect(html).toContain(notes.y);
    expect(html).not.toContain(notes.n);

    // Emptying a note hides its row again.
    await page.goto('/portfolios/');
    const listing = page.locator(`#listing-${hashes[1]}`);
    await listing.locator('a.note-button').click();
    await listing.locator('.note-form textarea').fill('');
    await listing.locator('.note-form button[type="submit"]').click();
    await expect(listing.locator('tr.notes')).toBeHidden();
    await expect(listing.locator('a.note-button')).toHaveText('Add a note');

    for (const hash of hashes) {
      expect((await act(page, { 'delete-portfolio': hash })).success).toBe(true);
    }
  });

  test('public portfolio page shows pre-loaded bill', async ({ page }) => {
    await page.goto('/portfolios/pwtp1/');
    await expect(page.locator('text=HB2049').first()).toBeVisible({ timeout: 10000 });
  });

  test('a public portfolio page shows its name, its description, and a smart portfolio’s criteria', async ({ page }) => {
    await page.goto('/portfolios/pwtp1/');
    await expect(page.locator('h1')).toContainText('Public Test Portfolio');
    await expect(page.locator('#portfolio-about')).toContainText('Public portfolio for browser testing');
    await expect(page.locator('#portfolio-about p.criteria')).toHaveCount(0);

    // pwts1 is legislator@example.com's, of bills tagged "education."
    await page.goto('/portfolios/pwts1/');
    await expect(page.locator('h1')).toContainText('Education Bills');
    await expect(page.locator('#portfolio-about p.criteria')).toHaveText('Bills tagged education are added to this portfolio automatically.');
    await expect(page.locator('#public-portfolio')).toContainText('HB41');

    // An empty portfolio is a page, saying so.
    await page.goto('/portfolios/pwte1/');
    await expect(page.locator('h1')).toContainText('Empty Portfolio');
    await expect(page.locator('text=This portfolio has no bills.')).toBeVisible();
  });

  test.describe('without JavaScript', () => {
    test.use({ javaScriptEnabled: false });

    test('the Create button goes to a page with the forms, which make a portfolio', async ({ page }) => {
      await loginTestUser(page);
      await page.goto('/portfolios/');
      await expect(page.locator('p.create-portfolio a')).toHaveAttribute('href', '/portfolios/create/');
      await page.goto('/portfolios/create/');
      const form = page.locator('form:has(input[name="add-portfolio"])');
      const name = `Without script ${Date.now()}`;
      await form.locator('input[name="form_data[name]"]').fill(name);
      await Promise.all([page.waitForNavigation(), form.locator('input[type="submit"]').click()]);
      await expect(page).toHaveURL(/\/portfolios\/#[a-z0-9]{5}$/);
      await expect(page.locator('h1', { hasText: name })).toBeVisible();

      // A smart portfolio without a criterion comes back here, saying why.
      await page.goto('/portfolios/create/');
      const smart = page.locator('form:has(input[name="add-smart-portfolio"])');
      await smart.locator('input[name="form_data[name]"]').fill('Nothing');
      await Promise.all([page.waitForNavigation(), smart.locator('input[type="submit"]').click()]);
      await expect(page).toHaveURL(/\/portfolios\/create\/$/);
      await expect(page.locator('#messages')).toContainText('a tag, a patron, or a committee');

      expect((await act(page, { 'delete-portfolio': await hashOf(page, name) })).success).toBe(true);
    });
  });

  test('an email’s unsubscribe link asks, then turns off each portfolio’s email, which editing one turns back on', async ({ page }) => {
    // tester@example.com's portfolio, pwt04, sends email. (pwtest04 is their unsubscribe hash.)
    await loginAs(page, 'tester@example.com');
    const setEmail = async (choice) => {
      await page.goto('/portfolios/');
      await page.locator('#portfolio-pwt04 a.edit-portfolio').click();
      const dialog = page.locator('#edit-pwt04');
      await dialog.locator(`#edit-pwt04-${choice}`).check();
      await Promise.all([page.waitForNavigation(), dialog.locator('input[type="submit"]').click()]);
    };
    await setEmail('daily');

    await page.goto('/portfolios/unsubscribe/pwtest04/');
    await Promise.all([page.waitForNavigation(), page.locator('#unsubscribe input[type="submit"]').click()]);
    await expect(page.locator('#messages')).toContainText('You won’t get any more email');

    // Following it again says so.
    await page.goto('/portfolios/unsubscribe/pwtest04/');
    await expect(page.locator('#content, body').first()).toContainText('already unsubscribed');

    // The portfolio's email is off, and editing it turns it back on.
    await page.goto('/portfolios/');
    await expect(page.locator('#edit-pwt04-none')).toBeChecked();
    await setEmail('daily');
    await page.goto('/portfolios/unsubscribe/pwtest04/');
    await expect(page.locator('#unsubscribe')).toContainText('Stop sending you email');
    await setEmail('none');

    // A link that isn't one is a 404.
    expect((await page.request.get('/portfolios/unsubscribe/zzzzzzzz/')).status()).toBe(404);
  });

  test('portfolios’ preferences are gone, and their addresses go to the account', async ({ page }) => {
    for (const from of ['/portfolios/preferences/', '/photosynthesis/preferences/']) {
      const resp = await page.request.get(from, { maxRedirects: 0 });
      expect(resp.status(), from).toBe(301);
      expect(new URL(resp.headers().location).pathname, from).toBe('/account/');
    }
    await loginTestUser(page);
    await page.goto('/portfolios/');
    await expect(page.locator('a[href="/portfolios/preferences/"]')).toHaveCount(0);
  });

  test('Photosynthesis’s old addresses go to the new ones, but not when a form is sent', async ({ page }) => {
    const moved = {
      '/photosynthesis/': '/portfolios/',
      '/photosynthesis/pwtp1/': '/portfolios/pwtp1/',
      '/photosynthesis/rss/portfolio/pwtp1/': '/portfolios/pwtp1/rss/',
      '/photosynthesis/portfolios/': '/portfolios/organizations/',
      '/photosynthesis/portfolios/edit/pwtp1/': '/portfolios/edit/pwtp1/',
      '/photosynthesis/unsubscribe/pwtest04/': '/portfolios/unsubscribe/pwtest04/',
    };
    for (const [from, to] of Object.entries(moved)) {
      const resp = await page.request.get(from, { maxRedirects: 0 });
      expect(resp.status(), from).toBe(301);
      expect(new URL(resp.headers().location).pathname, from).toBe(to);
    }

    // A form sent to an old address (from a page opened before the move) still works there.
    await loginAs(page, 'testuser@example.com');
    const resp = await page.request.post('/photosynthesis/portfolios/edit/pwt01/', { form: { submit: 'Save Changes' }, maxRedirects: 0 });
    // It reached the edit page, which (with no token) asks for the change again.
    expect(resp.status()).toBe(200);
    expect(await resp.text()).toContain('This page was out of date');
  });

  test('/portfolios/organizations/ lists organizations with public portfolios', async ({ page }) => {
    await page.goto('/portfolios/organizations/');
    await expect(page.locator('text=Test Organization')).toBeVisible({ timeout: 10000 });
  });

  // htdocs/js/portfolio-embed.js, on somebody else's site, loaded from this one as
  // /js/portfolio-{ID}.js (or, if it's given as copied, from that site, with the ID put in the file).
  // The portfolio comes from the local API, not api.richmondsunlight.com.
  async function embed(page, src, copied = null) {
    await page.route('http://example.test/**', async (route) => {
      if (route.request().url().endsWith('/portfolio-embed.js')) {
        const script = (await (await page.request.get('/js/portfolio-embed.js')).text())
          .replace("var PORTFOLIO_ID = '';", `var PORTFOLIO_ID = '${copied}';`);
        expect(script).toContain(`'${copied}'`);
        return route.fulfill({ contentType: 'text/javascript', body: script });
      }
      return route.fulfill({
        contentType: 'text/html',
        body: '<!doctype html><title>A site</title><h1>Our bills</h1>'
          + `<script src="${src}"></script><p id="after">The end.</p>`,
      });
    });
    // Chromium won't let a page on the internet load the script straight from this one, which is on a
    // private network here (but not in production), so Playwright gets it.
    await page.route(`${process.env.PLAYWRIGHT_BASE_URL}/js/**`, async (route) => (
      route.fulfill({ response: await route.fetch() })
    ));
    await page.route('https://api.richmondsunlight.com/**', async (route) => {
      const url = route.request().url().replace('https://api.richmondsunlight.com', process.env.PLAYWRIGHT_API_BASE_URL);
      return route.fulfill({ response: await route.fetch({ url }) });
    });
    await page.goto('http://example.test/');
    return page.locator('section.richmond-sunlight-portfolio');
  }

  const remote = (id) => new URL(`/js/portfolio-${id}.js`, process.env.PLAYWRIGHT_BASE_URL).href;

  test('a public portfolio can be shown on another site, where the script is', async ({ page }) => {
    const section = await embed(page, remote('pwtp1'));
    await expect(section.locator('h2 a')).toHaveText('Public Test Portfolio');
    await expect(section.locator('h2 a')).toHaveAttribute('href', 'https://www.richmondsunlight.com/portfolios/pwtp1/');
    await expect(section.locator('ul > li')).toHaveCount(1);
    await expect(section.locator('li a')).toHaveText('HB2049');
    await expect(section.locator('li')).toContainText('child restraint device');
    await expect(section.locator('li em')).toHaveText('Left in Appropriations (February 4, 2025)');
    // It goes where the script is, and is plain HTML, for the site's own styles.
    await expect(page.locator('script + section + p#after')).toHaveCount(1);
    expect(await section.locator('[style], [class]').count()).toBe(0);
  });

  test('a copy of the portfolio script, with its ID put in it, works on another site', async ({ page }) => {
    const section = await embed(page, '/portfolio-embed.js', 'pwtp1');
    await expect(section.locator('h2 a')).toHaveText('Public Test Portfolio');
  });

  test('a private portfolio isn’t shown on another site, but linked to', async ({ page }) => {
    const section = await embed(page, remote('pwt01'));
    await expect(section.locator('a')).toHaveText('See this portfolio on Richmond Sunlight');
    await expect(section.locator('h2, ul')).toHaveCount(0);
  });

  test('/portfolios/ tells how to show a public portfolio on another site, with code that works there', async ({ page, context }) => {
    await context.grantPermissions(['clipboard-read', 'clipboard-write']);
    await loginTestUser(page);
    await page.goto('/portfolios/');

    // A public portfolio has the code, to copy; it's hidden until asked for.
    const embedCode = page.locator('#portfolio-pwtp1 details.embed');
    const code = embedCode.locator('textarea');
    await expect(code).toBeHidden();
    await embedCode.locator('summary').click();
    await expect(code).toBeVisible();
    const snippet = await code.inputValue();
    expect(snippet).toBe(`<script src="${process.env.PLAYWRIGHT_BASE_URL}/js/portfolio-pwtp1.js"></script>`);
    await embedCode.locator('button.copy').click();
    await expect(embedCode.locator('button.copy')).toHaveText('Copied');
    // (The clipboard can be read only over HTTPS, which the tests aren't.)
    if (await page.evaluate(() => window.isSecureContext)) {
      expect(await page.evaluate(() => navigator.clipboard.readText())).toBe(snippet);
    }

    // A private one doesn't, but can be made public, in its edit dialog.
    const priv = page.locator('#portfolio-pwt01');
    await expect(priv.locator('details.embed')).toHaveCount(0);
    await priv.locator('p.visibility a', { hasText: 'make it public' }).click();
    await expect(page.locator('dialog#edit-pwt01')).toBeVisible();

    // The code works on another site.
    const section = await embed(page, snippet.match(/src="([^"]+)"/)[1]);
    await expect(section.locator('h2 a')).toHaveText('Public Test Portfolio');
  });

  test('the portfolio script shows nothing without a portfolio ID', async ({ page }) => {
    const section = await embed(page, new URL('/js/portfolio-embed.js', process.env.PLAYWRIGHT_BASE_URL).href);
    await expect(page.locator('p#after')).toBeVisible();
    await expect(section).toHaveCount(0);
  });
});
