'use strict';

/**
 * PR #12 review fixes (2, 3, 4, 5, 6) behavioural tests.
 * Designed to FAIL on commit 6214daa and PASS after the fixes.
 */

const fs = require('fs');
const path = require('path');
const vm = require('vm');

const root = path.resolve(__dirname, '..');
const helpersSrc = fs.readFileSync(path.join(root, 'resources/views/partials/log-helpers.blade.php'), 'utf8');
const explorerSrc = fs.readFileSync(path.join(root, 'resources/views/explorer/index.blade.php'), 'utf8');
const settingsSrc = fs.readFileSync(path.join(root, 'resources/views/settings/index.blade.php'), 'utf8');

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

// FIX 2: Flat query helpers live in log-helpers.blade.php, parse shared links, support 10 hides + remove 3rd without nested parens
const fnCompose = extractFn(helpersSrc, 'composeFlatQuery');
const fnParse = extractFn(helpersSrc, 'parseFlatQuery');
if (fnCompose && fnParse) {
  const ctx = vm.createContext({ String, Array, RegExp });
  vm.runInContext(fnCompose + '\n' + fnParse, ctx);
  const terms = [];
  for (let i = 1; i <= 10; i++) terms.push('NOT "noise' + i + '"');
  const q = ctx.composeFlatQuery('ospf', terms);
  check(!q.includes('(('), 'Fix 2: 10 hides produce a flat query with zero nested brackets', q);
  // Deduplicate check
  const parsed = ctx.parseFlatQuery(q);
  check(
    parsed.baseQuery === 'ospf' && parsed.extraTerms.length === 10,
    'Fix 2: reopening shared link parses baseQuery and all 10 separate hide terms',
    JSON.stringify(parsed)
  );
  // Remove 3rd hide ("noise3")
  parsed.extraTerms.splice(2, 1);
  const qAfter = ctx.composeFlatQuery(parsed.baseQuery, parsed.extraTerms);
  check(
    !qAfter.includes('noise3') && qAfter.includes('noise2') && qAfter.includes('noise4') && !qAfter.includes('(('),
    'Fix 2: removing 3rd hide keeps the other 9 intact and flat',
    qAfter
  );
} else {
  check(false, 'Fix 2: composeFlatQuery() and parseFlatQuery() exist in log-helpers.blade.php');
}
check(!explorerSrc.includes("'(' + state.q + ') AND '"), 'Fix 2: Explorer no longer wraps nested brackets around state.q');

// FIX 3: Explorer title & subtitle helper
const fnTitle = extractFn(explorerSrc, 'formatExplorerHeader');
if (fnTitle) {
  const ctx = vm.createContext({ Number, Array, String });
  vm.runInContext(fnTitle, ctx);
  const paged = ctx.formatExplorerHeader({
    total: 1247,
    rows: new Array(50).fill({}),
    which_devices: [{}, {}, {}],
    matched_devices_count: 48,
    searched_devices_count: 48,
    truncated_scope: false,
    includes_unmanaged: true,
    page: 1,
  });
  check(
    paged.title === '1,247 messages'
      && paged.subtitle.includes('The 50 messages on this page are from 3 devices. 48 devices searched.')
      && paged.subtitle.includes('Includes sources not in LibreNMS'),
    'Fix 3: paged result separates total from page devices and notes unmanaged sources',
    JSON.stringify(paged)
  );
  const allOnPage = ctx.formatExplorerHeader({
    total: 31,
    rows: new Array(31).fill({}),
    which_devices: [{}, {}, {}],
    matched_devices_count: 48,
    searched_devices_count: 48,
    truncated_scope: false,
    includes_unmanaged: false,
    page: 1,
  });
  check(
    allOnPage.title === '31 messages on 3 of 48 devices',
    'Fix 3: all messages on page uses "31 messages on 3 of 48 devices"',
    JSON.stringify(allOnPage)
  );
} else {
  check(false, 'Fix 3: formatExplorerHeader() helper exists in Explorer');
}

// FIX 4: Page info updates after exact total arrives, omits "of 50 or more" when total unknown, disables Older at 10,000
const fnPaging = extractFn(explorerSrc, 'computeExplorerPaging');
if (fnPaging) {
  const ctx = vm.createContext({ Number, String });
  vm.runInContext(fnPaging, ctx);
  const unk = ctx.computeExplorerPaging({ page: 2, limit: 50, rowCount: 50, total: null });
  check(unk.label === '51 to 100' && !unk.label.includes('or more'), 'Fix 4: unknown total shows "51 to 100" without "or more"', JSON.stringify(unk));
  const atCap = ctx.computeExplorerPaging({ page: 200, limit: 50, rowCount: 50, total: 50000 });
  check(atCap.disableNext === true && atCap.label.includes('Narrow the search to see older logs'), 'Fix 4: disables Older at 10,000 row limit with device-tab wording', JSON.stringify(atCap));
} else {
  check(false, 'Fix 4: computeExplorerPaging() helper exists in Explorer');
}

// FIX 5: "Name not clear" removed from rows, shown once in "Which devices" with required title
const renderRowsMatch = explorerSrc.match(/function renderRows\([\s\S]*?\n    \}/);
check(
  renderRowsMatch && !renderRowsMatch[0].includes('Name not clear'),
  'Fix 5: Explorer rows no longer render "Name not clear" badge'
);
check(
  explorerSrc.includes('Logs sent with a shared name are not included'),
  'Fix 5: "Which devices" shows "Name not clear" with title "Logs sent with a shared name are not included"'
);

// FIX 6: Settings listens for "invalid" to open Advanced + preserves unchecked streams after validation error
check(
  settingsSrc.includes("'invalid'") && settingsSrc.includes('gl-settings-advanced'),
  'Fix 6: Settings opens Advanced on invalid event and focuses field'
);
check(
  settingsSrc.includes("old('default_streams_mode') === 'list'"),
  'Fix 6: Settings preserves unchecked streams after validation error'
);

console.log('\nSUMMARY: ' + passed + ' passed, ' + failed + ' failed.');
process.exit(failed > 0 ? 1 : 0);
