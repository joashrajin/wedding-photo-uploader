const fs = require('fs');
const path = require('path');
const { execFileSync } = require('child_process');
const { test, expect } = require('@playwright/test');

const REPO_ROOT = path.resolve(__dirname, '..');
const GALLERY_CSS = fs.readFileSync(
    path.join(REPO_ROOT, 'blocks/gallery/build/style-index.css'),
    'utf8'
);
const GALLERY_JS = fs.readFileSync(
    path.join(REPO_ROOT, 'assets/js/gallery.js'),
    'utf8'
);
const SIMPLE_LIGHTBOX_JS = fs.readFileSync(
    path.join(REPO_ROOT, 'assets/js/simple-lightbox.min.js'),
    'utf8'
);

/**
 * Render gallery block HTML and localized script data via the real PHP class.
 */
function renderGalleriesWithPhp(galleries) {
    const phpCode = `
        define('ABSPATH', __DIR__ . '/');
        define('AISLE_ALBUM_VERSION', '1.5.0');
        define('AISLE_ALBUM_DIR', ${JSON.stringify(REPO_ROOT + '/')});
        define('AISLE_ALBUM_URL', 'https://example.test/wp-content/plugins/aisle-album/');

        $localized = array();
        class Aisle_Album_Media { const UNAPPROVED = '_aisle_album_unapproved'; }
        function add_action($tag, $cb, $p = 10, $a = 1) {}
        function add_filter($tag, $cb, $p = 10, $a = 1) {}
        function remove_filter($tag, $cb, $p = 10) {}
        function wp_register_style() {}
        function wp_register_script() {}
        function wp_enqueue_style() {}
        function wp_enqueue_script() {}
        function register_block_type() {}
        function wp_localize_script($handle, $name, $data) {
            global $localized;
            $localized[$name] = $data;
        }
        function __($text) { return $text; }
        function esc_html__($text) { return htmlspecialchars($text, ENT_QUOTES, 'UTF-8'); }
        function esc_attr__($text) { return htmlspecialchars($text, ENT_QUOTES, 'UTF-8'); }
        function esc_html_e($text) { echo htmlspecialchars($text, ENT_QUOTES, 'UTF-8'); }
        function esc_html($text) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'); }
        function esc_attr($text) { return htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8'); }
        function esc_url($url) { return htmlspecialchars((string) $url, ENT_QUOTES, 'UTF-8'); }
        function absint($val) { return abs((int) $val); }
        function sanitize_text_field($str) { return trim((string) $str); }
        function sanitize_key($key) { return preg_replace('/[^a-z0-9_\\-]/', '', strtolower((string) $key)); }
        function get_option($name) { return 'F j, Y'; }
        function mysql2date($format, $date) { return date($format, strtotime($date)); }
        function _prime_post_caches() {}
        function wp_list_pluck($list, $field) {
            return array_map(function($item) use ($field) { return $item->$field; }, $list);
        }
        function get_post_meta() { return false; }
        function get_block_wrapper_attributes($attrs = array()) {
            $parts = array();
            foreach ($attrs as $k => $v) {
                $parts[] = $k . '="' . htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8') . '"';
            }
            return implode(' ', $parts);
        }
        function wp_get_attachment_image_src($id, $size) {
            $svg = rawurlencode('<svg xmlns="http://www.w3.org/2000/svg" width="400" height="400"><rect width="400" height="400" fill="#d9e4ec"/><text x="50%" y="50%" dominant-baseline="middle" text-anchor="middle" font-family="sans-serif" font-size="24" fill="#334155">Photo ' . $id . '</text></svg>');
            return array('data:image/svg+xml;charset=utf-8,' . $svg, 400, 400);
        }
        function wp_get_attachment_url($id) {
            return 'https://example.test/video-' . $id . '.mp4';
        }

        require_once AISLE_ALBUM_DIR . 'includes/class-aisle-album-gallery.php';

        class MockWpdb {
            public $prefix = 'wp_';
            public $rows = array();
            public function get_results($sql) { return $this->rows; }
        }
        $wpdb = new MockWpdb();
        $gallery = new Aisle_Album_Gallery();
        $gallery->register_block();

        $spec = json_decode($argv[1], true);
        $htmlParts = array();
        foreach ($spec as $entry) {
            $wpdb->rows = array_map(function($row) { return (object) $row; }, $entry['items']);
            $htmlParts[] = $gallery->render_block($entry['attributes'] ?? array());
        }

        echo json_encode(array(
            'html' => implode("\\n", $htmlParts),
            'localized' => $localized,
        ));
    `;

    const raw = execFileSync('php', ['-r', phpCode, JSON.stringify(galleries)], {
        encoding: 'utf8',
    });
    return JSON.parse(raw);
}

/**
 * Minimal offline jQuery shim covering the methods used by assets/js/gallery.js.
 */
const JQUERY_SHIM = `
(function(window, document) {
    const dataStore = new WeakMap();
    function getData(el) {
        let map = dataStore.get(el);
        if (!map) {
            map = new Map();
            dataStore.set(el, map);
        }
        return map;
    }

    function JQ(elements) {
        this.elements = elements;
        this.length = elements.length;
        for (let i = 0; i < elements.length; i++) {
            this[i] = elements[i];
        }
    }

    JQ.prototype.appendTo = function(target) {
        const parent = typeof target === 'string' ? document.querySelector(target) : target;
        this.elements.forEach((el) => parent.appendChild(el));
        return this;
    };
    JQ.prototype.find = function(selector) {
        const found = [];
        this.elements.forEach((el) => {
            el.querySelectorAll(selector).forEach((child) => found.push(child));
        });
        return new JQ(found);
    };
    JQ.prototype.map = function(fn) {
        const results = [];
        this.elements.forEach((el, idx) => {
            const val = fn.call(el, idx, el);
            if (val !== null && val !== undefined) {
                results.push(val);
            }
        });
        return new JQ(results);
    };
    JQ.prototype.get = function() {
        return this.elements.slice();
    };
    JQ.prototype.prop = function(name, value) {
        if (arguments.length === 1) {
            return this.elements[0] ? this.elements[0][name] : undefined;
        }
        this.elements.forEach((el) => { el[name] = value; });
        return this;
    };
    JQ.prototype.text = function(value) {
        if (arguments.length === 0) {
            return this.elements.map((el) => el.textContent).join('');
        }
        this.elements.forEach((el) => { el.textContent = value; });
        return this;
    };
    JQ.prototype.trigger = function(eventName) {
        this.elements.forEach((el) => {
            if (eventName === 'focus') {
                el.focus();
            } else {
                el.dispatchEvent(new Event(eventName, { bubbles: true }));
            }
        });
        return this;
    };
    JQ.prototype.on = function(eventName, selectorOrHandler, maybeHandler) {
        const delegated = typeof selectorOrHandler === 'string';
        const selector = delegated ? selectorOrHandler : null;
        const handler = delegated ? maybeHandler : selectorOrHandler;
        this.elements.forEach((el) => {
            el.addEventListener(eventName, function(e) {
                if (selector) {
                    const matched = e.target && e.target.closest ? e.target.closest(selector) : null;
                    if (matched && el.contains(matched)) {
                        handler.call(matched, e);
                    }
                } else {
                    handler.call(el, e);
                }
            });
        });
        return this;
    };
    JQ.prototype.is = function(selector) {
        return this.elements.some((el) => el.matches && el.matches(selector));
    };
    JQ.prototype.closest = function(selector) {
        const found = [];
        this.elements.forEach((el) => {
            const match = el.closest(selector);
            if (match && !found.includes(match)) {
                found.push(match);
            }
        });
        return new JQ(found);
    };
    JQ.prototype.removeClass = function(cls) {
        this.elements.forEach((el) => el.classList.remove(cls));
        return this;
    };
    JQ.prototype.addClass = function(cls) {
        this.elements.forEach((el) => el.classList.add(cls));
        return this;
    };
    JQ.prototype.attr = function(name, value) {
        if (arguments.length === 1) {
            return this.elements[0] ? this.elements[0].getAttribute(name) : undefined;
        }
        this.elements.forEach((el) => el.setAttribute(name, value));
        return this;
    };
    JQ.prototype.each = function(fn) {
        this.elements.forEach((el, idx) => fn.call(el, idx, el));
        return this;
    };
    JQ.prototype.data = function(key, value) {
        const el = this.elements[0];
        if (!el) return undefined;
        const map = getData(el);
        if (arguments.length === 1) {
            return map.get(key);
        }
        this.elements.forEach((node) => getData(node).set(key, value));
        return this;
    };
    JQ.prototype.removeData = function(key) {
        this.elements.forEach((node) => getData(node).delete(key));
        return this;
    };

    function jQuery(arg) {
        if (typeof arg === 'function') {
            if (document.readyState === 'loading') {
                document.addEventListener('DOMContentLoaded', () => arg(jQuery));
            } else {
                arg(jQuery);
            }
            return;
        }
        if (typeof arg === 'string') {
            const trimmed = arg.trim();
            if (trimmed.startsWith('<')) {
                const tpl = document.createElement('template');
                tpl.innerHTML = trimmed;
                return new JQ(Array.from(tpl.content.children));
            }
            return new JQ(Array.from(document.querySelectorAll(trimmed)));
        }
        if (arg instanceof JQ) {
            return arg;
        }
        return new JQ(arg ? [arg] : []);
    }
    window.jQuery = jQuery;
    window.$ = jQuery;
})(window, document);
`;

async function mountGalleries(page, galleries) {
    const { html, localized } = renderGalleriesWithPhp(galleries);
    const localizedScript = Object.entries(localized)
        .map(([key, value]) => `window[${JSON.stringify(key)}] = ${JSON.stringify(value)};`)
        .join('\n');

    await page.setContent(`<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <title>Gallery Filter Accessibility Test</title>
    <style>
        body {
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
            max-width: 960px;
            margin: 32px auto;
            padding: 0 24px;
            background: #ffffff;
            color: #1a1a1f;
        }
        ${GALLERY_CSS}
    </style>
</head>
<body>
    ${html}
    <script>${JQUERY_SHIM}</script>
    <script>${SIMPLE_LIGHTBOX_JS}</script>
    <script>${localizedScript}</script>
    <script>${GALLERY_JS}</script>
</body>
</html>`);
}

test.describe('Gallery filter group semantics and live status announcements', () => {
    test('exposes group role, accessible name, and polite status announcements on filter changes', async ({ page }) => {
        await mountGalleries(page, [
            {
                attributes: { columns: 3, showFilters: true },
                items: [
                    { id: 1, image_id: 101, uploader_name: 'Alice', filename: 'a.jpg', date_uploaded: '2026-06-01 10:00:00', file_type: 'photo' },
                    { id: 2, image_id: 102, uploader_name: 'Bob', filename: 'b.jpg', date_uploaded: '2026-06-01 11:00:00', file_type: 'photo' },
                    { id: 3, image_id: 103, uploader_name: 'Carol', filename: 'c.mp4', date_uploaded: '2026-06-01 12:00:00', file_type: 'video' },
                ],
            },
        ]);

        const filterGroup = page.getByRole('group', { name: 'Filter gallery by media type' });
        await expect(filterGroup).toBeVisible();

        const status = page.locator('.gallery-filter-status');
        await expect(status).toHaveAttribute('role', 'status');
        await expect(status).toHaveAttribute('aria-live', 'polite');
        await expect(status).toHaveAttribute('aria-atomic', 'true');
        await expect(status).toHaveText('');

        const emptyState = page.locator('.no-items.gallery-empty-state');
        await expect(emptyState).toBeHidden();

        // Filter to Photos (2 items)
        const photosBtn = filterGroup.getByRole('button', { name: 'Photos' });
        await photosBtn.click();
        await expect(photosBtn).toHaveAttribute('aria-pressed', 'true');
        await expect(photosBtn).toBeFocused();
        await expect(page.locator('.gallery-item:not([hidden])')).toHaveCount(2);
        await expect(status).toHaveText('Showing 2 items.');
        await expect(emptyState).toBeHidden();

        // Filter to Videos (1 item - singular)
        const videosBtn = filterGroup.getByRole('button', { name: 'Videos' });
        await videosBtn.click();
        await expect(videosBtn).toHaveAttribute('aria-pressed', 'true');
        await expect(videosBtn).toBeFocused();
        await expect(page.locator('.gallery-item:not([hidden])')).toHaveCount(1);
        await expect(status).toHaveText('Showing 1 item.');
        await expect(emptyState).toBeHidden();

        // Re-clicking active filter clears and resets status text for screen reader re-announcement
        await page.evaluate(() => {
            window.__statusMutations = [];
            const el = document.querySelector('.gallery-filter-status');
            new MutationObserver(() => {
                window.__statusMutations.push(el.textContent);
            }).observe(el, { childList: true, characterData: true, subtree: true });
        });
        await videosBtn.click();
        await expect(status).toHaveText('Showing 1 item.');
        const mutations = await page.evaluate(() => window.__statusMutations);
        expect(mutations).toEqual(['', 'Showing 1 item.']);

        // Filter back to All (3 items)
        const allBtn = filterGroup.getByRole('button', { name: 'All' });
        await allBtn.click();
        await expect(page.locator('.gallery-item:not([hidden])')).toHaveCount(3);
        await expect(status).toHaveText('Showing 3 items.');
    });

    test('shows visible empty state and announces zero matches when filter returns no items', async ({ page }) => {
        await mountGalleries(page, [
            {
                attributes: { columns: 3, showFilters: true },
                items: [
                    { id: 1, image_id: 201, uploader_name: 'Alice', filename: 'a.jpg', date_uploaded: '2026-06-01 10:00:00', file_type: 'photo' },
                    { id: 2, image_id: 202, uploader_name: 'Bob', filename: 'b.jpg', date_uploaded: '2026-06-01 11:00:00', file_type: 'photo' },
                ],
            },
        ]);

        const filterGroup = page.getByRole('group', { name: 'Filter gallery by media type' });
        const status = page.locator('.gallery-filter-status');
        const emptyState = page.locator('.no-items.gallery-empty-state');

        await expect(emptyState).toBeHidden();
        await page.screenshot({ path: '/tmp/gallery-all-items.png', fullPage: true });

        // Click Videos when only photos exist
        await filterGroup.getByRole('button', { name: 'Videos' }).click();
        await expect(page.locator('.gallery-item:not([hidden])')).toHaveCount(0);
        await expect(emptyState).toBeVisible();
        await expect(emptyState).toHaveText('No matching items in this gallery.');
        await expect(status).toHaveText('No matching items in this gallery.');
        await page.screenshot({ path: '/tmp/gallery-empty-filter.png', fullPage: true });

        // Switch back to Photos
        await filterGroup.getByRole('button', { name: 'Photos' }).click();
        await expect(page.locator('.gallery-item:not([hidden])')).toHaveCount(2);
        await expect(emptyState).toBeHidden();
        await expect(status).toHaveText('Showing 2 items.');
    });

    test('keeps multiple gallery blocks on the same page completely independent', async ({ page }) => {
        await mountGalleries(page, [
            {
                attributes: { columns: 2, showFilters: true },
                items: [
                    { id: 1, image_id: 301, uploader_name: 'Alice', filename: 'a.jpg', date_uploaded: '2026-06-01 10:00:00', file_type: 'photo' },
                    { id: 2, image_id: 302, uploader_name: 'Bob', filename: 'b.jpg', date_uploaded: '2026-06-01 11:00:00', file_type: 'photo' },
                ],
            },
            {
                attributes: { columns: 2, showFilters: true },
                items: [
                    { id: 3, image_id: 303, uploader_name: 'Carol', filename: 'c.mp4', date_uploaded: '2026-06-01 12:00:00', file_type: 'video' },
                ],
            },
        ]);

        const galleries = page.locator('.wedding-gallery-container');
        await expect(galleries).toHaveCount(2);

        const first = galleries.nth(0);
        const second = galleries.nth(1);

        // Filter first gallery to Videos -> 0 items, empty state shown only in first
        await first.getByRole('button', { name: 'Videos' }).click();
        await expect(first.locator('.gallery-item:not([hidden])')).toHaveCount(0);
        await expect(first.locator('.gallery-empty-state')).toBeVisible();
        await expect(first.locator('.gallery-filter-status')).toHaveText('No matching items in this gallery.');

        // Second gallery must remain untouched
        await expect(second.locator('.gallery-item:not([hidden])')).toHaveCount(1);
        await expect(second.locator('.gallery-empty-state')).toBeHidden();
        await expect(second.locator('.gallery-filter-status')).toHaveText('');

        // Filter second gallery to Videos -> 1 item
        await second.getByRole('button', { name: 'Videos' }).click();
        await expect(second.locator('.gallery-item:not([hidden])')).toHaveCount(1);
        await expect(second.locator('.gallery-empty-state')).toBeHidden();
        await expect(second.locator('.gallery-filter-status')).toHaveText('Showing 1 item.');

        // First gallery still shows its empty state
        await expect(first.locator('.gallery-empty-state')).toBeVisible();
        await expect(first.locator('.gallery-filter-status')).toHaveText('No matching items in this gallery.');
    });
});
