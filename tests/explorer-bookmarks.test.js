'use strict';

/**
 * Log Explorer browser-saved searches tests (normalization, validation,
 * storage key isolation, limits, and markup safety).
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

// Storage key must differ from Device tab key
const expKeyMatch = explorerSrc.match(/var expBmKey = '([^']+)'/);
const devKeyMatch = deviceSrc.match(/var bmKey = '([^']+)'/);
check(
  expKeyMatch && devKeyMatch && expKeyMatch[1] !== devKeyMatch[1] && expKeyMatch[1] === 'librenms_graylog_explorer_bookmarks_v1',
  'Explorer bookmark storage key is isolated from Device tab key',
  JSON.stringify({ exp: expKeyMatch && expKeyMatch[1], dev: devKeyMatch && devKeyMatch[1] })
);

// Required markup IDs & safety checks
['gl-exp-bookmark-btn', 'gl-exp-saved-wrap', 'gl-exp-saved-btn', 'gl-exp-saved-menu', 'gl-exp-bookmarks-list'].forEach(function (id) {
  check(explorerSrc.includes('id="' + id + '"'), 'Explorer markup contains #' + id);
});
check(
  explorerSrc.includes('go.textContent = bm.name;') && explorerSrc.includes('ev.stopPropagation();'),
  'Explorer bookmark rendering uses textContent and delete calls stopPropagation()'
);

const fnNorm = extractFn(explorerSrc, 'normalizeExplorerBookmark');
const fnParse = extractFn(explorerSrc, 'parseExplorerBookmarks');
if (fnNorm && fnParse) {
  const ctx = vm.createContext({ String, Array, RegExp, JSON });
  vm.runInContext(fnNorm + '\n' + fnParse, ctx);

  // Valid round trip
  const full = {
    name: '  Core OSPF errors  ',
    q: 'ospf AND down',
    locationId: '12',
    os: 'aos8',
    groupId: '3',
    eventType: 'routing.ospf.down',
    level: '3',
    deviceId: '42',
    deviceLabel: 'core-sw-01.example.test',
  };
  const round = ctx.parseExplorerBookmarks(JSON.stringify([full]));
  check(
    round.length === 1
      && round[0].name === 'Core OSPF errors'
      && round[0].q === 'ospf AND down'
      && round[0].locationId === '12'
      && round[0].os === 'aos8'
      && round[0].groupId === '3'
      && round[0].eventType === 'routing.ospf.down'
      && round[0].level === '3'
      && round[0].deviceId === '42'
      && round[0].deviceLabel === 'core-sw-01.example.test',
    'Valid bookmark round-trips cleanly',
    JSON.stringify(round)
  );

  // Malformed JSON and non-array payloads
  check(JSON.stringify(ctx.parseExplorerBookmarks('{bad json')) === '[]', 'Bad JSON returns []');
  check(JSON.stringify(ctx.parseExplorerBookmarks('{}')) === '[]', 'Object JSON {} returns []');
  check(JSON.stringify(ctx.parseExplorerBookmarks('null')) === '[]', 'null JSON returns []');

  // Invalid entries dropped
  check(ctx.normalizeExplorerBookmark(null) === null, 'null entry returns null');
  check(ctx.normalizeExplorerBookmark([]) === null, 'array entry returns null');
  check(ctx.normalizeExplorerBookmark({ name: '   ', q: 'ospf' }) === null, 'empty name returns null');
  check(ctx.normalizeExplorerBookmark({ name: 'Empty filters', q: '   ' }) === null, 'no query or filter returns null');
  check(
    ctx.normalizeExplorerBookmark({ name: 'Label only', deviceLabel: 'core-sw-01.example.test' }) === null,
    'deviceLabel alone does not count as a filter'
  );

  // Filter-only entry (no query) is valid
  const filterOnly = ctx.normalizeExplorerBookmark({ name: 'Site 7 warnings', locationId: '7', level: '4' });
  check(
    filterOnly !== null && filterOnly.q === '' && filterOnly.locationId === '7' && filterOnly.level === '4',
    'Filter-only entry without q is valid',
    JSON.stringify(filterOnly)
  );

  // Invalid IDs and levels sanitized to ''
  const badFields = ctx.normalizeExplorerBookmark({
    name: 'Sanitize test',
    q: 'bgp',
    locationId: '0',
    groupId: '-5',
    deviceId: '12abc',
    level: '8',
  });
  check(
    badFields !== null
      && badFields.locationId === ''
      && badFields.groupId === ''
      && badFields.deviceId === ''
      && badFields.level === '',
    'Invalid IDs and level > 7 are cleared to empty strings',
    JSON.stringify(badFields)
  );
  const badLevelNeg = ctx.normalizeExplorerBookmark({ name: 'Neg level', q: 'bgp', level: '-1' });
  const badLevelText = ctx.normalizeExplorerBookmark({ name: 'Text level', q: 'bgp', level: 'warn' });
  const validLevelZero = ctx.normalizeExplorerBookmark({ name: 'Zero level', q: 'bgp', level: '0' });
  const validLevelSeven = ctx.normalizeExplorerBookmark({ name: 'Seven level', q: 'bgp', level: '7' });
  check(
    badLevelNeg.level === '' && badLevelText.level === '' && validLevelZero.level === '0' && validLevelSeven.level === '7',
    'Level accepts 0..7 only',
    JSON.stringify([badLevelNeg.level, badLevelText.level, validLevelZero.level, validLevelSeven.level])
  );

  // Name cap at 40 chars after trim
  const longName = ctx.normalizeExplorerBookmark({ name: '  ' + 'A'.repeat(55) + '  ', q: 'ospf' });
  check(longName !== null && longName.name.length === 40, 'Name is trimmed and capped at 40 chars', JSON.stringify(longName && longName.name));

  // Newest 12 limit
  const fifteen = [];
  for (let i = 1; i <= 15; i++) {
    fifteen.push({ name: 'Search ' + i, q: 'term' + i });
  }
  const capped = ctx.parseExplorerBookmarks(JSON.stringify(fifteen));
  check(
    capped.length === 12 && capped[0].name === 'Search 4' && capped[11].name === 'Search 15',
    'Keeps newest 12 valid bookmarks',
    JSON.stringify({ len: capped.length, first: capped[0] && capped[0].name, last: capped[capped.length - 1] && capped[capped.length - 1].name })
  );

  // Mixed list drops invalid entries before capping
  const mixed = ctx.parseExplorerBookmarks(JSON.stringify([
    null,
    { name: 'Only label', deviceLabel: 'sw1' },
    { name: 'Keep me', q: 'link down' },
    { name: '', q: 'drop me' },
  ]));
  check(
    mixed.length === 1 && mixed[0].name === 'Keep me',
    'parseExplorerBookmarks drops invalid entries from mixed array',
    JSON.stringify(mixed)
  );
} else {
  check(false, 'normalizeExplorerBookmark() and parseExplorerBookmarks() exist in Explorer');
}

// Bubbling click tests: saving must keep the Saved searches dropdown open (not closed by wireDropdown's document listener)
const fnWire = extractFn(helpersSrc, 'wireDropdown');
function runSaveBubbleTest(label, handlerBlock, btnVar, fnNormSrc, fnParseSrc, extraGlobals) {
  const attrs = {};
  const menu = { style: { display: 'none' } };
  const btn = { setAttribute: function (k, v) { attrs[k] = v; }, getAttribute: function (k) { return attrs[k]; }, addEventListener: function () {} };
  const wrap = { contains: function () { return false; } };
  const saveBtn = {
    textContent: 'Save this search',
    listeners: [],
    addEventListener: function (type, fn) { if (type === 'click') this.listeners.push(fn); },
  };
  const docListeners = [];
  const doc = {
    getElementById: function (id) {
      if (id.endsWith('-wrap')) return wrap;
      if (id.endsWith('-btn')) return btn;
      if (id.endsWith('-menu')) return menu;
      return null;
    },
    addEventListener: function (type, fn) { if (type === 'click') docListeners.push(fn); },
  };
  const store = {};
  const ctxObj = Object.assign({
    String,
    Array,
    RegExp,
    JSON,
    document: doc,
    window: { prompt: function () { return 'My Search'; } },
    localStorage: {
      getItem: function (k) { return Object.prototype.hasOwnProperty.call(store, k) ? store[k] : null; },
      setItem: function (k, v) { store[k] = String(v); },
    },
    setTimeout: function () { return 0; },
    selectedText: function () { return ''; },
    flashBmBtn: function () {},
    renderExplorerBookmarks: function () {},
    renderBookmarks: function () {},
  }, extraGlobals || {});
  ctxObj[btnVar] = saveBtn;
  const ctx = vm.createContext(ctxObj);
  vm.runInContext(
    fnWire + '\n' + (fnNormSrc || '') + '\n' + (fnParseSrc || '') + '\n'
      + 'var setSavedOpen = wireDropdown("s-wrap", "s-btn", "s-menu");\n'
      + handlerBlock,
    ctx
  );
  const ev = {
    target: saveBtn,
    stopped: false,
    stopPropagation: function () { this.stopped = true; },
  };
  saveBtn.listeners.forEach(function (fn) { fn(ev); });
  if (!ev.stopped) {
    docListeners.forEach(function (fn) { fn(ev); });
  }
  check(
    menu.style.display === 'block' && attrs['aria-expanded'] === 'true',
    label + ' keeps Saved searches menu open after bubbling click',
    JSON.stringify({ display: menu.style.display, expanded: attrs['aria-expanded'], stopped: ev.stopped })
  );
}

const expHandlerMatch = explorerSrc.match(/if \(expBmBtn\) \{[\s\S]*?\n    \}/);
const devHandlerMatch = deviceSrc.match(/if \(bmBtn\) \{[\s\S]*?\n    \}/);
if (fnWire && expHandlerMatch && devHandlerMatch && fnNorm && fnParse) {
  runSaveBubbleTest('Explorer', expHandlerMatch[0], 'expBmBtn', fnNorm, fnParse, {
    qEl: { value: 'ospf' },
    state: { q: 'ospf', locationId: '', os: '', groupId: '', eventType: '', level: '', deviceId: '', deviceLabel: '' },
    expBmKey: 'librenms_graylog_explorer_bookmarks_v1',
    loadExplorerBookmarks: function () { return []; },
  });
  runSaveBubbleTest('Device tab', devHandlerMatch[0], 'bmBtn', '', '', {
    state: { q: 'ospf', level: '', stream: '' },
    bmKey: 'librenms_graylog_bookmarks_v1',
    loadBookmarks: function () { return []; },
  });
} else {
  check(false, 'Extracted wireDropdown and both save button click handlers');
}

// Dropdown exclusivity tests (multiple menus, real Save handlers, toggle, inside/outside/Escape, inactive close)
function makeDropdownHarness() {
  const docListeners = { click: [], keydown: [] };
  const elements = {};
  const doc = {
    getElementById: function (id) { return elements[id] || null; },
    addEventListener: function (type, fn) { if (docListeners[type]) docListeners[type].push(fn); },
  };
  function registerDropdown(prefix) {
    const insideEl = { id: prefix + '-inside' };
    const attrs = { 'aria-expanded': 'false' };
    const menu = { style: { display: 'none' } };
    const btn = {
      id: prefix + '-btn',
      listeners: [],
      setAttribute: function (k, v) { attrs[k] = v; },
      getAttribute: function (k) { return attrs[k]; },
      addEventListener: function (type, fn) { if (type === 'click') this.listeners.push(fn); },
    };
    const wrap = {
      id: prefix + '-wrap',
      contains: function (t) { return t === wrap || t === btn || t === menu || t === insideEl; },
    };
    elements[prefix + '-wrap'] = wrap;
    elements[prefix + '-btn'] = btn;
    elements[prefix + '-menu'] = menu;
    return {
      btn,
      menu,
      insideEl,
      attrs,
      isOpen: function () { return menu.style.display === 'block' && attrs['aria-expanded'] === 'true'; },
      isClosed: function () { return menu.style.display === 'none' && attrs['aria-expanded'] === 'false'; },
      clickToggle: function () {
        const ev = { target: btn, stopped: false, stopPropagation: function () { this.stopped = true; } };
        btn.listeners.forEach(function (fn) { fn(ev); });
        if (!ev.stopped) docListeners.click.forEach(function (fn) { fn(ev); });
      },
    };
  }
  function clickTarget(target) {
    const ev = { target, stopped: false, stopPropagation: function () { this.stopped = true; } };
    docListeners.click.forEach(function (fn) { fn(ev); });
  }
  function pressEscape() {
    docListeners.keydown.forEach(function (fn) { fn({ key: 'Escape' }); });
  }
  return { doc, docListeners, elements, registerDropdown, clickTarget, pressEscape };
}

if (fnWire && expHandlerMatch && devHandlerMatch && fnNorm && fnParse) {
  const h = makeDropdownHarness();
  const ddA = h.registerDropdown('a');
  const ddB = h.registerDropdown('b');
  const ddC = h.registerDropdown('c');
  const ddCtx = vm.createContext({ document: h.doc });
  vm.runInContext(
    fnWire + '\n'
      + 'var setA = wireDropdown("a-wrap", "a-btn", "a-menu");\n'
      + 'var setB = wireDropdown("b-wrap", "b-btn", "b-menu");\n'
      + 'var setC = wireDropdown("c-wrap", "c-btn", "c-menu");\n',
    ddCtx
  );

  // 1. Open A, then B: only B is open
  ddA.clickToggle();
  ddB.clickToggle();
  check(
    ddA.isClosed() && ddB.isOpen() && ddC.isClosed(),
    'wireDropdown: opening B closes A so only B is open',
    JSON.stringify({ a: ddA.menu.style.display, b: ddB.menu.style.display, c: ddC.menu.style.display })
  );

  // 3. Calling setSavedOpen(true) twice leaves it open
  ddCtx.setB(true);
  ddCtx.setB(true);
  check(ddB.isOpen(), 'wireDropdown: calling setter(true) twice leaves menu open');

  // 6. Closing an inactive menu does not close the active one
  ddCtx.setA(false);
  check(ddA.isClosed() && ddB.isOpen(), 'wireDropdown: closing inactive menu A keeps active menu B open');

  // 5. Clicking inside keeps it open; clicking outside or pressing Escape closes it
  h.clickTarget(ddB.insideEl);
  check(ddB.isOpen(), 'wireDropdown: clicking inside menu keeps it open');
  h.clickTarget({ id: 'outside' });
  check(ddB.isClosed(), 'wireDropdown: clicking outside closes menu');
  ddB.clickToggle();
  check(ddB.isOpen(), 'wireDropdown: menu reopens after outside click');
  h.pressEscape();
  check(ddB.isClosed(), 'wireDropdown: Escape closes open menu');

  // 4. Clicking the same toggle twice closes it, and it can be reopened
  ddC.clickToggle();
  const cAfterFirst = ddC.isOpen();
  ddC.clickToggle();
  const cAfterSecond = ddC.isClosed();
  ddC.clickToggle();
  const cAfterThird = ddC.isOpen();
  check(
    cAfterFirst && cAfterSecond && cAfterThird,
    'wireDropdown: clicking toggle twice closes menu and third click reopens it',
    JSON.stringify({ cAfterFirst, cAfterSecond, cAfterThird })
  );

  // 2. With Export open, run each page's real extracted Save handler: Export closes and Saved stays open
  function runExportVsSaveTest(label, handlerBlock, btnVar, fnNormSrc, fnParseSrc, extraGlobals) {
    const eh = makeDropdownHarness();
    const expDD = eh.registerDropdown('exp');
    const savedDD = eh.registerDropdown('saved');
    const saveBtn = {
      textContent: 'Save this search',
      listeners: [],
      addEventListener: function (type, fn) { if (type === 'click') this.listeners.push(fn); },
    };
    const store = {};
    const ctxObj = Object.assign({
      String, Array, RegExp, JSON,
      document: eh.doc,
      window: { prompt: function () { return 'Saved Check'; } },
      localStorage: {
        getItem: function (k) { return Object.prototype.hasOwnProperty.call(store, k) ? store[k] : null; },
        setItem: function (k, v) { store[k] = String(v); },
      },
      setTimeout: function () { return 0; },
      selectedText: function () { return ''; },
      flashBmBtn: function () {},
      renderExplorerBookmarks: function () {},
      renderBookmarks: function () {},
    }, extraGlobals || {});
    ctxObj[btnVar] = saveBtn;
    const ctx = vm.createContext(ctxObj);
    vm.runInContext(
      fnWire + '\n' + (fnNormSrc || '') + '\n' + (fnParseSrc || '') + '\n'
        + 'var setExportOpen = wireDropdown("exp-wrap", "exp-btn", "exp-menu");\n'
        + 'var setSavedOpen = wireDropdown("saved-wrap", "saved-btn", "saved-menu");\n'
        + handlerBlock,
      ctx
    );
    expDD.clickToggle();
    const ev = { target: saveBtn, stopped: false, stopPropagation: function () { this.stopped = true; } };
    saveBtn.listeners.forEach(function (fn) { fn(ev); });
    if (!ev.stopped) eh.docListeners.click.forEach(function (fn) { fn(ev); });
    check(
      expDD.isClosed() && savedDD.isOpen(),
      label + ': saving closes open Export menu and keeps Saved open',
      JSON.stringify({ expDisplay: expDD.menu.style.display, expExp: expDD.attrs['aria-expanded'], savedDisplay: savedDD.menu.style.display, savedExp: savedDD.attrs['aria-expanded'] })
    );
  }

  runExportVsSaveTest('Explorer', expHandlerMatch[0], 'expBmBtn', fnNorm, fnParse, {
    qEl: { value: 'ospf' },
    state: { q: 'ospf', locationId: '', os: '', groupId: '', eventType: '', level: '', deviceId: '', deviceLabel: '' },
    expBmKey: 'librenms_graylog_explorer_bookmarks_v1',
    loadExplorerBookmarks: function () { return []; },
  });
  runExportVsSaveTest('Device tab', devHandlerMatch[0], 'bmBtn', '', '', {
    state: { q: 'ospf', level: '', stream: '' },
    bmKey: 'librenms_graylog_bookmarks_v1',
    loadBookmarks: function () { return []; },
  });
}

console.log('\nSUMMARY: ' + passed + ' passed, ' + failed + ' failed.');
process.exit(failed > 0 ? 1 : 0);
