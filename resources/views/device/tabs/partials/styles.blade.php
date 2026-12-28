<style>
.gl-wrap { margin-top: 8px; }
.gl-primary-bar { display: flex; flex-wrap: wrap; gap: 6px; align-items: center; margin-bottom: 8px; }
.gl-search-box { flex: 1 1 240px; min-width: 200px; max-width: 440px; }
.gl-more-wrap { position: relative; display: inline-block; }
.gl-more-menu {
    position: absolute; right: 0; top: calc(100% + 4px); z-index: 1040;
    width: 340px; max-width: calc(100vw - 32px);
    background: var(--bs-body-bg, #fff); color: inherit;
    border: 1px solid rgba(128,128,128,0.35); border-radius: 5px;
    box-shadow: 0 6px 20px rgba(0,0,0,0.18); padding: 10px 12px; font-size: 12px;
}
.gl-more-sec { margin-bottom: 10px; padding-bottom: 8px; border-bottom: 1px solid rgba(128,128,128,0.2); }
.gl-more-sec:last-child { margin-bottom: 0; padding-bottom: 0; border-bottom: none; }
.gl-more-title { font-size: 11px; font-weight: 600; text-transform: uppercase; letter-spacing: 0.03em; opacity: 0.7; margin-bottom: 6px; }
.gl-more-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 6px; }
.gl-more-actions { display: flex; flex-wrap: wrap; gap: 5px; }
.gl-pills { display: flex; flex-wrap: wrap; gap: 5px; margin-bottom: 8px; align-items: center; }
.gl-pill { cursor: pointer; font-size: 12px; padding: 2px 9px; border-radius: 12px; border: 1px solid rgba(128,128,128,0.35); background: transparent; color: inherit; }
.gl-pill:hover, .gl-pill.active { background: #337ab7; color: #fff; border-color: #337ab7; }
.gl-sub-bar { display: flex; flex-wrap: wrap; gap: 6px; align-items: center; margin-bottom: 8px; font-size: 12px; }
.gl-sub-chip { display: inline-flex; align-items: center; border-radius: 12px; border: 1px solid rgba(128,128,128,0.35); overflow: hidden; font-size: 11px; }
.gl-sub-chip-btn { border: none; background: transparent; color: inherit; padding: 2px 8px; cursor: pointer; }
.gl-sub-chip-btn:hover { background: rgba(51,122,183,0.16); }
.gl-sub-chip-x { border: none; border-left: 1px solid rgba(128,128,128,0.28); background: transparent; color: #d9534f; padding: 2px 6px; cursor: pointer; font-weight: 700; }
.gl-sub-chip-x:hover { background: #d9534f; color: #fff; }
.gl-histo-box { padding: 8px 12px; border: 1px solid rgba(128,128,128,0.25); border-radius: 4px; margin-bottom: 10px; }
.gl-row { cursor: pointer; }
.gl-row:focus { outline: 2px solid #337ab7; outline-offset: -2px; }
.gl-fields-row { background: rgba(128,128,128,0.06); }
.gl-fields-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(280px, 1fr)); gap: 8px 16px; padding: 10px 8px; font-size: 12px; }
.gl-field-item { display: flex; flex-direction: column; gap: 2px; border: 1px solid rgba(128,128,128,0.2); border-radius: 4px; padding: 5px 8px; background: rgba(128,128,128,0.03); min-width: 0; }
.gl-field-head { display: flex; align-items: center; justify-content: space-between; gap: 8px; min-width: 0; }
.gl-field-key { font-weight: 600; font-size: 11px; opacity: 0.85; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.gl-field-val { font-family: monospace; font-size: 12px; overflow-wrap: anywhere; word-break: normal; }
.gl-field-actions { display: inline-flex; gap: 4px; flex-shrink: 0; white-space: nowrap; }
.gl-field-btn { border: none; background: transparent; cursor: pointer; padding: 0 3px; font-size: 11px; opacity: 0.8; }
.gl-field-btn:hover { opacity: 1; text-decoration: underline; }
.gl-msg-cell { font-family: monospace; font-size: 12px; word-break: break-word; }
.gl-sev-badge { display: inline-block; min-width: 68px; text-align: center; font-size: 11px; padding: 2px 6px; border-radius: 3px; color: #fff; }
.gl-sev-err { background: #c9302c; }
.gl-sev-warn { background: #b86b00; }
.gl-sev-info { background: #0b6b8a; }
.gl-sev-debug { background: #555555; }
.gl-sub-badge { display: inline-block; font-size: 11px; padding: 1px 6px; border-radius: 3px; border: 1px solid rgba(128,128,128,0.35); font-family: monospace; white-space: nowrap; }
.gl-cnt-badge { display: inline-block; min-width: 30px; text-align: center; font-size: 11px; font-weight: 700; padding: 2px 6px; border-radius: 10px; background: #337ab7; color: #fff; }
.gl-group-list { margin: 6px 0 0 0; padding-left: 18px; font-family: monospace; font-size: 11px; max-height: 200px; overflow-y: auto; }
.gl-tl-item { border-left: 3px solid #5bc0de; padding: 6px 12px; margin-bottom: 8px; background: rgba(128,128,128,.04); border-radius: 0 4px 4px 0; }
.gl-tl-danger { border-left-color: #d9534f; }
.gl-tl-warning { border-left-color: #f0ad4e; }
.gl-tl-success { border-left-color: #5cb85c; }
.gl-ev-tag { display: inline-block; font-size: 10px; font-family: monospace; padding: 1px 5px; border-radius: 3px; background: rgba(91,192,222,.18); border: 1px solid rgba(91,192,222,.4); margin-top: 2px; }
</style>
