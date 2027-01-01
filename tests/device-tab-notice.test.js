'use strict';

const fs = require('fs');
const path = require('path');
const vm = require('vm');
const assert = require('assert');

const helpersPath = path.resolve(__dirname, '../resources/views/partials/log-helpers.blade.php');
const helpersRaw = fs.readFileSync(helpersPath, 'utf8');
const helpersMatch = helpersRaw.match(/<script>([\s\S]*?)<\/script>/);
assert.ok(helpersMatch, 'log-helpers.blade.php must contain a <script> block');

const bladePath = path.resolve(__dirname, '../resources/views/device/tabs/partials/scripts.blade.php');
const rawBlade = fs.readFileSync(bladePath, 'utf8');
const scriptMatch = rawBlade.match(/<script>([\s\S]*?)<\/script>/);
assert.ok(scriptMatch, 'scripts.blade.php must contain a <script> block');
const scriptSrc = scriptMatch[1];

const sandbox = {
    window: {},
    document: {
        getElementById: () => null,
    },
    console,
};
sandbox.globalThis = sandbox;
sandbox.window = sandbox;

vm.runInNewContext(helpersMatch[1], sandbox, { filename: 'log-helpers.blade.php' });
vm.runInNewContext(scriptSrc, sandbox, { filename: 'scripts.blade.php' });

const helpers = sandbox.__glDeviceNotice;
assert.ok(helpers && typeof helpers.shouldShowAmbiguousNotice === 'function', 'shouldShowAmbiguousNotice helper must be exposed from scripts.blade.php');
assert.ok(typeof helpers.buildAmbiguousNoticeHtml === 'function', 'buildAmbiguousNoticeHtml helper must be exposed from scripts.blade.php');

const { shouldShowAmbiguousNotice, buildAmbiguousNoticeHtml } = helpers;

const emptyFilters = { q: '', level: '', portId: '', stream: '' };
const emptyWithSuppressed = { ok: true, rows: [], suppressed_aliases: ['sw1'] };

// 1. Shows when ok, 0 rows, suppressed aliases present, and ALL filters empty
assert.strictEqual(
    shouldShowAmbiguousNotice(emptyWithSuppressed, emptyFilters),
    true,
    'shows notice when ok, 0 rows, suppressed aliases non-empty, and all filters empty'
);
console.log('PASS: Task 3: shows notice when all filters are empty');

// 2. Hidden when query filter is set
assert.strictEqual(
    shouldShowAmbiguousNotice(emptyWithSuppressed, { ...emptyFilters, q: 'bgp' }),
    false,
    'hides notice when query filter (q) is set'
);
console.log('PASS: Task 3: hides notice when query filter is set');

// 3. Hidden when severity filter is set (including level "0")
assert.strictEqual(
    shouldShowAmbiguousNotice(emptyWithSuppressed, { ...emptyFilters, level: '3' }),
    false,
    'hides notice when severity filter (level=3) is set'
);
assert.strictEqual(
    shouldShowAmbiguousNotice(emptyWithSuppressed, { ...emptyFilters, level: '0' }),
    false,
    'hides notice when severity filter (level=0) is set'
);
console.log('PASS: Task 3: hides notice when severity filter is set');

// 4. Hidden when port filter is set
assert.strictEqual(
    shouldShowAmbiguousNotice(emptyWithSuppressed, { ...emptyFilters, portId: '42' }),
    false,
    'hides notice when port filter is set'
);
console.log('PASS: Task 3: hides notice when port filter is set');

// 5. Hidden when stream filter is set
assert.strictEqual(
    shouldShowAmbiguousNotice(emptyWithSuppressed, { ...emptyFilters, stream: '65a1b2c3d4e5' }),
    false,
    'hides notice when stream filter is set'
);
console.log('PASS: Task 3: hides notice when stream filter is set');

// 6. Hidden when rows exist, data.ok is false, or no suppressed aliases
assert.strictEqual(
    shouldShowAmbiguousNotice({ ok: true, rows: [{ message: 'hi' }], suppressed_aliases: ['sw1'] }, emptyFilters),
    false,
    'hides notice when rows are non-empty'
);
assert.strictEqual(
    shouldShowAmbiguousNotice({ ok: false, rows: [], suppressed_aliases: ['sw1'] }, emptyFilters),
    false,
    'hides notice when data.ok is false'
);
assert.strictEqual(
    shouldShowAmbiguousNotice({ ok: true, rows: [], suppressed_aliases: [] }, emptyFilters),
    false,
    'hides notice when suppressed_aliases is empty'
);
console.log('PASS: Task 3: hides notice when rows exist, request failed, or no suppressed aliases');

// 7. Notice wording says "may", includes escaped aliases, and includes Identity link only for admins
const adminHtml = buildAmbiguousNoticeHtml(['<sw1>'], '/plugin/graylog/identity?x="1"');
assert.ok(
    adminHtml.includes("No logs found. Some identifiers are shared with other devices and were skipped, so this device's logs may be hidden."),
    'notice uses exact "may be hidden" wording'
);
assert.ok(adminHtml.includes('&lt;sw1&gt;') && !adminHtml.includes('<sw1>'), 'escapes suppressed alias HTML');
assert.ok(adminHtml.includes('href="/plugin/graylog/identity?x=&quot;1&quot;"'), 'includes escaped Identity link for admin');

const nonAdminHtml = buildAmbiguousNoticeHtml(['sw1'], '');
assert.ok(!nonAdminHtml.includes('<a '), 'omits Identity link for non-admin users');
console.log('PASS: Task 3: notice wording uses "may", escapes HTML, and links Identity for admins only');

console.log('\nAll Task 3 Node assertions passed.');
