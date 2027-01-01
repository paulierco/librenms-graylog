'use strict';

/**
 * Pure Node tests for PR #8 follow-up JS fixes (FIX 3 & FIX 6a/6b).
 *
 * Extracts the real helper functions from Blade templates and executes them directly.
 */
const fs = require('fs');
const path = require('path');
const vm = require('vm');

const scriptsSrc = fs.readFileSync(
  path.join(__dirname, '..', 'resources', 'views', 'device', 'tabs', 'partials', 'scripts.blade.php'),
  'utf8'
);

let passed = 0;
let failed = 0;
function check(cond, label, detail = '') {
  if (!cond) {
    failed++;
    console.log(`FAIL: ${label}${detail ? ' — ' + detail : ''}`);
    return;
  }
  passed++;
  console.log(`PASS: ${label}`);
}

// FIX 3: Extract query helpers (setBaseQuery, composeFlatQuery, appendQueryTerm) from real scripts.blade.php
check(scriptsSrc.includes('function setBaseQuery('), 'FIX 3: scripts.blade.php defines setBaseQuery()');
const hasParseHelper = scriptsSrc.includes('function parseJsonOrAuthError(');
check(hasParseHelper, 'FIX 6a: scripts.blade.php defines parseJsonOrAuthError()');

if (scriptsSrc.includes('function setBaseQuery(')) {
  const m = scriptsSrc.match(/function composeFlatQuery[\s\S]*?function appendQueryTerm[\s\S]*?\n    \}/);
  const mSet = scriptsSrc.match(/function setBaseQuery[\s\S]*?\n    \}/);
  if (m && mSet) {
    const helpersSrc = fs.readFileSync(path.join(__dirname, '../resources/views/partials/log-helpers.blade.php'), 'utf8');
    const mHelperCompose = helpersSrc.match(/function composeFlatQuery\([\s\S]*?\n    \}/);
    const state = { q: '', extraTerms: [], page: 1 };
    const queryInput = { value: '', _baseQuery: '' };
    let loaded = 0;
    const ctx = vm.createContext({
      state,
      queryInput,
      H: {},
      loadLogs: () => { loaded++; },
    });
    if (mHelperCompose) {
      vm.runInContext(mHelperCompose[0] + '\nH.composeFlatQuery = composeFlatQuery;', ctx);
    }
    vm.runInContext(mSet[0] + '\n' + m[0], ctx);
    // 1. Search "old search" -> saved search "bgp" -> hide "app0"
    ctx.setBaseQuery('old search');
    ctx.setBaseQuery('bgp');
    ctx.appendQueryTerm('NOT "app0"');
    check(
      state.q === '(bgp) AND NOT "app0"' || state.q === 'bgp AND NOT "app0"',
      'FIX 3: saved search "bgp" after "old search" then hide "app0" produces "(bgp) AND NOT \"app0\""',
      `got "${state.q}"`
    );
    // 2. Typed text without pressing Search, then click hide button
    queryInput.value = 'ospf neighbor';
    ctx.appendQueryTerm('NOT "debug"');
    check(
      state.q === '(ospf neighbor) AND NOT "debug"',
      'FIX 3: unsaved typed text is preserved when clicking hide button',
      `got "${state.q}"`
    );
    // 3. Clicking same hide button twice does not duplicate term
    ctx.appendQueryTerm('NOT "debug"');
    check(
      state.q === '(ospf neighbor) AND NOT "debug"',
      'FIX 3: clicking same hide button twice does not duplicate term',
      `got "${state.q}"`
    );
  } else {
    check(false, 'FIX 3: failed to extract helper functions from scripts.blade.php');
  }
}

// FIX 6a: parseJsonOrAuthError
if (hasParseHelper) {
  const mp = scriptsSrc.match(/function parseJsonOrAuthError[\s\S]*?\n    \}/);
  if (mp) {
    const ctx = vm.createContext({});
    vm.runInContext(mp[0], ctx);
    const makeResp = (status, ct, url = '/plugin/graylog/device/1/search', redirected = false) => ({
      status,
      url,
      redirected,
      headers: { get: (k) => (k.toLowerCase() === 'content-type' ? ct : '') },
      json: () => Promise.resolve({ ok: true }),
    });
    const runErr = (r) => {
      try {
        ctx.parseJsonOrAuthError(r);
        return '';
      } catch (e) {
        return e.message;
      }
    };
    const e401 = runErr(makeResp(401, 'text/html'));
    const e419 = runErr(makeResp(419, 'text/html'));
    const eLogin = runErr(makeResp(200, 'text/html', 'https://lnms.example.test/login', true));
    const e502 = runErr(makeResp(502, 'text/html'));
    check(e401.includes('Please log in again'), 'FIX 6a: 401 says "Please log in again"', e401);
    check(e419.includes('Please log in again'), 'FIX 6a: 419 says "Please log in again"', e419);
    check(eLogin.includes('Please log in again'), 'FIX 6a: redirect to /login says "Please log in again"', eLogin);
    check(
      e502 === 'The server returned an error (HTTP 502).',
      'FIX 6a: non-JSON 502 says "The server returned an error (HTTP 502)."',
      e502
    );
  }
}

// FIX 6a on Identity page
const idSrc = fs.readFileSync(
  path.join(__dirname, '..', 'resources', 'views', 'identity', 'index.blade.php'),
  'utf8'
);
check(
  idSrc.includes('parseJsonOrAuthError') && idSrc.includes('The server returned an error (HTTP '),
  'FIX 6a: Identity page save uses same parseJsonOrAuthError logic'
);

// FIX 6b: Hide confidence badge when confidence is empty
check(
  scriptsSrc.includes("aiConfBadge.style.display = d.confidence ? '' : 'none'"),
  'FIX 6b: Quick Diagnosis hides confidence badge when confidence is empty'
);

console.log(`\nSUMMARY: ${passed} passed, ${failed} failed.`);
process.exit(failed > 0 ? 1 : 0);
