const { expect } = require('@playwright/test');

// Post a comment (process-comments.php), and return the response. Comments from one address are
// limited to one every five seconds, and every test posts from the same one (tests run at once), so
// it waits and tries again when it's told that. (They're also limited to ten in five minutes, which a
// run of the tests doesn't reach, but two runs in a row can.) The form's field names are an anti-spam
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

module.exports = { postComment };
