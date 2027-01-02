{{-- Shared JavaScript helpers for both the Device Graylog tab and Log Explorer. Include once per page. --}}
<script>
(function () {
    if (window.__glLogHelpers) return;

    function esc(str) {
        return String(str == null ? '' : str)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;')
            .replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }

    function pad2(n) { return (n < 10 ? '0' : '') + n; }

    function detectTimeZoneName() {
        try {
            return Intl.DateTimeFormat().resolvedOptions().timeZone || 'Local';
        } catch (e) {
            return 'Local';
        }
    }

    function formatTsInMode(iso, tzMode) {
        if (!iso) return '';
        var d = new Date(iso);
        if (isNaN(d.getTime())) return String(iso);
        if (tzMode === 'utc') {
            return d.getUTCFullYear() + '-' + pad2(d.getUTCMonth() + 1) + '-' + pad2(d.getUTCDate())
                + ' ' + pad2(d.getUTCHours()) + ':' + pad2(d.getUTCMinutes()) + ':' + pad2(d.getUTCSeconds());
        }
        return d.getFullYear() + '-' + pad2(d.getMonth() + 1) + '-' + pad2(d.getDate())
            + ' ' + pad2(d.getHours()) + ':' + pad2(d.getMinutes()) + ':' + pad2(d.getSeconds());
    }

    function formatAxisTimeInMode(iso, tzMode) {
        if (!iso) return '';
        var d = new Date(iso);
        if (isNaN(d.getTime())) return String(iso);
        if (tzMode === 'utc') {
            return pad2(d.getUTCHours()) + ':' + pad2(d.getUTCMinutes());
        }
        return pad2(d.getHours()) + ':' + pad2(d.getMinutes());
    }

    function isoToDatetimeLocalInput(iso, tzMode) {
        if (!iso) return '';
        var d = new Date(iso);
        if (isNaN(d.getTime())) return '';
        if (tzMode === 'utc') {
            return d.getUTCFullYear() + '-' + pad2(d.getUTCMonth() + 1) + '-' + pad2(d.getUTCDate())
                + 'T' + pad2(d.getUTCHours()) + ':' + pad2(d.getUTCMinutes());
        }
        return d.getFullYear() + '-' + pad2(d.getMonth() + 1) + '-' + pad2(d.getDate())
            + 'T' + pad2(d.getHours()) + ':' + pad2(d.getMinutes());
    }

    function datetimeLocalInputToUtcIso(val, tzMode) {
        var m = String(val || '').match(/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})(?::(\d{2}))?/);
        if (!m) return '';
        var y = parseInt(m[1], 10);
        var mo = parseInt(m[2], 10);
        var da = parseInt(m[3], 10);
        var hh = parseInt(m[4], 10);
        var mm = parseInt(m[5], 10);
        var ss = m[6] ? parseInt(m[6], 10) : 0;
        var d = tzMode === 'utc'
            ? new Date(Date.UTC(y, mo - 1, da, hh, mm, ss))
            : new Date(y, mo - 1, da, hh, mm, ss);
        if (isNaN(d.getTime())) return '';
        return d.toISOString();
    }

    function rowStableKey(row) {
        if (!row) return '';
        if (row.id) return 'id:' + String(row.id);
        return 'tm:' + String(row.timestamp || '') + '|' + String(row.message || '').slice(0, 80);
    }

    function normalizePattern(msg) {
        return String(msg || '')
            .replace(/\[\d+\]/g, '[*]')
            .replace(/msg_id\(-?\d+\)/g, 'msg_id(*)')
            .replace(/repeated \d+ times/g, 'repeated * times')
            .replace(/(\.cfg)[A-Za-z0-9]{6}\b/g, '$1*')
            .replace(/\bport \d+\b/g, 'port *');
    }

    function countOpenRowsInCurrentList(openRowKeys, rows, viewMode) {
        if (!openRowKeys || !Array.isArray(rows) || !rows.length) return 0;
        var present = {};
        for (var i = 0; i < rows.length; i++) {
            var r = rows[i];
            if (viewMode === 'grouped') {
                present['grp:' + (r.level != null ? r.level : 'x') + '|' + (r.subsystem || '') + '|' + normalizePattern(r.message)] = true;
            } else {
                present[rowStableKey(r)] = true;
            }
        }
        var count = 0;
        var keys = Object.keys(openRowKeys);
        for (var j = 0; j < keys.length; j++) {
            if (openRowKeys[keys[j]] && present[keys[j]]) count++;
        }
        return count;
    }

    function findMatchingPortId(row, ports) {
        if (!row || !Array.isArray(ports) || !ports.length) return null;
        var haystack = String(row.message || '');
        if (row.interface) haystack += ' ' + String(row.interface);
        var f = row.fields || {};
        if (f.interface) haystack += ' ' + String(f.interface);
        if (f.port) haystack += ' ' + String(f.port);
        if (f.ifName) haystack += ' ' + String(f.ifName);
        var sorted = ports.slice().sort(function (a, b) {
            return String(b.name || '').length - String(a.name || '').length;
        });
        for (var i = 0; i < sorted.length; i++) {
            var p = sorted[i];
            var name = String(p.name || '').trim();
            if (!name) continue;
            var safe = name.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
            var re = /^\d+$/.test(name)
                ? new RegExp('\\b(?:port|interface|intf)\\s+' + safe + '(?![A-Za-z0-9/])', 'i')
                : new RegExp('(^|[^A-Za-z0-9/])' + safe + '($|[^A-Za-z0-9/])', 'i');
            if (re.test(haystack)) {
                return Number(p.port_id);
            }
        }
        return null;
    }

    function buildHidePatternFromRow(row) {
        if (!row) return '';
        var origMsg = String(row.message || '');
        var rawTokens = origMsg.split(/[\s,;:()\[\]{}=<>|]+/);
        var runs = [];
        var curRun = [];
        for (var i = 0; i < rawTokens.length; i++) {
            var tok = rawTokens[i];
            if (!tok) {
                if (curRun.length) { runs.push(curRun); curRun = []; }
                continue;
            }
            var isVariable = /[\d\/\\@#%$*+~`"'^!?]/.test(tok) || !/^[A-Za-z][A-Za-z_-]*$/.test(tok);
            if (isVariable) {
                if (curRun.length) { runs.push(curRun); curRun = []; }
            } else {
                curRun.push(tok);
            }
        }
        if (curRun.length) runs.push(curRun);

        function phraseExistsInMessage(phrase, message) {
            var pWords = String(phrase || '').toLowerCase().match(/[a-z0-9]+/g) || [];
            var mWords = String(message || '').toLowerCase().match(/[a-z0-9]+/g) || [];
            if (!pWords.length || pWords.length > mWords.length) return false;
            for (var a = 0; a <= mWords.length - pWords.length; a++) {
                var ok = true;
                for (var b = 0; b < pWords.length; b++) {
                    if (mWords[a + b] !== pWords[b]) { ok = false; break; }
                }
                if (ok) return true;
            }
            return false;
        }

        var bestRun = [];
        for (var r = 0; r < runs.length; r++) {
            if (runs[r].length >= 2 && runs[r].length > bestRun.length) bestRun = runs[r];
        }
        if (bestRun.length >= 2) {
            var bestPhrase = bestRun.join(' ');
            if (phraseExistsInMessage(bestPhrase, origMsg)) return bestPhrase;
        }

        var bestWord = '';
        for (var r2 = 0; r2 < runs.length; r2++) {
            for (var w = 0; w < runs[r2].length; w++) {
                var cand = runs[r2][w];
                if (cand.length >= 5 && cand.length > bestWord.length && phraseExistsInMessage(cand, origMsg)) bestWord = cand;
            }
        }
        if (bestWord !== '') return bestWord;

        if (row.subsystem) {
            var subTok = String(row.subsystem).split('/')[0].trim();
            if (subTok.length >= 5 && !/[\d\/]/.test(subTok) && phraseExistsInMessage(subTok, origMsg)) return subTok;
        }
        return '';
    }

    function humanRangeLabel(sec) {
        var n = parseInt(sec, 10) || 3600;
        if (n % 86400 === 0) {
            var d = n / 86400;
            return d === 1 ? 'Last day' : 'Last ' + d + ' days';
        }
        if (n % 3600 === 0) {
            var h = n / 3600;
            return h === 1 ? 'Last hour' : 'Last ' + h + ' hours';
        }
        var m = Math.max(1, Math.round(n / 60));
        return m === 1 ? 'Last 1 minute' : 'Last ' + m + ' minutes';
    }

    function formatTermChipLabel(term, catalog) {
        var raw = String(term == null ? '' : term).trim();
        var isExc = /^NOT\s+/i.test(raw);
        var body = raw.replace(/^NOT\s+/i, '').trim();
        var unwrapped = (body.length >= 2 && body.charAt(0) === '(' && body.charAt(body.length - 1) === ')')
            ? body.slice(1, -1).trim()
            : body;
        var cat = catalog || {};
        var keys = Object.keys(cat);
        for (var i = 0; i < keys.length; i++) {
            var entry = cat[keys[i]];
            if (!entry || !entry.lucene) continue;
            var luc = String(entry.lucene).trim();
            if (body === luc || unwrapped === luc || ('(' + luc + ')') === body) {
                return { label: String(entry.label || keys[i]), title: raw, isExc: isExc, isEvent: true };
            }
        }
        var clean = body.replace(/^"(.*)"$/, '$1');
        return { label: (isExc ? 'Hide ' : '') + clean, title: raw, isExc: isExc, isEvent: false };
    }

    function composeFlatQuery(baseQuery, extraTerms) {
        function clean(v) {
            var t = String(v == null ? '' : v).trim();
            // trim() also eats the space of a trailing "\ ", which would escape our bracket.
            return /(^|[^\\])(\\\\)*\\$/.test(t) ? t + ' ' : t;
        }
        function isOneGroup(s) {
            if (s.charAt(0) !== '(' || s.charAt(s.length - 1) !== ')') return false;
            var depth = 0;
            var inQuote = false;
            for (var i = 0; i < s.length; i++) {
                var ch = s.charAt(i);
                if (ch === '\\') { i++; continue; }
                if (ch === '"') { inQuote = !inQuote; continue; }
                if (inQuote) continue;
                if (/[\/\[\]{}]/.test(ch)) return false;
                if (ch === '(') depth++;
                if (ch === ')') {
                    depth--;
                    if (depth === 0) return i === s.length - 1;
                }
            }
            return false;
        }
        var base = clean(baseQuery);
        var terms = [];
        (extraTerms || []).forEach(function (t) {
            var c = clean(t);
            if (c !== '' && terms.indexOf(c) === -1) terms.push(c);
        });
        return (base !== '' ? [isOneGroup(base) ? base : '(' + base + ')'] : []).concat(terms).join(' AND ');
    }

    function parseFlatQuery(rawQuery) {
        var raw = String(rawQuery == null ? '' : rawQuery).trim();
        if (!raw) return { baseQuery: '', extraTerms: [] };
        // Only split "a AND NOT b AND (c)" chains. Anything else stays one base query,
        // so composeFlatQuery() wraps it whole and its meaning cannot change.
        var whole = { baseQuery: raw, extraTerms: [] };
        var words = [];
        var cur = '';
        var depth = 0;
        var inQuote = false;
        for (var i = 0; i < raw.length; i++) {
            var ch = raw.charAt(i);
            var next = raw.charAt(i + 1);
            if (ch === '\\') { cur += ch + next; i++; continue; }
            if (!inQuote && depth === 0) {
                if (/\s/.test(ch)) {
                    if (cur !== '') words.push(cur);
                    cur = '';
                    continue;
                }
                if (/[\/\[\]{}&|!]/.test(ch)) return whole;
                if ((ch === '"' || ch === '(') && cur !== '' && cur.charAt(cur.length - 1) !== ':') return whole;
            }
            cur += ch;
            var closed = false;
            if (ch === '"') {
                inQuote = !inQuote;
                closed = !inQuote;
            } else if (!inQuote && ch === '(') {
                depth++;
            } else if (!inQuote && ch === ')') {
                depth--;
                if (depth < 0) return whole;
                closed = true;
            }
            if (closed && depth === 0 && next !== '' && !/\s/.test(next)) return whole;
        }
        if (inQuote || depth !== 0) return whole;
        if (cur !== '') words.push(cur);

        var terms = [];
        for (var w = 0; w < words.length; w++) {
            if (terms.length) {
                if (words[w] !== 'AND') return whole;
                w++;
            }
            var not = words[w] === 'NOT';
            if (not) w++;
            var word = words[w] || '';
            if (word === '' || /^(AND|OR|NOT)$/.test(word) || /^[+\-]/.test(word) || /^\(\s*\)$/.test(word)) return whole;
            terms.push((not ? 'NOT ' : '') + word);
        }

        var baseQuery = '';
        if (!/^NOT /.test(terms[0])) {
            if (terms.length === 1) return whole;
            baseQuery = terms.shift();
            if (baseQuery.charAt(0) === '(') baseQuery = baseQuery.slice(1, -1).trim();
        }
        return {
            baseQuery: baseQuery,
            extraTerms: terms.filter(function (t, idx) { return terms.indexOf(t) === idx; })
        };
    }

    // term === null removes the base search; otherwise removes that exact extra term.
    function removeQueryPart(text, appliedQuery, baseQuery, extraTerms, term) {
        var cur = String(text == null ? '' : text).trim();
        var base = String(baseQuery == null ? '' : baseQuery);
        var terms = (extraTerms || []).slice();
        var edited = cur !== String(appliedQuery == null ? '' : appliedQuery).trim()
            && cur !== composeFlatQuery(base, terms).trim();
        var next = edited ? parseFlatQuery(cur) : { baseQuery: base, extraTerms: terms };
        var removed = false;
        if (term === null) {
            removed = next.baseQuery === base;
            if (removed) next.baseQuery = '';
        } else {
            var at = next.extraTerms.indexOf(term);
            removed = at !== -1;
            if (removed) next.extraTerms.splice(at, 1);
        }
        return {
            baseQuery: next.baseQuery,
            extraTerms: next.extraTerms,
            q: (removed || next.extraTerms.length) ? composeFlatQuery(next.baseQuery, next.extraTerms) : cur
        };
    }

    function computeSeverityCounts(st) {
        var s = st || {};
        var err = Number(s.error || 0);
        var warn = Number(s.warning || 0);
        var info = Number(s.info || 0);
        var unk = Number(s.unknown || 0);
        var all = typeof s.total === 'number' ? Number(s.total) : (err + warn + info + unk);
        return { err: err, warnOrWorse: err + warn, all: all, unknown: unk };
    }

    function sevKey(level) {
        if (level === null || level === undefined) return 'unknown';
        if (level <= 3) return 'err';
        if (level === 4) return 'warn';
        return level <= 6 ? 'info' : 'debug';
    }

    function sevBadge(level, name) {
        var cls = 'gl-sev-debug';
        if (level !== null && level !== undefined) {
            if (level <= 3) cls = 'gl-sev-err';
            else if (level === 4) cls = 'gl-sev-warn';
            else if (level <= 6) cls = 'gl-sev-info';
        } else {
            cls = 'gl-sev-unk';
        }
        var label = name || (level !== null && level !== undefined ? ('Level ' + level) : 'Unknown');
        return '<span class="gl-sev-badge ' + cls + '" title="Syslog level ' + esc(level == null ? '?' : level) + '">' + esc(label) + '</span>';
    }

    function highlightMsg(text, query) {
        var plain = String(text == null ? '' : text);
        if (!query || !query.trim()) return esc(plain);
        var cleanedQ = String(query)
            .replace(/\bNOT\s+[A-Za-z0-9_.-]+:"(?:\\.|[^"\\])*"/gi, ' ')
            .replace(/\bNOT\s+"(?:\\.|[^"\\])*"/gi, ' ')
            .replace(/\bNOT\s+\S+/gi, ' ');
        var tokens = [];
        var re = /"([^"]{2,40})"|\b([A-Za-z0-9._\/-]{3,32})\b/g;
        var m;
        while ((m = re.exec(cleanedQ)) !== null && tokens.length < 8) {
            var tok = (m[1] || m[2] || '').trim();
            if (!tok || /^(AND|OR|NOT|level|source|action|gl2_remote_ip)$/i.test(tok)) continue;
            tokens.push(tok);
        }
        if (!tokens.length) return esc(plain);

        var ranges = [];
        tokens.forEach(function (tok) {
            var reTok = new RegExp(tok.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'), 'gi');
            var tm;
            while ((tm = reTok.exec(plain)) !== null) {
                if (tm[0].length > 0) ranges.push([tm.index, tm.index + tm[0].length]);
                if (reTok.lastIndex === tm.index) reTok.lastIndex++;
            }
        });
        if (!ranges.length) return esc(plain);
        ranges.sort(function (a, b) { return a[0] - b[0] || b[1] - a[1]; });
        var merged = [ranges[0]];
        for (var i = 1; i < ranges.length; i++) {
            var prev = merged[merged.length - 1];
            if (ranges[i][0] <= prev[1]) {
                if (ranges[i][1] > prev[1]) prev[1] = ranges[i][1];
            } else {
                merged.push(ranges[i]);
            }
        }
        var out = '';
        var cursor = 0;
        merged.forEach(function (r) {
            if (r[0] > cursor) out += esc(plain.slice(cursor, r[0]));
            out += '<mark style="padding:0 2px;background:#fff3cd;color:#000;">' + esc(plain.slice(r[0], r[1])) + '</mark>';
            cursor = r[1];
        });
        if (cursor < plain.length) out += esc(plain.slice(cursor));
        return out;
    }

    function parseJsonOrAuthError(r) {
        if (r.status === 401 || r.status === 419) {
            throw new Error('Please log in again (your session expired).');
        }
        var ct = String(r.headers.get('content-type') || '').toLowerCase();
        var respUrl = String(r.url || '');
        if (r.redirected && /\/login\b/i.test(respUrl)) {
            throw new Error('Please log in again (your session expired).');
        }
        if (!ct.includes('application/json')) {
            if (/\/login\b/i.test(respUrl)) {
                throw new Error('Please log in again (your session expired).');
            }
            throw new Error('The server returned an error (HTTP ' + r.status + ').');
        }
        return r.json();
    }

    function copyTextWithFallback(text, onDone) {
        function fallback() {
            try {
                var ta = document.createElement('textarea');
                ta.value = text;
                ta.setAttribute('readonly', '');
                ta.style.position = 'fixed';
                ta.style.opacity = '0';
                document.body.appendChild(ta);
                ta.select();
                document.execCommand('copy');
                document.body.removeChild(ta);
                if (onDone) onDone(true);
            } catch (e) {
                if (onDone) onDone(false);
            }
        }
        if (navigator.clipboard && navigator.clipboard.writeText) {
            navigator.clipboard.writeText(text).then(function () {
                if (onDone) onDone(true);
            }).catch(fallback);
        } else {
            fallback();
        }
    }

    function wireDropdown(wrapId, btnId, menuId) {
        var wrap = document.getElementById(wrapId);
        var btn = document.getElementById(btnId);
        var menu = document.getElementById(menuId);
        if (!wrap || !btn || !menu) return function () {};
        function setOpen(open) {
            // Only one menu may be open at a time, including when opened from code.
            var active = wireDropdown.active;
            if (open && active && active !== setOpen) active(false);
            if (open) wireDropdown.active = setOpen;
            else if (active === setOpen) wireDropdown.active = null;
            menu.style.display = open ? 'block' : 'none';
            btn.setAttribute('aria-expanded', open ? 'true' : 'false');
        }
        btn.addEventListener('click', function (ev) {
            ev.stopPropagation();
            setOpen(menu.style.display === 'none');
        });
        document.addEventListener('click', function (ev) {
            if (!wrap.contains(ev.target)) setOpen(false);
        });
        document.addEventListener('keydown', function (ev) {
            if (ev.key === 'Escape') setOpen(false);
        });
        return setOpen;
    }

    function buildFieldsGrid(row, onFieldFilter) {
        var grid = document.createElement('div');
        grid.className = 'gl-fields-grid';
        var allFields = Object.assign({
            source: row.source,
            gl2_remote_ip: row.gl2_remote_ip,
            facility: row.facility,
            level: row.level
        }, row.fields || {});

        Object.keys(allFields).forEach(function (k) {
            var v = allFields[k];
            if (v === null || v === undefined || v === '' || v === '-') return;
            var valStr = (typeof v === 'object') ? JSON.stringify(v) : String(v);
            var item = document.createElement('div');
            item.className = 'gl-field-item';

            var head = document.createElement('div');
            head.className = 'gl-field-head';

            var keyEl = document.createElement('span');
            keyEl.className = 'gl-field-key';
            keyEl.title = k;
            keyEl.textContent = k;

            head.appendChild(keyEl);
            if (typeof onFieldFilter === 'function') {
                var acts = document.createElement('span');
                acts.className = 'gl-field-actions';

                var plusBtn = document.createElement('button');
                plusBtn.type = 'button';
                plusBtn.className = 'gl-field-btn text-success';
                plusBtn.textContent = '+Filter';
                plusBtn.addEventListener('click', function (ev) {
                    ev.stopPropagation();
                    onFieldFilter(k, valStr, false);
                });

                var minusBtn = document.createElement('button');
                minusBtn.type = 'button';
                minusBtn.className = 'gl-field-btn text-danger';
                minusBtn.textContent = '-Exclude';
                minusBtn.addEventListener('click', function (ev) {
                    ev.stopPropagation();
                    onFieldFilter(k, valStr, true);
                });

                acts.appendChild(plusBtn);
                acts.appendChild(minusBtn);
                head.appendChild(acts);
            }

            var valEl = document.createElement('div');
            valEl.className = 'gl-field-val';
            valEl.textContent = valStr;

            item.appendChild(head);
            item.appendChild(valEl);
            grid.appendChild(item);
        });
        return grid;
    }

    function buildRowActions(row, opts) {
        var o = opts || {};
        var bar = document.createElement('div');
        bar.className = 'gl-row-actions';

        if (typeof o.onShowAround === 'function') {
            var aroundBtn = document.createElement('button');
            aroundBtn.type = 'button';
            aroundBtn.className = 'btn btn-default btn-xs';
            aroundBtn.textContent = 'Show 5 min around it';
            aroundBtn.addEventListener('click', function (ev) {
                ev.stopPropagation();
                o.onShowAround(row);
            });
            bar.appendChild(aroundBtn);
        }

        if (typeof o.onHidePattern === 'function') {
            var hidePat = buildHidePatternFromRow(row);
            var hideBtn = document.createElement('button');
            hideBtn.type = 'button';
            hideBtn.className = 'btn btn-default btn-xs';
            hideBtn.textContent = 'Hide messages like this';
            if (!hidePat) {
                hideBtn.disabled = true;
                hideBtn.title = 'No fixed text to hide';
            } else {
                hideBtn.title = 'Hide messages containing "' + hidePat + '"';
                hideBtn.addEventListener('click', function (ev) {
                    ev.stopPropagation();
                    o.onHidePattern(hidePat, row);
                });
            }
            bar.appendChild(hideBtn);
        }

        var matchedPortId = findMatchingPortId(row, o.ports || []);
        if (matchedPortId !== null && o.deviceUrlBase) {
            var portLink = document.createElement('a');
            portLink.className = 'btn btn-default btn-xs';
            portLink.href = String(o.deviceUrlBase).replace(/\/+$/, '') + '/tab=port/port=' + encodeURIComponent(String(matchedPortId)) + '/';
            portLink.textContent = 'Open port';
            portLink.addEventListener('click', function (ev) { ev.stopPropagation(); });
            bar.appendChild(portLink);
        }

        var copyBtn = document.createElement('button');
        copyBtn.type = 'button';
        copyBtn.className = 'btn btn-default btn-xs';
        copyBtn.textContent = 'Copy';
        copyBtn.addEventListener('click', function (ev) {
            ev.stopPropagation();
            var txt = formatTsInMode(row.timestamp, o.tzMode || 'local') + ' ' + (row.level_name || '') + ' ' + (row.message || '');
            copyTextWithFallback(txt.trim(), function (ok) {
                copyBtn.textContent = ok ? '✓ Copied' : 'Copy failed';
                setTimeout(function () { copyBtn.textContent = 'Copy'; }, 1500);
            });
        });
        bar.appendChild(copyBtn);

        return bar;
    }

    function renderHistogramBars(histoEl, buckets, opts) {
        if (!histoEl) return;
        var o = opts || {};
        if (o.unavailable) {
            histoEl.innerHTML = '<div class="gl-facet-na" style="padding:32px 0;text-align:center;">Chart not available</div>';
            return;
        }
        if (!buckets || !buckets.length) {
            histoEl.innerHTML = '<div class="text-muted text-center" style="padding:34px 0;font-size:12px;">No messages in this time range.</div>';
            return;
        }
        var maxVal = 0;
        buckets.forEach(function (b) { if (b.total > maxVal) maxVal = b.total; });
        if (maxVal === 0) {
            histoEl.innerHTML = '<div class="text-muted text-center" style="padding:34px 0;font-size:12px;">No messages in this time range.</div>';
            return;
        }

        var tzMode = o.tzMode || 'local';
        histoEl.innerHTML = '';
        var tip = document.createElement('div');
        tip.className = 'gl-chart-tip';
        tip.style.display = 'none';
        histoEl.appendChild(tip);

        var barsWrap = document.createElement('div');
        barsWrap.className = 'gl-chart-bars';
        barsWrap.setAttribute('role', 'group');
        barsWrap.setAttribute('aria-label', 'Message volume bars');

        var plotH = 88;
        buckets.forEach(function (b, idx) {
            var barBtn = document.createElement('button');
            barBtn.type = 'button';
            barBtn.className = 'gl-chart-bar';
            var fullTime = b.start_iso ? formatTsInMode(b.start_iso, tzMode) : String(b.bucket || '');
            var tipText = fullTime + ' — ' + b.total + ' total (' + (b.error || 0) + ' err, ' + (b.warning || 0) + ' warn, ' + (b.info || 0) + ' info' + ((b.unknown || 0) > 0 ? ', ' + b.unknown + ' unk' : '') + ')';
            barBtn.setAttribute('aria-label', tipText + (o.onZoom ? '. Click to zoom in.' : ''));
            barBtn.setAttribute('title', tipText);

            function addSeg(val, cls) {
                if (!val) return;
                var seg = document.createElement('span');
                seg.className = 'gl-chart-seg ' + cls;
                seg.style.height = Math.max(2, Math.round((val / maxVal) * plotH)) + 'px';
                barBtn.appendChild(seg);
            }
            addSeg(b.error || 0, 'is-err');
            addSeg(b.warning || 0, 'is-warn');
            addSeg(b.info || 0, 'is-info');
            addSeg(b.unknown || 0, 'is-unk');

            function showTip() {
                tip.textContent = tipText;
                tip.style.display = 'block';
                var pct = ((idx + 0.5) / buckets.length) * 100;
                tip.style.left = Math.max(15, Math.min(85, pct)) + '%';
            }
            function hideTip() { tip.style.display = 'none'; }
            barBtn.addEventListener('mouseenter', showTip);
            barBtn.addEventListener('focus', showTip);
            barBtn.addEventListener('mouseleave', hideTip);
            barBtn.addEventListener('blur', hideTip);

            if (typeof o.onZoom === 'function') {
                barBtn.addEventListener('click', function () {
                    if (b.start_iso && b.end_iso) o.onZoom(b.start_iso, b.end_iso);
                });
            }

            barsWrap.appendChild(barBtn);
        });
        histoEl.appendChild(barsWrap);

        var axis = document.createElement('div');
        axis.className = 'gl-chart-axis';
        var ticks = [0, Math.floor((buckets.length - 1) * 0.25), Math.floor((buckets.length - 1) * 0.5), Math.floor((buckets.length - 1) * 0.75), buckets.length - 1];
        var used = {};
        ticks.forEach(function (i) {
            if (used[i] || !buckets[i]) return;
            used[i] = true;
            var s = document.createElement('span');
            s.textContent = buckets[i].start_iso ? formatAxisTimeInMode(buckets[i].start_iso, tzMode) : String(buckets[i].bucket || '');
            axis.appendChild(s);
        });
        histoEl.appendChild(axis);
    }

    function bindExpandableRow(tr, detailTr, key, openRowKeys) {
        var initiallyOpen = Boolean(key && openRowKeys && openRowKeys[key]);
        tr.setAttribute('tabindex', '0');
        tr.setAttribute('role', 'button');
        tr.setAttribute('aria-expanded', initiallyOpen ? 'true' : 'false');
        detailTr.style.display = initiallyOpen ? '' : 'none';
        function toggleDetail() {
            var open = detailTr.style.display === 'none';
            detailTr.style.display = open ? '' : 'none';
            tr.setAttribute('aria-expanded', open ? 'true' : 'false');
            if (key && openRowKeys) {
                if (open) openRowKeys[key] = true;
                else delete openRowKeys[key];
            }
        }
        tr.addEventListener('click', toggleDetail);
        tr.addEventListener('keydown', function (ev) {
            if (ev.key === 'Enter' || ev.key === ' ') {
                ev.preventDefault();
                toggleDetail();
            }
        });
    }

    // Mirrors AiEvidenceService::isSensitiveFieldKey().
    function isSensitiveFieldKey(key) {
        var raw = String(key == null ? '' : key).trim();
        if (/(password|passwd|secret|token|community|apikey|privatekey|psk)$/i.test(raw)) return true;
        var split = raw.replace(/([a-z0-9])([A-Z])/g, '$1 $2').toLowerCase();
        return /(^|[^a-z0-9])(password|passwd|pass|pwd|secret|shared_secret|psksecret|token|access_token|refresh_token|api_key|apikey|authorization|cookie|set_cookie|private_key|ssh_key|snmp_community|community|psk|pre_shared_key)($|[^a-z0-9])/.test(split);
    }

    function collectQueryFields(rows) {
        var core = ['source', 'facility', 'level', 'gl2_remote_ip'];
        var secretText = /\[REDACTED|passw|passphrase|secret|token|bearer|community|authorization|cookie|-----BEGIN|(^|[^a-z0-9])(pass|pwd|psk|key)($|[^a-z0-9])/i;
        var found = Object.create(null);
        function add(key, v) {
            if (!/^[A-Za-z][A-Za-z0-9_.-]*$/.test(key) || isSensitiveFieldKey(key)) return;
            if (v === null || v === undefined || typeof v === 'object') return;
            var val = String(v).trim();
            if (val === '' || val === '-') return;
            var f = found[key] || (found[key] = { count: 0, values: Object.create(null) });
            f.count++;
            if (val.length > 64 || /^[\[{]/.test(val) || /[\x00-\x1f\x7f]/.test(val) || secretText.test(val)) return;
            f.values[val] = (f.values[val] || 0) + 1;
        }
        function coreRank(k) {
            var i = core.indexOf(k);
            return i === -1 ? core.length : i;
        }
        (Array.isArray(rows) ? rows : []).forEach(function (row) {
            if (!row) return;
            core.forEach(function (k) { add(k, row[k]); });
            var extra = row.fields && typeof row.fields === 'object' ? row.fields : {};
            Object.keys(extra).forEach(function (k) {
                if (core.indexOf(k) !== -1 || /^gl2_/.test(k) || /^(message|full_message|timestamp|streams)$/.test(k)) return;
                add(k, extra[k]);
            });
        });
        return Object.keys(found).sort(function (a, b) {
            return coreRank(a) - coreRank(b) || found[b].count - found[a].count || (a < b ? -1 : 1);
        }).slice(0, 40).map(function (k) {
            var vals = found[k].values;
            return {
                name: k,
                values: Object.keys(vals).sort(function (a, b) {
                    return vals[b] - vals[a] || (a < b ? -1 : 1);
                }).slice(0, 10)
            };
        });
    }

    // Each suggestion is the full query text, because a datalist replaces the whole input.
    function buildQuerySuggestions(text, fields) {
        var s = String(text == null ? '' : text);
        var start = 0;
        var inQuote = false;
        for (var i = 0; i < s.length; i++) {
            var ch = s.charAt(i);
            if (ch === '\\') { i++; continue; }
            if (ch === '"') { inQuote = !inQuote; continue; }
            if (!inQuote && (/\s/.test(ch) || (ch === '(' && s.charAt(i - 1) !== ':'))) start = i + 1;
        }
        var head = s.slice(0, start);
        var token = s.slice(start);
        if (token === '' && head !== '') return [];
        var out = [];
        var colon = token.indexOf(':');
        if (colon === -1) {
            (fields || []).forEach(function (f) {
                if (f.name.toLowerCase().indexOf(token.toLowerCase()) === 0) out.push(head + f.name + ':');
            });
            return out.slice(0, 20);
        }
        var name = token.slice(0, colon);
        var part = token.slice(colon + 1).toLowerCase();
        (fields || []).forEach(function (f) {
            if (f.name !== name) return;
            f.values.forEach(function (v) {
                var bare = /^[A-Za-z0-9_][A-Za-z0-9_.-]*$/.test(v) && !/^(AND|OR|NOT)$/.test(v);
                var written = bare && part.charAt(0) !== '"'
                    ? v
                    : '"' + v.replace(/\\/g, '\\\\').replace(/"/g, '\\"') + '"';
                var lower = written.toLowerCase();
                if (lower.indexOf(part) === 0 && lower !== part) out.push(head + name + ':' + written);
            });
        });
        return out;
    }

    function wireQuerySuggest(inputId, listId) {
        var input = document.getElementById(inputId);
        var list = document.getElementById(listId);
        if (!input || !list) return function () {};
        var fields = [];
        var shown = '';
        function refresh() {
            var options = buildQuerySuggestions(input.value, fields);
            var key = JSON.stringify(options);
            if (key === shown) return;
            shown = key;
            list.textContent = '';
            options.forEach(function (value) {
                var opt = document.createElement('option');
                opt.value = value;
                list.appendChild(opt);
            });
        }
        input.addEventListener('input', refresh);
        input.addEventListener('focus', refresh);
        return function (rows) {
            var next = collectQueryFields(rows);
            if (next.length) fields = next;
            refresh();
        };
    }

    window.__glLogHelpers = {
        esc: esc,
        pad2: pad2,
        detectTimeZoneName: detectTimeZoneName,
        formatTsInMode: formatTsInMode,
        formatAxisTimeInMode: formatAxisTimeInMode,
        isoToDatetimeLocalInput: isoToDatetimeLocalInput,
        datetimeLocalInputToUtcIso: datetimeLocalInputToUtcIso,
        rowStableKey: rowStableKey,
        normalizePattern: normalizePattern,
        countOpenRowsInCurrentList: countOpenRowsInCurrentList,
        findMatchingPortId: findMatchingPortId,
        buildHidePatternFromRow: buildHidePatternFromRow,
        humanRangeLabel: humanRangeLabel,
        formatTermChipLabel: formatTermChipLabel,
        composeFlatQuery: composeFlatQuery,
        parseFlatQuery: parseFlatQuery,
        removeQueryPart: removeQueryPart,
        computeSeverityCounts: computeSeverityCounts,
        sevKey: sevKey,
        sevBadge: sevBadge,
        highlightMsg: highlightMsg,
        parseJsonOrAuthError: parseJsonOrAuthError,
        copyTextWithFallback: copyTextWithFallback,
        wireDropdown: wireDropdown,
        buildFieldsGrid: buildFieldsGrid,
        buildRowActions: buildRowActions,
        renderHistogramBars: renderHistogramBars,
        bindExpandableRow: bindExpandableRow,
        isSensitiveFieldKey: isSensitiveFieldKey,
        collectQueryFields: collectQueryFields,
        buildQuerySuggestions: buildQuerySuggestions,
        wireQuerySuggest: wireQuerySuggest
    };
})();
</script>
