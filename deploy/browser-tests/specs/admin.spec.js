const { test, expect } = require('@playwright/test');
const { postComment } = require('../comments');

// The admin pages (htdocs/admin/), behind Docker's Basic Auth login (deploy/docker-setup-site.sh),
// and what they change: a day's highlights, comments, and bills' tags. Each changes things only when
// asked from its own page (same_site_request()).

test.use({ httpCredentials: { username: 'admin', password: 'password123' } });

// Log in as test user 90001 (deploy/mysql/test-users.sql).
async function login(page) {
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
    throw new Error('Logging in gave no session');
  }
  await page.context().addCookies([
    { name: 'PHPSESSID', value: match[1], domain: 'rs_web', path: '/', secure: false },
  ]);
}

test.describe('Admin pages', () => {
  test('a video’s ID is only ever a number', async ({ request }) => {
    const resp = await request.get('/admin/video/', { params: { id: '0 OR 1=1' } });
    expect(await resp.text()).toContain('No such file available.');
  });

  test('an orphaned chyron’s key can’t change the query it’s used in', async ({ request }) => {
    // Without a match, this changes nothing. An unescaped quotation mark makes the query fail.
    const resp = await request.post('/admin/video/orphaned-chyrons.php', {
      form: { 'chyron["]': '', 'ignore["]': 'y' },
    });
    const text = await resp.text();
    expect(text).toContain('Done.');
    expect(text).not.toContain('Query failed');
  });

  // The fixtures' day's highlights are chosen when Docker is set up (deploy/docker-setup-site.sh).
  test('a day’s highlight can be hidden, and shown again', async ({ page }) => {
    await page.goto('/admin/day-highlights.php?date=2026-01-26');
    const button = page.locator('form[method=post] button').first();
    await expect(button).toBeVisible();
    const label = await button.getAttribute('aria-label');
    const [action, bill] = label.split(' ');
    const other = action === 'Hide' ? 'Show' : 'Hide';

    await button.click();
    await expect(page.locator(`button[aria-label="${other} ${bill}"]`)).toBeVisible();

    await page.locator(`button[aria-label="${other} ${bill}"]`).click();
    await expect(page.locator(`button[aria-label="${action} ${bill}"]`)).toBeVisible();
  });

  test('a comment can be made an editor’s pick, and deleted', async ({ page }) => {
    test.setTimeout(60000);
    // SB793 (in test-records.sql), which no other spec uses, not HB41: other specs load HB41's page
    // while this runs, and a load that read its comments before the change can cache them again,
    // as they were, after the change clears them.
    const billPath = '/bill/2025/sb793/';
    const text = `A comment to moderate, ${Date.now()}.`;
    await page.goto(billPath);
    const billId = await page.locator('input[name="comment[bill_id]"]').inputValue();
    await postComment(page.request, {
      expiration_date: 'Moderation Tester',
      zip: 'moderation@example.com',
      bill_id: billId,
      comment: text,
    });

    await page.goto('/admin/comments/');
    const comment = page.locator('div.comment', { hasText: text });
    await expect(comment).toBeVisible();

    await comment.locator('a', { hasText: 'editor’s pick' }).click();
    await expect(page.locator('body')).toContainText('Comment marked as an editor’s pick.');
    await page.goto(billPath);
    await expect(page.locator('.comment.editors-pick', { hasText: text })).toBeVisible();

    await page.goto('/admin/comments/');
    await comment.locator('a', { hasText: 'delete' }).click();
    await expect(page).toHaveURL(/\/admin\/comments\/$/);
    await expect(comment).toHaveAttribute('style', /color: #999/);
    await page.goto(billPath);
    await expect(page.locator('#comment-list')).not.toContainText(text);
  });

  // A page elsewhere could otherwise have an administrator's browser make the change.
  test('a change asked for from elsewhere is refused', async ({ page }) => {
    const link = await (async () => {
      await page.goto('/admin/comments/');
      return page.locator('a', { hasText: 'spam' }).first().getAttribute('href');
    })();

    const comments = await page.request.get(link);
    expect(comments.status()).toBe(403);
    const tags = await page.request.post('/admin/tag.php', { form: { 'bill[1]': 'elsewhere' } });
    expect(tags.status()).toBe(403);
    const highlights = await page.request.post('/admin/day-highlights.php?date=2026-01-26', { form: { bill_id: '1', hidden: 'y' } });
    expect(highlights.status()).toBe(403);
  });

  test('a bill can be tagged', async ({ page }) => {
    await login(page);
    await page.goto('/admin/tag.php');
    const bill = page.locator('#bills .bill').first();
    await expect(bill).toBeVisible();
    const billPath = await bill.locator('h2 a').getAttribute('href');
    const tag = `pwadmin${Date.now()}`;

    await bill.locator('textarea').fill(tag);
    const [response] = await Promise.all([
      page.waitForResponse((resp) => resp.url().endsWith('/admin/tag.php') && resp.request().method() === 'POST'),
      page.locator('#bills input[type=submit]').click(),
    ]);
    expect(response.status()).toBe(200);

    await page.goto(billPath);
    await expect(page.locator('#tags_list')).toContainText(tag);
  });
});

test('a logged-in user’s recommended bills', async ({ page }) => {
  await login(page);
  const response = await page.goto('/recommended-bills/');
  expect(response.status()).toBe(200);
  await expect(page.locator('h1')).toContainText('Recommended Bills');
  // Bills like those they've looked at, or (if they haven't looked at enough yet) none.
  await expect(page.locator('#interests')).toContainText(/Based on Your Interests|don’t have any bills to recommend/);
});
