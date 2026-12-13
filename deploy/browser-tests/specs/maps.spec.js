const { test, expect } = require('@playwright/test');

// The maps load Mapbox (about 2 MB) only when they're about to come into view, and the maps of
// districts and localities get their shapes from /map/{set}.json, not from the page. The maps need
// a Mapbox token (settings.local.inc.php), so these are skipped where there isn't one.

const MAPBOX = '/js/vendor/mapbox-gl/dist/mapbox-gl.js';

// Records the paths requested, and the page's errors.
function watch(page) {
  const seen = { paths: [], errors: [] };
  page.on('request', (request) => seen.paths.push(new URL(request.url()).pathname));
  page.on('pageerror', (error) => seen.errors.push(error.message));
  return seen;
}

test.describe('Map data', () => {
  for (const set of ['house-districts', 'senate-districts', 'localities']) {
    test(`/map/${set}.json is simplified GeoJSON that browsers may cache`, async ({ request }) => {
      const response = await request.get(`/map/${set}.json`);
      expect(response.status()).toBe(200);
      expect(response.headers()['content-type']).toContain('application/json');
      expect(response.headers()['cache-control']).toMatch(/^public, max-age=\d+$/);

      const data = await response.json();
      expect(data.type).toBe('FeatureCollection');
      expect(data.bbox).toHaveLength(4);
      expect(data.features.length).toBeGreaterThan(0);
      // Rounded to four decimal places.
      const point = data.features[0].geometry.coordinates[0][0][0];
      expect(point.every((n) => Math.abs(n * 1e4 - Math.round(n * 1e4)) < 1e-6)).toBe(true);
    });
  }

  test('each district names who represents it', async ({ request }) => {
    const data = await (await request.get('/map/senate-districts.json')).json();
    const properties = data.features[0].properties;
    expect(properties.chamber).toBe('senate');
    expect(properties.shortname).toMatch(/^[a-z0-9-]+$/);
    expect(['D', 'R', 'I']).toContain(properties.party);
  });

  test('an unknown set is a 404', async ({ request }) => {
    expect((await request.get('/map-data.php?set=nope')).status()).toBe(404);
  });
});

// The home page's map can be near enough the top to load at once, but Mapbox no longer holds up
// the page, and the localities' shapes aren't in it.
test('the home page loads its map after the page, and its shapes separately', async ({ page }) => {
  const seen = watch(page);
  const response = await page.goto('/');
  test.skip(await page.locator('#map').count() === 0, 'No Mapbox token is set');
  const html = await response.text();
  expect(html).not.toContain(MAPBOX);
  expect(html).not.toContain('"MultiPolygon"');

  await page.locator('#map').scrollIntoViewIfNeeded();
  await expect(page.locator('#map canvas.mapboxgl-canvas')).toBeVisible({ timeout: 30000 });
  await expect.poll(() => seen.paths.includes('/map/localities.json'), { timeout: 30000 }).toBe(true);
  expect(seen.errors).toEqual([]);
});

test('the legislators list’s district map loads each chamber’s districts when shown', async ({ page }) => {
  const seen = watch(page);
  await page.goto('/legislators/');
  test.skip(await page.locator('#district_map').count() === 0, 'No Mapbox token is set');
  await page.waitForLoadState('networkidle');
  expect(seen.paths).not.toContain(MAPBOX);

  await page.locator('.tabs > ul a[href="#districts"]').click();
  await expect(page.locator('#district_map canvas.mapboxgl-canvas')).toBeVisible({ timeout: 30000 });
  await expect.poll(() => seen.paths.includes('/map/house-districts.json'), { timeout: 30000 }).toBe(true);
  expect(seen.paths).not.toContain('/map/senate-districts.json');

  await page.locator('.map-toggle button[data-chamber="senate"]').click();
  await expect.poll(() => seen.paths.includes('/map/senate-districts.json'), { timeout: 30000 }).toBe(true);
  expect(seen.errors).toEqual([]);
});

for (const [name, path, container] of [
  ['a legislator’s page', '/legislator/aqaskew/', '#district_map'],
  ['a bill’s page', '/bill/2024/hj14/', '#map'],
]) {
  test(`${name} draws its map once it is scrolled to`, async ({ page }) => {
    const seen = watch(page);
    await page.goto(path);
    test.skip(await page.locator(container).count() === 0, 'No Mapbox token is set');

    await page.locator(container).scrollIntoViewIfNeeded();
    await expect(page.locator(`${container} canvas.mapboxgl-canvas`)).toBeVisible({ timeout: 30000 });
    expect(seen.paths).toContain(MAPBOX);
    expect(seen.paths).not.toContain('/js/vendor/@turf/turf/turf.min.js');
    expect(seen.errors).toEqual([]);
  });
}
