'use strict';

/**
 * Filter chip removal tests: preserve typed-but-unsearched text in both
 * Log Explorer and the Device Graylog tab, and remove extra terms by value.
 */

const fs = require('fs');
const path = require('path');
const vm = require('vm');

const root = path.resolve(__dirname, '..');
const helpersSrc = fs.readFileSync(path.join(root, 'resources/views/partials/log-helpers.blade.php'), 'utf8');
const explorerSrc = fs.readFileSync(path.join(root, 'resources/views/explorer/index.blade.php'), 'utf8');
const deviceSrc = fs.readFileSync(path.join(root, 'resources/views/device/tabs/partials/scripts.blade.php'), 'utf8');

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

const fnCompose = extractFn(helpersSrc, 'composeFlatQuery');
const fnParse = extractFn(helpersSrc, 'parseFlatQuery');
const fnRemove = extractFn(helpersSrc, 'removeQueryPart');

if (fnCompose && fnParse && fnRemove) {
  const ctx = vm.createContext({ String, Array, RegExp });
  vm.runInContext(fnCompose + '\n' + fnParse + '\n' + fnRemove, ctx);

  // Table tests with base "ospf", extra ["NOT \"x\""], applied "(ospf) AND NOT \"x\""
  const cases = [
    ['unchanged remove hide', '(ospf) AND NOT "x"', 'NOT "x"', '(ospf)'],
    ['unchanged remove base', '(ospf) AND NOT "x"', null, 'NOT "x"'],
    ['replaced with bgp remove hide', 'bgp', 'NOT "x"', 'bgp'],
    ['replaced with bgp remove base', 'bgp', null, 'bgp'],
    ['edited AND foo remove hide', '(ospf) AND NOT "x" AND foo', 'NOT "x"', '(ospf) AND foo'],
    ['edited AND foo remove base', '(ospf) AND NOT "x" AND foo', null, 'NOT "x" AND foo'],
    ['unsplittable edit remove hide', '(ospf) AND NOT "x" foo', 'NOT "x"', '(ospf) AND NOT "x" foo'],
    ['empty box remove hide', '', 'NOT "x"', ''],
    ['empty box remove base', '', null, ''],
  ];
  cases.forEach(function (c) {
    const extras = ['NOT "x"'];
    const res = ctx.removeQueryPart(c[1], '(ospf) AND NOT "x"', 'ospf', extras, c[2]);
    check(res.q === c[3], 'removeQueryPart: ' + c[0], JSON.stringify(res));
    check(extras.length === 1 && extras[0] === 'NOT "x"', 'removeQueryPart does not mutate extraTerms: ' + c[0], JSON.stringify(extras));
  });

  // Base and applied query both "ospf AND b", box unchanged, remove base -> empty
  const compoundBase = ctx.removeQueryPart('ospf AND b', 'ospf AND b', 'ospf AND b', [], null);
  check(
    compoundBase.q === '' && compoundBase.baseQuery === '' && compoundBase.extraTerms.length === 0,
    'removeQueryPart removes compound base when box unchanged',
    JSON.stringify(compoundBase)
  );

  // Reversed hides in box: remove "x" leaves only "y"
  const reversed = ctx.removeQueryPart(
    '(ospf) AND NOT "y" AND NOT "x"',
    '(ospf) AND NOT "x" AND NOT "y"',
    'ospf',
    ['NOT "x"', 'NOT "y"'],
    'NOT "x"'
  );
  check(
    reversed.q === '(ospf) AND NOT "y"' && JSON.stringify(reversed.extraTerms) === JSON.stringify(['NOT "y"']),
    'removeQueryPart removes by value when box reorders hides',
    JSON.stringify(reversed)
  );

  // Real Explorer removeQueryChip updates state, input, page, and runs one search
  const fnExpRemove = extractFn(explorerSrc, 'removeQueryChip');
  if (fnExpRemove) {
    let runCount = 0;
    const expCtx = vm.createContext({
      String,
      Array,
      qEl: { value: '(ospf) AND NOT "x" AND foo' },
      state: { baseQuery: 'ospf', extraTerms: ['NOT "x"'], q: '(ospf) AND NOT "x"', page: 3 },
      H: { removeQueryPart: ctx.removeQueryPart },
      runSearch: function () { runCount++; },
    });
    vm.runInContext(fnExpRemove, expCtx);
    expCtx.removeQueryChip('NOT "x"');
    check(
      expCtx.state.q === '(ospf) AND foo'
        && expCtx.qEl.value === '(ospf) AND foo'
        && expCtx.state.baseQuery === 'ospf'
        && JSON.stringify(expCtx.state.extraTerms) === JSON.stringify(['foo'])
        && expCtx.state.page === 1
        && runCount === 1,
      'Explorer removeQueryChip updates state, input, page, and runs one search',
      JSON.stringify({ q: expCtx.state.q, base: expCtx.state.baseQuery, extra: expCtx.state.extraTerms, page: expCtx.state.page, runCount })
    );
  } else {
    check(false, 'Explorer removeQueryChip() exists');
  }

  // Real Device tab removeQueryChip updates state, queryInput, page, and runs one load
  const fnDevRemove = extractFn(deviceSrc, 'removeQueryChip');
  if (fnDevRemove) {
    let loadCount = 0;
    const devCtx = vm.createContext({
      String,
      Array,
      queryInput: { value: '(ospf) AND NOT "x" AND foo', _baseQuery: 'ospf' },
      state: { extraTerms: ['NOT "x"'], q: '(ospf) AND NOT "x"', page: 4 },
      H: { removeQueryPart: ctx.removeQueryPart },
      loadLogs: function () { loadCount++; },
    });
    vm.runInContext(fnDevRemove, devCtx);
    devCtx.removeQueryChip('NOT "x"');
    check(
      devCtx.state.q === '(ospf) AND foo'
        && devCtx.queryInput.value === '(ospf) AND foo'
        && devCtx.queryInput._baseQuery === 'ospf'
        && JSON.stringify(devCtx.state.extraTerms) === JSON.stringify(['foo'])
        && devCtx.state.page === 1
        && loadCount === 1,
      'Device tab removeQueryChip updates state, input, page, and runs one load',
      JSON.stringify({ q: devCtx.state.q, base: devCtx.queryInput._baseQuery, extra: devCtx.state.extraTerms, page: devCtx.state.page, loadCount })
    );
  } else {
    check(false, 'Device tab removeQueryChip() exists');
  }
} else {
  check(false, 'removeQueryPart(), composeFlatQuery(), and parseFlatQuery() exist in log-helpers.blade.php');
}

// Verify other chip handlers call syncUnsaved() / syncUnsavedQuery() first
const expRender = extractFn(explorerSrc, 'renderChips') || '';
['Remove location filter', 'Remove system filter', 'Remove group filter', 'Remove event filter', 'Remove severity filter', 'Remove device filter', 'Remove custom date range'].forEach(function (lbl) {
  const idx = expRender.indexOf(lbl);
  const snippet = idx !== -1 ? expRender.slice(idx, idx + 120) : '';
  check(snippet.includes('syncUnsaved()'), 'Explorer chip calls syncUnsaved(): ' + lbl, snippet);
});
const devRender = extractFn(deviceSrc, 'renderActiveChips') || '';
['Remove severity filter', 'Remove port filter', 'Remove stream filter', 'Remove custom date range'].forEach(function (lbl) {
  const idx = devRender.indexOf(lbl);
  const snippet = idx !== -1 ? devRender.slice(idx, idx + 120) : '';
  check(snippet.includes('syncUnsavedQuery()'), 'Device chip calls syncUnsavedQuery(): ' + lbl, snippet);
});

check(helpersSrc.includes('removeQueryPart: removeQueryPart'), 'window.__glLogHelpers exports removeQueryPart');

console.log('\nSUMMARY: ' + passed + ' passed, ' + failed + ' failed.');
process.exit(failed > 0 ? 1 : 0);
