const fs = require('fs');
const path = require('path');
const { execFileSync } = require('child_process');
const { test, expect } = require('@playwright/test');

const ROOT = path.resolve(__dirname, '..');
const CSS_CONTENT = fs.readFileSync(path.join(ROOT, 'assets/css/styles.css'), 'utf8');
const JS_CONTENT = fs.readFileSync(path.join(ROOT, 'assets/js/scripts.js'), 'utf8');
const JQUERY_SHIM = fs.readFileSync(path.join(ROOT, 'tests/helpers/jquery-shim.js'), 'utf8');
const RENDERED_FORM = execFileSync('php', [path.join(ROOT, 'tests/helpers/render-form.php')], {
	encoding: 'utf8',
});

async function mountUploaderPage(page) {
	const html = `<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>Aisle Album Uploader Accessibility Test</title>
<style>
body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; background: #f3f4f6; padding: 32px; margin: 0; }
${CSS_CONTENT}
</style>
</head>
<body>
${RENDERED_FORM}
<script>
window.aisleAlbum = {
	ajaxUrl: '/wp-admin/admin-ajax.php',
	maxPhotoBytes: 20 * 1024 * 1024,
	maxVideoBytes: 100 * 1024 * 1024
};
</script>
<script>${JQUERY_SHIM}</script>
<script>${JS_CONTENT}</script>
</body>
</html>`;

	await page.setContent(html, { waitUntil: 'load' });
}

test.describe('Uploader form accessibility', () => {
	test('renders split progress, status, and alert containers with collapsed empty regions', async ({ page }) => {
		await mountUploaderPage(page);

		const progress = page.locator('#upload-progress');
		const messages = page.locator('#upload-messages');
		const errors = page.locator('#upload-errors');

		await expect(progress).toHaveAttribute('hidden', '');
		await expect(progress).not.toHaveAttribute('role', /.+/);
		await expect(progress).not.toHaveAttribute('aria-live', /.+/);

		await expect(messages).toHaveAttribute('role', 'status');
		await expect(messages).toHaveAttribute('aria-live', 'polite');
		await expect(messages).toHaveAttribute('aria-atomic', 'true');

		await expect(errors).toHaveAttribute('role', 'alert');
		await expect(errors).toHaveAttribute('aria-atomic', 'true');

		// Empty live regions stay in the DOM but collapse to zero height so spacing is unchanged.
		const heights = await page.evaluate(() => ({
			messagesHeight: document.getElementById('upload-messages').getBoundingClientRect().height,
			errorsHeight: document.getElementById('upload-errors').getBoundingClientRect().height,
		}));
		expect(heights.messagesHeight).toBe(0);
		expect(heights.errorsHeight).toBe(0);
	});

	test('binds aria-invalid, aria-describedby, alert text, and focus on empty submission and clears on interaction', async ({ page }) => {
		await mountUploaderPage(page);

		await page.click('#submit-photos');

		const fileInput = page.locator('#photo_upload');
		const errors = page.locator('#upload-errors');
		const messages = page.locator('#upload-messages');

		await expect(errors).toContainText('Please select at least one file to upload.');
		await expect(messages).toBeEmpty();
		await expect(fileInput).toHaveAttribute('aria-invalid', 'true');
		await expect(fileInput).toHaveAttribute('aria-describedby', 'upload-errors');

		const focusedId = await page.evaluate(() => document.activeElement && document.activeElement.id);
		expect(focusedId).toBe('photo_upload');

		// Selecting a file clears the validation error state.
		await fileInput.setInputFiles({
			name: 'ceremony.jpg',
			mimeType: 'image/jpeg',
			buffer: Buffer.from('fake-jpeg-data'),
		});

		await expect(fileInput).not.toHaveAttribute('aria-invalid', /.+/);
		await expect(fileInput).not.toHaveAttribute('aria-describedby', /.+/);
		await expect(errors).toBeEmpty();

		// Clicking .clear-files clears stale aria-invalid state if present.
		await page.evaluate(() => {
			const input = document.getElementById('photo_upload');
			input.setAttribute('aria-invalid', 'true');
			input.setAttribute('aria-describedby', 'upload-errors');
		});
		await page.click('.clear-files');
		await expect(fileInput).not.toHaveAttribute('aria-invalid', /.+/);
		await expect(fileInput).not.toHaveAttribute('aria-describedby', /.+/);
	});

	test('binds error state and focus to #uploader_name on whitespace-only name and clears on input', async ({ page }) => {
		await mountUploaderPage(page);

		await page.locator('#photo_upload').setInputFiles({
			name: 'toast.jpg',
			mimeType: 'image/jpeg',
			buffer: Buffer.from('fake-jpeg-data'),
		});
		await page.fill('#uploader_name', '   ');
		await page.click('#submit-photos');

		const nameInput = page.locator('#uploader_name');
		const errors = page.locator('#upload-errors');

		await expect(errors).toContainText('Please enter your name.');
		await expect(nameInput).toHaveAttribute('aria-invalid', 'true');
		await expect(nameInput).toHaveAttribute('aria-describedby', 'upload-errors');

		const focusedId = await page.evaluate(() => document.activeElement && document.activeElement.id);
		expect(focusedId).toBe('uploader_name');

		// Typing a valid name clears aria-invalid, aria-describedby, and #upload-errors.
		await nameInput.fill('Alex');
		await expect(nameInput).not.toHaveAttribute('aria-invalid', /.+/);
		await expect(nameInput).not.toHaveAttribute('aria-describedby', /.+/);
		await expect(errors).toBeEmpty();
	});

	test('exposes progressbar ARIA attributes and throttles #upload-messages updates during multi-chunk uploads', async ({ page }) => {
		await mountUploaderPage(page);

		await page.evaluate(() => {
			window.__mockNow = 10000;
			Date.now = () => window.__mockNow;

			window.__statusUpdates = [];
			const statusNode = document.getElementById('upload-messages');
			const observer = new MutationObserver(() => {
				const text = statusNode.textContent.trim();
				if (text) {
					window.__statusUpdates.push({ time: window.__mockNow, text });
				}
			});
			observer.observe(statusNode, { childList: true, subtree: true, characterData: true });

			window.__activeXhrs = [];
			window.XMLHttpRequest = class MockXHR {
				constructor() {
					this.upload = new EventTarget();
					this._listeners = new EventTarget();
					this.status = 0;
					this.responseText = '';
				}
				addEventListener(type, listener) {
					this._listeners.addEventListener(type, listener);
				}
				open() {}
				send() {
					window.__activeXhrs.push(this);
				}
				emitProgress(loaded, total) {
					const ev = new Event('progress');
					ev.lengthComputable = true;
					ev.loaded = loaded;
					ev.total = total;
					this.upload.dispatchEvent(ev);
				}
				finish(status, body) {
					this.status = status;
					this.responseText = JSON.stringify(body);
					this._listeners.dispatchEvent(new Event('load'));
				}
			};
		});

		await page.fill('#uploader_name', 'Jordan');
		await page.locator('#photo_upload').setInputFiles([
			{ name: 'photo1.jpg', mimeType: 'image/jpeg', buffer: Buffer.from('1111') },
			{ name: 'photo2.jpg', mimeType: 'image/jpeg', buffer: Buffer.from('2222') },
		]);

		await page.click('#submit-photos');
		await page.waitForFunction(() => window.__activeXhrs.length === 1);

		// Progressbar must be mounted in #upload-progress (not #upload-messages) with full ARIA semantics.
		const progressBar = page.locator('#upload-progress .wpu-progress-bar');
		await expect(progressBar).toBeVisible();
		await expect(page.locator('#upload-messages .wpu-progress-bar')).toHaveCount(0);
		await expect(progressBar).toHaveAttribute('role', 'progressbar');
		await expect(progressBar).toHaveAttribute('aria-label', 'Upload progress');
		await expect(progressBar).toHaveAttribute('aria-valuemin', '0');
		await expect(progressBar).toHaveAttribute('aria-valuemax', '100');

		// Fire 8 rapid chunks for file 1 within 400ms (must NOT flood #upload-messages).
		await page.evaluate(() => {
			const xhr = window.__activeXhrs[0];
			for (let pct = 5; pct <= 40; pct += 5) {
				window.__mockNow += 50;
				xhr.emitProgress(pct, 100);
			}
		});

		await expect(progressBar).toHaveAttribute('aria-valuenow', '20');
		await expect(progressBar).toHaveAttribute('aria-valuetext', '20%, Uploading file 1 of 2');

		const countAfterRapidChunks = await page.evaluate(() => window.__statusUpdates.length);
		expect(countAfterRapidChunks).toBe(1); // Only the initial "Starting upload..." announcement.

		// Advance past the 2-second throttle and cross the 25% overall milestone (50% of file 1).
		await page.evaluate(() => {
			window.__mockNow += 2100;
			window.__activeXhrs[0].emitProgress(50, 100);
		});

		await expect(progressBar).toHaveAttribute('aria-valuenow', '25');
		await expect(progressBar).toHaveAttribute('aria-valuetext', '25%, Uploading file 1 of 2');
		await expect(page.locator('#upload-messages')).toContainText('Uploading file 1 of 2 (25%)');

		// Another chunk 500ms later at 70% of file 1 (35% overall) must remain throttled.
		await page.evaluate(() => {
			window.__mockNow += 500;
			window.__activeXhrs[0].emitProgress(70, 100);
		});
		expect(await page.evaluate(() => window.__statusUpdates.length)).toBe(2);

		// Finish file 1 and advance 2.1s so file 2 transition announces.
		await page.evaluate(() => {
			window.__mockNow += 2100;
			window.__activeXhrs[0].finish(200, { success: true, data: 'ok' });
		});

		await page.waitForFunction(() => window.__activeXhrs.length === 2);
		await expect(page.locator('#upload-messages')).toContainText('Uploading file 2 of 2 (50%)');

		// Complete file 2.
		await page.evaluate(() => {
			window.__mockNow += 2100;
			window.__activeXhrs[1].emitProgress(50, 100);
			window.__activeXhrs[1].finish(200, { success: true, data: 'ok' });
		});

		await expect(page.locator('#upload-messages')).toContainText('Successfully uploaded 2 files.');
		await expect(page.locator('#upload-progress')).toHaveAttribute('hidden', '');
		await expect(page.locator('#upload-errors')).toBeEmpty();

		const updates = await page.evaluate(() => window.__statusUpdates);
		expect(updates.length).toBeLessThanOrEqual(5);
	});

	test('posts partial upload failure summary once to #upload-errors without double-announcing', async ({ page }) => {
		await mountUploaderPage(page);

		await page.evaluate(() => {
			let callIndex = 0;
			window.XMLHttpRequest = class MockXHR {
				constructor() {
					this.upload = new EventTarget();
					this._listeners = new EventTarget();
					this.status = 0;
					this.responseText = '';
				}
				addEventListener(type, listener) {
					this._listeners.addEventListener(type, listener);
				}
				open() {}
				send() {
					const idx = callIndex++;
					setTimeout(() => {
						this.status = 200;
						if (idx === 0) {
							this.responseText = JSON.stringify({ success: true, data: 'ok' });
						} else {
							this.responseText = JSON.stringify({
								success: false,
								data: { message: 'bad.jpg: this photo could not be processed.' },
							});
						}
						this._listeners.dispatchEvent(new Event('load'));
					}, 10);
				}
			};
		});

		await page.fill('#uploader_name', 'Sam');
		await page.locator('#photo_upload').setInputFiles([
			{ name: 'good.jpg', mimeType: 'image/jpeg', buffer: Buffer.from('good') },
			{ name: 'bad.jpg', mimeType: 'image/jpeg', buffer: Buffer.from('bad') },
		]);

		await page.click('#submit-photos');

		const errors = page.locator('#upload-errors');
		const messages = page.locator('#upload-messages');

		await expect(errors).toContainText('Successfully uploaded 1 file.');
		await expect(errors).toContainText('bad.jpg: this photo could not be processed.');
		await expect(messages).toBeEmpty();
		await expect(page.locator('#upload-progress')).toHaveAttribute('hidden', '');
	});
});
