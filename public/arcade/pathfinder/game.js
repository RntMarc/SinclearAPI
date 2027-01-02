/* Pfadfinder — JS-Schale.
 *
 * Verantwortung analog rocket-boost/gridflow:
 *   - Session-Token aus dem URL-Fragment lesen & alle 4 Min erneuern
 *   - WASM-Modul laden (mit arrayBuffer-Fallback)
 *   - Free-Play: Level-Auswahl + Fortschritt melden
 *   - Daily Challenge: Start/Fortsetzen, Zwischenstand speichern, Abschluss
 *   - Responsive HUD & Overlays
 *
 * Spiellogik, Rendering und Pointer liegen vollständig in Go (pathfinder.wasm).
 */
(function () {
    'use strict';

    var API_BASE = '/api/v2/arcade';
    var DAILY_LEVEL_COUNT = 5;
    var RENEW_EVERY_MS = 4 * 60 * 1000;
    var RENEW_BEFORE_MS = 8 * 60 * 1000;

    var ui = {
        app: document.getElementById('app'),
        stage: document.getElementById('stage'),
        hudLevel: document.getElementById('hudLevel'),
        hudFlows: document.getElementById('hudFlows'),
        hudCoverage: document.getElementById('hudCoverage'),
        hudMoves: document.getElementById('hudMoves'),
        hudProgressFill: document.getElementById('hudProgressFill'),
        metricTimer: document.getElementById('metricTimer'),
        hudTimer: document.getElementById('hudTimer'),
        btnUndo: document.getElementById('btnUndo'),
        btnReset: document.getElementById('btnReset'),
        btnHint: document.getElementById('btnHint'),
        btnMenu: document.getElementById('btnMenu'),
        btnExit: document.getElementById('btnExit'),
        overlay: document.getElementById('overlay'),
        ovTitle: document.getElementById('ovTitle'),
        ovBody: document.getElementById('ovBody'),
        ovHint: document.getElementById('ovHint'),
        debug: document.getElementById('debug')
    };

    var api = null;
    var token = readToken();
    var lastRenewAt = Date.now();
    var renewing = null;
    var debugEnabled = /(?:^|[?&])debug=1(?:&|$)/.test(location.search);

    // Spielzustand
    var mode = 'menu';          // menu | free | daily
    var freeSize = 5;
    var freeLevel = 1;
    var levelStartMs = 0;

    var progressLoaded = false;
    var progressByKey = {};     // "<size>:<level>" -> { boardSize, levelNumber, bestTimeMs, bestMoves, hintsUsed }

    var dailyAttemptId = '';
    var dailySeed = '';
    var dailyLevel = 0;
    var dailyStartedMs = 0;
    var timerId = null;
    var saveTimer = null;

    // ---- Token --------------------------------------------------------------

    function readToken() {
        try {
            var hash = location.hash.replace(/^#/, '');
            if (!hash) return '';
            return new URLSearchParams(hash).get('arcade_token') || '';
        } catch (err) {
            return '';
        }
    }

    function writeTokenToHash(value) {
        try {
            if (window.history && window.history.replaceState) {
                window.history.replaceState(null, '', '#arcade_token=' + encodeURIComponent(value));
            }
        } catch (err) { /* Komfort, kein Fehlerfall. */ }
    }

    function renewSession() {
        if (!token) return Promise.resolve();
        if (renewing) return renewing;
        renewing = fetch(API_BASE + '/session/renew', {
            method: 'POST',
            headers: { 'Authorization': 'Bearer ' + token }
        }).then(function (response) {
            if (response.status === 401) { token = ''; return null; }
            if (!response.ok) return null;
            return response.json().then(function (data) {
                if (data && typeof data.token === 'string' && data.token !== '') {
                    token = data.token;
                    lastRenewAt = Date.now();
                    writeTokenToHash(token);
                }
                return null;
            });
        }).catch(function () { return null; }).then(function () { renewing = null; }, function () { renewing = null; });
        return renewing;
    }

    function apiFetch(method, path, body) {
        var opts = { method: method, headers: {} };
        if (body) {
            opts.headers['Content-Type'] = 'application/json';
            opts.body = JSON.stringify(body);
        }
        if (token) opts.headers['Authorization'] = 'Bearer ' + token;
        return fetch(API_BASE + path, opts).then(function (response) {
            if (response.status === 401) { token = ''; }
            return response.json().catch(function () { return {}; }).then(function (data) {
                return { status: response.status, ok: response.ok, data: data };
            });
        });
    }

    // Alle Arcade-Endpunkte verpacken ihre Nutzdaten in { data: ... }.
    function unwrap(payload) {
        if (payload && typeof payload === 'object' && payload.data !== undefined) {
            return payload.data;
        }
        return payload;
    }

    // Freie Zeichenflaeche (Stage unterhalb des HUD) an Go melden, damit
    // Brett und Pointer-Mapping dieselben CSS-Pixel nutzen.
    function syncStageRect() {
        if (!api || !ui.stage) return;
        var rect = ui.stage.getBoundingClientRect();
        if (rect.width <= 0 || rect.height <= 0) return;
        var canvasEl = document.getElementById('game');
        var cRect = canvasEl.getBoundingClientRect();
        api.setStageRect(rect.left - cRect.left, rect.top - cRect.top, rect.width, rect.height);
    }

    // ---- Overlay ------------------------------------------------------------

    function showOverlay(title, bodyHtml, hint) {
        ui.ovTitle.textContent = title;
        ui.ovBody.innerHTML = bodyHtml;
        ui.ovHint.textContent = hint || '';
        ui.overlay.classList.remove('is-hidden');
    }

    function hideOverlay() {
        ui.overlay.classList.add('is-hidden');
        ui.app.classList.remove('is-hidden');
        requestAnimationFrame(syncStageRect);
    }

    function hint(text) {
        ui.ovHint.textContent = text || '';
    }

    function btn(label, kind, onClick) {
        var b = document.createElement('button');
        b.type = 'button';
        b.className = 'cta' + (kind ? ' ' + kind : '');
        b.textContent = label;
        b.addEventListener('click', onClick);
        return b;
    }

    function exitToArcade() {
        stopTimer();
        saveDailyState();
        if (window.history.length > 1) {
            window.history.back();
            setTimeout(function () {
                if (!document.hidden) {
                    location.href = '/arcade';
                }
            }, 350);
            return;
        }
        location.href = '/arcade';
    }

    // ---- Menü ---------------------------------------------------------------

    function showMenu() {
        stopTimer();
        mode = 'menu';
        ui.app.classList.add('is-hidden');
        var body = document.createElement('div');
        body.className = 'menu';
        body.appendChild(btn('Free-Play', 'cta-primary', showFreeConfig));
        body.appendChild(btn('Daily Challenge', 'cta-daily', showDailyStatus));
        body.appendChild(btn('Zurück zur Arcade', 'cta-ghost', exitToArcade));
        showOverlay('Pfadfinder', '', token ? '' : 'Ohne Spiel-Sitzung werden Fortschritt und Score nicht gespeichert.');
        ui.ovBody.innerHTML = '';
        ui.ovBody.appendChild(body);
    }

    // ---- Free-Play ----------------------------------------------------------

    function progressKey(size, level) {
        return size + ':' + level;
    }

    function storeProgressEntry(entry) {
        if (!entry || typeof entry.boardSize !== 'number' || typeof entry.levelNumber !== 'number') {
            return;
        }
        progressByKey[progressKey(entry.boardSize, entry.levelNumber)] = entry;
    }

    function loadProgress() {
        if (!token) return Promise.resolve();
        return apiFetch('GET', '/progress').then(function (res) {
            if (!res.ok) return;
            var payload = unwrap(res.data);
            var levels = payload && Array.isArray(payload.levels) ? payload.levels : [];
            progressByKey = {};
            levels.forEach(storeProgressEntry);
            progressLoaded = true;
        }).catch(function () { /* Best-effort Anzeige */ });
    }

    function countSolvedForSize(size) {
        var prefix = size + ':';
        var count = 0;
        Object.keys(progressByKey).forEach(function (k) {
            if (k.indexOf(prefix) === 0) count++;
        });
        return count;
    }

    function formatBestStats(entry) {
        var parts = ['Gelöst', formatMs(entry.bestTimeMs)];
        if (typeof entry.bestMoves === 'number') {
            parts.push(entry.bestMoves + ' ' + (entry.bestMoves === 1 ? 'Zug' : 'Züge'));
        }
        if (typeof entry.hintsUsed === 'number' && entry.hintsUsed > 0) {
            parts.push(entry.hintsUsed + ' ' + (entry.hintsUsed === 1 ? 'Hinweis' : 'Hinweise'));
        }
        return parts.join(' · ');
    }

    function showFreeConfig() {
        var body = document.createElement('div');
        body.className = 'config';

        var sizeSummary = div('', 'size-summary');
        var statusBox = div('', 'level-status');

        function refreshLevelStatus() {
            if (!token) {
                sizeSummary.classList.add('is-hidden');
                statusBox.classList.add('is-hidden');
                return;
            }
            sizeSummary.classList.remove('is-hidden');
            statusBox.classList.remove('is-hidden');

            var solvedCount = countSolvedForSize(freeSize);
            if (!progressLoaded) {
                sizeSummary.textContent = 'Lade Fortschritt …';
            } else if (solvedCount > 0) {
                sizeSummary.textContent = freeSize + '×' + freeSize + ': ' + solvedCount + ' Level gelöst';
            } else {
                sizeSummary.textContent = freeSize + '×' + freeSize + ': noch kein Level gelöst';
            }

            var entry = progressByKey[progressKey(freeSize, freeLevel)];
            if (entry) {
                statusBox.textContent = formatBestStats(entry);
                statusBox.classList.add('is-solved');
            } else {
                statusBox.textContent = progressLoaded ? 'Noch nicht gelöst' : '—';
                statusBox.classList.remove('is-solved');
            }
        }

        var sizeRow = document.createElement('div');
        sizeRow.className = 'seg';
        [5, 7, 9].forEach(function (s) {
            var b = document.createElement('button');
            b.type = 'button';
            b.className = 'seg-btn' + (s === freeSize ? ' is-active' : '');
            b.textContent = s + '×' + s;
            b.addEventListener('click', function () {
                freeSize = s;
                Array.prototype.forEach.call(sizeRow.querySelectorAll('.seg-btn'), function (x) {
                    x.classList.toggle('is-active', x.textContent === (s + '×' + s));
                });
                refreshLevelStatus();
            });
            sizeRow.appendChild(b);
        });

        var levelRow = document.createElement('div');
        levelRow.className = 'level-row';
        var minus = document.createElement('button');
        minus.type = 'button';
        minus.className = 'ctrl-btn';
        minus.textContent = '−';
        minus.addEventListener('click', function () {
            if (freeLevel > 1) {
                freeLevel--;
                label.textContent = 'Level ' + freeLevel;
                refreshLevelStatus();
            }
        });
        var label = document.createElement('span');
        label.className = 'level-label';
        label.textContent = 'Level ' + freeLevel;
        var plus = document.createElement('button');
        plus.type = 'button';
        plus.className = 'ctrl-btn';
        plus.textContent = '+';
        plus.addEventListener('click', function () {
            freeLevel++;
            label.textContent = 'Level ' + freeLevel;
            refreshLevelStatus();
        });

        levelRow.appendChild(minus);
        levelRow.appendChild(label);
        levelRow.appendChild(plus);

        body.appendChild(sizeRow);
        body.appendChild(sizeSummary);
        body.appendChild(levelRow);
        body.appendChild(statusBox);
        body.appendChild(btn('Starten', 'cta-primary', startFree));
        body.appendChild(btn('Zurück', 'cta-ghost', showMenu));

        showOverlay('Free-Play', '');
        ui.ovBody.innerHTML = '';
        ui.ovBody.appendChild(body);
        refreshLevelStatus();

        if (token) {
            loadProgress().then(function () {
                if (statusBox.isConnected) refreshLevelStatus();
            });
        }
    }

    function startFree() {
        if (!api || api.freeStart(freeSize, freeLevel) !== 1) {
            hint('Level konnte nicht erzeugt werden.');
            return;
        }
        mode = 'free';
        levelStartMs = Date.now();
        ui.metricTimer.hidden = false;
        ui.btnHint.classList.remove('is-hidden');
        ui.hudLevel.textContent = freeSize + '×' + freeSize + ' · Level ' + freeLevel;
        hideOverlay();
        startTimer();
    }

    // ---- Daily Challenge ----------------------------------------------------

    function showDailyStatus() {
        if (!token) {
            showOverlay('Daily Challenge', '', '');
            var b = document.createElement('div');
            b.className = 'menu';
            b.appendChild(btn('Zurück', 'cta-ghost', showMenu));
            ui.ovBody.innerHTML = '';
            ui.ovBody.appendChild(b);
            ui.ovHint.textContent = 'Für die Daily Challenge bitte über die Beyond-App starten.';
            return;
        }

        apiFetch('GET', '/daily').then(function (res) {
            if (!res.ok && res.status !== 200) {
                showOverlay('Daily Challenge', '', '');
                var b = document.createElement('div');
                b.className = 'menu';
                b.appendChild(btn('Zurück', 'cta-ghost', showMenu));
                ui.ovBody.innerHTML = '';
                ui.ovBody.appendChild(b);
                ui.ovHint.textContent = 'Status konnte nicht geladen werden.';
                return;
            }
            renderDailyStatus(unwrap(res.data));
        });
    }

    function renderDailyStatus(d) {
        var status = d && d.status;
        var body = document.createElement('div');
        body.className = 'menu';

        if (status === 'completed') {
            body.appendChild(div('Heute geschafft!', 'menu-title'));
            body.appendChild(div(formatMs(d.durationMs), 'menu-meta'));
        } else if (status === 'in_progress') {
            body.appendChild(div('Läuft noch', 'menu-title'));
            body.appendChild(div('Du kannst deinen Versuch fortsetzen. Die Zeit läuft weiter.', 'menu-meta'));
            body.appendChild(btn('Fortsetzen', 'cta-daily', startDaily));
        } else {
            body.appendChild(div('Tägliche Challenge', 'menu-title'));
            body.appendChild(div('5 Level (2× 5×5, 2× 7×7, 1× 9×9). Genau ein Versuch pro Tag – die Zeit läuft ab Start.', 'menu-meta'));
            body.appendChild(btn('Starten', 'cta-daily', startDaily));
        }

        body.appendChild(btn('Zurück', 'cta-ghost', showMenu));
        showOverlay('Daily Challenge', '');
        ui.ovBody.innerHTML = '';
        ui.ovBody.appendChild(body);
        ui.ovHint.textContent = '';
    }

    function startDaily() {
        apiFetch('POST', '/daily/start').then(function (res) {
            if (!res.ok) {
                var err = res.data && res.data.error;
                var msg = err === 'daily_already_completed'
                    ? 'Du hast die heutige Challenge bereits abgeschlossen.'
                    : 'Die Challenge konnte nicht gestartet werden.';
                showOverlay('Daily Challenge', '');
                var b = document.createElement('div');
                b.className = 'menu';
                b.appendChild(div(msg, 'menu-meta'));
                b.appendChild(btn('Zurück', 'cta-ghost', showMenu));
                ui.ovBody.innerHTML = '';
                ui.ovBody.appendChild(b);
                return;
            }
            beginDaily(unwrap(res.data));
        });
    }

    function beginDaily(d) {
        if (!d || !d.attemptId || !d.seed) {
            showOverlay('Daily Challenge', '');
            var b = document.createElement('div');
            b.className = 'menu';
            b.appendChild(div('Challenge-Antwort war unvollständig.', 'menu-meta'));
            b.appendChild(btn('Zurück', 'cta-ghost', showMenu));
            ui.ovBody.innerHTML = '';
            ui.ovBody.appendChild(b);
            return;
        }
        dailyAttemptId = d.attemptId;
        dailySeed = d.seed;
        dailyStartedMs = d.startedAt ? Date.parse(d.startedAt) : Date.now();
        dailyLevel = 0;

        var state = d.state || { levelIndex: 0, segs: [] };
        dailyLevel = (typeof state.levelIndex === 'number')
            ? Math.min(Math.max(0, state.levelIndex), DAILY_LEVEL_COUNT - 1)
            : 0;

        if (!api || api.dailyStart(dailySeed, dailyLevel) !== 1) {
            hint('Level konnte nicht erzeugt werden.');
            return;
        }
        if (state.segs && state.segs.length > 0 && state.levelIndex === dailyLevel) {
            api.restoreState(JSON.stringify(state));
        }

        mode = 'daily';
        ui.metricTimer.hidden = false;
        ui.btnHint.classList.add('is-hidden');
        ui.hudLevel.textContent = 'Daily ' + (dailyLevel + 1) + '/' + DAILY_LEVEL_COUNT;
        hideOverlay();
        startTimer();
    }

    function saveDailyState() {
        if (mode !== 'daily' || !dailyAttemptId || !api) return;
        var state = api.exportState();
        if (!state || state === '{}') return;
        apiFetch('PUT', '/daily/state', { attemptId: dailyAttemptId, state: JSON.parse(state) });
    }

    function scheduleSave() {
        if (saveTimer) clearTimeout(saveTimer);
        saveTimer = setTimeout(saveDailyState, 800);
    }

    function completeDaily() {
        stopTimer();
        apiFetch('POST', '/daily/complete', { attemptId: dailyAttemptId }).then(function (res) {
            if (!res.ok) {
                showOverlay('Tägliche Challenge', '');
                var b = document.createElement('div');
                b.className = 'menu';
                b.appendChild(div('Abschluss fehlgeschlagen.', 'menu-meta'));
                b.appendChild(btn('Zurück', 'cta-ghost', showMenu));
                ui.ovBody.innerHTML = '';
                ui.ovBody.appendChild(b);
                return;
            }
            var d = unwrap(res.data) || {};
            var body = document.createElement('div');
            body.className = 'menu';
            body.appendChild(div('Challenge geschafft!', 'menu-title'));
            body.appendChild(div(formatMs(d.durationMs), 'menu-meta'));
            if (typeof d.rank === 'number') {
                body.appendChild(div('Platz #' + d.rank + ' von heute', 'menu-meta'));
            }
            body.appendChild(btn('Zum Menü', 'cta-primary', showMenu));
            showOverlay('Tägliche Challenge', '');
            ui.ovBody.innerHTML = '';
            ui.ovBody.appendChild(body);
        });
    }

    // ---- HUD / Timer --------------------------------------------------------

    function startTimer() {
        stopTimer();
        tickTimer();
        timerId = setInterval(tickTimer, 1000);
    }

    function stopTimer() {
        if (timerId) { clearInterval(timerId); timerId = null; }
        if (saveTimer) { clearTimeout(saveTimer); saveTimer = null; }
    }

    function tickTimer() {
        var startMs = mode === 'daily' ? dailyStartedMs : (mode === 'free' ? levelStartMs : 0);
        if (!startMs) return;
        ui.hudTimer.textContent = formatMs(Math.max(0, Date.now() - startMs));
    }

    function formatMs(ms) {
        var total = Math.max(0, Math.round(Number(ms) || 0));
        var s = Math.floor(total / 1000);
        var m = Math.floor(s / 60);
        var r = s % 60;
        return m + ':' + (r < 10 ? '0' : '') + r;
    }

    function div(text, cls) {
        var d = document.createElement('div');
        if (cls) d.className = cls;
        d.textContent = text;
        return d;
    }

    // ---- WASM-Loader --------------------------------------------------------

    function instantiateFromBytes(go) {
        return fetch('pathfinder.wasm', { cache: 'no-cache' }).then(function (response) {
            if (!response.ok) throw new Error('HTTP ' + response.status);
            return response.arrayBuffer().then(function (bytes) {
                return WebAssembly.instantiate(bytes, go.importObject).then(function (res) {
                    return res.instance;
                });
            });
        });
    }

    function loadWasm(go) {
        return fetch('pathfinder.wasm', { cache: 'no-cache' }).then(function (response) {
            if (!response.ok) throw new Error('HTTP ' + response.status);
            if (typeof WebAssembly.instantiateStreaming !== 'function') {
                return instantiateFromBytes(go);
            }
            try {
                return WebAssembly.instantiateStreaming(response, go.importObject)
                    .then(function (res) { return res.instance; })
                    .catch(function () { return instantiateFromBytes(go); });
            } catch (err) {
                return instantiateFromBytes(go);
            }
        });
    }

    function waitForRuntime() {
        return new Promise(function (resolve, reject) {
            var started = performance.now();
            (function check() {
                if (window.pathfinder) { resolve(window.pathfinder); return; }
                if (performance.now() - started > 5000) {
                    reject(new Error('Go-Runtime hat sich nicht initialisiert.'));
                    return;
                }
                setTimeout(check, 16);
            })();
        });
    }

    function boot() {
        if (typeof Go === 'undefined') { bootError('Die Go-Laufzeit (wasm_exec.js) fehlt.'); return; }
        if (typeof WebAssembly === 'undefined') { bootError('WebAssembly wird nicht unterstützt.'); return; }

        var go;
        try { go = new Go(); } catch (err) { bootError('Go-Laufzeit konnte nicht initialisiert werden.'); return; }

        loadWasm(go).then(function (instance) {
            var run = go.run(instance);
            if (run && typeof run.catch === 'function') {
                run.catch(function (err) { console.error('go.run:', err); });
            }
            return waitForRuntime();
        }).then(function (runtime) {
            api = runtime;
            showMenu();
        }).catch(function (err) {
            console.error(err);
            bootError('Das Spiel konnte nicht geladen werden.');
        });
    }

    function bootError(msg) {
        showOverlay('Pfadfinder', '', '');
        ui.ovBody.innerHTML = '';
        ui.ovBody.appendChild(div(msg, 'menu-meta'));
        var b = document.createElement('div');
        b.className = 'menu';
        b.appendChild(btn('Neu laden', 'cta-primary', function () { location.reload(); }));
        ui.ovBody.appendChild(b);
    }

    // ---- Bridge Go -> JS ----------------------------------------------------

    window.pathfinderShell = {
        onHud: function (flows, total, coverage, moves, canUndo, canReset) {
            ui.hudFlows.textContent = flows + '/' + total;
            ui.hudCoverage.textContent = coverage + ' %';
            ui.hudMoves.textContent = String(moves);
            if (ui.hudProgressFill) {
                var pct = Math.max(0, Math.min(100, Number(coverage) || 0));
                ui.hudProgressFill.style.width = pct + '%';
                ui.hudProgressFill.classList.toggle('is-full', pct >= 100);
            }
            if (typeof canUndo === 'boolean') {
                ui.btnUndo.disabled = !canUndo;
            }
            if (typeof canReset === 'boolean') {
                ui.btnReset.disabled = !canReset;
            }
            if (mode === 'daily') scheduleSave();
        },
        onLevelComplete: function (index, moves, hintsUsed) {
            if (mode === 'free') {
                var timeMs = Math.max(0, Date.now() - levelStartMs);
                var finishedSize = freeSize;
                var finishedLevel = freeLevel;
                var prev = progressByKey[progressKey(finishedSize, finishedLevel)];
                if (token) {
                    apiFetch('PUT', '/progress/levels/' + finishedSize + '/' + finishedLevel, {
                        timeMs: timeMs,
                        moves: moves,
                        hintsUsed: hintsUsed
                    }).then(function (res) {
                        if (res.ok) {
                            storeProgressEntry(unwrap(res.data));
                            progressLoaded = true;
                        }
                    });
                }
                showFreeComplete(timeMs, moves, prev);
            } else if (mode === 'daily') {
                if (index >= DAILY_LEVEL_COUNT - 1) {
                    saveDailyState();
                    completeDaily();
                } else {
                    var next = index + 1;
                    // Nicht waehrend des Go->JS-Callbacks wieder in Go rufen.
                    setTimeout(function () {
                        dailyLevel = next;
                        if (api) api.dailyStart(dailySeed, next);
                        ui.hudLevel.textContent = 'Daily ' + (next + 1) + '/' + DAILY_LEVEL_COUNT;
                        saveDailyState();
                    }, 0);
                }
            }
        }
    };

    function showFreeComplete(timeMs, moves, prevEntry) {
        stopTimer();
        var body = document.createElement('div');
        body.className = 'menu';
        body.appendChild(div('Geschafft!', 'menu-title'));
        body.appendChild(div(formatMs(timeMs) + ' · ' + moves + ' ' + (moves === 1 ? 'Zug' : 'Züge'), 'menu-meta'));
        if (prevEntry && typeof prevEntry.bestTimeMs === 'number') {
            var bestText = timeMs < prevEntry.bestTimeMs
                ? 'Neue Bestzeit! (Vorher ' + formatMs(prevEntry.bestTimeMs) + ')'
                : 'Bestzeit: ' + formatMs(prevEntry.bestTimeMs);
            body.appendChild(div(bestText, 'level-status' + (timeMs < prevEntry.bestTimeMs ? ' is-solved' : '')));
        }
        body.appendChild(btn('Nächstes Level', 'cta-primary', function () {
            freeLevel++;
            startFree();
        }));
        body.appendChild(btn('Zum Menü', 'cta-ghost', showMenu));
        showOverlay('Level abgeschlossen', '');
        ui.ovBody.innerHTML = '';
        ui.ovBody.appendChild(body);
    }

    // ---- UI-Events ----------------------------------------------------------

    ui.btnUndo.addEventListener('click', function () { if (api) api.undo(); });
    ui.btnReset.addEventListener('click', function () { if (api) api.reset(); });
    ui.btnHint.addEventListener('click', function () { if (api) api.hint(); });
    ui.btnMenu.addEventListener('click', function () {
        saveDailyState();
        showMenu();
    });
    if (ui.btnExit) {
        ui.btnExit.addEventListener('click', exitToArcade);
    }

    if (typeof ResizeObserver === 'function' && ui.stage) {
        var ro = new ResizeObserver(function () { syncStageRect(); });
        ro.observe(ui.stage);
    }
    window.addEventListener('resize', syncStageRect);

    document.addEventListener('visibilitychange', function () {
        if (document.hidden) return;
        if (token && Date.now() - lastRenewAt >= RENEW_BEFORE_MS) renewSession();
    });

    setInterval(function () {
        if (document.hidden || !token) return;
        if (Date.now() - lastRenewAt >= RENEW_EVERY_MS) renewSession();
    }, 30 * 1000);

    showOverlay('Pfadfinder', '', 'Lädt …');
    ui.ovBody.innerHTML = '';
    boot();
})();
