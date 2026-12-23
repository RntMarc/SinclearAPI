//go:build js && wasm

// Gridflow — Go/WASM-Spielschicht.
//
// Go besitzt Simulation, Rendering, Pointer-Eingabe auf dem Canvas und den
// Frame-Loop. Die JS-Schale (public/arcade/gridflow/game.js) kümmert sich um
// Session-Token, Score-API, HTML-HUD/Overlays und das Laden des WASM-Moduls.
package main

import (
	"math"
	"syscall/js"

	"sinclear.de/arcade/gridflow/game"
)

const fixedStep = 1.0 / 60.0

var (
	document js.Value
	ctx      js.Value
	canvas   js.Value
	shell    js.Value

	world *game.World

	frameFn     js.Func
	resizeFn    js.Func
	ptrDownFn   js.Func
	ptrMoveFn   js.Func
	ptrUpFn     js.Func
	apiFuncs    []js.Func
	seedCounter int64

	cssW, cssH float64
	dpr        float64

	// Sicherer Stage-Bereich (von CSS-Layout gemeldet), in den das 1:1-Brett zentriert wird
	stageX, stageY, stageW, stageH float64
	boardX, boardY, boardSize      float64

	paused      bool
	runReported bool
	draftShown  bool
	debugOn     bool
	activeTool  = "road" // "road" | "lane" | "oneway" | "select" | "demolish"

	dragging    bool
	dragMoved   bool
	activePtrID int
	lastCellX   = -1
	lastCellY   = -1
	hoverX      = -1
	hoverY      = -1

	lastTS     float64
	accum      float64
	animTime   float64
	hudAccum   float64
	frameCount int
	debugAccum float64
)

func main() {
	document = js.Global().Get("document")
	shell = js.Global().Get("gridflowShell")

	canvas = document.Call("getElementById", "game")
	ctx = canvas.Call("getContext", "2d", map[string]any{"alpha": false})

	world = game.New(nextSeed())

	applySize()
	registerAPI()
	registerEvents()

	frameFn = js.FuncOf(frame)
	js.Global().Call("requestAnimationFrame", frameFn)

	select {}
}

func nextSeed() int64 {
	seedCounter++
	now := int64(js.Global().Get("Date").Call("now").Float())
	return now ^ (seedCounter * 0x517cc1b727220a95)
}

func callShell(method string, args ...any) {
	if shell.IsUndefined() || shell.IsNull() {
		return
	}
	fn := shell.Get(method)
	if fn.Type() == js.TypeFunction {
		shell.Call(method, args...)
	}
}

func registerAPI() {
	api := js.Global().Get("Object").New()

	add := func(name string, fn func(this js.Value, args []js.Value) any) {
		f := js.FuncOf(fn)
		apiFuncs = append(apiFuncs, f)
		api.Set(name, f)
	}

	add("start", func(this js.Value, args []js.Value) any {
		world.Start(nextSeed())
		paused = false
		runReported = false
		draftShown = false
		lastTS = 0
		accum = 0
		hudAccum = 1
		activeTool = "road"
		callShell("onState", "running")
		pushHUD()
		pushSelection()
		return nil
	})

	add("pause", func(this js.Value, args []js.Value) any {
		next := len(args) > 0 && args[0].Truthy()
		if next != paused {
			paused = next
			lastTS = 0
			accum = 0
		}
		return nil
	})

	add("setSpeed", func(this js.Value, args []js.Value) any {
		if len(args) > 0 {
			m := args[0].Float()
			if m >= 1.5 {
				world.SpeedMult = 2.0
			} else {
				world.SpeedMult = 1.0
			}
		}
		return nil
	})

	add("setTool", func(this js.Value, args []js.Value) any {
		if len(args) > 0 {
			activeTool = args[0].String()
		}
		return nil
	})

	add("setJunction", func(this js.Value, args []js.Value) any {
		if len(args) > 0 && world.HasSelect {
			kind := game.JunctionType(args[0].Int())
			if world.SetJunction(world.SelectedX, world.SelectedY, kind) {
				pushHUD()
				pushSelection()
			}
		}
		return nil
	})

	add("switchLight", func(this js.Value, args []js.Value) any {
		if world.HasSelect {
			if world.SwitchLightPhase(world.SelectedX, world.SelectedY) {
				pushSelection()
			}
		}
		return nil
	})

	add("upgradeSelectedLane", func(this js.Value, args []js.Value) any {
		if world.HasSelect {
			if world.UpgradeLanes(world.SelectedX, world.SelectedY) {
				pushHUD()
				pushSelection()
			}
		}
		return nil
	})

	add("toggleSelectedOneWay", func(this js.Value, args []js.Value) any {
		if world.HasSelect {
			if world.ToggleOneWay(world.SelectedX, world.SelectedY) {
				pushHUD()
				pushSelection()
			}
		}
		return nil
	})

	add("clearSelectedOneWay", func(this js.Value, args []js.Value) any {
		if world.HasSelect {
			if world.ClearOneWay(world.SelectedX, world.SelectedY) {
				pushHUD()
				pushSelection()
			}
		}
		return nil
	})

	add("demolishSelected", func(this js.Value, args []js.Value) any {
		if world.HasSelect {
			if world.Demolish(world.SelectedX, world.SelectedY) {
				pushHUD()
				pushSelection()
			}
		}
		return nil
	})

	add("clearSelection", func(this js.Value, args []js.Value) any {
		world.ClearSelection()
		pushSelection()
		return nil
	})

	add("pickDraft", func(this js.Value, args []js.Value) any {
		if len(args) > 0 {
			if world.PickDraft(args[0].Int()) {
				draftShown = false
				callShell("onState", "running")
				pushHUD()
				pushSelection()
			}
		}
		return nil
	})

	add("setStageRect", func(this js.Value, args []js.Value) any {
		if len(args) >= 4 {
			stageX = args[0].Float()
			stageY = args[1].Float()
			stageW = args[2].Float()
			stageH = args[3].Float()
			computeBoardRect()
		}
		return nil
	})

	add("setDebug", func(this js.Value, args []js.Value) any {
		debugOn = len(args) > 0 && args[0].Truthy()
		return nil
	})

	js.Global().Set("gridflow", api)
}

func registerEvents() {
	resizeFn = js.FuncOf(func(this js.Value, args []js.Value) any {
		applySize()
		return nil
	})
	js.Global().Call("addEventListener", "resize", resizeFn)

	ptrDownFn = js.FuncOf(onPointerDown)
	ptrMoveFn = js.FuncOf(onPointerMove)
	ptrUpFn = js.FuncOf(onPointerUp)

	canvas.Call("addEventListener", "pointerdown", ptrDownFn)
	js.Global().Call("addEventListener", "pointermove", ptrMoveFn)
	js.Global().Call("addEventListener", "pointerup", ptrUpFn)
	js.Global().Call("addEventListener", "pointercancel", ptrUpFn)
}

func applySize() {
	w := js.Global().Get("innerWidth").Float()
	h := js.Global().Get("innerHeight").Float()
	if w < 1 {
		w = 360
	}
	if h < 1 {
		h = 640
	}
	r := js.Global().Get("devicePixelRatio").Float()
	if r < 1 {
		r = 1
	}
	if r > 2 {
		r = 2
	}
	cssW, cssH, dpr = w, h, r

	canvas.Set("width", int(math.Round(cssW*dpr)))
	canvas.Set("height", int(math.Round(cssH*dpr)))

	if stageW <= 0 || stageH <= 0 {
		stageX, stageY, stageW, stageH = 0, 0, cssW, cssH
	}
	computeBoardRect()
}

func computeBoardRect() {
	// Platz für die äußeren Portal-Badges rund um das Quadrat freihalten
	margin := math.Min(stageW, stageH) * 0.085
	if margin < 26 {
		margin = 26
	}
	if margin > 42 {
		margin = 42
	}
	availW := stageW - margin*2
	availH := stageH - margin*2
	size := math.Min(availW, availH)
	if size < 140 {
		size = 140
	}
	boardSize = size
	boardX = stageX + (stageW-size)/2
	boardY = stageY + (stageH-size)/2
}

func screenToCell(clientX, clientY float64) (int, int, bool) {
	cells := world.VisualRadius*2 + 1
	if boardSize <= 0 || cells <= 0 {
		return -1, -1, false
	}
	cellPx := boardSize / cells
	originX := boardX + boardSize/2 - (float64(game.Center)+0.5)*cellPx
	originY := boardY + boardSize/2 - (float64(game.Center)+0.5)*cellPx

	gx := int(math.Floor((clientX - originX) / cellPx))
	gy := int(math.Floor((clientY - originY) / cellPx))
	if !world.InBounds(gx, gy) {
		return -1, -1, false
	}
	return gx, gy, true
}

func onPointerDown(this js.Value, args []js.Value) any {
	if len(args) == 0 || (world.State != game.StateRunning && world.State != game.StateIdle) {
		return nil
	}
	ev := args[0]
	if ev.Get("button").Int() == 2 {
		// Rechtsklick = schneller Abriss auf Desktop
		gx, gy, ok := screenToCell(ev.Get("clientX").Float(), ev.Get("clientY").Float())
		if ok && world.Demolish(gx, gy) {
			pushHUD()
			pushSelection()
		}
		return nil
	}
	gx, gy, ok := screenToCell(ev.Get("clientX").Float(), ev.Get("clientY").Float())
	if !ok {
		world.ClearSelection()
		pushSelection()
		return nil
	}

	dragging = true
	dragMoved = false
	activePtrID = ev.Get("pointerId").Int()
	lastCellX, lastCellY = gx, gy
	hoverX, hoverY = gx, gy

	applyToolAt(gx, gy, false)
	return nil
}

func onPointerMove(this js.Value, args []js.Value) any {
	if len(args) == 0 {
		return nil
	}
	ev := args[0]
	cx := ev.Get("clientX").Float()
	cy := ev.Get("clientY").Float()
	gx, gy, ok := screenToCell(cx, cy)
	if ok {
		hoverX, hoverY = gx, gy
	} else {
		hoverX, hoverY = -1, -1
	}

	if !dragging || ev.Get("pointerId").Int() != activePtrID {
		return nil
	}
	if !ok || (gx == lastCellX && gy == lastCellY) {
		return nil
	}
	dragMoved = true
	// Interpolieren falls Finger schnell über 2 Kacheln zieht
	steps := int(math.Max(math.Abs(float64(gx-lastCellX)), math.Abs(float64(gy-lastCellY))))
	sx, sy := lastCellX, lastCellY
	for i := 1; i <= steps; i++ {
		t := float64(i) / float64(steps)
		ix := int(math.Round(float64(sx) + float64(gx-sx)*t))
		iy := int(math.Round(float64(sy) + float64(gy-sy)*t))
		if world.InBounds(ix, iy) {
			applyToolAt(ix, iy, true)
		}
	}
	lastCellX, lastCellY = gx, gy
	return nil
}

func onPointerUp(this js.Value, args []js.Value) any {
	if len(args) == 0 || !dragging {
		return nil
	}
	if args[0].Get("pointerId").Int() != activePtrID {
		return nil
	}
	dragging = false
	return nil
}

func applyToolAt(x, y int, isDrag bool) {
	t := &world.Grid[y][x]
	changed := false

	switch activeTool {
	case "road":
		if !t.HasRoad || t.Draining {
			changed = world.BuildRoad(x, y)
			if changed && !isDrag && world.Grid[y][x].IsIntersection() {
				world.SelectTile(x, y)
			}
		} else if !isDrag {
			// Tap auf bestehende Straße/Kreuzung öffnet bequem das Kreuzungs-/Spur-Menü!
			world.SelectTile(x, y)
		}
	case "lane":
		if t.HasRoad {
			changed = world.UpgradeLanes(x, y)
			if !isDrag {
				world.SelectTile(x, y)
			}
		}
	case "oneway":
		if t.HasRoad && !isDrag {
			changed = world.ToggleOneWay(x, y)
			world.SelectTile(x, y)
		}
	case "demolish":
		if t.HasRoad {
			changed = world.Demolish(x, y)
		}
	case "select":
		if !isDrag {
			world.SelectTile(x, y)
		}
	}

	if changed {
		pushHUD()
	}
	pushSelection()
}

// --- Frame-Loop & Sync mit JS-Schale ---

func frame(this js.Value, args []js.Value) any {
	ts := args[0].Float()
	if lastTS == 0 {
		lastTS = ts
	}
	dt := (ts - lastTS) / 1000.0
	lastTS = ts
	if dt < 0 {
		dt = 0
	}
	if dt > 0.1 {
		dt = 0.1
	}

	animTime += dt

	if !paused {
		accum += dt
		steps := 0
		for accum >= fixedStep && steps < 6 {
			world.Step(fixedStep)
			accum -= fixedStep
			steps++
		}
	}

	// Zustandsübergänge an JS-Schale melden
	if world.State == game.StateDrafting && !draftShown {
		draftShown = true
		pushHUD()
		c := world.DraftChoices
		callShell("onDraft",
			world.Wave+1,
			c[0].Title, c[0].Description, c[0].Icon,
			c[1].Title, c[1].Description, c[1].Icon,
			c[2].Title, c[2].Description, c[2].Icon,
		)
	}

	if world.State == game.StateDead && !runReported {
		runReported = true
		pushHUD()
		callShell("onRunEnd",
			world.Score,
			world.DurationMs(),
			world.Wave,
			world.Delivered,
			world.GridSize(),
			world.PeakVehicles,
		)
	}

	hudAccum += dt
	if hudAccum >= 0.1 {
		hudAccum = 0
		pushHUD()
	}

	render()

	if debugOn {
		frameCount++
		debugAccum += dt
		if debugAccum >= 0.4 {
			fps := int(math.Round(float64(frameCount) / debugAccum))
			ms := math.Round((debugAccum/float64(frameCount))*10000) / 10
			callShell("debug", fps, ms, len(world.Vehicles), world.GridSize())
			frameCount = 0
			debugAccum = 0
		}
	}

	js.Global().Call("requestAnimationFrame", frameFn)
	return nil
}

func pushHUD() {
	banner := ""
	if world.BannerTimer > 0 {
		banner = world.BannerText
	}
	callShell("onHud",
		world.Score,
		world.Wave,
		world.WaveDelivered,
		world.WaveTarget,
		math.Round(world.Flow*10)/10,
		math.Round(world.FlowDelta*10)/10,
		world.GridSize(),
		world.WaveTheme.Label(),
		banner,
		world.Inv.Roads,
		world.Inv.LaneUpgrades,
		world.Inv.OneWays,
		world.Inv.Lights,
		world.Inv.Roundabouts,
		world.Inv.Turbos,
		world.Inv.Overpasses,
	)
}

func pushSelection() {
	if !world.HasSelect || !world.InBounds(world.SelectedX, world.SelectedY) {
		callShell("onSelection", false, -1, -1, false, false, false, false, 1, false, 0)
		return
	}
	t := &world.Grid[world.SelectedY][world.SelectedX]
	if !t.HasRoad {
		world.HasSelect = false
		callShell("onSelection", false, -1, -1, false, false, false, false, 1, false, 0)
		return
	}
	straight := (t.Conn == (game.DirN.Bit() | game.DirS.Bit())) ||
		(t.Conn == (game.DirE.Bit() | game.DirW.Bit()))
	callShell("onSelection",
		true,
		world.SelectedX,
		world.SelectedY,
		t.IsIntersection(),
		t.IsFourWay(),
		straight,
		t.PortalID >= 0,
		int(t.Lanes),
		t.OneWay,
		int(t.Junction),
	)
}

// --- Canvas-2D-Renderer ---

func render() {
	ctx.Call("setTransform", dpr, 0, 0, dpr, 0, 0)

	// Tiefdunkler Beyond-Arcade-Hintergrund
	ctx.Set("fillStyle", "#070b14")
	ctx.Call("fillRect", 0, 0, cssW, cssH)

	// Dezentes Hintergrund-Gitter über den gesamten Viewport
	ctx.Set("strokeStyle", "rgba(148, 163, 184, 0.045)")
	ctx.Set("lineWidth", 1)
	ctx.Call("beginPath")
	for x := math.Mod(boardX, 28); x < cssW; x += 28 {
		ctx.Call("moveTo", x, 0)
		ctx.Call("lineTo", x, cssH)
	}
	for y := math.Mod(boardY, 28); y < cssH; y += 28 {
		ctx.Call("moveTo", 0, y)
		ctx.Call("lineTo", cssW, y)
	}
	ctx.Call("stroke")

	cells := world.VisualRadius*2 + 1
	cellPx := boardSize / cells
	originX := boardX + boardSize/2 - (float64(game.Center)+0.5)*cellPx
	originY := boardY + boardSize/2 - (float64(game.Center)+0.5)*cellPx

	// 1:1-Brettfläche
	ctx.Set("fillStyle", "#0c1322")
	roundRectFill(boardX, boardY, boardSize, boardSize, 12)

	// Clipping auf das Spielfeld für Kacheln & Straßen
	ctx.Call("save")
	roundRectPath(boardX, boardY, boardSize, boardSize, 12)
	ctx.Call("clip")

	minC, maxC := world.MinCoord(), world.MaxCoord()

	// Dezente Rasterlinien innerhalb des aktiven Bretts
	ctx.Set("strokeStyle", "rgba(148, 163, 184, 0.10)")
	ctx.Set("lineWidth", 1)
	ctx.Call("beginPath")
	for i := minC; i <= maxC+1; i++ {
		px := originX + float64(i)*cellPx
		py := originY + float64(i)*cellPx
		ctx.Call("moveTo", px, boardY)
		ctx.Call("lineTo", px, boardY+boardSize)
		ctx.Call("moveTo", boardX, py)
		ctx.Call("lineTo", boardX+boardSize, py)
	}
	ctx.Call("stroke")

	// Hover-Highlight beim Bauen
	if hoverX >= minC && hoverX <= maxC && hoverY >= minC && hoverY <= maxC && world.State == game.StateRunning {
		hx := originX + float64(hoverX)*cellPx
		hy := originY + float64(hoverY)*cellPx
		if activeTool == "demolish" {
			ctx.Set("fillStyle", "rgba(239, 68, 68, 0.14)")
		} else {
			ctx.Set("fillStyle", "rgba(56, 189, 248, 0.10)")
		}
		ctx.Call("fillRect", hx+1, hy+1, cellPx-2, cellPx-2)
	}

	// Pass 1: Straßen-Asphalt (Ebene 0)
	for y := minC; y <= maxC; y++ {
		for x := minC; x <= maxC; x++ {
			t := &world.Grid[y][x]
			if !t.HasRoad {
				continue
			}
			drawRoadBase(t, originX+float64(x)*cellPx, originY+float64(y)*cellPx, cellPx)
		}
	}

	// Pass 2: Spurmarkierungen, Einbahn-Pfeile, Ampel-Haltelinien & Kreisverkehre
	for y := minC; y <= maxC; y++ {
		for x := minC; x <= maxC; x++ {
			t := &world.Grid[y][x]
			if !t.HasRoad {
				continue
			}
			drawRoadMarkings(t, x, y, originX+float64(x)*cellPx, originY+float64(y)*cellPx, cellPx)
		}
	}

	// Pass 3: Fahrzeuge Ebene 0 (normal + untere Überführungs-Ebene)
	for i := range world.Vehicles {
		v := &world.Vehicles[i]
		if v.Layer == 0 {
			drawVehicle(v, originX, originY, cellPx)
		}
	}

	// Pass 4: Überführungs-Brückendecks (Ebene 1)
	for y := minC; y <= maxC; y++ {
		for x := minC; x <= maxC; x++ {
			t := &world.Grid[y][x]
			if t.HasRoad && t.Junction == game.JunctionOverpass {
				drawOverpassDeck(t, originX+float64(x)*cellPx, originY+float64(y)*cellPx, cellPx)
			}
		}
	}

	// Pass 5: Fahrzeuge Ebene 1 (oben auf der Überführung)
	for i := range world.Vehicles {
		v := &world.Vehicles[i]
		if v.Layer == 1 {
			drawVehicle(v, originX, originY, cellPx)
		}
	}

	// Auswahl-Fokus-Rahmen (Ecken-Reticle)
	if world.HasSelect && world.InBounds(world.SelectedX, world.SelectedY) {
		sx := originX + float64(world.SelectedX)*cellPx
		sy := originY + float64(world.SelectedY)*cellPx
		drawSelectionReticle(sx, sy, cellPx)
	}

	ctx.Call("restore")

	// Äußerer Rahmen des 1:1-Spielfelds
	ctx.Set("strokeStyle", "rgba(148, 163, 184, 0.28)")
	ctx.Set("lineWidth", 2)
	roundRectStroke(boardX, boardY, boardSize, boardSize, 12)

	// Pass 6: Rand-Portale (A–J) entlang der äußeren Kanten
	for i := range world.Portals {
		p := &world.Portals[i]
		if p.Active {
			drawPortal(p, originX, originY, cellPx)
		}
	}
}

func roadWidth(t *game.Tile, cellPx float64) float64 {
	if t.Lanes >= 2 || t.OneWay {
		return cellPx * 0.62
	}
	return cellPx * 0.44
}

func drawRoadBase(t *game.Tile, px, py, cellPx float64) {
	cx, cy := px+cellPx/2, py+cellPx/2
	rw := roadWidth(t, cellPx)
	half := rw / 2

	fill := "#1e293b"
	if t.Lanes >= 2 || t.OneWay {
		fill = "#24334a"
	}
	if t.Draining {
		fill = "#3b1f2b"
	}

	// Überführung: hier nur die untere Achse (O/W bei OverpassNSOver) zeichnen
	if t.Junction == game.JunctionOverpass {
		ctx.Set("fillStyle", fill)
		if t.OverpassNSOver {
			ctx.Call("fillRect", px, cy-half, cellPx, rw)
		} else {
			ctx.Call("fillRect", cx-half, py, rw, cellPx)
		}
		return
	}

	// Straßen-Randlinien (dezenter heller Saum)
	ctx.Set("fillStyle", "rgba(148, 163, 184, 0.16)")
	borderPad := 2.0
	drawTileArmRects(t, px, py, cx, cy, cellPx, rw+borderPad*2)

	// Eigentlicher Asphalt
	ctx.Set("fillStyle", fill)
	drawTileArmRects(t, px, py, cx, cy, cellPx, rw)

	// Kreisverkehr-Außenkörper
	if t.Junction == game.JunctionRoundabout || t.Junction == game.JunctionTurboRoundabout {
		outerR := cellPx * 0.41
		if t.Junction == game.JunctionTurboRoundabout {
			outerR = cellPx * 0.46
		}
		ctx.Set("fillStyle", "rgba(148, 163, 184, 0.22)")
		ctx.Call("beginPath")
		ctx.Call("arc", cx, cy, outerR+1.5, 0, math.Pi*2)
		ctx.Call("fill")

		ctx.Set("fillStyle", fill)
		ctx.Call("beginPath")
		ctx.Call("arc", cx, cy, outerR, 0, math.Pi*2)
		ctx.Call("fill")
	}
}

func drawTileArmRects(t *game.Tile, px, py, cx, cy, cellPx, rw float64) {
	half := rw / 2
	// Abgerundete Mitte
	ctx.Call("beginPath")
	ctx.Call("arc", cx, cy, half, 0, math.Pi*2)
	ctx.Call("fill")

	if t.Conn&game.DirN.Bit() != 0 {
		ctx.Call("fillRect", cx-half, py, rw, cellPx/2)
	}
	if t.Conn&game.DirS.Bit() != 0 {
		ctx.Call("fillRect", cx-half, cy, rw, cellPx/2)
	}
	if t.Conn&game.DirW.Bit() != 0 {
		ctx.Call("fillRect", px, cy-half, cellPx/2, rw)
	}
	if t.Conn&game.DirE.Bit() != 0 {
		ctx.Call("fillRect", cx, cy-half, cellPx/2, rw)
	}
}

func drawRoadMarkings(t *game.Tile, gx, gy int, px, py, cellPx float64) {
	cx, cy := px+cellPx/2, py+cellPx/2
	rw := roadWidth(t, cellPx)
	half := rw / 2

	// Untere Überführungs-Achse markieren
	if t.Junction == game.JunctionOverpass {
		ctx.Set("strokeStyle", "rgba(226, 232, 240, 0.26)")
		ctx.Set("lineWidth", 1.2)
		ctx.Call("setLineDash", []any{4, 4})
		ctx.Call("beginPath")
		if t.OverpassNSOver {
			ctx.Call("moveTo", px, cy)
			ctx.Call("lineTo", px+cellPx, cy)
		} else {
			ctx.Call("moveTo", cx, py)
			ctx.Call("lineTo", cx, py+cellPx)
		}
		ctx.Call("stroke")
		ctx.Call("setLineDash", []any{})
		return
	}

	// Einbahn-Pfeile auf geraden Einbahnkacheln
	if t.OneWay {
		ctx.Set("strokeStyle", "rgba(56, 189, 248, 0.65)")
		ctx.Set("lineWidth", 2)
		ctx.Call("beginPath")
		if t.OneWayDir == game.DirN || t.OneWayDir == game.DirS {
			ctx.Call("setLineDash", []any{4, 4})
			ctx.Call("moveTo", cx, py+2)
			ctx.Call("lineTo", cx, py+cellPx-2)
		} else {
			ctx.Call("setLineDash", []any{4, 4})
			ctx.Call("moveTo", px+2, cy)
			ctx.Call("lineTo", px+cellPx-2, cy)
		}
		ctx.Call("stroke")
		ctx.Call("setLineDash", []any{})

		// Chevron-Richtungspfeil in der Mitte
		drawOneWayChevron(cx, cy, t.OneWayDir, cellPx*0.16)
		return
	}

	// Mittellinien je angeschlossenem Arm
	isTwoLane := t.Lanes >= 2
	armEnd := cellPx * 0.26
	if t.IsIntersection() {
		armEnd = half + 2
	}

	drawArmLine := func(d game.Dir) {
		if t.Conn&d.Bit() == 0 {
			return
		}
		x1, y1, x2, y2 := cx, cy, cx, cy
		switch d {
		case game.DirN:
			y1 = py
			y2 = cy - armEnd
		case game.DirS:
			y1 = py + cellPx
			y2 = cy + armEnd
		case game.DirW:
			x1 = px
			x2 = cx - armEnd
		case game.DirE:
			x1 = px + cellPx
			x2 = cx + armEnd
		}
		if t.ArmCount() <= 2 {
			x2, y2 = cx, cy
		}

		// Haupt-Mitteltrennlinie
		if isTwoLane {
			ctx.Set("strokeStyle", "rgba(226, 232, 240, 0.42)")
			ctx.Set("lineWidth", 1.5)
			ctx.Call("setLineDash", []any{})
		} else {
			ctx.Set("strokeStyle", "rgba(226, 232, 240, 0.28)")
			ctx.Set("lineWidth", 1.1)
			ctx.Call("setLineDash", []any{4, 4})
		}
		ctx.Call("beginPath")
		ctx.Call("moveTo", x1, y1)
		ctx.Call("lineTo", x2, y2)
		ctx.Call("stroke")

		// Zusätzliche gestrichelte Spur-Trennlinien bei 2 Spuren pro Richtung
		if isTwoLane {
			ctx.Set("strokeStyle", "rgba(226, 232, 240, 0.22)")
			ctx.Set("lineWidth", 1.0)
			ctx.Call("setLineDash", []any{3, 4})
			off := half * 0.5
			ctx.Call("beginPath")
			if d == game.DirN || d == game.DirS {
				ctx.Call("moveTo", x1-off, y1)
				ctx.Call("lineTo", x2-off, y2)
				ctx.Call("moveTo", x1+off, y1)
				ctx.Call("lineTo", x2+off, y2)
			} else {
				ctx.Call("moveTo", x1, y1-off)
				ctx.Call("lineTo", x2, y2-off)
				ctx.Call("moveTo", x1, y1+off)
				ctx.Call("lineTo", x2, y2+off)
			}
			ctx.Call("stroke")
		}
		ctx.Call("setLineDash", []any{})
	}

	for d := game.Dir(0); d < 4; d++ {
		drawArmLine(d)
	}

	// Kreisverkehr-Insel & Ringmarkierung
	if t.Junction == game.JunctionRoundabout || t.Junction == game.JunctionTurboRoundabout {
		isTurbo := t.Junction == game.JunctionTurboRoundabout
		innerR := cellPx * 0.165
		ringR := cellPx * 0.285
		if isTurbo {
			innerR = cellPx * 0.145
			ringR = cellPx * 0.305
		}

		ctx.Set("strokeStyle", "rgba(56, 189, 248, 0.38)")
		ctx.Set("lineWidth", 1.2)
		ctx.Call("setLineDash", []any{3, 3})
		ctx.Call("beginPath")
		ctx.Call("arc", cx, cy, ringR, 0, math.Pi*2)
		ctx.Call("stroke")
		ctx.Call("setLineDash", []any{})

		ctx.Set("fillStyle", "#0c1322")
		ctx.Call("beginPath")
		ctx.Call("arc", cx, cy, innerR, 0, math.Pi*2)
		ctx.Call("fill")

		if isTurbo {
			ctx.Set("strokeStyle", "#34d399")
			ctx.Set("lineWidth", 2.4)
		} else {
			ctx.Set("strokeStyle", "#38bdf8")
			ctx.Set("lineWidth", 2.0)
		}
		ctx.Call("beginPath")
		ctx.Call("arc", cx, cy, innerR, 0, math.Pi*2)
		ctx.Call("stroke")
		return
	}

	// Ampel-Haltelinien (2-Phasen & 4-Phasen mit separater Linksabbieger-Anzeige)
	if t.Junction == game.JunctionLight2 || t.Junction == game.JunctionLight4 {
		drawTrafficLightBars(t, gx, gy, cx, cy, half, cellPx)
	}

	// Abriss-Hinweis (Auslaufend)
	if t.Draining {
		ctx.Set("strokeStyle", "rgba(248, 113, 113, 0.75)")
		ctx.Set("lineWidth", 1.5)
		ctx.Call("setLineDash", []any{3, 3})
		ctx.Call("strokeRect", px+3, py+3, cellPx-6, cellPx-6)
		ctx.Call("setLineDash", []any{})
	}
}

func signalColor(sig game.LightSignal) string {
	switch sig {
	case game.SignalGreen:
		return "#22c55e"
	case game.SignalYellow:
		return "#facc15"
	default:
		return "#ef4444"
	}
}

func drawTrafficLightBars(t *game.Tile, gx, gy int, cx, cy, half, cellPx float64) {
	barDist := half + 2.5
	barThick := math.Max(2.5, cellPx*0.075)
	is4 := t.Junction == game.JunctionLight4

	for d := game.Dir(0); d < 4; d++ {
		if t.Conn&d.Bit() == 0 {
			continue
		}
		sigMain := world.SignalFor(t, gx, gy, d, game.TurnStraight)
		sigLeft := world.SignalFor(t, gx, gy, d, game.TurnLeft)

		ctx.Set("lineWidth", barThick)
		ctx.Set("lineCap", "round")

		drawHalfBar := func(col string, a, b float64) {
			ctx.Set("strokeStyle", col)
			ctx.Call("beginPath")
			switch d {
			case game.DirN: // Einfahrt von Nord -> rechte Hälfte ist links von cx
				ctx.Call("moveTo", cx-half*b, cy-barDist)
				ctx.Call("lineTo", cx-half*a, cy-barDist)
			case game.DirS: // Einfahrt von Süd -> rechte Hälfte ist rechts von cx
				ctx.Call("moveTo", cx+half*a, cy+barDist)
				ctx.Call("lineTo", cx+half*b, cy+barDist)
			case game.DirE: // Einfahrt von Ost -> rechte Hälfte ist oberhalb cy
				ctx.Call("moveTo", cx+barDist, cy-half*b)
				ctx.Call("lineTo", cx+barDist, cy-half*a)
			case game.DirW: // Einfahrt von West -> rechte Hälfte ist unterhalb cy
				ctx.Call("moveTo", cx-barDist, cy+half*a)
				ctx.Call("lineTo", cx-barDist, cy+half*b)
			}
			ctx.Call("stroke")
		}

		if is4 {
			// Äußerer Balken: Geradeaus/Rechts, innerer Balken: Linksabbieger-Phase
			drawHalfBar(signalColor(sigMain), 0.56, 0.92)
			drawHalfBar(signalColor(sigLeft), 0.14, 0.44)
		} else {
			drawHalfBar(signalColor(sigMain), 0.16, 0.90)
		}
	}

	// Kleiner Mittel-Indikator bei 4-Phasen-Ampel (Linksabbieger-Modus erkennbar)
	if is4 {
		ctx.Set("fillStyle", "rgba(56, 189, 248, 0.85)")
		ctx.Call("beginPath")
		ctx.Call("arc", cx, cy, math.Max(2.2, cellPx*0.055), 0, math.Pi*2)
		ctx.Call("fill")
	}
}

func drawOverpassDeck(t *game.Tile, px, py, cellPx float64) {
	cx, cy := px+cellPx/2, py+cellPx/2
	rw := roadWidth(t, cellPx)
	half := rw / 2

	// Weicher Schatten unter dem oberen Brückendeck
	ctx.Call("save")
	ctx.Set("shadowColor", "rgba(2, 6, 16, 0.85)")
	ctx.Set("shadowBlur", 10)
	ctx.Set("fillStyle", "#2a3b55")
	if t.OverpassNSOver {
		ctx.Call("fillRect", cx-half, py, rw, cellPx)
	} else {
		ctx.Call("fillRect", px, cy-half, cellPx, rw)
	}
	ctx.Call("restore")

	// Leuchtende Brücken-Geländer
	ctx.Set("strokeStyle", "rgba(56, 189, 248, 0.72)")
	ctx.Set("lineWidth", 2)
	ctx.Call("beginPath")
	if t.OverpassNSOver {
		ctx.Call("moveTo", cx-half, py+2)
		ctx.Call("lineTo", cx-half, py+cellPx-2)
		ctx.Call("moveTo", cx+half, py+2)
		ctx.Call("lineTo", cx+half, py+cellPx-2)
	} else {
		ctx.Call("moveTo", px+2, cy-half)
		ctx.Call("lineTo", px+cellPx-2, cy-half)
		ctx.Call("moveTo", px+2, cy+half)
		ctx.Call("lineTo", px+cellPx-2, cy+half)
	}
	ctx.Call("stroke")

	// Mittellinie auf der Brücke
	ctx.Set("strokeStyle", "rgba(226, 232, 240, 0.38)")
	ctx.Set("lineWidth", 1.2)
	ctx.Call("setLineDash", []any{4, 4})
	ctx.Call("beginPath")
	if t.OverpassNSOver {
		ctx.Call("moveTo", cx, py)
		ctx.Call("lineTo", cx, py+cellPx)
	} else {
		ctx.Call("moveTo", px, cy)
		ctx.Call("lineTo", px+cellPx, cy)
	}
	ctx.Call("stroke")
	ctx.Call("setLineDash", []any{})
}

func drawOneWayChevron(cx, cy float64, dir game.Dir, size float64) {
	ctx.Call("save")
	ctx.Call("translate", cx, cy)
	var rot float64
	switch dir {
	case game.DirE:
		rot = 0
	case game.DirS:
		rot = math.Pi / 2
	case game.DirW:
		rot = math.Pi
	case game.DirN:
		rot = -math.Pi / 2
	}
	ctx.Call("rotate", rot)
	ctx.Set("strokeStyle", "#38bdf8")
	ctx.Set("lineWidth", 2)
	ctx.Set("lineCap", "round")
	ctx.Set("lineJoin", "round")
	ctx.Call("beginPath")
	ctx.Call("moveTo", -size*0.5, -size*0.7)
	ctx.Call("lineTo", size*0.55, 0)
	ctx.Call("lineTo", -size*0.5, size*0.7)
	ctx.Call("stroke")
	ctx.Call("restore")
}

func drawVehicle(v *game.Vehicle, originX, originY, cellPx float64) {
	vx := originX + v.WorldX*cellPx
	vy := originY + v.WorldY*cellPx

	vLen := v.Length * cellPx
	vWid := cellPx * 0.13
	if v.Kind == game.VehicleTruck {
		vWid = cellPx * 0.145
	}
	if vLen < 7 {
		vLen = 7
	}
	if vWid < 4.5 {
		vWid = 4.5
	}

	// Frist-Warnring erst ab 72 % der Frist zeichnen (sauberes, ruhiges Bild im Normalfluss)
	ratio := v.Age / math.Max(1, v.Deadline)
	if ratio > 0.72 {
		ringR := vLen*0.62 + 3
		if v.Overdue {
			pulse := 0.65 + 0.35*math.Sin(animTime*8)
			ctx.Set("strokeStyle", "rgba(239, 68, 68, "+formatAlpha(pulse)+")")
			ctx.Set("lineWidth", 2.2)
			ctx.Call("beginPath")
			ctx.Call("arc", vx, vy, ringR, 0, math.Pi*2)
			ctx.Call("stroke")
		} else {
			rem := 1.0 - (ratio-0.72)/0.28
			ctx.Set("strokeStyle", "#f59e0b")
			ctx.Set("lineWidth", 1.8)
			ctx.Call("beginPath")
			ctx.Call("arc", vx, vy, ringR, -math.Pi/2, -math.Pi/2+math.Pi*2*rem)
			ctx.Call("stroke")
		}
	}

	ctx.Call("save")
	ctx.Call("translate", vx, vy)
	ctx.Call("rotate", v.Angle)

	// Karosserie
	if v.Kind == game.VehicleExpress {
		ctx.Set("fillStyle", "#f8fafc")
	} else {
		ctx.Set("fillStyle", v.Color)
	}
	roundRectFill(-vLen/2, -vWid/2, vLen, vWid, vWid*0.32)

	// Ziel-Farbmarkierung bei Express-Fahrzeugen + Blaulicht-Strobe
	if v.Kind == game.VehicleExpress {
		ctx.Set("fillStyle", v.Color)
		ctx.Call("fillRect", vLen*0.1, -vWid/2, vLen*0.35, vWid)
		if math.Sin(v.FlashPhase) > 0 {
			ctx.Set("fillStyle", "#38bdf8")
		} else {
			ctx.Set("fillStyle", "#ef4444")
		}
		ctx.Call("beginPath")
		ctx.Call("arc", -vLen*0.08, 0, vWid*0.34, 0, math.Pi*2)
		ctx.Call("fill")
	} else if v.Kind == game.VehicleTruck {
		// Kabinen-Trennlinie beim LKW
		ctx.Set("fillStyle", "rgba(7, 11, 20, 0.45)")
		ctx.Call("fillRect", vLen*0.14, -vWid/2, 1.5, vWid)
	}

	// Scheinwerfer
	ctx.Set("fillStyle", "rgba(255, 255, 255, 0.9)")
	ctx.Call("fillRect", vLen/2-1.4, -vWid/2+0.8, 1.4, vWid*0.26)
	ctx.Call("fillRect", vLen/2-1.4, vWid/2-0.8-vWid*0.26, 1.4, vWid*0.26)

	// Bremslichter
	if v.Braking || v.Speed < 0.12 {
		ctx.Set("fillStyle", "#ef4444")
		ctx.Call("fillRect", -vLen/2-0.8, -vWid/2+0.7, 1.5, vWid-1.4)
	}

	ctx.Call("restore")
}

func drawPortal(p *game.Portal, originX, originY, cellPx float64) {
	cx := originX + (float64(p.X)+0.5)*cellPx
	cy := originY + (float64(p.Y)+0.5)*cellPx

	badgeR := math.Min(14, math.Max(10, cellPx*0.28))
	bx, by := cx, cy
	switch p.Side {
	case game.DirN:
		by = boardY - badgeR - 4
	case game.DirS:
		by = boardY + boardSize + badgeR + 4
	case game.DirW:
		bx = boardX - badgeR - 4
	case game.DirE:
		bx = boardX + boardSize + badgeR + 4
	}

	// Kleiner leuchtender Anschlussbalken direkt an der Brettkante
	ctx.Set("fillStyle", p.Color)
	barLen := cellPx * 0.48
	switch p.Side {
	case game.DirN:
		ctx.Call("fillRect", cx-barLen/2, boardY-2, barLen, 5)
	case game.DirS:
		ctx.Call("fillRect", cx-barLen/2, boardY+boardSize-3, barLen, 5)
	case game.DirW:
		ctx.Call("fillRect", boardX-2, cy-barLen/2, 5, barLen)
	case game.DirE:
		ctx.Call("fillRect", boardX+boardSize-3, cy-barLen/2, 5, barLen)
	}

	// Hinweis-Pulsieren, wenn ein neues Portal noch nicht ans Straßennetz angebunden ist
	tile := &world.Grid[p.Y][p.X]
	needsConnect := tile.ArmCount() < 2
	if needsConnect || (p.Pending && p.BlockedFor > 1.5) {
		pulse := 0.45 + 0.55*math.Abs(math.Sin(animTime*5))
		col := p.Color
		if p.Pending && p.BlockedFor > 2.5 {
			col = "#ef4444"
		}
		ctx.Set("strokeStyle", col)
		ctx.Set("lineWidth", 2.2)
		ctx.Call("beginPath")
		ctx.Call("arc", bx, by, badgeR+3+pulse*4, 0, math.Pi*2)
		ctx.Call("stroke")
	}

	// Portal-Plakette
	ctx.Set("fillStyle", p.Color)
	ctx.Call("beginPath")
	ctx.Call("arc", bx, by, badgeR, 0, math.Pi*2)
	ctx.Call("fill")

	// Schonfrist-Bogen bei frisch freigeschalteten Portalen
	if p.GraceTimer > 0 {
		frac := math.Min(1, p.GraceTimer/14.0)
		ctx.Set("strokeStyle", "#ffffff")
		ctx.Set("lineWidth", 2)
		ctx.Call("beginPath")
		ctx.Call("arc", bx, by, badgeR+2.5, -math.Pi/2, -math.Pi/2+math.Pi*2*frac)
		ctx.Call("stroke")
	}

	ctx.Set("fillStyle", "#04121f")
	ctx.Set("font", "800 12px ui-sans-serif, system-ui, sans-serif")
	ctx.Set("textAlign", "center")
	ctx.Set("textBaseline", "middle")
	ctx.Call("fillText", p.Label, bx, by+0.5)
}

func drawSelectionReticle(px, py, cellPx float64) {
	pad := 2.0
	corner := math.Max(6, cellPx*0.24)
	x0, y0 := px+pad, py+pad
	x1, y1 := px+cellPx-pad, py+cellPx-pad

	ctx.Set("strokeStyle", "#38bdf8")
	ctx.Set("lineWidth", 2.4)
	ctx.Set("lineCap", "round")
	ctx.Call("beginPath")
	// Oben links
	ctx.Call("moveTo", x0, y0+corner)
	ctx.Call("lineTo", x0, y0)
	ctx.Call("lineTo", x0+corner, y0)
	// Oben rechts
	ctx.Call("moveTo", x1-corner, y0)
	ctx.Call("lineTo", x1, y0)
	ctx.Call("lineTo", x1, y0+corner)
	// Unten rechts
	ctx.Call("moveTo", x1, y1-corner)
	ctx.Call("lineTo", x1, y1)
	ctx.Call("lineTo", x1-corner, y1)
	// Unten links
	ctx.Call("moveTo", x0+corner, y1)
	ctx.Call("lineTo", x0, y1)
	ctx.Call("lineTo", x0, y1-corner)
	ctx.Call("stroke")
}

func roundRectPath(x, y, w, h, r float64) {
	if r > w/2 {
		r = w / 2
	}
	if r > h/2 {
		r = h / 2
	}
	ctx.Call("beginPath")
	ctx.Call("moveTo", x+r, y)
	ctx.Call("arcTo", x+w, y, x+w, y+h, r)
	ctx.Call("arcTo", x+w, y+h, x, y+h, r)
	ctx.Call("arcTo", x, y+h, x, y, r)
	ctx.Call("arcTo", x, y, x+w, y, r)
	ctx.Call("closePath")
}

func roundRectFill(x, y, w, h, r float64) {
	roundRectPath(x, y, w, h, r)
	ctx.Call("fill")
}

func roundRectStroke(x, y, w, h, r float64) {
	roundRectPath(x, y, w, h, r)
	ctx.Call("stroke")
}

func formatAlpha(a float64) string {
	v := int(math.Round(a * 100))
	if v < 0 {
		v = 0
	}
	if v > 100 {
		v = 100
	}
	if v == 100 {
		return "1"
	}
	d1 := byte('0' + v/10)
	d2 := byte('0' + v%10)
	return string([]byte{'0', '.', d1, d2})
}
