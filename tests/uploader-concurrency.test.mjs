import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';
import { fileURLToPath } from 'node:url';

const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);
const SCRIPTS_PATH = path.resolve(__dirname, '../assets/js/scripts.js');

function escapeHtmlBasic(str) {
    return String(str)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
}

function createHarness({
    scriptPath = SCRIPTS_PATH,
    files = [],
    uploaderName = 'Alex Guest',
    nonce = 'test-nonce-123',
    accessCode = 'WEDDING2027',
    maxPhotoBytes = 200 * 1024 * 1024,
    maxVideoBytes = 500 * 1024 * 1024,
    onSend,
}) {
    const progressHistory = [];
    const statusHistory = [];
    const currentFileHistory = [];
    const buttonDisabledHistory = [];
    const scheduledTimeouts = [];

    const elements = new Map();

    function makeEl(selector, initial = {}) {
        const el = {
            selector,
            _text: initial.text ?? '',
            _html: initial.html ?? '',
            _val: initial.val ?? '',
            _props: { ...(initial.props || {}) },
            _css: {},
            _classes: new Set(),
            _visible: true,
            _handlers: new Map(),
            files: initial.files ?? [],
            name: initial.name ?? '',
            value: initial.value ?? '',
        };

        const wrapper = {
            0: el,
            length: 1,
            ready(fn) {
                el._ready = fn;
                return wrapper;
            },
            on(events, fn) {
                for (const evt of events.split(/\s+/)) {
                    el._handlers.set(evt, fn);
                }
                return wrapper;
            },
            text(val) {
                if (val === undefined) {
                    return el._text;
                }
                el._text = String(val);
                if (selector === '.wpu-progress-percent') {
                    progressHistory.push({ source: 'percentText', value: el._text });
                } else if (selector === '.wpu-progress-status') {
                    statusHistory.push(el._text);
                } else if (selector === '.wpu-current-file') {
                    currentFileHistory.push(el._text);
                }
                return wrapper;
            },
            html(val) {
                if (val === undefined) {
                    return el._html;
                }
                el._html = String(val);
                return wrapper;
            },
            val(v) {
                if (v === undefined) {
                    return el._val;
                }
                el._val = v;
                if (selector === '#photo_upload' && v === '') {
                    el.files = [];
                }
                return wrapper;
            },
            prop(key, v) {
                if (v === undefined) {
                    return el._props[key];
                }
                el._props[key] = v;
                if (selector === '#submit-photos' && key === 'disabled') {
                    buttonDisabledHistory.push(Boolean(v));
                }
                return wrapper;
            },
            css(key, v) {
                el._css[key] = v;
                if (selector === '.wpu-progress-fill' && key === 'width') {
                    progressHistory.push({ source: 'fillWidth', value: parseFloat(v) });
                }
                return wrapper;
            },
            addClass(cls) {
                for (const c of cls.split(/\s+/).filter(Boolean)) {
                    el._classes.add(c);
                }
                return wrapper;
            },
            removeClass(cls) {
                for (const c of cls.split(/\s+/).filter(Boolean)) {
                    el._classes.delete(c);
                }
                return wrapper;
            },
            show() {
                el._visible = true;
                return wrapper;
            },
            hide() {
                el._visible = false;
                return wrapper;
            },
            append(html) {
                el._html += html;
                return wrapper;
            },
            remove() {
                el._html = '';
                return wrapper;
            },
            find(subSelector) {
                if (subSelector === '[name="aisle_album_nonce"]') {
                    return makeEl(subSelector, { val: nonce });
                }
                if (subSelector === '[name="aisle_album_code"], [name="aisle_album_extra"]') {
                    const fields = [
                        { name: 'aisle_album_code', value: accessCode },
                        { name: 'aisle_album_extra', value: '' },
                    ];
                    return {
                        each(cb) {
                            for (const f of fields) {
                                cb.call(f);
                            }
                        },
                    };
                }
                return makeEl(subSelector);
            },
            _el: el,
        };

        elements.set(selector, wrapper);
        return wrapper;
    }

    const doc = { _isDoc: true };
    let readyCallback = null;

    makeEl('#wedding-photo-form');
    makeEl('#submit-photos', { text: 'Upload Media', props: { disabled: false } });
    makeEl('#upload-messages');
    makeEl('#photo_upload', { files });
    makeEl('#uploader_name', { val: uploaderName });
    makeEl('.drag-drop-area');
    makeEl('.drag-drop-message');
    makeEl('.wpu-progress-fill');
    makeEl('.wpu-progress-percent');
    makeEl('.wpu-progress-status');
    makeEl('.wpu-current-file');

    function jQuery(target) {
        if (target === doc) {
            return {
                ready(fn) {
                    readyCallback = fn;
                },
            };
        }
        if (target === '<div>') {
            let escaped = '';
            return {
                text(str) {
                    escaped = escapeHtmlBasic(str);
                    return this;
                },
                html() {
                    return escaped;
                },
            };
        }
        if (typeof target === 'string') {
            if (!elements.has(target)) {
                return makeEl(target);
            }
            return elements.get(target);
        }
        return makeEl('anonymous');
    }

    class MockFormData {
        constructor() {
            this.entries = [];
        }
        append(key, value) {
            this.entries.push([key, value]);
        }
        get(key) {
            const found = this.entries.find(([k]) => k === key);
            return found ? found[1] : undefined;
        }
    }

    const stats = {
        inFlight: 0,
        maxInFlight: 0,
        totalRequests: 0,
        abortedRequests: 0,
        requests: [],
    };

    class MockXMLHttpRequest {
        constructor() {
            this.status = 0;
            this.responseText = '';
            this._listeners = new Map();
            this._aborted = false;
            this._settled = false;
            this.upload = {
                _listeners: new Map(),
                addEventListener(event, fn) {
                    this._listeners.set(event, fn);
                },
                emit(event, payload) {
                    const fn = this._listeners.get(event);
                    if (fn) {
                        fn(payload);
                    }
                },
            };
        }
        addEventListener(event, fn) {
            this._listeners.set(event, fn);
        }
        _emit(event) {
            const fn = this._listeners.get(event);
            if (fn) {
                fn();
            }
        }
        open(method, url, asyncFlag) {
            this.method = method;
            this.url = url;
            this.async = asyncFlag;
        }
        send(formData) {
            this.formData = formData;
            stats.totalRequests++;
            stats.inFlight++;
            if (stats.inFlight > stats.maxInFlight) {
                stats.maxInFlight = stats.inFlight;
            }
            stats.requests.push(this);

            const finish = (type, { status = 200, responseText = '' } = {}) => {
                if (this._settled) {
                    return;
                }
                this._settled = true;
                stats.inFlight--;
                this.status = status;
                this.responseText = responseText;
                this._emit(type);
            };

            const xhr = this;
            this._finish = finish;
            onSend(xhr, formData, {
                progress(loaded, total) {
                    if (!xhr._settled) {
                        xhr.upload.emit('progress', {
                            lengthComputable: true,
                            loaded,
                            total,
                        });
                    }
                },
                succeed(data = 'Uploaded') {
                    finish('load', {
                        status: 200,
                        responseText: JSON.stringify({ success: true, data }),
                    });
                },
                failJson(message, stop = false) {
                    finish('load', {
                        status: 200,
                        responseText: JSON.stringify({
                            success: false,
                            data: { message, stop },
                        }),
                    });
                },
                networkError() {
                    finish('error');
                },
            });
        }
        abort() {
            if (this._settled) {
                return;
            }
            this._aborted = true;
            stats.abortedRequests++;
            this._finish('abort');
        }
    }

    const wrappedSetTimeout = (fn, delay, ...args) => {
        scheduledTimeouts.push(delay);
        return setTimeout(fn, delay, ...args);
    };

    const windowObj = {
        aisleAlbum: {
            ajaxUrl: '/wp-admin/admin-ajax.php',
            maxPhotoBytes,
            maxVideoBytes,
        },
    };

    const context = vm.createContext({
        window: windowObj,
        document: doc,
        jQuery,
        FormData: MockFormData,
        XMLHttpRequest: MockXMLHttpRequest,
        setTimeout: wrappedSetTimeout,
        clearTimeout,
        Promise,
        Array,
        Map,
        Set,
        Math,
        Error,
        JSON,
        Boolean,
        String,
        parseFloat,
        console,
    });

    const source = fs.readFileSync(scriptPath, 'utf8');
    vm.runInContext(source, context, { filename: scriptPath });
    assert.ok(typeof readyCallback === 'function', 'jQuery(document).ready callback must register');
    readyCallback(jQuery);

    async function submit() {
        const submitHandler = elements.get('#wedding-photo-form')._el._handlers.get('submit');
        assert.ok(typeof submitHandler === 'function', 'form submit handler must register');
        await submitHandler({ preventDefault() {} });
    }

    return {
        submit,
        stats,
        elements,
        progressHistory,
        statusHistory,
        currentFileHistory,
        buttonDisabledHistory,
        scheduledTimeouts,
    };
}

test('uploads 20 files concurrently with a strict cap of 3 active XHR requests', async () => {
    const files = Array.from({ length: 20 }, (_, i) => ({
        name: `photo-${i + 1}.jpg`,
        size: 1024 * 100,
        type: 'image/jpeg',
    }));

    const harness = createHarness({
        files,
        onSend(xhr, formData, ctrl) {
            assert.equal(formData.get('action'), 'aisle_album_upload');
            assert.equal(formData.get('aisle_album_nonce'), 'test-nonce-123');
            assert.equal(formData.get('uploader_name'), 'Alex Guest');
            setTimeout(() => {
                ctrl.progress(50 * 1024, 100 * 1024);
            }, 5);
            setTimeout(() => {
                ctrl.progress(100 * 1024, 100 * 1024);
                ctrl.succeed('Successfully uploaded 1 file.');
            }, 15);
        },
    });

    await harness.submit();

    // Regression guard: fails if sequential (1) or exceeds concurrency cap (> 3).
    assert.equal(harness.stats.maxInFlight, 3, 'Expected concurrency cap of exactly 3 active requests');
    assert.equal(harness.stats.totalRequests, 20);
    assert.equal(harness.stats.inFlight, 0);

    const messagesEl = harness.elements.get('#upload-messages')._el;
    assert.match(messagesEl._html, /Successfully uploaded 20 files/);
    assert.ok(messagesEl._classes.has('success'));

    // Submit button disabled during upload and restored in finally.
    assert.deepEqual(harness.buttonDisabledHistory, [true, false]);
    assert.equal(harness.elements.get('#submit-photos').text(), 'Upload Media');
    assert.equal(harness.elements.get('#photo_upload')._el.files.length, 0);
});

test('progress bar increases monotonically from 0% to 100% during out-of-order concurrent transfers', async () => {
    const files = [
        { name: 'slow-large.jpg', size: 4000, type: 'image/jpeg' },
        { name: 'fast-small.jpg', size: 1000, type: 'image/jpeg' },
        { name: 'medium.jpg', size: 2000, type: 'image/jpeg' },
        { name: 'tail.jpg', size: 3000, type: 'image/jpeg' },
    ];

    const controllers = new Map();
    const harness = createHarness({
        files,
        onSend(xhr, formData, ctrl) {
            const file = formData.get('photo_upload[]');
            controllers.set(file.name, ctrl);
        },
    });

    const submitPromise = harness.submit();

    // Wait a tick for initial 3 workers to dispatch.
    await new Promise(resolve => setImmediate(resolve));
    assert.equal(harness.stats.inFlight, 3);

    // Worker 2 finishes completely before Worker 1 makes half progress.
    controllers.get('slow-large.jpg').progress(1000, 4200); // multipart overhead total > file.size
    controllers.get('fast-small.jpg').progress(1050, 1050);
    controllers.get('fast-small.jpg').succeed();

    await new Promise(resolve => setImmediate(resolve));
    // Worker 2 should have picked up tail.jpg now.
    assert.ok(controllers.has('tail.jpg'), 'Worker should pick up 4th file immediately');

    controllers.get('medium.jpg').progress(1000, 2000);
    controllers.get('tail.jpg').progress(1500, 3000);
    controllers.get('slow-large.jpg').progress(4200, 4200);
    controllers.get('slow-large.jpg').succeed();
    controllers.get('medium.jpg').succeed();
    controllers.get('tail.jpg').succeed();

    await submitPromise;

    const widths = harness.progressHistory
        .filter(item => item.source === 'fillWidth')
        .map(item => item.value);

    assert.ok(widths.length >= 4, 'Expected multiple progress updates');
    assert.equal(widths[0], 0);
    assert.equal(widths[widths.length - 1], 100);

    for (let i = 1; i < widths.length; i++) {
        assert.ok(
            widths[i] >= widths[i - 1],
            `Progress jumped backward: ${widths[i - 1]}% -> ${widths[i]}%`
        );
    }

    // Verify status text reports completed counts & active uploads rather than sequential index.
    assert.ok(
        harness.statusHistory.some(s => /complete,\s+\d+\s+active/.test(s)),
        `Expected concurrent status text, got: ${JSON.stringify(harness.statusHistory)}`
    );
    assert.ok(
        harness.statusHistory.every(s => !/Uploading file \d+ of \d+/.test(s)),
        'Should not use sequential file index progress text'
    );
    assert.ok(
        harness.currentFileHistory.some(s => s.startsWith('Active: ')),
        'Expected active filenames in progress details'
    );
});

test('fatal stop: true aborts sibling XHRs, skips queued files, and reports one stop error with unsent count', async () => {
    const files = Array.from({ length: 10 }, (_, i) => ({
        name: `wedding-${i + 1}.jpg`,
        size: 1024,
        type: 'image/jpeg',
    }));

    const controllers = [];
    const harness = createHarness({
        files,
        onSend(xhr, formData, ctrl) {
            controllers.push({ xhr, ctrl, file: formData.get('photo_upload[]') });
        },
    });

    const submitPromise = harness.submit();
    await new Promise(resolve => setImmediate(resolve));

    assert.equal(harness.stats.inFlight, 3);
    assert.equal(harness.stats.totalRequests, 3);

    // First active request fails with stop: true while sibling requests 2 & 3 are in flight.
    controllers[0].ctrl.failJson('The event access code is incorrect.', true);

    await submitPromise;

    assert.equal(harness.stats.totalRequests, 3, 'Queued files 4..10 must not be sent');
    assert.equal(harness.stats.abortedRequests, 2, 'Both active sibling XHRs must be aborted');
    assert.equal(harness.stats.inFlight, 0);

    const messagesEl = harness.elements.get('#upload-messages')._el;
    assert.ok(messagesEl._classes.has('error'));
    assert.match(messagesEl._html, /The event access code is incorrect\. \(10 files not sent\)/);

    const listItems = messagesEl._html.match(/<li>.*?<\/li>/g) || [];
    assert.equal(listItems.length, 1, `Expected exactly 1 failure item, got: ${messagesEl._html}`);
    assert.doesNotMatch(messagesEl._html, /Upload was cancelled/i);
    assert.doesNotMatch(messagesEl._html, /connection was lost/i);

    assert.deepEqual(harness.buttonDisabledHistory, [true, false]);
    assert.equal(harness.elements.get('#photo_upload')._el.files.length, 10, 'File input should stay populated when 0 succeeded');
});

test('mixed batch pre-validates oversized files, continues past non-stop errors, escapes HTML, and clears input on partial success', async () => {
    const xssFileName = '<img src=x onerror=alert(1)>.jpg';
    const files = [
        ...Array.from({ length: 10 }, (_, i) => ({
            name: `valid-${i + 1}.jpg`,
            size: 1024 * 50,
            type: 'image/jpeg',
        })),
        {
            name: 'huge-ceremony.mp4',
            size: 600 * 1024 * 1024, // exceeds 500MB video limit
            type: 'video/mp4',
        },
        {
            name: xssFileName,
            size: 1024 * 20,
            type: 'image/jpeg',
        },
    ];

    const sentFileNames = [];
    const harness = createHarness({
        files,
        onSend(xhr, formData, ctrl) {
            const file = formData.get('photo_upload[]');
            sentFileNames.push(file.name);
            setTimeout(() => {
                if (file.name === xssFileName) {
                    ctrl.failJson('Corrupted image file.', false);
                } else {
                    ctrl.succeed();
                }
            }, 5);
        },
    });

    await harness.submit();

    // Oversized file must be rejected before sending any network request.
    assert.ok(!sentFileNames.includes('huge-ceremony.mp4'), 'Oversized file must not be sent over XHR');
    assert.equal(harness.stats.totalRequests, 11);

    const messagesEl = harness.elements.get('#upload-messages')._el;
    assert.ok(messagesEl._classes.has('info'), 'Partial success should show info status');
    assert.match(messagesEl._html, /Successfully uploaded 10 files/);

    const listItems = messagesEl._html.match(/<li>.*?<\/li>/g) || [];
    assert.equal(listItems.length, 2, `Expected 2 failure items, got: ${messagesEl._html}`);
    assert.match(messagesEl._html, /huge-ceremony\.mp4: This file is too large/);
    assert.match(messagesEl._html, /&lt;img src=x onerror=alert\(1\)&gt;\.jpg: Corrupted image file\./);
    assert.doesNotMatch(messagesEl._html, /<img src=x/, 'User-controlled filename must be HTML-escaped');

    // File input cleared on partial success.
    assert.equal(harness.elements.get('#photo_upload')._el.files.length, 0);
    assert.deepEqual(harness.buttonDisabledHistory, [true, false]);
});

test('renders final results immediately with no hardcoded 600ms completion pause', async () => {
    const files = Array.from({ length: 6 }, (_, i) => ({
        name: `quick-${i + 1}.jpg`,
        size: 1024,
        type: 'image/jpeg',
    }));

    const harness = createHarness({
        files,
        onSend(xhr, formData, ctrl) {
            setTimeout(() => ctrl.succeed(), 2);
        },
    });

    const start = performance.now();
    await harness.submit();
    const elapsedMs = performance.now() - start;

    assert.ok(elapsedMs < 200, `Expected immediate completion without 600ms delay, took ${elapsedMs.toFixed(1)}ms`);
    assert.ok(
        !harness.scheduledTimeouts.includes(600),
        `Found unexpected 600ms setTimeout: ${JSON.stringify(harness.scheduledTimeouts)}`
    );
    assert.match(harness.elements.get('#upload-messages')._el._html, /Successfully uploaded 6 files/);
});
