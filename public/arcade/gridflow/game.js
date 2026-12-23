/* Gridflow — JS-Schale.
 *
 * Verantwortung analog rocket-boost:
 *   - Session-Token aus dem URL-Fragment lesen & alle 4 Min erneuern (wichtig für lange Runs!)
 *   - WASM-Modul laden (mit arrayBuffer-Fallback)
 *   - Score + Metadaten an /api/v2/arcade/scores senden
 *   - Responsive HUD, Werkzeug-Dock, Kreuzungs-Inspektor & Wellen-Draft steuern
 *
 * Simulation, Rendering und Spielfeld-Pointer liegen vollständig in Go (gridflow.wasm).
 */
(function () {
    'use strict';

    var API_BASE = '/api/v2/arcade';
    var RENEW_EVERY_MS = 4 * 60 * 1000;
    var RENEW_BEFORE_SCORE_MS = 8 * 60 * 1000;
    var RENEW_TICK_MS = 30 * 1000;

    var DRAFT_ICONS = {
        road: '┼',
        lane: '║',
        oneway: '»',
        light: '●',
        roundabout: '◎',
        turbo: '◉',
        overpass: '╬'
    };

    var ui = {
        app: document.getElementById('app'),
        stage: document.getElementById('stage'),
        dock: document.querySelector('.hud-dock'),
        overlay: document.getElementById('overlay'),
        title: document.getElementById('overlayTitle'),
        text: document.getElementById('overlayText'),
        result: document.getElementById('overlayScore'),
        meta: document.getElementById('overlayMeta'),
        button: document.getElementById('overlayBtn'),
        hint: document.getElementById('overlayHint'),
        draftOverlay: document.getElementById('draftOverlay'),
        draftTitle: document.getElementById('draftTitle'),
        draftSub: document.getElementById('draftSub'),
        draftCards: document.getElementById('draftCards'),
        hudScore: document.getElementById('hudScore'),
        hudWave: document.getElementById('hudWave'),
        hudWaveProg: document.getElementById('hudWaveProg'),
        hudGrid: document.getElementById('hudGrid'),
        hudTheme: document.getElementById('hudTheme'),
        hudFlowPct: document.getElementById('hudFlowPct'),
        hudFlowFill: document.getElementById('hudFlowFill'),
        banner: document.getElementById('banner'),
        pauseBadge: document.getElementById('pauseBadge'),
        btnSpeed1: document.getElementById('btnSpeed1'),
        btnSpeed2: document.getElementById('btnSpeed2'),
        btnPause: document.getElementById('btnPause'),
        invRoad: document.getElementById('invRoad'),
        invLane: document.getElementById('invLane'),
        invOneWay: document.getElementById('invOneWay'),
        invLight: document.getElementById('invLight'),
        invRb: document.getElementById('invRb'),
        invTurbo: document.getElementById('invTurbo'),
        invOverpass: document.getElementById('invOverpass'),
        inspector: document.getElementById('inspectorSection'),
        inspectorTitle: document.getElementById('inspectorTitle'),
        inspectorActions: document.getElementById('inspectorActions'),
        btnCloseInspector: document.getElementById('btnCloseInspector'),
        debug: document.getElementById('debug')
    };

    var toolBtns = Array.prototype.slice.call(document.querySelectorAll('.tool-btn'));

    var state = 'boot';
    var api = null;
    var isPaused = false;
    var activeTool = 'road';
    var inv = { roads: 0, lanes: 0, oneways: 0, lights: 0, rb: 0, turbo: 0, overpass: 0 };
    var lastSel = null;

    var token = readToken();
    var lastRenewAt = Date.now();
    var renewing = null;
    var activeSubmits = 0;
    var runSeq = 0;
    var loadMs = 0;
    var debugEnabled = /(?:^|[?&])debug=1(?:&|$)/.test(location.search);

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
        } catch (err) {
            /* Komfort-Update, kein Fehlerfall. */
        }
    }

    function syncStageRect() {
        if (!api || !ui.stage) return;
        var rect = ui.stage.getBoundingClientRect();
        if (rect.width > 0 && rect.height > 0) {
            api.setStageRect(rect.left, rect.top, rect.width, rect.height);
        }
    }

    function showOverlay(opts) {
        ui.overlay.classList.remove('is-hidden');
        ui.draftOverlay.hidden = true;
        ui.title.textContent = opts.title || 'Gridflow';
        ui.text.textContent = opts.text || '';
        ui.text.hidden = !opts.text;

        if (opts.result === null || opts.result === undefined) {
            ui.result.hidden = true;
            ui.result.textContent = '';
        } else {
            ui.result.hidden = false;
            ui.result.textContent = String(opts.result);
        }

        if (opts.meta) {
            ui.meta.hidden = false;
            ui.meta.textContent = opts.meta;
        } else {
            ui.meta.hidden = true;
            ui.meta.textContent = '';
        }

        ui.button.hidden = !opts.button;
        ui.button.textContent = opts.button || '';
        ui.hint.textContent = opts.hint || '';
        state = opts.state;
    }

    function hideOverlay() {
        ui.overlay.classList.add('is-hidden');
        ui.app.classList.remove('is-hidden');
        requestAnimationFrame(syncStageRect);
    }

    function showBoot() {
        ui.app.classList.add('is-hidden');
        showOverlay({ state: 'boot', title: 'Gridflow', text: 'Lädt …' });
    }

    function showIdle() {
        var hint = token ? '' : 'Ohne Spiel-Sitzung wird der Score nicht gespeichert.';
        showOverlay({
            state: 'idle',
            title: 'Gridflow',
            text: 'Verbinde die Rand-Portale, baue Ampeln, Kreisverkehre & Brücken und halte den Verkehrsfluss am Laufen.',
            button: 'Start',
            hint: hint
        });
    }

    function showError(message) {
        showOverlay({
            state: 'error',
            title: 'Spiel konnte nicht starten',
            text: message,
            button: 'Neu laden'
        });
    }

    function setPaused(next) {
        if (!api || state !== 'running') return;
        isPaused = !!next;
        api.pause(isPaused);
        ui.btnPause.textContent = isPaused ? 'Weiter' : 'Pause';
        ui.btnPause.classList.toggle('is-paused', isPaused);
        ui.pauseBadge.hidden = !isPaused;
    }

    function setSpeed(mult) {
        if (!api) return;
        api.setSpeed(mult);
        ui.btnSpeed1.classList.toggle('is-active', mult === 1);
        ui.btnSpeed2.classList.toggle('is-active', mult === 2);
    }

    function setTool(name) {
        activeTool = name;
        toolBtns.forEach(function (btn) {
            btn.classList.toggle('is-active', btn.getAttribute('data-tool') === name);
        });
        if (api) api.setTool(name);
    }

    function startGame() {
        if (!api) return;
        hideOverlay();
        ui.draftOverlay.hidden = true;
        state = 'running';
        isPaused = false;
        ui.btnPause.textContent = 'Pause';
        ui.btnPause.classList.remove('is-paused');
        ui.pauseBadge.hidden = true;
        setSpeed(1);
        setTool('road');
        if (debugEnabled) api.setDebug(true);
        api.start();
        requestAnimationFrame(syncStageRect);
    }

    // --- Kreuzungs- & Kachel-Inspektor ---

    function renderInspector() {
        if (!lastSel || !lastSel.hasSel) {
            ui.inspector.hidden = true;
            ui.dock.classList.remove('has-inspector');
            requestAnimationFrame(syncStageRect);
            return;
        }

        ui.inspector.hidden = false;
        ui.dock.classList.add('has-inspector');
        ui.inspectorActions.innerHTML = '';

        var s = lastSel;
        if (s.isIntersection) {
            ui.inspectorTitle.textContent = s.isFourWay ? '4er-Kreuzung' : '3er-Kreuzung';
            addInspBtn('Ungeregelt', '', s.junction === 0, false, false, function () {
                api.setJunction(0);
            });
            addInspBtn('Ampel (2-Ph)', s.junction === 1 || s.junction === 2 ? 'aktiv' : String(inv.lights),
                s.junction === 1, s.junction !== 1 && s.junction !== 2 && inv.lights <= 0, false, function () {
                    api.setJunction(1);
                });
            addInspBtn('Ampel + Links', s.junction === 1 || s.junction === 2 ? 'frei' : String(inv.lights),
                s.junction === 2, s.junction !== 1 && s.junction !== 2 && inv.lights <= 0, false, function () {
                    api.setJunction(2);
                });
            if (s.junction === 1 || s.junction === 2) {
                addInspBtn('Phase schalten', '↻', false, false, false, function () {
                    api.switchLight();
                });
            }
            addInspBtn('Kreisverkehr', String(inv.rb), s.junction === 3, s.junction !== 3 && inv.rb <= 0, false, function () {
                api.setJunction(3);
            });
            if (inv.turbo > 0 || s.junction === 4) {
                addInspBtn('Turbo-Kreisel', String(inv.turbo), s.junction === 4, s.junction !== 4 && inv.turbo <= 0, false, function () {
                    api.setJunction(4);
                });
            }
            if (s.isFourWay) {
                addInspBtn('Überführung', String(inv.overpass), s.junction === 5, s.junction !== 5 && inv.overpass <= 0, false, function () {
                    api.setJunction(5);
                });
            }
        } else {
            ui.inspectorTitle.textContent = s.isPortal ? 'Rand-Portal' : 'Straßenabschnitt';
        }

        // Spur-Ausbau & Einbahnstraße
        if (!s.oneWay && s.lanes < 2) {
            addInspBtn('Auf 2-Spur', String(inv.lanes), false, inv.lanes <= 0, false, function () {
                api.upgradeSelectedLane();
            });
        }
        if (s.isStraight && !s.isPortal) {
            if (s.oneWay) {
                addInspBtn('Richtung drehen', '⇄', true, false, false, function () {
                    api.toggleSelectedOneWay();
                });
                addInspBtn('Einbahn aufheben', '↩', false, false, false, function () {
                    api.clearSelectedOneWay();
                });
            } else {
                addInspBtn('Einbahnstraße', String(inv.oneways), false, inv.oneways <= 0, false, function () {
                    api.toggleSelectedOneWay();
                });
            }
        }
        if (!s.isPortal) {
            addInspBtn('Abriss', '✕', false, false, true, function () {
                api.demolishSelected();
            });
        }

        requestAnimationFrame(syncStageRect);
    }

    function addInspBtn(label, badge, active, disabled, warn, onClick) {
        var btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'insp-btn' + (active ? ' is-active' : '') + (warn ? ' is-warn' : '');
        btn.disabled = !!disabled;

        var spanLabel = document.createElement('span');
        spanLabel.textContent = label;
        btn.appendChild(spanLabel);

        if (badge) {
            var spanBadge = document.createElement('span');
            spanBadge.className = 'insp-badge';
            spanBadge.textContent = badge;
            btn.appendChild(spanBadge);
        }

        btn.addEventListener('click', function () {
            if (!btn.disabled && api) onClick();
        });
        ui.inspectorActions.appendChild(btn);
    }

    // --- Session & Score API ---

    function renewSession() {
        if (!token) return Promise.resolve();
        if (renewing) return renewing;

        renewing = fetch(API_BASE + '/session/renew', {
            method: 'POST',
            headers: { 'Authorization': 'Bearer ' + token }
        }).then(function (response) {
            if (response.status === 401) {
                token = '';
                return null;
            }
            if (!response.ok) return null;
            return response.json().then(function (data) {
                if (data && typeof data.token === 'string' && data.token !== '') {
                    token = data.token;
                    lastRenewAt = Date.now();
                    writeTokenToHash(token);
                }
                return null;
            });
        }).catch(function () {
            return null;
        }).then(function () {
            renewing = null;
        }, function () {
            renewing = null;
        });

        return renewing;
    }

    function submitScore(score, meta, seq) {
        if (!token) return;
        activeSubmits++;

        var prepare = Promise.resolve();
        if (Date.now() - lastRenewAt > RENEW_BEFORE_SCORE_MS) {
            prepare = renewSession();
        }

        prepare.then(function () {
            if (!token) {
                if (seq === runSeq) {
                    ui.hint.textContent = 'Sitzung abgelaufen – bitte Spiel neu aus Beyond starten.';
                }
                return null;
            }
            return fetch(API_BASE + '/scores', {
                method: 'POST',
                headers: {
                    'Authorization': 'Bearer ' + token,
                    'Content-Type': 'application/json'
                },
                body: JSON.stringify({ score: score, meta: meta })
            }).then(function (response) {
                if (response.status === 401) {
                    token = '';
                    if (seq === runSeq) {
                        ui.hint.textContent = 'Sitzung abgelaufen – bitte Spiel neu aus Beyond starten.';
                    }
                    return null;
                }
                if (!response.ok) {
                    if (seq === runSeq) {
                        ui.hint.textContent = 'Score konnte nicht gespeichert werden (' + response.status + ').';
                    }
                    return null;
                }
                return response.json().then(function (data) {
                    if (seq !== runSeq) return null;
                    if (data && data.isPersonalBest) {
                        ui.hint.textContent = 'Neuer Rekord!';
                    } else if (data && typeof data.bestScore === 'number') {
                        ui.hint.textContent = 'Rekord: ' + data.bestScore;
                    } else {
                        ui.hint.textContent = 'Score gespeichert.';
                    }
                    return null;
                });
            });
        }).catch(function () {
            if (seq === runSeq) {
                ui.hint.textContent = 'Keine Verbindung – Score nicht gespeichert.';
            }
        }).then(function () {
            activeSubmits--;
        });
    }

    function handleRunEnd(score, durationMs, wave, delivered, gridSize, peakVehicles) {
        runSeq++;
        var seq = runSeq;
        var safeScore = Math.max(0, Math.round(Number(score) || 0));
        var meta = {
            durationMs: Math.max(0, Math.round(Number(durationMs) || 0)),
            wave: Math.max(1, Math.round(Number(wave) || 1)),
            delivered: Math.max(0, Math.round(Number(delivered) || 0)),
            gridSize: Math.max(5, Math.round(Number(gridSize) || 5)),
            peakVehicles: Math.max(0, Math.round(Number(peakVehicles) || 0))
        };

        var metaText = 'Welle ' + meta.wave + ' · ' + meta.delivered + ' Fahrzeuge · ' + meta.gridSize + '×' + meta.gridSize;
        showOverlay({
            state: 'dead',
            title: 'Verkehrskollaps',
            result: safeScore,
            meta: metaText,
            button: 'Nochmal',
            hint: token ? 'Score wird gespeichert …' : 'Score nicht gespeichert (keine Sitzung).'
        });

        if (token) {
            submitScore(safeScore, meta, seq);
        }
    }

    // --- WASM-Loader (mit arrayBuffer-Fallback) ---

    function instantiateFromBytes(go) {
        return fetch('gridflow.wasm', { cache: 'no-cache' }).then(function (response) {
            if (!response.ok) throw new Error('HTTP ' + response.status);
            return response.arrayBuffer().then(function (bytes) {
                return WebAssembly.instantiate(bytes, go.importObject).then(function (res) {
                    return res.instance;
                });
            });
        });
    }

    function loadWasm(go) {
        return fetch('gridflow.wasm', { cache: 'no-cache' }).then(function (response) {
            if (!response.ok) throw new Error('HTTP ' + response.status);
            if (typeof WebAssembly.instantiateStreaming !== 'function') {
                return instantiateFromBytes(go);
            }
            var streaming;
            try {
                streaming = WebAssembly.instantiateStreaming(response, go.importObject);
            } catch (err) {
                return instantiateFromBytes(go);
            }
            return streaming.then(function (res) {
                return res.instance;
            }).catch(function () {
                return instantiateFromBytes(go);
            });
        });
    }

    function waitForRuntime() {
        return new Promise(function (resolve, reject) {
            var started = performance.now();
            (function check() {
                if (window.gridflow) {
                    resolve(window.gridflow);
                    return;
                }
                if (performance.now() - started > 5000) {
                    reject(new Error('Go-Runtime hat sich nicht initialisiert.'));
                    return;
                }
                setTimeout(check, 16);
            })();
        });
    }

    function boot() {
        if (typeof Go === 'undefined') {
            showError('Die Go-Laufzeit (wasm_exec.js) fehlt.');
            return;
        }
        if (typeof WebAssembly === 'undefined') {
            showError('WebAssembly wird von diesem Browser nicht unterstützt.');
            return;
        }

        var startedAt = performance.now();
        var go;
        try {
            go = new Go();
        } catch (err) {
            console.error(err);
            showError('Die Go-Laufzeit konnte nicht initialisiert werden.');
            return;
        }

        loadWasm(go).then(function (instance) {
            loadMs = performance.now() - startedAt;
            var run = go.run(instance);
            if (run && typeof run.catch === 'function') {
                run.catch(function (err) {
                    console.error('go.run:', err);
                });
            }
            return waitForRuntime();
        }).then(function (runtime) {
            api = runtime;
            if (debugEnabled) {
                api.setDebug(true);
                ui.debug.hidden = false;
            }
            showIdle();
        }).catch(function (err) {
            console.error(err);
            showError('Das Spiel konnte nicht geladen werden. Bitte Verbindung prüfen und neu laden.');
        });
    }

    // --- Bridge Go -> JS ---

    window.gridflowShell = {
        onState: function (name) {
            state = name;
            if (name === 'running') {
                ui.draftOverlay.hidden = true;
                hideOverlay();
            }
        },
        onHud: function (
            score, wave, waveDel, waveTarget, flow, flowDelta,
            gridSize, themeLabel, bannerText,
            r, ln, ow, lt, rb, tb, ov
        ) {
            ui.hudScore.textContent = String(score);
            ui.hudWave.textContent = String(wave);
            ui.hudWaveProg.textContent = waveDel + ' / ' + waveTarget;
            ui.hudGrid.textContent = gridSize + '×' + gridSize;
            ui.hudTheme.textContent = themeLabel;

            var f = Math.max(0, Math.min(100, Number(flow) || 0));
            ui.hudFlowPct.textContent = Math.round(f) + ' %';
            ui.hudFlowFill.style.width = f.toFixed(1) + '%';
            ui.hudFlowFill.classList.toggle('is-warn', f <= 55 && f > 25);
            ui.hudFlowFill.classList.toggle('is-crit', f <= 25);
            ui.hudFlowPct.style.color = f <= 25 ? '#f87171' : (f <= 55 ? '#fbbf24' : '#34d399');

            if (bannerText) {
                ui.banner.hidden = false;
                ui.banner.textContent = bannerText;
            } else {
                ui.banner.hidden = true;
            }

            var invChanged = (inv.roads !== r || inv.lanes !== ln || inv.oneways !== ow ||
                inv.lights !== lt || inv.rb !== rb || inv.turbo !== tb || inv.overpass !== ov);
            inv = { roads: r, lanes: ln, oneways: ow, lights: lt, rb: rb, turbo: tb, overpass: ov };

            ui.invRoad.textContent = String(r);
            ui.invLane.textContent = String(ln);
            ui.invOneWay.textContent = String(ow);
            ui.invLight.textContent = String(lt);
            ui.invRb.textContent = String(rb);
            ui.invTurbo.textContent = String(tb);
            ui.invOverpass.textContent = String(ov);

            if (invChanged && lastSel && lastSel.hasSel) {
                renderInspector();
            }
        },
        onSelection: function (hasSel, x, y, isInter, isFour, isStraight, isPortal, lanes, oneWay, junction) {
            lastSel = {
                hasSel: !!hasSel,
                x: x,
                y: y,
                isIntersection: !!isInter,
                isFourWay: !!isFour,
                isStraight: !!isStraight,
                isPortal: !!isPortal,
                lanes: lanes,
                oneWay: !!oneWay,
                junction: junction
            };
            renderInspector();
        },
        onDraft: function (nextWave, t0, d0, i0, t1, d1, i1, t2, d2, i2) {
            state = 'drafting';
            ui.draftTitle.textContent = 'Welle ' + nextWave + ' vorbereiten';
            var willExpand = (nextWave === 3 || nextWave === 6 || nextWave === 10);
            ui.draftSub.textContent = willExpand
                ? 'Das Spielfeld zoomt gleich heraus und öffnet neue Rand-Portale! Wähle dein Ausbau-Paket:'
                : 'Wähle 1 von 3 Ausbau-Paketen für die nächste Welle:';

            var cards = [
                { title: t0, desc: d0, icon: i0 },
                { title: t1, desc: d1, icon: i1 },
                { title: t2, desc: d2, icon: i2 }
            ];
            ui.draftCards.innerHTML = '';
            cards.forEach(function (c, idx) {
                var btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'draft-card';
                btn.innerHTML =
                    '<span class="draft-icon">' + (DRAFT_ICONS[c.icon] || '✦') + '</span>' +
                    '<span class="draft-name"></span>' +
                    '<span class="draft-desc"></span>';
                btn.querySelector('.draft-name').textContent = c.title;
                btn.querySelector('.draft-desc').textContent = c.desc;
                btn.addEventListener('click', function () {
                    if (api) api.pickDraft(idx);
                });
                ui.draftCards.appendChild(btn);
            });
            ui.draftOverlay.hidden = false;
        },
        onRunEnd: function (score, durationMs, wave, delivered, gridSize, peakVehicles) {
            handleRunEnd(score, durationMs, wave, delivered, gridSize, peakVehicles);
        },
        debug: function (fps, ms, vehicles, gridSize) {
            if (!debugEnabled) return;
            ui.debug.hidden = false;
            ui.debug.textContent = 'FPS ' + fps + ' · ' + ms + ' ms · Autos ' + vehicles + ' · ' + gridSize + '×' + gridSize + ' · Load ' + Math.round(loadMs) + ' ms';
        }
    };

    // --- UI-Events ---

    ui.button.addEventListener('click', function () {
        if (state === 'error') {
            location.reload();
            return;
        }
        startGame();
    });

    ui.btnSpeed1.addEventListener('click', function () { setSpeed(1); });
    ui.btnSpeed2.addEventListener('click', function () { setSpeed(2); });
    ui.btnPause.addEventListener('click', function () { setPaused(!isPaused); });
    ui.btnCloseInspector.addEventListener('click', function () {
        if (api) api.clearSelection();
    });

    toolBtns.forEach(function (btn) {
        btn.addEventListener('click', function () {
            setTool(btn.getAttribute('data-tool'));
        });
    });

    document.addEventListener('keydown', function (event) {
        if (event.repeat) return;
        if (state === 'drafting' && api) {
            if (event.key === '1') { api.pickDraft(0); return; }
            if (event.key === '2') { api.pickDraft(1); return; }
            if (event.key === '3') { api.pickDraft(2); return; }
        }
        if (state !== 'running') return;
        if (event.code === 'Space' || event.key === ' ') {
            event.preventDefault();
            setPaused(!isPaused);
        } else if (event.key === '1') {
            setTool('road');
        } else if (event.key === '2') {
            setTool('lane');
        } else if (event.key === '3') {
            setTool('oneway');
        } else if (event.key === '4') {
            setTool('demolish');
        } else if (event.key === 'Escape' && api) {
            api.clearSelection();
        }
    });

    document.addEventListener('contextmenu', function (event) {
        event.preventDefault();
    });

    if (typeof ResizeObserver === 'function') {
        var ro = new ResizeObserver(function () {
            syncStageRect();
        });
        ro.observe(ui.stage);
    }
    window.addEventListener('resize', syncStageRect);

    document.addEventListener('visibilitychange', function () {
        if (document.hidden) {
            if (state === 'running' && !isPaused) {
                setPaused(true);
            }
            return;
        }
        if (token && Date.now() - lastRenewAt >= RENEW_BEFORE_SCORE_MS) {
            renewSession();
        }
    });

    window.addEventListener('pagehide', function () {
        if (state === 'running' && !isPaused) {
            setPaused(true);
        }
    });

    setInterval(function () {
        if (document.hidden || !token || activeSubmits > 0) return;
        if (Date.now() - lastRenewAt >= RENEW_EVERY_MS) {
            renewSession();
        }
    }, RENEW_TICK_MS);

    showBoot();
    boot();
})();
