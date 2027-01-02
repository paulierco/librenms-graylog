'use strict';

/**
 * Search field/value autocomplete tests: collector ordering & caps,
 * secret-key drift check against AiEvidenceService.php, full-query datalist
 * suggestions, and fake-DOM wiring for Explorer and Device tab.
 */

const fs = require('fs');
const path = require('path');
const vm = require('vm');

const root = path.resolve(__dirname, '..');
const helpersSrc = fs.readFileSync(path.join(root, 'resources/views/partials/log-helpers.blade.php'), 'utf8');
const explorerSrc = fs.readFileSync(path.join(root, 'resources/views/explorer/index.blade.php'), 'utf8');
const toolbarSrc = fs.readFileSync(path.join(root, 'resources/views/device/tabs/partials/toolbar.blade.php'), 'utf8');
const scriptsSrc = fs.readFileSync(path.join(root, 'resources/views/device/tabs/partials/scripts.blade.php'), 'utf8');
const aiSrc = fs.readFileSync(path.join(root, 'src/Services/AiEvidenceService.php'), 'utf8');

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

const fnSens = extractFn(helpersSrc, 'isSensitiveFieldKey');
const fnCollect = extractFn(helpersSrc, 'collectQueryFields');
const fnSuggest = extractFn(helpersSrc, 'buildQuerySuggestions');
const fnWire = extractFn(helpersSrc, 'wireQuerySuggest');

check(
  helpersSrc.includes('isSensitiveFieldKey: isSensitiveFieldKey')
    && helpersSrc.includes('collectQueryFields: collectQueryFields')
    && helpersSrc.includes('buildQuerySuggestions: buildQuerySuggestions')
    && helpersSrc.includes('wireQuerySuggest: wireQuerySuggest'),
  'window.__glLogHelpers exports all four autocomplete helpers'
);

if (fnSens && fnCollect && fnSuggest && fnWire) {
  const ctx = vm.createContext({ String, Array, RegExp, Object, JSON });
  vm.runInContext(fnSens + '\n' + fnCollect + '\n' + fnSuggest, ctx);

  // --- Collector ordering, deduplication, and caps ---
  const rows = [
    null,
    {
      source: 'sw1-core',
      facility: 'local0',
      level: 0,
      gl2_remote_ip: '192.0.2.1',
      subsystem: 'should_skip_top_level',
      normalized_event: 'should_skip_top_level',
      fields: {
        action: 'deny',
        beta: 'b1',
        alpha: 'a1',
        empty: '',
        dash: '-',
        nil: null,
        obj: { nested: 1 },
        jsonArr: '[1,2]',
        jsonObj: '{"k":"v"}',
        gl2_source_input: 'inp1',
        full_message: 'raw',
        message: 'msg',
        timestamp: '2027-01-01T00:00:00Z',
        streams: 's1',
        constructor: 'ctor_val',
        command: 'snmp-server community abc',
      },
    },
    {
      source: 'sw2',
      facility: 'local0',
      level: 4,
      fields: {
        action: 'allow',
        beta: 'b2',
        alpha: 'a1',
      },
    },
    {
      source: 'sw1-core',
      fields: {
        action: 'deny',
      },
    },
    { fields: [] },
  ];
  const collected = ctx.collectQueryFields(rows);
  const names = collected.map(function (f) { return f.name; });
  check(
    JSON.stringify(names.slice(0, 4)) === JSON.stringify(['source', 'facility', 'level', 'gl2_remote_ip']),
    'Core fields come first in fixed order',
    JSON.stringify(names.slice(0, 4))
  );
  const extraOrder = names.slice(4);
  check(
    extraOrder.indexOf('action') === 0
      && extraOrder.indexOf('alpha') < extraOrder.indexOf('beta'),
    'Extra fields sorted by row count then alphabetically',
    JSON.stringify(extraOrder)
  );
  const srcEntry = collected.find(function (f) { return f.name === 'source'; });
  check(
    JSON.stringify(srcEntry.values) === JSON.stringify(['sw1-core', 'sw2']),
    'Values deduplicated and sorted by frequency',
    JSON.stringify(srcEntry)
  );
  const lvlEntry = collected.find(function (f) { return f.name === 'level'; });
  check(
    lvlEntry && lvlEntry.values.indexOf('0') !== -1,
    'level: 0 is kept',
    JSON.stringify(lvlEntry)
  );
  ['empty', 'dash', 'nil', 'obj', 'gl2_source_input', 'full_message', 'message', 'timestamp', 'streams', 'subsystem', 'normalized_event'].forEach(function (bad) {
    check(names.indexOf(bad) === -1, 'Skips disallowed/empty field: ' + bad, JSON.stringify(names));
  });
  const jsonArrEntry = collected.find(function (f) { return f.name === 'jsonArr'; });
  const jsonObjEntry = collected.find(function (f) { return f.name === 'jsonObj'; });
  check(
    jsonArrEntry.values.length === 0 && jsonObjEntry.values.length === 0,
    'JSON string values are not suggested',
    JSON.stringify({ jsonArr: jsonArrEntry, jsonObj: jsonObjEntry })
  );
  check(names.indexOf('constructor') !== -1, 'Field named constructor does not break collector');
  const cmdEntry = collected.find(function (f) { return f.name === 'command'; });
  check(
    cmdEntry && cmdEntry.values.length === 0,
    'Value "snmp-server community abc" under key "command" is never suggested',
    JSON.stringify(cmdEntry)
  );
  const authCookieRows = [
    { fields: { detail: 'Authorization: Basic YWJj' } },
    { fields: { detail: 'Cookie: sid=abc' } },
    { fields: { detail: 'Set-Cookie: a=b' } },
    { fields: { detail: 'normal detail' } },
  ];
  const detailEntry = ctx.collectQueryFields(authCookieRows).find(function (f) { return f.name === 'detail'; });
  check(
    detailEntry && JSON.stringify(detailEntry.values) === JSON.stringify(['normal detail']),
    'Authorization/Cookie/Set-Cookie values under harmless key detail are filtered while normal value stays',
    JSON.stringify(detailEntry)
  );

  // Caps: 40 fields, 10 values per field, 64 chars per value
  const capRows = [];
  for (let i = 0; i < 50; i++) {
    const fields = {};
    fields['f' + String(i).padStart(2, '0')] = 'v' + i;
    capRows.push({ fields });
  }
  const cappedFields = ctx.collectQueryFields(capRows);
  check(cappedFields.length === 40, 'Collector caps field count at 40', 'got=' + cappedFields.length);

  const manyValRows = [];
  for (let i = 0; i < 15; i++) {
    manyValRows.push({ fields: { tag: 'val' + i } });
  }
  manyValRows.push({ fields: { tag: 'x'.repeat(65) } });
  manyValRows.push({ fields: { tag: 'y'.repeat(64) } });
  const tagEntry = ctx.collectQueryFields(manyValRows).find(function (f) { return f.name === 'tag'; });
  check(
    tagEntry && tagEntry.values.length === 10 && tagEntry.values.indexOf('x'.repeat(65)) === -1,
    'Collector caps values at 10 per field and skips >64-char values',
    JSON.stringify({ len: tagEntry && tagEntry.values.length })
  );
  const ok64Rows = [{ fields: { exact64: 'y'.repeat(64) } }];
  const ok64Entry = ctx.collectQueryFields(ok64Rows).find(function (f) { return f.name === 'exact64'; });
  check(ok64Entry && ok64Entry.values.length === 1, '64-char value is allowed');

  // --- Sensitive field drift check against AiEvidenceService.php ---
  const keysBlock = aiSrc.match(/private const SENSITIVE_FIELD_KEYS = \[([\s\S]*?)\];/);
  const suffixBlock = aiSrc.match(/foreach \(\[([^\]]+)\] as \$suffix\)/);
  const phpKeys = keysBlock ? Array.from(keysBlock[1].matchAll(/'([^']+)'/g), (m) => m[1]) : [];
  const phpSuffixes = suffixBlock ? Array.from(suffixBlock[1].matchAll(/'([^']+)'/g), (m) => m[1]) : [];
  check(phpKeys.length >= 15 && phpSuffixes.length >= 5, 'Extracted SENSITIVE_FIELD_KEYS and suffix list from AiEvidenceService.php');
  phpKeys.forEach(function (k) {
    check(ctx.isSensitiveFieldKey(k) === true, 'JS rejects AiEvidenceService key: ' + k);
  });
  phpSuffixes.forEach(function (s) {
    check(ctx.isSensitiveFieldKey('custom_' + s) === true, 'JS rejects AiEvidenceService suffix: custom_' + s);
    check(ctx.isSensitiveFieldKey('custom' + s) === true, 'JS rejects AiEvidenceService suffix (no underscore): custom' + s);
  });
  ['userPass', 'apiKey', 'x-api_key'].forEach(function (k) {
    check(ctx.isSensitiveFieldKey(k) === true, 'Rejects sensitive key: ' + k);
  });
  ['bypass_reason', 'compass', 'passive'].forEach(function (k) {
    check(ctx.isSensitiveFieldKey(k) === false, 'Allows non-sensitive key: ' + k);
  });

  // --- Suggestions matrix ---
  const sampleFields = [
    { name: 'source', values: ['sw1-core', 'sw2'] },
    { name: 'interface', values: ['1/1/48'] },
    { name: 'user', values: ['DOM\\bob "x"'] },
  ];
  const suggestCases = [
    ['ospf AND so', ['ospf AND source:']],
    ['(so', ['(source:']],
    ['ospf AND NOT source:s', ['ospf AND NOT source:sw1-core', 'ospf AND NOT source:sw2']],
    ['source:SW', ['source:sw1-core', 'source:sw2']],
    ['source:"sw', ['source:"sw1-core"', 'source:"sw2"']],
    ['interface:', ['interface:"1/1/48"']],
    ['user:"DOM', ['user:"DOM\\\\bob \\"x\\""']],
    ['ospf ', []],
    ['"a so', []],
    ['source:(s', []],
    ['source:sw2', []],
  ];
  suggestCases.forEach(function (c) {
    const got = ctx.buildQuerySuggestions(c[0], sampleFields);
    check(JSON.stringify(got) === JSON.stringify(c[1]), 'buildQuerySuggestions(' + JSON.stringify(c[0]) + ')', JSON.stringify(got));
  });

  // --- Wiring tests with fake DOM ---
  function makeList() {
    let clears = 0;
    const el = {
      children: [],
      appendChild: function (ch) { this.children.push(ch); },
      get clears() { return clears; },
    };
    Object.defineProperty(el, 'textContent', {
      get: function () { return ''; },
      set: function (v) { if (v === '') { clears++; this.children = []; } },
    });
    return el;
  }
  const listeners = {};
  const fakeInput = {
    value: 'so',
    addEventListener: function (type, fn) { listeners[type] = fn; },
  };
  const fakeList = makeList();
  const wireCtx = vm.createContext({
    String, Array, RegExp, Object, JSON,
    document: {
      getElementById: function (id) {
        if (id === 'inp') return fakeInput;
        if (id === 'lst') return fakeList;
        return null;
      },
      createElement: function () { return { value: '' }; },
    },
  });
  vm.runInContext(fnSens + '\n' + fnCollect + '\n' + fnSuggest + '\n' + fnWire, wireCtx);
  const setRows = wireCtx.wireQuerySuggest('inp', 'lst');
  setRows([{ source: 'sw1-core', facility: 'local0', level: 3 }]);
  check(
    fakeList.children.length === 1 && fakeList.children[0].value === 'source:' && fakeList.clears === 1,
    'setRows populates datalist options on input value "so"',
    JSON.stringify({ children: fakeList.children, clears: fakeList.clears })
  );
  // Unchanged options cause no DOM writes
  listeners.input();
  check(fakeList.clears === 1, 'Unchanged options cause no DOM writes', 'clears=' + fakeList.clears);
  // Empty rows keep old fields
  setRows([]);
  fakeInput.value = 'fac';
  listeners.input();
  check(
    fakeList.children.length === 1 && fakeList.children[0].value === 'facility:' && fakeList.clears === 2,
    'Empty rows keep previous autocomplete fields and input event refreshes options',
    JSON.stringify({ children: fakeList.children, clears: fakeList.clears })
  );
  // Missing element returns no-op function
  const noop = wireCtx.wireQuerySuggest('missing-a', 'missing-b');
  check(typeof noop === 'function', 'Missing element returns no-op function');
  noop([{ source: 'sw9' }]);
} else {
  check(false, 'All four autocomplete helpers extracted from log-helpers.blade.php');
}

// Page wiring checks
check(
  explorerSrc.includes('id="gl-exp-q" list="gl-exp-q-suggest"')
    && explorerSrc.includes('<datalist id="gl-exp-q-suggest"></datalist>')
    && (explorerSrc.match(/setSuggestRows\(state\.lastRows\);/g) || []).length === 1,
  'Explorer wires #gl-exp-q to #gl-exp-q-suggest and calls setSuggestRows(state.lastRows) once'
);
check(
  toolbarSrc.includes('id="gl-query" list="gl-query-suggest"')
    && toolbarSrc.includes('<datalist id="gl-query-suggest"></datalist>')
    && (scriptsSrc.match(/setSuggestRows\(state\.lastRows\);/g) || []).length === 1,
  'Device tab wires #gl-query to #gl-query-suggest and calls setSuggestRows(state.lastRows) once'
);

console.log('\nSUMMARY: ' + passed + ' passed, ' + failed + ' failed.');
process.exit(failed > 0 ? 1 : 0);
