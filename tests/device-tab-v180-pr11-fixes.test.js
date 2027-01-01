'use strict';

/**
 * PR #11 review fixes (1-10) behavioural tests.
 * Designed to FAIL on commit 56af657 and PASS after the fixes.
 */

const fs = require('fs');
const path = require('path');
const vm = require('vm');

const root = path.resolve(__dirname, '..');
const toolbarSrc = fs.readFileSync(path.join(root, 'resources/views/device/tabs/partials/toolbar.blade.php'), 'utf8');
const panelsSrc = fs.readFileSync(path.join(root, 'resources/views/device/tabs/partials/panels.blade.php'), 'utf8');
const helpersSrc = fs.readFileSync(path.join(root, 'resources/views/partials/log-helpers.blade.php'), 'utf8');
const scriptsSrc = helpersSrc + '\n' + fs.readFileSync(path.join(root, 'resources/views/device/tabs/partials/scripts.blade.php'), 'utf8');
const stylesSrc = fs.readFileSync(path.join(root, 'resources/views/hooks/styles.blade.php'), 'utf8');
const graylog7Src = fs.readFileSync(path.join(root, 'resources/views/device/tabs/graylog7.blade.php'), 'utf8');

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

function extractFn(name) {
  const re = new RegExp('function ' + name + '\\([^)]*\\)\\s*\\{[\\s\\S]*?\\n    \\}');
  const m = scriptsSrc.match(re);
  return m ? m[0] : null;
}

function tryLoad(sandbox, name) {
  const src = extractFn(name);
  if (!src) return false;
  vm.runInContext(src, sandbox);
  return true;
}

function graylogWords(str) {
  return String(str || '').toLowerCase().match(/[a-z0-9]+/g) || [];
}

function isPhraseInMessage(phrase, message) {
  const pw = graylogWords(phrase);
  const mw = graylogWords(message);
  if (!pw.length || pw.length > mw.length) return false;
  for (let i = 0; i <= mw.length - pw.length; i++) {
    let ok = true;
    for (let j = 0; j < pw.length; j++) {
      if (mw[i + j] !== pw[j]) { ok = false; break; }
    }
    if (ok) return true;
  }
  return false;
}

// Build sandbox
const sandbox = {
  Date, Math, Array, String, Number, Object, RegExp, parseInt, isNaN,
  state: { q: '', extraTerms: [], page: 1, range: 3600, from: '', to: '', prevWindow: null, settingsLimit: 50, limit: 50 },
  queryInput: { value: '', _baseQuery: '' },
  rangeSelect: { value: '3600', options: [{ value: '900' }, { value: '3600' }, { value: '86400' }], querySelector: () => null, appendChild(o) { this.options.push(o); }, insertBefore(o) { this.options.push(o); } },
  document: { createElement: () => ({ value: '', text: '' }) },
  absBarEl: { style: { display: 'none' } },
  eventCatalog: {
    'interface.down': { label: 'Interface Down', lucene: '(("changed state to down" OR "link down") AND down)' },
  },
  loadCalls: 0,
  loadLogs() { sandbox.loadCalls++; },
  updateTzUi() {},
};
vm.createContext(sandbox);
['esc', 'pad2', 'buildHidePatternFromRow', 'highlightMsg', 'rowStableKey', 'setBaseQuery', 'composeFlatQuery', 'appendQueryTerm', 'syncUnsavedQuery', 'humanRangeLabel', 'formatTermChipLabel', 'shouldDeferLiveUpdate', 'ensureRangeOption', 'restoreZoomWindow', 'resetToLastHour', 'computeSeverityCounts'].forEach((n) => tryLoad(sandbox, n));

// FIX 1: buildHidePatternFromRow produces a real consecutive phrase present in the message
const fix1Cases = [
  { msg: 'Port 1/1/48 link down', sub: 'portMgr' },
  { msg: 'Interface GigabitEthernet1/0/5, changed state to down', sub: 'LINK-3-UPDOWN' },
  { msg: '%LINEPROTO-5-UPDOWN: Line protocol on Interface Gi1/0/5, changed state to up', sub: 'LINEPROTO-5-UPDOWN' },
  { msg: 'BGP peer 192.0.2.1 changed state from Established to Idle', sub: 'bgp' },
  { msg: 'login from 192.0.2.3', sub: 'swlogd' },
  { msg: 'temperature is 45 C', sub: 'env' },
];
fix1Cases.forEach((c) => {
  const pat = sandbox.buildHidePatternFromRow({ message: c.msg, subsystem: c.sub });
  const inMsg = pat !== '' && isPhraseInMessage(pat, c.msg);
  check(inMsg, 'Fix 1: hide pattern matches real word order in "' + c.msg + '"', 'got=' + JSON.stringify(pat));
});
const noFixed = sandbox.buildHidePatternFromRow({ message: '192.0.2.1 1/1/48 00:11:22', subsystem: 'swlogd' });
check(noFixed === '', 'Fix 1: returns empty string when only variable tokens exist and subsystem is not in message', 'got=' + JSON.stringify(noFixed));
check(scriptsSrc.includes('No fixed text to hide'), 'Fix 1: disables hide button with title "No fixed text to hide"');

// FIX 2: Zoom out restores exact previous custom range & Reset to Last hour really sets 3600
if (typeof sandbox.restoreZoomWindow === 'function') {
  sandbox.state.range = 3600;
  sandbox.state.from = '2027-01-01T08:00:00.000Z';
  sandbox.state.to = '2027-01-01T10:00:00.000Z';
  sandbox.state.prevWindow = { range: 3600, from: '2027-01-01T06:00:00.000Z', to: '2027-01-01T12:00:00.000Z' };
  sandbox.restoreZoomWindow();
  check(
    sandbox.state.from === '2027-01-01T06:00:00.000Z' &&
    sandbox.state.to === '2027-01-01T12:00:00.000Z' &&
    sandbox.state.prevWindow === null,
    'Fix 2: Zoom out restores exact previous custom from/to window',
    JSON.stringify({ from: sandbox.state.from, to: sandbox.state.to })
  );
  sandbox.state.range = 86400;
  sandbox.state.from = '2027-01-01T08:00:00.000Z';
  sandbox.state.to = '2027-01-01T10:00:00.000Z';
  sandbox.state.prevWindow = { range: 86400, from: '', to: '' };
  sandbox.resetToLastHour();
  check(
    sandbox.state.range === 3600 && sandbox.state.from === '' && sandbox.state.to === '',
    'Fix 2: Reset to Last hour sets range=3600 and clears custom dates',
    JSON.stringify({ range: sandbox.state.range, from: sandbox.state.from })
  );
} else {
  check(false, 'Fix 2: restoreZoomWindow() and resetToLastHour() helpers exist');
}
check(scriptsSrc.includes('Boolean(state.prevWindow)'), 'Fix 2: Zoom out button shows only after a zoom (not for every custom range)');

// FIX 3: Severity counts match what clicking shows ("Error or worse", "Warning or worse" = err+warn, "All", plain text "Without severity")
if (typeof sandbox.computeSeverityCounts === 'function') {
  const sc = sandbox.computeSeverityCounts({ error: 30, warning: 178, info: 1034, unknown: 5, total: 1247 });
  check(sc.err === 30 && sc.warnOrWorse === 208 && sc.all === 1247 && sc.unknown === 5, 'Fix 3: Warning or worse sums error+warning (208), All=1247, unknown=5', JSON.stringify(sc));
} else {
  check(false, 'Fix 3: computeSeverityCounts() helper exists');
}
check(scriptsSrc.includes('Error or worse') && scriptsSrc.includes('Warning or worse') && scriptsSrc.includes('Without severity:'), 'Fix 3: Severity labels use "Error or worse", "Warning or worse", and plain "Without severity:"');

// FIX 4: Event chips show catalog label with raw lucene in title
if (typeof sandbox.formatTermChipLabel === 'function') {
  const evLucene = sandbox.eventCatalog['interface.down'].lucene;
  const matched = sandbox.formatTermChipLabel(evLucene, sandbox.eventCatalog);
  const plain = sandbox.formatTermChipLabel('bgp', sandbox.eventCatalog);
  check(matched.label === 'Interface Down' && matched.title === evLucene, 'Fix 4: known event query displays catalog label with raw lucene in title', JSON.stringify(matched));
  check(plain.label === 'bgp', 'Fix 4: unknown query displays plain search text', JSON.stringify(plain));
} else {
  check(false, 'Fix 4: formatTermChipLabel() helper exists');
}

// FIX 5: Unsaved typed text preserved across every filter click via syncUnsavedQuery()
if (typeof sandbox.syncUnsavedQuery === 'function') {
  sandbox.setBaseQuery('old');
  sandbox.queryInput.value = 'typed unsaved text';
  sandbox.syncUnsavedQuery();
  check(sandbox.state.q === 'typed unsaved text' && sandbox.queryInput._baseQuery === 'typed unsaved text', 'Fix 5: syncUnsavedQuery adopts unsaved typed text');
  // Calling twice with no edits keeps extraTerms intact
  sandbox.appendQueryTerm('NOT "noise"');
  sandbox.syncUnsavedQuery();
  check(sandbox.state.q === '(typed unsaved text) AND NOT "noise"', 'Fix 5: repeated syncUnsavedQuery keeps existing extraTerms without duplicating', sandbox.state.q);
} else {
  check(false, 'Fix 5: syncUnsavedQuery() helper exists');
}

// FIX 6: Dynamic range labels and settingsLimit preserved in share URL
if (typeof sandbox.humanRangeLabel === 'function') {
  check(
    sandbox.humanRangeLabel(1800) === 'Last 30 minutes' && sandbox.humanRangeLabel(2592000) === 'Last 30 days',
    'Fix 6: humanRangeLabel formats custom Settings ranges cleanly',
    sandbox.humanRangeLabel(1800) + ' / ' + sandbox.humanRangeLabel(2592000)
  );
} else {
  check(false, 'Fix 6: humanRangeLabel() helper exists');
}
check(graylog7Src.includes('data-settings-limit=') && scriptsSrc.includes('state.limit === state.settingsLimit'), 'Fix 6: share URL preserves limit when different from Settings default');

// FIX 7: Live mode defers updates when row open / page > 1 / scrolled down, stops on hidden tab
if (typeof sandbox.shouldDeferLiveUpdate === 'function') {
  check(sandbox.shouldDeferLiveUpdate({ hasOpenRow: true, page: 1, scrollY: 0 }) === true, 'Fix 7: defers live update when a row is open');
  check(sandbox.shouldDeferLiveUpdate({ hasOpenRow: false, page: 2, scrollY: 0 }) === true, 'Fix 7: defers live update when page > 1');
  check(sandbox.shouldDeferLiveUpdate({ hasOpenRow: false, page: 1, scrollY: 300 }) === true, 'Fix 7: defers live update when scrolled down');
  check(sandbox.shouldDeferLiveUpdate({ hasOpenRow: false, page: 1, scrollY: 0 }) === false, 'Fix 7: allows live refresh on page 1 at top with no open row');
} else {
  check(false, 'Fix 7: shouldDeferLiveUpdate() helper exists');
}
check(panelsSrc.includes('New messages - show') && scriptsSrc.includes('document.hidden') && scriptsSrc.includes('visibilitychange'), 'Fix 7: live mode has "New messages - show" button and pauses when tab is hidden');

// FIX 8: Below 768px "Narrow down" is collapsed behind a toggle button with badge
check(panelsSrc.includes('id="gl-narrow-toggle"') && panelsSrc.includes('id="gl-narrow-badge"') && stylesSrc.includes('.gl-narrow-toggle'), 'Fix 8: mobile Narrow down toggle button with active filter badge present');

// FIX 9: highlightMsg matches plain text first (no broken HTML on "style", "mark", "amp") and skips NOT words
const hStyle = sandbox.highlightMsg('port style link & mark amp test', 'style NOT mark');
check(
  hStyle.includes('<mark style="padding:0 2px;background:#fff3cd;color:#000;">style</mark>') &&
  !hStyle.includes('<mark style="padding:0 2px;background:#fff3cd;color:#000;">mark</mark>') &&
  hStyle.includes('&amp;'),
  'Fix 9: highlightMsg highlights "style" safely, preserves &amp;, and skips NOT "mark"',
  hStyle
);
const hAmp = sandbox.highlightMsg('A & B amp value', 'amp');
check(
  hAmp.includes('A &amp; B <mark style="padding:0 2px;background:#fff3cd;color:#000;">amp</mark> value'),
  'Fix 9: searching "amp" does not corrupt HTML &amp; entity',
  hAmp
);

// FIX 10: url() base path, clear counts on error, rowStableKey uses row.id
check(graylog7Src.includes('data-device-url-base=') && scriptsSrc.includes('deviceUrlBase'), 'Fix 10a: Open port uses LibreNMS url() base path');
check(
  sandbox.rowStableKey({ id: 'abc-123', timestamp: 't1', message: 'm1' }) === 'id:abc-123',
  'Fix 10c: rowStableKey uses row.id',
  sandbox.rowStableKey({ id: 'abc-123', timestamp: 't1', message: 'm1' })
);
check(scriptsSrc.includes("summaryEl.textContent = ''") && scriptsSrc.includes("pageInfoEl.textContent = ''"), 'Fix 10b: clears old count and page info after failed request');

console.log('\nSUMMARY: ' + passed + ' passed, ' + failed + ' failed.');
process.exit(failed > 0 ? 1 : 0);
