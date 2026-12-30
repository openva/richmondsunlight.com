const { test, expect } = require('@playwright/test');
const { postComment, csrfToken } = require('../comments');

const billPath = '/bill/2025/hb41/';
const apiBaseUrl = process.env.PLAYWRIGHT_API_BASE_URL;

function escapeRegex(literal) {
  // Escape all characters that have special meaning in regular expressions
  return literal.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
}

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
    { name: 'PHPSESSID', value: match[1], domain: 'rs_web', path: '/' },
  ]);
}

async function loginTrustedUser(page) {
  const resp = await page.request.post('/account/login/', {
    form: {
      'form_data[email]': 'trusted@example.com',
      'form_data[password]': 'password123',
      submit: 'Log In',
      'form_data[return_uri]': '/',
    },
    maxRedirects: 0,
  });

  const setCookie = resp.headers()['set-cookie'] || '';
  const match = setCookie.match(/PHPSESSID=([^;]+)/);
  if (!match) {
    throw new Error('Trusted login did not return a PHPSESSID cookie');
  }

  await page.context().addCookies([
    { name: 'PHPSESSID', value: match[1], domain: 'rs_web', path: '/' },
  ]);
}

test.describe('Bill interactions', () => {
  test('can add tags via AJAX and see them in the DOM', async ({ page, request }) => {
    const tagText = `pw-tag-${Date.now()}`;
    const cleanTag = tagText.replace(/[^a-zA-Z0-9 ]/g, '').toLowerCase();

    await page.goto(billPath);
    // Set the hidden input directly (plugin hides it) and submit via the page script.
    await page.locator('#tags').evaluate((el, value) => {
      el.value = value;
    }, tagText);

    const [response] = await Promise.all([
      page.waitForResponse(
        (resp) =>
          resp.url().includes('/process-tags.php') && resp.status() >= 200 && resp.status() < 300
      ),
      page.click('#tags_submit', { force: true }),
    ]);

    expect(response.ok()).toBeTruthy();
    await page.reload();
    await expect(page.locator('#tags_list li', { hasText: cleanTag })).toBeVisible({ timeout: 15000 });
  });

  test('can add a comment via AJAX and see it appended', async ({ page, request }) => {
    const commentText = `Playwright comment ${Date.now()}`;

    await page.goto(billPath);
    const billId = await page.locator('#bill_id').first().inputValue();
    await postComment(request, {
      expiration_date: 'Playwright Tester',
      zip: 'playwright@example.com',
      age: 'https://example.com',
      bill_id: billId,
      comment: commentText,
    });

    await page.reload();
    await expect(page.locator('#comment-list')).toContainText(commentText, { timeout: 15000 });
  });

  test('logged-in user can add a comment via AJAX and see it appended', async ({ page }) => {
    await loginTestUser(page);

    const commentText = `Playwright logged-in comment ${Date.now()}`;

    await page.goto(billPath);
    const billId = await page.locator('#bill_id').first().inputValue();
    await postComment(page.request, {
      expiration_date: 'Playwright Tester',
      zip: 'testuser@example.com',
      age: 'https://example.com',
      bill_id: billId,
      comment: commentText,
      csrf_token: await csrfToken(page),
    });

    await page.reload();
    await expect(page.locator('#comment-list')).toContainText(commentText, { timeout: 15000 });
  });

  test('logged-in user can add tags via AJAX and see them in the DOM', async ({ page }) => {
    await loginTestUser(page);

    const tagText = `pw-tag-${Date.now()}`;
    const cleanTag = tagText.replace(/[^a-zA-Z0-9 ]/g, '').toLowerCase();

    await page.goto(billPath);
    await page.locator('#tags').evaluate((el, value) => {
      el.value = value;
    }, tagText);

    const [response] = await Promise.all([
      page.waitForResponse(
        (resp) =>
          resp.url().includes('/process-tags.php') && resp.status() >= 200 && resp.status() < 300
      ),
      page.click('#tags_submit', { force: true }),
    ]);

    expect(response.ok()).toBeTruthy();
    await page.reload();
    await expect(page.locator('#tags_list li', { hasText: cleanTag })).toBeVisible({ timeout: 15000 });
  });

  test('trusted user can delete a tag via UI', async ({ page }) => {
    await loginTrustedUser(page);

    const tagText = `pw-tag-delete-${Date.now()}`;
    const cleanTag = tagText.replace(/[^a-zA-Z0-9 ]/g, '').toLowerCase();

    // SB839 (in test-records.sql), not HB41: other specs load HB41's page while this runs, and a
    // load that began before the delete can put the bill back in Memcached, tag and all.
    await page.goto('/bill/2025/sb839/');
    await page.locator('#tags').evaluate((el, value) => {
      el.value = value;
    }, tagText);

    const [addResponse] = await Promise.all([
      page.waitForResponse(
        (resp) =>
          resp.url().includes('/process-tags.php') && resp.status() >= 200 && resp.status() < 300
      ),
      page.click('#tags_submit', { force: true }),
    ]);
    expect(addResponse.ok()).toBeTruthy();

    await page.reload();
    const tagItem = page.locator('#tags_list li', { hasText: cleanTag });
    const deleteLink = tagItem.locator('.delete-tag');
    await expect(deleteLink).toBeVisible({ timeout: 10000 });

    const [deleteResponse] = await Promise.all([
      page.waitForResponse(
        (resp) =>
          resp.url().includes('/delete-tags.php') && resp.status() >= 200 && resp.status() < 300
      ),
      deleteLink.click(),
    ]);
    expect(deleteResponse.ok()).toBeTruthy();
    await page.reload();
    await expect(page.locator('#tags_list li', { hasText: cleanTag })).toHaveCount(0, { timeout: 15000 });
  });

  test('delete-tags.php refuses a trusted user\'s request without their CSRF token', async ({ page }) => {
    await loginTrustedUser(page);
    for (const token of [undefined, 'wrong']) {
      // (No tag has this ID, so nothing would be deleted even if the request were accepted.)
      const resp = await page.request.post('/delete-tags.php', {
        form: { tag_id: '999999999', bill_id: '1', tag: 'forged', ...(token ? { csrf_token: token } : {}) },
      });
      expect(resp.status()).toBe(403);
      expect((await resp.json()).error).toBeTruthy();
    }
  });

  test('logged-in user can track a bill from the bill page via AJAX', async ({ page }) => {
    // Log in as tester@example.com (free user, no pre-loaded bills)
    const resp = await page.request.post('/account/login/', {
      form: {
        'form_data[email]': 'tester@example.com',
        'form_data[password]': 'password123',
        submit: 'Log In',
        'form_data[return_uri]': '/',
      },
      maxRedirects: 0,
    });
    const setCookie = resp.headers()['set-cookie'] || '';
    const match = setCookie.match(/PHPSESSID=([^;]+)/);
    if (!match) throw new Error('Login did not return a PHPSESSID cookie');
    await page.context().addCookies([
      { name: 'PHPSESSID', value: match[1], domain: 'rs_web', path: '/' },
    ]);

    await page.goto(billPath);

    // tester@example.com's portfolio, pwt04, has a checkbox.
    const box = page.locator('#track-bill input.track-portfolio[data-portfolio="pwt04"]');
    await expect(box).toBeVisible({ timeout: 10000 });
    const posted = () => page.waitForResponse(r => r.url().includes('/photosynthesis/process-actions.php'));

    // If a previous run left the bill in it, take it out first.
    if (await box.isChecked()) {
      const [cleared] = await Promise.all([posted(), box.uncheck()]);
      expect(cleared.status()).toBe(200);
    }

    // Checking it adds the bill, without leaving the page.
    const [tracked] = await Promise.all([posted(), box.check()]);
    expect(tracked.status()).toBe(200);
    const trackBody = await tracked.json();
    expect(trackBody.success).toBe(true);
    expect(trackBody.record_id).toBeTruthy();
    await expect(page).toHaveURL(new RegExp(escapeRegex(billPath)));
    await expect(box).toHaveAttribute('data-record', String(trackBody.record_id));
    await expect(box).toBeEnabled();

    // Unchecking it removes it.
    const [untracked] = await Promise.all([posted(), box.uncheck()]);
    expect(untracked.status()).toBe(200);
    expect((await untracked.json()).success).toBe(true);
    await expect(box).not.toBeChecked();
    await expect(box).toHaveAttribute('data-record', '');
  });

  test('bill detail page renders patron name', async ({ page }) => {
    await page.goto(billPath);
    const patronLink = page.locator('#bill-metadata a.legislator').first();
    await expect(patronLink).toBeVisible({ timeout: 10000 });
    await expect(patronLink).not.toBeEmpty();
  });

  test('bill detail page renders status history', async ({ page }) => {
    await page.goto(billPath);
    await expect(page.locator('#status-history')).toBeVisible({ timeout: 10000 });
  });

  test('bill detail page renders full text link', async ({ page }) => {
    await page.goto(billPath);
    await expect(page.locator('a[href*="/fulltext/"]')).toBeVisible({ timeout: 10000 });
  });

  test('bill detail page renders tags section', async ({ page }) => {
    await page.goto(billPath);
    await expect(page.locator('#tags_list')).toBeVisible({ timeout: 10000 });
  });

  test('untrusted user cannot delete tags', async ({ page }) => {
    await loginTestUser(page);

    // Fetch an existing tag via API to get a tag ID without relying on cache invalidation timing.
    const apiResponse = await page.request.get(`${apiBaseUrl}/1.1/bill/2025/hb41.json`);
    const billJson = await apiResponse.json();
    const tags = billJson.tags || {};
    const firstTagId = Object.keys(tags)[0];
    const firstTagName = tags[firstTagId];
    if (!firstTagId) {
      throw new Error('No existing tags found to test deletion');
    }

    const deleteAttempt = await page.request.post('/delete-tags.php', {
      form: {
        tag_id: firstTagId,
        bill_id: billJson.id,
        tag: firstTagName,
      },
    });

    expect(deleteAttempt.status()).toBe(403);
  });
});

test.describe('The law that a bill created', () => {
  test('a bill that became law and added one section links to it, below its summary', async ({ page }) => {
    await page.goto('/bill/2025/sb738/');
    const link = page.locator('h2:text-is("Description") ~ #new-law a');
    await expect(link).toHaveAttribute('href', 'https://vacode.org/22.1-79.3:1/');
    await expect(link).toHaveText(/^§\s22\.1-79\.3:1, Student cell phone and smart device possession/);
  });

  test('a vetoed bill that would have added a section does not', async ({ page }) => {
    await page.goto('/bill/2025/sb1350/');
    await expect(page.getByRole('heading', { name: 'Description' })).toBeVisible();
    await expect(page.locator('#new-law')).toHaveCount(0);
  });

  test('a law that added several sections does not', async ({ page }) => {
    await page.goto('/bill/2025/hb2723/');
    await expect(page.getByRole('heading', { name: 'Description' })).toBeVisible();
    await expect(page.locator('#new-law')).toHaveCount(0);
  });
});
