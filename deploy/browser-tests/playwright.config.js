const { defineConfig } = require('@playwright/test');

module.exports = defineConfig({
  testDir: __dirname + '/specs',
  timeout: 60_000,
  retries: 0,
  // GitHub's runners have 4 CPUs, and Playwright would use half. Each spec file's tests still run
  // in order, on one worker (fullyParallel is off), but files that change the same data (test user
  // 90001's portfolios, a bill's comments) are likelier to run at once.
  workers: process.env.CI ? 4 : undefined,
  use: {
    baseURL: process.env.PLAYWRIGHT_BASE_URL || 'http://rs_web',
    headless: true,
    viewport: { width: 1280, height: 720 },
  },
});
