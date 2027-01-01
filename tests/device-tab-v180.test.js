'use strict';

const fs = require('fs');
const path = require('path');
const vm = require('vm');

const root = path.resolve(__dirname, '..');
const toolbarSrc = fs.readFileSync(path.join(root, 'resources/views/device/tabs/partials/toolbar.blade.php'), 'utf8');
const panelsSrc = fs.readFileSync(path.join(root, 'resources/views/device/tabs/partials/panels.blade.php'), 'utf8');
const helpersSrc = fs.readFileSync(path.join(root, 'resources/views/partials/log-helpers.blade.php'), 'utf8');
const scriptsSrc = helpersSrc + '\n' + fs.readFileSync(path.join(root, 'resources/views/device/tabs/partials/scripts.blade.php'), 'utf8');

let passed = 0;
let failed = 0;
function check(cond, label, detail) {
  if (!cond) {
    failed++;
    console.error('FAIL: ' + label + (detail ? ' — ' + detail : ''));
  } else {
    passed++;
    console.log('PASS: ' + label);
  }
}

// 1. Extract pure helper functions from scripts.blade.php into sandbox
function extractFn(name) {
  const re = new RegExp('function ' + name + '\\([^)]*\\)\\s*\\{[\\s\\S]*?\\n    \\}');
  const m = scriptsSrc.match(re);
  if (!m) throw new Error('Could not extract function ' + name);
  return m[0];
}

const sandbox = {
  Intl,
  Date,
  Math,
  Array,
  String,
  Number,
  Object,
  RegExp,
  parseInt,
  isNaN,
  state: { q: '', extraTerms: [], page: 1 },
  queryInput: { value: '', _baseQuery: '' },
  loadLogs() {},
};
vm.createContext(sandbox);
[
  'pad2',
  'detectTimeZoneName',
  'formatTsInMode',
  'formatAxisTimeInMode',
  'isoToDatetimeLocalInput',
  'datetimeLocalInputToUtcIso',
  'findMatchingPortId',
  'buildHidePatternFromRow',
  'setBaseQuery',
  'composeFlatQuery',
  'syncUnsavedQuery',
  'appendQueryTerm',
].forEach((fn) => {
  if (fn === 'pad2') {
    vm.runInContext('function pad2(n) { return (n < 10 ? "0" : "") + n; }', sandbox);
  } else {
    vm.runInContext(extractFn(fn), sandbox);
  }
});

// 2. Timezone & Europe/Bucharest DST checks
const tz = process.env.TZ || '';
check(tz === 'Europe/Bucharest', 'Run with TZ=Europe/Bucharest', 'got TZ=' + tz);

// Winter (EET +02:00)
check(
  sandbox.formatTsInMode('2027-01-15T10:20:30.000Z', 'local') === '2027-01-15 12:20:30',
  'Winter EET local timestamp adds +2h',
  sandbox.formatTsInMode('2027-01-15T10:20:30.000Z', 'local')
);
check(
  sandbox.formatTsInMode('2027-01-15T10:20:30.000Z', 'utc') === '2027-01-15 10:20:30',
  'UTC mode preserves UTC timestamp'
);
check(
  sandbox.datetimeLocalInputToUtcIso('2027-01-15T12:20', 'local') === '2027-01-15T10:20:00.000Z',
  'Winter EET custom input converts to UTC ISO'
);
check(
  sandbox.isoToDatetimeLocalInput('2027-01-15T10:20:00.000Z', 'local') === '2027-01-15T12:20',
  'Winter UTC ISO fills custom input in EET local time'
);

// Summer (EEST +03:00)
check(
  sandbox.formatTsInMode('2027-07-15T10:20:30.000Z', 'local') === '2027-07-15 13:20:30',
  'Summer EEST local timestamp adds +3h'
);
check(
  sandbox.datetimeLocalInputToUtcIso('2027-07-15T13:20', 'local') === '2027-07-15T10:20:00.000Z',
  'Summer EEST custom input converts to UTC ISO'
);

// DST spring forward (2027-03-28: 03:00 EET jumps to 04:00 EEST)
check(
  sandbox.datetimeLocalInputToUtcIso('2027-03-28T02:59', 'local') === '2027-03-28T00:59:00.000Z',
  'DST spring-forward 02:59 EET -> 00:59Z',
  sandbox.datetimeLocalInputToUtcIso('2027-03-28T02:59', 'local')
);
check(
  sandbox.datetimeLocalInputToUtcIso('2027-03-28T04:00', 'local') === '2027-03-28T01:00:00.000Z',
  'DST spring-forward 04:00 EEST -> 01:00Z',
  sandbox.datetimeLocalInputToUtcIso('2027-03-28T04:00', 'local')
);
check(
  sandbox.formatAxisTimeInMode('2027-03-28T00:59:00.000Z', 'local') === '02:59' &&
  sandbox.formatAxisTimeInMode('2027-03-28T01:00:00.000Z', 'local') === '04:00',
  'DST spring-forward chart axis jumps 02:59 -> 04:00'
);

// DST fall back (2027-10-31: 04:00 EEST falls back to 03:00 EET)
check(
  sandbox.datetimeLocalInputToUtcIso('2027-10-31T02:30', 'local') === '2027-10-30T23:30:00.000Z',
  'DST fall-back 02:30 EEST -> 2027-10-30T23:30Z',
  sandbox.datetimeLocalInputToUtcIso('2027-10-31T02:30', 'local')
);
check(
  sandbox.datetimeLocalInputToUtcIso('2027-10-31T04:30', 'local') === '2027-10-31T02:30:00.000Z',
  'DST fall-back 04:30 EET -> 02:30Z',
  sandbox.datetimeLocalInputToUtcIso('2027-10-31T04:30', 'local')
);

// 3. Flat query rule with 9 excluded words
sandbox.setBaseQuery('link down');
for (let i = 1; i <= 9; i++) {
  sandbox.appendQueryTerm('NOT "noise' + i + '"');
}
const expected9 = '(link down) AND ' + Array.from({ length: 9 }, (_, i) => 'NOT "noise' + (i + 1) + '"').join(' AND ');
check(sandbox.state.q === expected9, 'Flat query keeps 9 exclusions without nested parens', sandbox.state.q);
check(!sandbox.state.q.includes('(('), 'Flat query has zero double parens');

// 4. Open port matcher & hide pattern helper
const samplePorts = [
  { port_id: 1, name: '1', alias: 'port one' },
  { port_id: 10, name: '1/1/48', alias: 'Uplink' },
];
check(sandbox.findMatchingPortId({ message: 'port 1 is down' }, samplePorts) === 1, 'Digit-only port 1 matches "port 1 is down"');
check(sandbox.findMatchingPortId({ message: 'user 1 logged in' }, samplePorts) === null, 'Digit-only port 1 ignores "user 1 logged in"');
check(sandbox.findMatchingPortId({ message: 'port 10 is down' }, samplePorts) === null, 'Digit-only port 1 ignores "port 10 is down"');
check(sandbox.findMatchingPortId({ message: 'Port 1/1/48 link down' }, samplePorts) === 10, 'Matches slot/port 1/1/48');
check(sandbox.findMatchingPortId({ message: 'OSPF neighbor down', interface: '1/1/48' }, samplePorts) === 10, 'Matches top-level row.interface');
check(sandbox.buildHidePatternFromRow({ subsystem: 'ipni/dos', message: 'drop from 192.0.2.1' }) === 'drop from', 'Hide pattern prefers real message phrase over subsystem not in message');
check(sandbox.buildHidePatternFromRow({ subsystem: '', message: 'NTP poll timeout 192.0.2.5 port 123' }) === 'NTP poll timeout', 'Hide pattern returns longest consecutive phrase in message');

// 5. Template & contract checks (no More menu, preserved bookmarks, local TZ default, deferred facets, live-mode preservation)
check(!toolbarSrc.includes('gl-more-menu') && !toolbarSrc.includes('gl-more-btn'), 'More menu removed from toolbar');
check(toolbarSrc.includes('id="gl-export-menu"') && toolbarSrc.includes('id="gl-export-csv"') && toolbarSrc.includes('id="gl-export-json"'), 'Export dropdown keeps CSV and JSON');
check(toolbarSrc.includes('id="gl-saved-menu"') && toolbarSrc.includes('gl-saved-qf'), 'Saved searches includes Settings filters');
check(scriptsSrc.includes("librenms_graylog_bookmarks_v1"), 'Browser bookmark localStorage key preserved');
check(scriptsSrc.includes("librenms_graylog_tz_v1") && scriptsSrc.includes("var savedTz = 'local'"), 'Local timezone is default and remembered');
check(panelsSrc.includes('on this page'), 'Row-scoped facets labelled "on this page"');
check(scriptsSrc.includes('Numbers not available'), 'Failed facet numbers show "Numbers not available" (never 0)');
check(scriptsSrc.includes("defer_facets") && scriptsSrc.includes("facets_only"), 'Facets load after messages');
check(scriptsSrc.includes('openRowKeys'), 'Live mode preserves expanded open rows');
check(scriptsSrc.includes('Show 5 min around it') && scriptsSrc.includes('Hide messages like this') && scriptsSrc.includes('Open port'), 'Expanded row actions present');
check(panelsSrc.includes('Messages') && panelsSrc.includes('Group repeats') && panelsSrc.includes('With alerts and changes'), 'New view names present');

console.log('\nSUMMARY: ' + passed + ' passed, ' + failed + ' failed.');
process.exit(failed > 0 ? 1 : 0);
