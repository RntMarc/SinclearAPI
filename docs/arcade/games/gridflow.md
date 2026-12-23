# Gridflow (Arcade-Spiel)

Strategisches Verkehrs- und Kreuzungs-Spiel für Beyond Arcade. Fahrzeuge spawnen
an farb- und buchstabenkodierten **Rand-Portalen** (`A`–`J`) und müssen innerhalb
einer individuellen Frist ein Ziel-Portal an einem anderen Rand erreichen.

| Eigenschaft | Wert |
|-------------|------|
| Slug | `gridflow` |
| Titel | Gridflow |
| Score-Richtung | `desc` (mehr gelieferte Punkte = besser) |
| Technik | Go 1.24+ → WebAssembly, JS-Schale für Token/API/HUD |
| Spielfeld | 1:1-Quadrat, wächst dynamisch (`5×5` → `7×7` → `9×9` → `11×11`) |
| Steuerung | Maus / Touch (Ziehen zum Bauen, Tippen für Kreuzungs-Menü), `1`–`4` Tools, `Leertaste` Pause |

## Spielprinzip

- **Schrittweises Herauszoomen:** Der Run startet auf einem kompakten `5×5`-Raster
  mit 4 Rand-Portalen (`A`–`D`). In Welle 3 (`7×7`), Welle 6 (`9×9`) und Welle 10
  (`11×11`) zoomt das Spielfeld weich heraus: Bestehende Portale wandern automatisch
  ein Feld nach außen (inkl. Gratis-Anschlusskachel), neue Portale öffnen sich mit
  Schonfrist und rund um den Kern entsteht neuer Platz für Ringstraßen und Bypässe.
- **Kreuzungs- & Spur-Baukasten:**
  - **1-spurige & 2-spurige Straßen** (inkl. Überholen langsamer LKW und Einordnen vor Kreuzungen)
  - **Einbahnstraßen** (2 parallele Spuren in eine Richtung, per Tap drehbar)
  - **Ampeln** mit umschaltbarem **2-Phasen-Modus** (`N/S ↔ O/W`) oder **4-Phasen-Modus
    mit separater Linksabbieger-Phase** (inkl. manuellem Phasenschalter)
  - **Kreisverkehr (1×1)** und **2-spuriger Turbo-Kreisel** (fließend, aber rückstau-anfällig)
  - **Überführung (Brücke)** für höhenfreien Geradeausverkehr auf 4er-Kreuzungen
  - **Rückbau (Abriss)** mit Auslauf-Phase und voller Rückerstattung ins Inventar
- **Wellen-Auswahl (Draft):** Nach jeder abgeschlossenen Welle wählst du 1 von 3
  zufälligen Ausbau-Paketen. Ab mittleren Wellen treten Themen-Stoßzeiten
  (*Berufsverkehr*, *Schwerlast* mit LKW, *Express-Welle* mit Blaulicht-Fahrzeugen) auf.
- **Verkehrsfluss-Balken (Stau-Balken):** Überfällige Fahrzeuge und blockierte
  Rand-Portale lassen den Balken (100 % → 0 %) kontinuierlich sinken. Nur bei
  komplett staufreiem Fluss regeneriert er sich langsam über pünktliche Ankünfte.
  Bei 0 % endet der Run.
- **Bauen im Pause-Modus & 1×/2×-Geschwindigkeit:** Die Pause friert nur die
  Simulation ein – Straßenbau und Kreuzungs-Umbauten bleiben aktiv.

## Architektur

```
arcade-src/gridflow/              Quellen (nicht öffentlich)
  main.go                         Canvas-2D-Renderer, Pointer-Input, Frame-Loop
  game/types.go                   Raster-, Portal-, Fahrzeug- und Inventar-Typen
  game/geometry.go                Spur-Offsets, Bezier-Kurven & Kreisverkehr-Geometrie
  game/routing.go                 Stau-gewichtetes A*/Dijkstra-Routing
  game/world.go                   Simulation, Zoom-Out, Ampeln, Physik, Wellen & Draft
  game/rng.go                     Deterministischer Xorshift64*-PRNG
  game/world_test.go              Unit-Tests (Routing, Zoom-Out, Ampeln, Brücken, Flow)
  build.sh                        WASM bauen + wasm_exec.js kopieren

public/arcade/gridflow/           Laufzeitdateien (statisch)
  index.html                      Canvas, Responsive HUD, Draft- & Status-Overlays
  style.css                       Mobile-Portrait- & Desktop-Landscape-Grid, Safe-Areas
  game.js                         Token-Renew (4 Min), WASM-Lader, Score-API, Inspektor
  gridflow.wasm                   Build-Artefakt (nicht im Git)
  wasm_exec.js                    Build-Artefakt (nicht im Git)
  thumbnail.png                   Katalogbild (640×360)
```

## Build & Deployment

```bash
./arcade-src/gridflow/build.sh
```

`build.sh` prüft mit `go vet` und `go test`, baut `gridflow.wasm` und kopiert
`wasm_exec.js` aus derselben Go-Installation. `update.sh` baut alle Spiele unter
`arcade-src/` lokal und überträgt die `.wasm`- und `wasm_exec.js`-Artefakte nach
erfolgreichem Server-Deploy per `scp`.

## Session, Score & Debug

- Token aus `#arcade_token=…`, automatisches Renew alle 4 Minuten (TTL 900 s),
  sodass auch lange Endlos-Runs zuverlässig gespeichert werden.
- Score-Abgabe (`POST /api/v2/arcade/scores`): `score` (PKW = 1, LKW = 2,
  Express = 3) und `meta = { durationMs, wave, delivered, gridSize, peakVehicles }`.
- `index.html?debug=1#arcade_token=…` zeigt FPS, Frame-Zeit, Fahrzeugzahl,
  Rastergröße und WASM-Ladezeit unten links.

## Admin-Eintrag

Die Migration `database/migrations/20261223200000_seed_gridflow_game.sql` legt
den Katalog-Eintrag rerun-sicher an (`slug = 'gridflow'`, `scoreDirection = 'desc'`,
`thumbnailUrl = '/arcade/gridflow/thumbnail.png'`).
