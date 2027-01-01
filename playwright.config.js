const fs = require('fs');
const { defineConfig } = require('@playwright/test');

const systemChrome = '/usr/bin/google-chrome';

module.exports = defineConfig({
	testDir: './tests',
	timeout: 30000,
	reporter: 'list',
	use: {
		browserName: 'chromium',
		headless: true,
		launchOptions: fs.existsSync(systemChrome)
			? { executablePath: systemChrome, args: ['--no-sandbox'] }
			: {},
	},
});
