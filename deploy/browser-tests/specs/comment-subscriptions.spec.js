const { test, expect } = require('@playwright/test');
const { postComment, csrfToken } = require('../comments');

// Subscribing to a bill's comments, from its comment form; the email about each new comment, which
// Docker's Mailpit receives (deploy/settings-docker.inc.php's SMTP_HOST); and unsubscribing, from
// the email's link. The users are deploy/mysql/test-users.sql's.

const billPath = '/bill/2025/hb41/';
const mailpit = 'http://mailpit:8025';

// Log in as a test user, and return their session's cookie.
async function login(page, email) {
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
    throw new Error(`Logging in as ${email} gave no session`);
  }
  await page.context().clearCookies();
  await page.context().addCookies([
    { name: 'PHPSESSID', value: match[1], domain: 'rs_web', path: '/', secure: false },
  ]);
  return match[1];
}

// The messages Mailpit has that contain this text.
async function mail(request, text) {
  const resp = await request.get(`${mailpit}/api/v1/search?query=${encodeURIComponent(`"${text}"`)}`);
  expect(resp.ok()).toBeTruthy();
  return (await resp.json()).messages || [];
}

test.describe.serial('Comment subscriptions', () => {
  test('a registered user subscribes, is emailed the next comment, and unsubscribes from the email', async ({ page }) => {
    test.setTimeout(90000);

    // tester@example.com subscribes, as they comment. (If an earlier run left them subscribed,
    // unsubscribe them first.)
    await login(page, 'tester@example.com');
    await page.goto(billPath);
    const unsubscribeFirst = page.locator('a', { hasText: 'Unsubscribe?' });
    if (await unsubscribeFirst.count()) {
      await unsubscribeFirst.click();
      await page.locator('#unsubscribe input[type=submit]').click();
      await page.goto(billPath);
    }
    await expect(page.locator('#subscribe')).toBeVisible();
    const billId = await page.locator('input[name="comment[bill_id]"]').inputValue();
    await postComment(page.request, {
      expiration_date: 'Comment Tester',
      zip: 'tester@example.com',
      bill_id: billId,
      subscribe: 'y',
      comment: `Subscribing, ${Date.now()}.`,
      csrf_token: await csrfToken(page),
    });
    await page.reload();
    await expect(page.locator('#subscribe')).toHaveCount(0);
    await expect(page.locator('#comment-form')).toContainText('You are subscribed');

    // testuser@example.com comments, and tester@example.com is emailed it.
    await login(page, 'testuser@example.com');
    await page.goto(billPath);
    const text = `A comment for subscribers, ${Date.now()}.`;
    await postComment(page.request, {
      expiration_date: 'Playwright Tester',
      zip: 'testuser@example.com',
      bill_id: billId,
      comment: text,
      csrf_token: await csrfToken(page),
    });
    let messages = [];
    await expect.poll(async () => (messages = await mail(page.request, text)).length, { timeout: 10000 }).toBe(1);
    expect(messages[0].To.map((to) => to.Address)).toEqual(['tester@example.com']);
    expect(messages[0].Subject).toMatch(/^Comment on HB41: /);
    const message = await (await page.request.get(`${mailpit}/api/v1/message/${messages[0].ID}`)).json();
    expect(message.Text).toContain(text);
    const unsubscribe = message.Text.match(/https:\/\/www\.richmondsunlight\.com(\/unsubscribe\/[0-9a-f]{8}\/)/)[1];
    expect(message.Text).not.toContain('testuser@example.com');

    // The email's link asks, and unsubscribes only when the button is pressed.
    await page.context().clearCookies();
    await page.goto(unsubscribe);
    await expect(page.locator('#unsubscribe')).toContainText('Stop emailing you the comments on HB41?');
    await page.goto(unsubscribe);
    await page.locator('#unsubscribe input[type=submit]').click();
    await expect(page.locator('#messages')).toContainText('You won’t get any more email about comments on HB41.');
    await page.goto(unsubscribe);
    await expect(page.locator('body')).toContainText('that unsubscribe link doesn’t work');

    await login(page, 'tester@example.com');
    await page.goto(billPath);
    await expect(page.locator('#subscribe')).toBeVisible();
  });

  // A commenter's email address could be anybody's, so only a registered user can subscribe.
  test('somebody without an account isn’t subscribed by commenting', async ({ page, playwright }) => {
    test.setTimeout(60000);

    await page.goto(billPath);
    await expect(page.locator('#subscribe')).toHaveCount(0);
    const billId = await page.locator('input[name="comment[bill_id]"]').inputValue();

    const request = await playwright.request.newContext({ baseURL: process.env.PLAYWRIGHT_BASE_URL });
    const resp = await postComment(request, {
      expiration_date: 'Anonymous Tester',
      zip: 'anonymous@example.com',
      bill_id: billId,
      subscribe: 'y',
      comment: `Not subscribing, ${Date.now()}.`,
    });
    const session = (resp.headers()['set-cookie'] || '').match(/PHPSESSID=([^;]+)/)[1];
    const bill = await request.get(billPath, { headers: { Cookie: `PHPSESSID=${session}` } });
    expect(await bill.text()).not.toContain('You are subscribed');
    await request.dispose();
  });
});
