# Gridflow (Go/WASM-Quellen)

Strategisches Verkehrs- und Kreuzungsspiel für Beyond Arcade.

- `game/` enthält die reine, deterministische Simulation (ohne `syscall/js`) inkl. Unit-Tests.
- `main.go` betreibt den Canvas-2D-Renderer, Pointer-/Touch-Eingaben und den `requestAnimationFrame`-Loop.
- Die dünne JS-Schale liegt unter `public/arcade/gridflow/` und übernimmt Session-Token, Score-API, Responsive HUD und Overlays.

## Lokal bauen & testen

```bash
./arcade-src/gridflow/build.sh
```

Ausführliche Spiel- und Architektur-Doku: [docs/arcade/games/gridflow.md](../../docs/arcade/games/gridflow.md).
