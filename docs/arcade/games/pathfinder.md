# Pfadfinder (Arcade-Spiel)

Numberlink-/Flow-Free-Logikrätsel für Beyond Arcade: verbinde alle Farbpaare
zu durchgehenden Linien, bis 100 % des Gitters belegt sind. Neben dem freien
Modus gibt es eine tägliche Challenge mit genau einem Versuch pro Tag.

| Eigenschaft | Wert |
|-------------|------|
| Slug | `pathfinder` |
| Titel | Pfadfinder |
| Wertungsmodus | `daily` (eine Strecke je UTC-Tag, ein Versuch) |
| Score-Richtung | `asc` (Gesamtzeit in ms, weniger ist besser) |
| Technik | Go 1.24+ → WebAssembly, JS-Schale für Token/API/HUD |
| Spielfeld | Quadratisch `5×5`, `7×7`, `9×9` |
| Steuerung | Maus / Touch (Ziehen zum Zeichnen, Tippen zum Trennen) |

## Spielprinzip

- **Free-Play:** Größe (`5×5`/`7×7`/`9×9`) und Levelnummer wählen. Jedes Level
  wird deterministisch aus `Hash(Generatorversion, Größe, Levelnummer)`
  erzeugt; dieselbe Nummer ist auf jedem Gerät identisch. Gelöste Level und
  Bestwerte (Zeit, Züge, Hinweise) werden serverseitig je Nutzer gespeichert.
- **Daily Challenge:** 5 Level (2× `5×5`, 2× `7×7`, 1× `9×9`), deren Seed der
  Server pro UTC-Tag einmalig zufällig erzeugt und erst mit dem Start
  ausliefert. Genau **ein** Versuch pro Tag; die Zeit läuft ab Start durch und
  wird serverseitig gemessen (`completedAt − startedAt`). Ein unterbrochener
  Versuch lässt sich mit Zwischenstand fortsetzen, ein neuer Start desselben
  Tages wird abgelehnt.
- **Regeln:** orthogonale Züge, keine Überlappung/Zellteilung, 100 % Füllgrad.
  Ein Level gilt als gelöst, sobald alle Farbpaare verbunden und alle Zellen
  belegt sind.
- **Bedienung:** Ziehen von einem Endpunkt startet einen neuen Pfad (Tippen auf
  einen Endpunkt setzt die Farbe zurück); Ziehen oder Tippen auf eine bestehende
  Pfadzelle kürzt den Pfad bis dorthin und zeichnet ab dort weiter; Zurückziehen
  kürzt den laufenden Pfad; Überzeichnen einer fremden Zelle trennt den
  gekreuzten Pfad sauber ab. Jede Farbe hat dabei immer höchstens einen
  zusammenhängenden orthogonalen Pfad ohne Abzweigungen oder lose Fragmente.
  Auf Desktop zeigen Hover-Hervorhebung und Cursor (`grab`/`pointer`/`grabbing`)
  interaktive Felder an. Gelöste Paare erhalten einen dezenten Glow; nach
  Abschluss pausiert das fertige Board kurz (~450 ms) vor dem Overlay bzw. dem
  nächsten Daily-Level. Aktionsbuttons (SVG-Icons) bieten Undo, Reset (jeweils
  deaktiviert ohne Verlauf/Änderung), Hinweis (deckt ein ganzes Farbpaar aus der
  gespeicherten Lösung auf; nur Free-Play) und Menü. Ein Fortschrittsbalken im
  HUD zeigt die Abdeckung.
- **Free-Play-Fortschritt:** Mit gültiger Spiel-Sitzung lädt das Free-Play-Menü
  gelöste Level und Bestwerte über `GET /arcade/progress` und zeigt sie je
  Größe bzw. ausgewähltem Level an.

## Generator & Solver

Solution-First-Ansatz:

1. **Hamiltonpfad:** zufälliger Hamiltonpfad über alle Zellen
   (Warnsdorff-Heuristik mit randomisierter Tie-Break-Wahl; Fallback ist ein
   deterministischer Zick-Zack-Pfad).
2. **Zerlegung:** Der Pfad wird an zufälligen Stellen in K Teilpfade
   (Mindestlänge 3, `K` = 4/6/8 je nach Größe) geschnitten; jeder Teilpfad
   erhält eine Farbe aus einer 10-Farben-Palette.
3. **Rätsel:** Angezeigt werden nur die beiden Endpunkte jedes Teilpfads.
4. **Qualitätssicherung:** trivial kleine 2×2-Pfade werden verworfen. Ein
   Backtracking-Solver (`game/solver.go`) prüft auf Wunsch die Lösungsanzahl;
   er wird nicht im Generierungspfad verwendet (Best-Effort), da die
   Lösungsexistenz per Konstruktion garantiert ist.

## Architektur

```
arcade-src/pathfinder/            Quellen (nicht öffentlich)
  main.go                         Canvas-2D-Renderer, Pointer-Input, Frame-Loop
  game/rng.go                     deterministischer Xorshift64*-PRNG
  game/seed.go                    Seed-Ableitung (Free-Play + Daily)
  game/types.go                   Gitter, Level, Palette
  game/generator.go               Hamiltonpfad, Zerlegung, Qualitätsfilter
  game/solver.go                  Backtracking-Solver (Best-Effort)
  game/board.go                   Spiellogik (Zeichnen, Undo, Reset, Hinweis)
  game/*_test.go                  Unit-Tests
  build.sh                        WASM bauen + wasm_exec.js kopieren

public/arcade/pathfinder/         Laufzeitdateien (statisch)
  index.html                      Canvas, HUD, Overlays
  style.css                       Mobile-Portrait-/Desktop-Layout, Safe-Areas
  game.js                         Token, Free-Play/Daily-API, HUD
  thumbnail.png                   Katalogbild (640×360)
  pathfinder.wasm                 Build-Artefakt (nicht im Git)
  wasm_exec.js                    Build-Artefakt (nicht im Git)
```

Die Spiellogik (`game/board.go`) ist vollständig vom Rendering getrennt:
`Board` führt die Pfade als geordnete Segmente, kennt aber keinen Canvas.
`main.go` zeichnet nur Snapshots und leitet Pointer-Eingaben weiter; die
JS-Schale kümmert sich ausschließlich um Token, API und Overlays.

## Build & Deployment

```bash
./arcade-src/pathfinder/build.sh
```

`build.sh` prüft mit `go vet` und `go test`, baut `pathfinder.wasm` und
kopiert `wasm_exec.js` aus derselben Go-Installation. `update.sh` baut alle
Spiele unter `arcade-src/` lokal und überträgt die `.wasm`- und
`wasm_exec.js`-Artefakte nach erfolgreichem Deploy per `scp`.

## API

- **Session-Token** (spiel-intern): `GET /arcade/daily`,
  `POST /arcade/daily/start`, `PUT /arcade/daily/state`,
  `POST /arcade/daily/complete` sowie `GET /arcade/progress` und
  `PUT /arcade/progress/levels/{boardSize}/{levelNumber}`.
- **JWT** (App): `GET /arcade/games/{slug}/progress`,
  `GET /arcade/games/{slug}/daily?from=&to=` sowie der erweiterte
  `GET /arcade/games/{slug}/leaderboard?date=`.
- Der Seed wird ausschließlich über `POST /arcade/daily/start` ausgeliefert und
  erscheint in keinem JWT-Endpunkt. `POST /arcade/scores` ist für Daily-Spiele
  gesperrt; der Score entsteht nur über den einmaligen Abschluss.

## Admin-Eintrag

Die Migration `database/migrations/20261228000100_seed_pathfinder_game.sql`
legt den Katalog-Eintrag rerun-sicher an (`slug = 'pathfinder'`,
`scoreDirection = 'asc'`, `scoringMode = 'daily'`,
`thumbnailUrl = '/arcade/pathfinder/thumbnail.png'`).
