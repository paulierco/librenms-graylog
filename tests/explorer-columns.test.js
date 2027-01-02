'use strict';

/**
 * Log Explorer column show/hide tests: persistence key isolation,
 * always-on Time & Message columns, dynamic colspan, and header/row syncing.
 */

const fs = require('fs');
const path = require('path');
const vm = require('vm');

const root = path.resolve(__dirname, '..');
const explorerSrc = fs.readFileSync(path.join(root, 'resources/views/explorer/index.blade.php'), 'utf8');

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

// Storage key is isolated
check(
  explorerSrc.includes("var colsKey = 'librenms_graylog_explorer_columns_v1';"),
  'Explorer columns use dedicated localStorage key librenms_graylog_explorer_columns_v1'
);

// Required menu markup and non-toggleable Time & Message
['gl-exp-cols-wrap', 'gl-exp-cols-btn', 'gl-exp-cols-menu', 'gl-exp-cols-reset'].forEach(function (id) {
  check(explorerSrc.includes('id="' + id + '"'), 'Explorer markup contains #' + id);
});
['device', 'severity', 'event'].forEach(function (col) {
  check(explorerSrc.includes('data-col-toggle="' + col + '"'), 'Explorer has toggle checkbox for ' + col);
});
check(
  !explorerSrc.includes('data-col-toggle="time"') && !explorerSrc.includes('data-col-toggle="message"'),
  'Time and Message columns cannot be hidden'
);

// No stale hardcoded colspan="5" or colSpan = 5 inside Explorer script/render paths
check(
  !explorerSrc.includes('td.colSpan = 5;') && !explorerSrc.includes('colspan="5" role="cell" style="padding:14px;"') && !explorerSrc.includes('colspan="5" role="cell" class="text-center text-muted" style="padding:18px;">Searching'),
  'Dynamic colspan replaces hardcoded 5 in renderRows and runSearch'
);

const fnNorm = extractFn(explorerSrc, 'normalizeExplorerColumns');
const fnParse = extractFn(explorerSrc, 'parseExplorerColumns');
const fnCount = extractFn(explorerSrc, 'visibleExplorerColCount');
const fnApply = extractFn(explorerSrc, 'applyExplorerColumns');

if (fnNorm && fnParse && fnCount && fnApply) {
  const ctx = vm.createContext({ String, Array, JSON });
  vm.runInContext(fnNorm + '\n' + fnParse + '\n' + fnCount, ctx);

  // Defaults & malformed storage payloads
  const def = ctx.parseExplorerColumns('{bad json');
  check(
    def.device === true && def.severity === true && def.event === true && ctx.visibleExplorerColCount(def) === 5,
    'Bad JSON falls back to all 5 columns visible',
    JSON.stringify(def)
  );
  ['null', '[]', '"str"', '123', '{}'].forEach(function (raw) {
    const p = ctx.parseExplorerColumns(raw);
    check(ctx.visibleExplorerColCount(p) === 5, 'Payload ' + raw + ' defaults to 5 visible columns', JSON.stringify(p));
  });

  // Explicit false hides only that column; truthy/missing values stay visible
  const partial = ctx.parseExplorerColumns(JSON.stringify({ device: false, severity: 'nope', event: false }));
  check(
    partial.device === false && partial.severity === true && partial.event === false && ctx.visibleExplorerColCount(partial) === 3,
    'Explicit false hides device and event, keeping severity/time/message (3 cols)',
    JSON.stringify(partial)
  );

  // All 3 optional columns hidden -> still 2 (Time + Message)
  const minCols = ctx.parseExplorerColumns(JSON.stringify({ device: false, severity: false, event: false }));
  check(ctx.visibleExplorerColCount(minCols) === 2, 'Minimum visible columns is 2 (Time + Message)', JSON.stringify(minCols));

  // applyExplorerColumns updates headers, checkboxes, and re-renders rows without losing state
  const ths = {
    device: { style: { display: '' }, hidden: false },
    severity: { style: { display: '' }, hidden: false },
    event: { style: { display: '' }, hidden: false },
  };
  const cbs = {
    device: { checked: true },
    severity: { checked: true },
    event: { checked: true },
  };
  let renderedRows = 0;
  const applyCtx = vm.createContext({
    state: { cols: { device: false, severity: true, event: false }, lastRows: [{ id: 'r1' }] },
    root: {
      querySelector: function (sel) {
        const tm = sel.match(/^th\[data-col="(\w+)"\]$/);
        if (tm) return ths[tm[1]] || null;
        const cm = sel.match(/^input\[data-col-toggle="(\w+)"\]$/);
        if (cm) return cbs[cm[1]] || null;
        return null;
      },
    },
    tbody: { querySelector: function () { return null; } },
    renderRows: function () { renderedRows++; },
  });
  vm.runInContext(fnNorm + '\n' + fnCount + '\n' + fnApply, applyCtx);
  applyCtx.applyExplorerColumns(true);
  check(
    ths.device.style.display === 'none' && ths.device.hidden === true && cbs.device.checked === false
      && ths.severity.style.display === '' && ths.severity.hidden === false && cbs.severity.checked === true
      && ths.event.style.display === 'none' && ths.event.hidden === true && cbs.event.checked === false
      && renderedRows === 1,
    'applyExplorerColumns syncs headers, checkboxes, and re-renders loaded rows',
    JSON.stringify({ ths, cbs, renderedRows })
  );

  // When no rows are loaded, applyExplorerColumns updates single-cell colspan
  let updatedSpan = null;
  const emptyCtx = vm.createContext({
    state: { cols: { device: false, severity: false, event: false }, lastRows: [] },
    root: { querySelector: function () { return null; } },
    tbody: {
      querySelector: function (sel) {
        if (sel === 'td[colspan]') return { setAttribute: function (k, v) { if (k === 'colspan') updatedSpan = v; } };
        return null;
      },
    },
    renderRows: function () {},
  });
  vm.runInContext(fnNorm + '\n' + fnCount + '\n' + fnApply, emptyCtx);
  emptyCtx.applyExplorerColumns(true);
  check(updatedSpan === '2', 'applyExplorerColumns updates empty/loading cell colspan to 2', String(updatedSpan));

  // Verify renderRows omits hidden columns and sets detail row colSpan dynamically
  const fnRenderRows = extractFn(explorerSrc, 'renderRows');
  if (fnRenderRows) {
    function makeEl(tag) {
      return {
        tagName: tag,
        className: '',
        innerHTML: '',
        colSpan: 0,
        attrs: {},
        style: {},
        children: [],
        setAttribute: function (k, v) { this.attrs[k] = v; },
        getAttribute: function (k) { return this.attrs[k]; },
        appendChild: function (ch) { this.children.push(ch); },
        addEventListener: function () {},
      };
    }
    const tbody = makeEl('tbody');
    const rowCtx = vm.createContext({
      String,
      Number,
      Array,
      Date,
      tbody,
      eventCatalog: {},
      deviceBaseUrl: '/device',
      deviceTabEnabled: true,
      state: {
        cols: { device: false, severity: true, event: false },
        portsByDevice: {},
        tzMode: 'utc',
        q: '',
        openRowKeys: { 'id:r1': true },
      },
      document: { createElement: makeEl },
      H: {
        rowStableKey: function (r) { return 'id:' + r.id; },
        sevKey: function () { return 'warn'; },
        esc: function (s) { return String(s == null ? '' : s); },
        formatTsInMode: function () { return '2027-01-01 12:00:00'; },
        findMatchingPortId: function () { return null; },
        sevBadge: function () { return '<span>Warn</span>'; },
        highlightMsg: function (m) { return String(m); },
        buildRowActions: function () { return makeEl('div'); },
        buildFieldsGrid: function () { return makeEl('div'); },
        bindExpandableRow: function () {},
      },
    });
    vm.runInContext(fnNorm + '\n' + fnCount + '\n' + fnRenderRows, rowCtx);
    rowCtx.renderRows([{ id: 'r1', device_id: 7, device_hostname: 'sw1.example.test', level: 4, level_name: 'Warning', normalized_event: 'interface.down', message: 'Link down' }]);
    const dataHtml = tbody.children[0].innerHTML;
    const detailSpan = tbody.children[1].children[0].colSpan;
    check(
      dataHtml.includes('data-col="time"')
        && dataHtml.includes('data-col="severity"')
        && dataHtml.includes('data-col="message"')
        && !dataHtml.includes('data-col="device"')
        && !dataHtml.includes('data-col="event"')
        && detailSpan === 3,
      'renderRows emits only visible columns (time, severity, message) and sets detail colSpan=3',
      JSON.stringify({ detailSpan, dataHtml })
    );
  } else {
    check(false, 'renderRows() extracted');
  }
} else {
  check(false, 'Column helper functions exist in Explorer');
}

// Menu uses role="group" (not role="menu") because it holds checkboxes/labels
check(
  explorerSrc.includes('id="gl-exp-cols-menu" class="gl-dt-dd-menu" style="display:none;" role="group" aria-label="Show columns"')
    && !explorerSrc.includes('id="gl-exp-cols-btn" class="btn btn-default btn-xs" aria-haspopup="true"'),
  'Columns popover uses role="group" with aria-label and no aria-haspopup="true"'
);

// Regression: runSearch() clears state.lastRows before fetch resolves so column toggles cannot resurrect stale rows
const fnRunSearch = extractFn(explorerSrc, 'runSearch');
if (fnRunSearch && fnNorm && fnCount) {
  let rowsAtFetch = null;
  let metaAtFetch = 'unset';
  const searchCtx = vm.createContext({
    String,
    URLSearchParams,
    activeCtrl: null,
    activeFacCtrl: null,
    AbortController: undefined,
    searchUrl: '/plugin/graylog/explorer/search',
    errBox: { style: { display: '' } },
    tbody: { innerHTML: '' },
    state: { reqSeq: 0, openRowKeys: { 'id:old': true }, lastRows: [{ id: 'old' }], lastMeta: { total: 42 }, cols: { device: true, severity: true, event: true } },
    renderChips: function () {},
    syncUrl: function () {},
    updateExports: function () {},
    buildParams: function () { return new URLSearchParams('range=3600'); },
    H: { parseJsonOrAuthError: function (r) { return r.json(); } },
    fetch: function () {
      rowsAtFetch = searchCtx.state.lastRows.slice();
      metaAtFetch = searchCtx.state.lastMeta;
      return { then: function () { return this; }, catch: function () { return this; } };
    },
  });
  vm.runInContext(fnNorm + '\n' + fnCount + '\n' + fnRunSearch, searchCtx);
  searchCtx.runSearch();
  check(
    Array.isArray(rowsAtFetch) && rowsAtFetch.length === 0 && searchCtx.state.lastRows.length === 0,
    'runSearch() clears state.lastRows before fetch resolves',
    JSON.stringify({ rowsAtFetch, lastRows: searchCtx.state.lastRows })
  );
  check(
    metaAtFetch === null && searchCtx.state.lastMeta === null,
    'runSearch() clears state.lastMeta before fetch resolves',
    JSON.stringify({ metaAtFetch, lastMeta: searchCtx.state.lastMeta })
  );
} else {
  check(false, 'runSearch() extracted for stale-row regression test');
}

// Regression: timezone toggle does not call renderRows([]) when state.lastRows is empty (loading/error state)
const tzHandlerMatch = explorerSrc.match(/if \(tzBtn\) tzBtn\.addEventListener\('click', function \(\) \{[\s\S]*?\n    \}\);/);
if (tzHandlerMatch) {
  let tzRenderCalls = 0;
  let tzDevicesCalls = 0;
  let tzFacetsCalls = 0;
  const tzListeners = [];
  const tzCtx = vm.createContext({
    tzKey: 'librenms_graylog_tz_v1',
    tzBtn: { addEventListener: function (t, fn) { if (t === 'click') tzListeners.push(fn); } },
    state: { tzMode: 'local', lastRows: [], lastMeta: null, reqSeq: 1 },
    localStorage: { setItem: function () {} },
    updateTzUi: function () {},
    renderChips: function () {},
    renderWhichDevices: function () { tzDevicesCalls++; },
    renderRows: function () { tzRenderCalls++; },
    loadFacets: function () { tzFacetsCalls++; },
    buildParams: function () { return new URLSearchParams(); },
  });
  vm.runInContext(tzHandlerMatch[0], tzCtx);
  tzListeners.forEach(function (fn) { fn(); });
  check(tzRenderCalls === 0, 'Timezone toggle skips renderRows() when state.lastRows is empty', 'calls=' + tzRenderCalls);
  check(
    tzDevicesCalls === 0 && tzFacetsCalls === 0,
    'Timezone toggle skips renderWhichDevices() and loadFacets() when state.lastMeta is null',
    JSON.stringify({ tzDevicesCalls, tzFacetsCalls })
  );
} else {
  check(false, 'tzBtn click handler extracted');
}

console.log('\nSUMMARY: ' + passed + ' passed, ' + failed + ' failed.');
process.exit(failed > 0 ? 1 : 0);
