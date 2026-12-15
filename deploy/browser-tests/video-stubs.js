const fs = require('fs');
const path = require('path');

// The fixtures' videos are elsewhere (archive.org, or the production video server), or don't exist,
// and Playwright's Chromium can't play MP4 anyway, so serve a blank, hour-long WebM in their place.
// That also keeps a test from waiting on another site, which can be slow to answer. It's served in
// ranges, as video hosts do, because a browser can't seek in a video that isn't.
const blank = fs.readFileSync(path.join(__dirname, 'fixtures', 'blank.webm'));
async function serveBlankVideo(page) {
  await page.route(/\.mp4(?:[?#]|$)/, (route) => {
    const range = /bytes=(\d+)-(\d*)/.exec(route.request().headers().range || '');
    const start = range ? parseInt(range[1], 10) : 0;
    const end = range && range[2] ? Math.min(parseInt(range[2], 10), blank.length - 1) : blank.length - 1;
    return route.fulfill({
      status: range ? 206 : 200,
      contentType: 'video/webm',
      headers: {
        'Accept-Ranges': 'bytes',
        ...(range ? { 'Content-Range': `bytes ${start}-${end}/${blank.length}` } : {}),
      },
      body: blank.subarray(start, end + 1),
    });
  });
}

// Videos' frames (posters and thumbnails) are on the production video server, which the fixture
// videos mostly aren't. Serve every one as a 1x1 GIF, so that none fails, or keeps a page waiting.
async function serveBlankFrames(page) {
  await page.route('https://video.richmondsunlight.com/**', (route) => route.fulfill({
    status: 200,
    contentType: 'image/gif',
    body: Buffer.from('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7', 'base64'),
  }));
}

module.exports = { serveBlankVideo, serveBlankFrames };
