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

  // Precedence and pure-AND chain edge cases
  const cases = [
    // Must stay whole (base = raw, no extras)
    ['ospf AND down OR bgp', 'ospf AND down OR bgp', []],
    ['ospf AND down OR bgp AND NOT "link down"', 'ospf AND down OR bgp AND NOT "link down"', []],
    ['(a) OR (b)', '(a) OR (b)', []],
    ['(a) OR (b) AND NOT "x"', '(a) OR (b) AND NOT "x"', []],
    ['NOT a AND b OR c', 'NOT a AND b OR c', []],
    ['ospf and down', 'ospf and down', []],
    ['not a AND b', 'not a AND b', []],
    ['ospf down AND bgp', 'ospf down AND bgp', []],
    ['(a) AND b c', '(a) AND b c', []],
    ['a || b AND c', 'a || b AND c', []],
    ['a && b AND c', 'a && b AND c', []],
    ['a AND -b', 'a AND -b', []],
    ['a AND !b', 'a AND !b', []],
    ['level:[0 TO 3] AND NOT "x"', 'level:[0 TO 3] AND NOT "x"', []],
    ['/x AND y/', '/x AND y/', []],
    ['"a""b" AND c', '"a""b" AND c', []],
    ['a AND', 'a AND', []],
    ['(a AND b', '(a AND b', []],
    ['a) AND (b', 'a) AND (b', []],
    ['() AND a', '() AND a', []],
    ['(ospf)', '(ospf)', []],
    // Must split
    ['(ospf AND down OR bgp) AND NOT "link down"', 'ospf AND down OR bgp', ['NOT "link down"']],
    ['((a AND b) OR c) AND NOT "x"', '(a AND b) OR c', ['NOT "x"']],
    ['(a OR b) AND (c OR d)', 'a OR b', ['(c OR d)']],
    ['a AND b AND b', 'a', ['b']],
    ['a  AND\tb', 'a', ['b']],
    ['NOT a AND b', '', ['NOT a', 'b']],
    ['NOT "x"', '', ['NOT "x"']],
    ['(a) AND constructor', 'a', ['constructor']],
    ['(a) AND NOT "foo AND bar (OR baz"', 'a', ['NOT "foo AND bar (OR baz"']],
    ['(a) AND NOT "say \\"hi\\" AND bye"', 'a', ['NOT "say \\"hi\\" AND bye"']],
    ['foo\\(bar AND baz', 'foo\\(bar', ['baz']],
    ['(a) AND source:"sw OR 1" AND NOT level:"6"', 'a', ['source:"sw OR 1"', 'NOT level:"6"']],
    ['', '', []],
  ];
  cases.forEach(function (c) {
    const res = ctx.parseFlatQuery(c[0]);
    const ok = res.baseQuery === c[1] && JSON.stringify(res.extraTerms) === JSON.stringify(c[2]);
    check(ok, 'Fix 2: parseFlatQuery(' + JSON.stringify(c[0]) + ')', JSON.stringify(res));
  });

  // Compose with Object.prototype property name
  const composedCtor = ctx.composeFlatQuery('', ['constructor']);
  check(composedCtor === 'constructor', 'Fix 2: composeFlatQuery keeps constructor term', composedCtor);

  // Avoid double brackets on single groups and keep escaped trailing spaces
  const composeCases = [
    ['(a AND b OR c)', '(a AND b OR c) AND NOT "x"'],
    ['(a) OR (b)', '((a) OR (b)) AND NOT "x"'],
    ['((a) OR b)', '((a) OR b) AND NOT "x"'],
    ['("a)" OR b)', '("a)" OR b) AND NOT "x"'],
    ['a\\ ', '(a\\ ) AND NOT "x"'],
    ['a\\\\', '(a\\\\) AND NOT "x"'],
  ];
  composeCases.forEach(function (c) {
    const out = ctx.composeFlatQuery(c[0], ['NOT "x"']);
    check(out === c[1], 'Fix 2: composeFlatQuery(' + JSON.stringify(c[0]) + ', [NOT "x"])', out);
  });
  const escapedSpaceParsed = ctx.parseFlatQuery('(a\\ ) AND b');
  const escapedSpaceRecomposed = ctx.composeFlatQuery(escapedSpaceParsed.baseQuery, escapedSpaceParsed.extraTerms);
  check(
    escapedSpaceRecomposed === '(a\\ ) AND b',
    'Fix 2: parse then compose preserves (a\\ ) AND b',
    escapedSpaceRecomposed
  );

  // Full Explorer flow: syncUnsaved + appendFlatTerm -> parse -> remove hide -> recompose
  const fnSync = extractFn(explorerSrc, 'syncUnsaved');
  const fnAppend = extractFn(explorerSrc, 'appendFlatTerm');
  if (fnSync && fnAppend) {
    let runCount = 0;
    const flowCtx = vm.createContext({
      String,
      Array,
      qEl: { value: 'ospf AND down OR bgp' },
      state: { baseQuery: '', extraTerms: [], q: '', page: 2 },
      H: { composeFlatQuery: ctx.composeFlatQuery, parseFlatQuery: ctx.parseFlatQuery },
      runSearch: function () { runCount++; },
    });
    vm.runInContext(fnSync + '\n' + fnAppend, flowCtx);
    flowCtx.appendFlatTerm('NOT "link down"');
    check(
      flowCtx.state.q === '(ospf AND down OR bgp) AND NOT "link down"'
        && flowCtx.qEl.value === '(ospf AND down OR bgp) AND NOT "link down"'
        && runCount === 1,
      'Fix 2: Explorer appendFlatTerm wraps ospf AND down OR bgp whole before hiding',
      flowCtx.state.q
    );
    const reparsed = ctx.parseFlatQuery(flowCtx.state.q);
    reparsed.extraTerms.splice(0, 1);
    const recomposed = ctx.composeFlatQuery(reparsed.baseQuery, reparsed.extraTerms);
    check(
      recomposed === '(ospf AND down OR bgp)',
      'Fix 2: removing hide after reparse restores (ospf AND down OR bgp)',
      recomposed
    );
  } else {
    check(false, 'Fix 2: syncUnsaved() and appendFlatTerm() exist in Explorer');
  }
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
