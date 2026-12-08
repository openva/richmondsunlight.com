const { expect } = require('@playwright/test');

// Post a comment (process-comments.php), and return the response. Comments from one address are
// limited to one every five seconds, and every test posts from the same one (tests run at once), so
// it waits and tries again when it's told that. (The site also allows only ten in five minutes, which
// two runs in a row could exceed, so Docker's settings allow more: COMMENTS_PER_FIVE_MINUTES.) The form's field names are an anti-spam
// measure: expiration_date is the name, zip the email address, and age the website.
async function postComment(request, form) {
  for (let attempt = 0; attempt < 5; attempt++) {
    const response = await request.post('/process-comments.php', { form });
    const body = await response.text();
    if (response.status() !== 409 || !body.includes('every five seconds')) {
      expect(response.ok(), `Comment POST failed: ${response.status()} ${body}`).toBeTruthy();
      return response;
    }
    await new Promise((resolve) => setTimeout(resolve, 6000));
  }
  throw new Error('Commenting was rate-limited five times');
}

// The CSRF token (see htdocs/includes/class.Csrf.php) in the page open in this browser, which a
// logged-in visitor's comment needs: a bill page has it if the browser has a session. (Logging in
// starts a new session, with a new token, so load the page after logging in.)
async function csrfToken(page) {
  return page.locator('#comment-form input[name="csrf_token"]').inputValue();
}

module.exports = { postComment, csrfToken };
