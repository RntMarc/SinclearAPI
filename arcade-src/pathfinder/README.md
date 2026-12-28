# Pfadfinder (Go/WASM-Quellen)

Numberlink-/Flow-Free-Logikrätsel für Beyond Arcade: verbinde alle Farbpaare
zu durchgehenden Linien, bis 100 % des Gitters belegt sind.

- `game/` enthält die reine, deterministische Logik (Generator, Solver,
  Spielfeld) ohne `syscall/js`, inkl. Unit-Tests.
- `main.go` betreibt den Canvas-2D-Renderer, Pointer-/Touch-Eingaben und den
  Frame-Loop.
- Die dünne JS-Schale liegt unter `public/arcade/pathfinder/` und übernimmt
  Session-Token, Daily-/Fortschritts-API, HUD und Overlays.

## Lokal bauen & testen

```bash
./arcade-src/pathfinder/build.sh
```

Ausführliche Spiel- und Architektur-Doku:
[docs/arcade/games/pathfinder.md](../../docs/arcade/games/pathfinder.md).
