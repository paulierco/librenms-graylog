'use strict';

/**
 * PR D part 3 (v1.9.0) Step 1 — live mode bug-fix regression tests.
 * Designed to FAIL on v1.8.0 (dfe5db8) and PASS after Step 1 fixes.
 */

const fs = require('fs');
const path = require('path');
const vm = require('vm');

const root = path.resolve(__dirname, '..');
const scriptsSrc = fs.readFileSync(path.join(root, 'resources/views/device/tabs/partials/scripts.blade.php'), 'utf8');
const helpersPath = path.join(root, 'resources/views/partials/log-helpers.blade.php');
const helpersSrc = fs.existsSync(helpersPath) ? fs.readFileSync(helpersPath, 'utf8') : '';
const combined = helpersSrc + '\n' + scriptsSrc;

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

function extractFn(src, name) {
  const re = new RegExp('function ' + name + '\\([^)]*\\)\\s*\\{[\\s\\S]*?\\n    \\}');
  const m = src.match(re);
  return m ? m[0] : null;
}

// 1. Live mode fix 1: checkNewestForLiveBanner compares against page 1's newest key, NOT current page's row 0
const hasPage1TopKey = scriptsSrc.includes('lastPage1TopKey');
check(hasPage1TopKey, 'Live fix 1: tracks state.lastPage1TopKey for current search');

// Simulate checkNewestForLiveBanner on page 2 where newest message on page 1 is UNCHANGED ("id-page1-top")
// while page 2 row 0 is "id-page2-top".
const fnBanner = extractFn(scriptsSrc, 'checkNewestForLiveBanner');
const fnKey = extractFn(combined, 'rowStableKey');
if (fnBanner && fnKey) {
  const liveNewBtn = { style: { display: 'none' } };
  const sandbox1 = {
    document: { hidden: false },
    URLSearchParams,
    state: {
      page: 2,
      lastRows: [{ id: 'id-page2-top', timestamp: '2027-01-01T11:00:00Z', message: 'older row' }],
      lastPage1TopKey: 'id:id-page1-top',
    },
    searchUrl: '/search',
    liveNewBtn,
    buildParams: () => new URLSearchParams('range=3600&page=2'),
    parseJsonOrAuthError: (r) => r.json(),
    fetch: () => Promise.resolve({
      json: () => Promise.resolve({ ok: true, rows: [{ id: 'id-page1-top', timestamp: '2027-01-01T12:00:00Z', message: 'newest row' }] }),
    }),
  };
  vm.createContext(sandbox1);
  vm.runInContext(fnKey + '\n' + fnBanner, sandbox1);
  sandbox1.checkNewestForLiveBanner();
  setTimeout(() => {
    check(
      liveNewBtn.style.display === 'none',
      'Live fix 1: on page 2, unchanged page-1 newest message does NOT show "New messages - show"',
      'display=' + liveNewBtn.style.display
    );

    // Now test when a genuinely newer message arrives on page 1
    sandbox1.fetch = () => Promise.resolve({
      json: () => Promise.resolve({ ok: true, rows: [{ id: 'id-brand-new', timestamp: '2027-01-01T12:05:00Z', message: 'new arrival' }] }),
    });
    sandbox1.checkNewestForLiveBanner();
    setTimeout(() => {
      check(
        liveNewBtn.style.display === '',
        'Live fix 1: on page 2, genuinely newer page-1 message DOES show "New messages - show"',
        'display=' + liveNewBtn.style.display
      );
      runFix2();
    }, 20);
  }, 20);
} else {
  check(false, 'Live fix 1: checkNewestForLiveBanner() and rowStableKey() extracted');
  runFix2();
}

function runFix2() {
  // 2. Live mode fix 2: count only open rows present in the CURRENT list; stale openRowKeys must NOT block live refresh
  const fnCount = extractFn(combined, 'countOpenRowsInCurrentList');
  if (fnCount && fnKey) {
    const sandbox2 = { String };
    vm.createContext(sandbox2);
    vm.runInContext(fnKey + '\n' + fnCount, sandbox2);
    const currentRows = [
      { id: 'r1', timestamp: '2027-01-01T12:00:00Z', message: 'row 1', level: 3 },
      { id: 'r2', timestamp: '2027-01-01T11:59:00Z', message: 'row 2', level: 4 },
    ];
    const staleOnly = sandbox2.countOpenRowsInCurrentList({ 'id:old-gone': true }, currentRows, 'raw');
    const visibleOne = sandbox2.countOpenRowsInCurrentList({ 'id:old-gone': true, 'id:r2': true }, currentRows, 'raw');
    check(staleOnly === 0, 'Live fix 2: stale openRowKeys not in current list count as 0', 'got=' + staleOnly);
    check(visibleOne === 1, 'Live fix 2: open row present in current list counts as 1', 'got=' + visibleOne);
  } else {
    check(false, 'Live fix 2: countOpenRowsInCurrentList() helper exists');
  }

  // Ensure openRowKeys is cleared when search/filter/range/page change
  check(
    scriptsSrc.includes('state.openRowKeys = {}') && scriptsSrc.includes('countOpenRowsInCurrentList('),
    'Live fix 2: device tab resets openRowKeys on context changes and uses countOpenRowsInCurrentList()'
  );

  console.log('\nSUMMARY: ' + passed + ' passed, ' + failed + ' failed.');
  process.exit(failed > 0 ? 1 : 0);
}
