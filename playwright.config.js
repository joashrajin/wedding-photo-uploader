const fs = require('fs');
const { defineConfig } = require('@playwright/test');

const systemChrome = '/usr/bin/google-chrome';
const launchOptions = fs.existsSync(systemChrome)
    ? { executablePath: systemChrome, args: ['--no-sandbox'] }
    : {};

module.exports = defineConfig({
    testDir: './tests',
    outputDir: '/tmp/playwright-test-results',
    use: {
        browserName: 'chromium',
        headless: true,
        launchOptions,
    },
});
