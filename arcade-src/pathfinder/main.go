//go:build js && wasm

// Pfadfinder — Go/WASM-Spielschicht.
//
// Go besitzt Generator, Spiellogik, Rendering und Pointer-Eingabe auf dem
// Canvas. Die JS-Schale (public/arcade/pathfinder/game.js) kümmert sich um
// Session-Token, Daily-/Fortschritts-API, HUD/Overlays und das WASM-Laden.
package main

import (
	"encoding/json"
	"fmt"
	"math"
	"syscall/js"

	"sinclear.de/arcade/pathfinder/game"
)

const (
	completeDelayMs = 450.0
	fontStack       = `system-ui, -apple-system, "Segoe UI", Roboto, sans-serif`
)

type rgbColor struct {
	r, g, b int
}

var (
	document js.Value
	canvas   js.Value
	ctx      js.Value
	shell    js.Value

	board            *game.Board
	mode             string // "free" | "daily"
	levelIdx         int
	hintsOK          bool
	completed        bool
	completeNotified bool
	completeAtMs     float64

	// Canvas-Metriken (CSS-Pixel)
	cssW, cssH float64
	dpr        float64
	lastCanvasW int
	lastCanvasH int
	stageRectX float64
	stageRectY float64
	stageRectW float64
	stageRectH float64
	boardX     float64
	boardY     float64
	boardSize  float64

	frameFn    js.Func
	ptrDownFn  js.Func
	ptrMoveFn  js.Func
	ptrUpFn    js.Func
	ptrLeaveFn js.Func
	blurFn     js.Func
	apiFuncs   []js.Func

	activePtr  int    = -1
	hoverCell  int    = -1
	lastCursor string = "default"
	paletteRGB []rgbColor
)

func init() {
	paletteRGB = make([]rgbColor, len(game.Palette))
	for i, c := range game.Palette {
		var r, g, b int
		fmt.Sscanf(c.Hex, "#%02x%02x%02x", &r, &g, &b)
		paletteRGB[i] = rgbColor{r: r, g: g, b: b}
	}
}

func main() {
	document = js.Global().Get("document")
	shell = js.Global().Get("pathfinderShell")

	canvas = document.Call("getElementById", "game")
	ctx = canvas.Call("getContext", "2d", map[string]any{"alpha": false})

	registerAPI()
	registerEvents()

	frameFn = js.FuncOf(frame)
	js.Global().Call("requestAnimationFrame", frameFn)

	select {}
}

// ---- JS-Bridge -------------------------------------------------------------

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

	add("freeStart", func(this js.Value, args []js.Value) any {
		if len(args) < 2 {
			return 0
		}
		size := args[0].Int()
		level := args[1].Int()
		return startFree(size, level)
	})

	add("dailyStart", func(this js.Value, args []js.Value) any {
		if len(args) < 2 {
			return 0
		}
		return startDaily(args[0].String(), args[1].Int())
	})

	add("exportState", func(this js.Value, args []js.Value) any {
		return exportState()
	})

	add("restoreState", func(this js.Value, args []js.Value) any {
		if len(args) < 1 {
			return 0
		}
		return restoreState(args[0].String())
	})

	add("undo", func(this js.Value, args []js.Value) any {
		if board == nil {
			return 0
		}
		resetInteraction()
		resetCompletion()
		ok := board.Undo()
		pushHUD()
		return boolInt(ok)
	})

	add("reset", func(this js.Value, args []js.Value) any {
		if board == nil {
			return 0
		}
		resetInteraction()
		resetCompletion()
		board.Reset()
		pushHUD()
		return 1
	})

	add("hint", func(this js.Value, args []js.Value) any {
		if board == nil || !hintsOK || completed {
			return 0
		}
		c := board.Hint()
		pushHUD()
		if c >= 0 {
			checkComplete()
		}
		return boolInt(c >= 0)
	})

	add("hud", func(this js.Value, args []js.Value) any {
		pushHUD()
		return nil
	})

	// Freie Zeichenflaeche unterhalb des HUD (CSS-Pixel relativ zum Canvas).
	add("setStageRect", func(this js.Value, args []js.Value) any {
		if len(args) < 4 {
			return nil
		}
		stageRectX = args[0].Float()
		stageRectY = args[1].Float()
		stageRectW = args[2].Float()
		stageRectH = args[3].Float()
		return nil
	})

	js.Global().Set("pathfinder", api)
}

// ---- Spielzustand ----------------------------------------------------------

func startFree(size, level int) int {
	if size != 5 && size != 7 && size != 9 {
		return 0
	}
	lvl, err := game.Generate(game.FreeSeed(size, level), size)
	if err != nil {
		return 0
	}
	mode = "free"
	levelIdx = level
	hintsOK = true
	resetInteraction()
	resetCompletion()
	board = game.NewBoard(lvl)
	pushHUD()
	return 1
}

func startDaily(seedHex string, index int) int {
	seed, ok := game.SeedFromHex(seedHex)
	if !ok {
		return 0
	}
	size := game.SizeForDailyIndex(index)
	lvl, err := game.Generate(game.DailyLevelSeed(seed, index), size)
	if err != nil {
		return 0
	}
	mode = "daily"
	levelIdx = index
	hintsOK = false
	resetInteraction()
	resetCompletion()
	board = game.NewBoard(lvl)
	pushHUD()
	return 1
}

type segJSON struct {
	Color int   `json:"color"`
	Cells []int `json:"cells"`
}

type stateJSON struct {
	LevelIndex int       `json:"levelIndex"`
	Segs       []segJSON `json:"segs"`
}

func exportState() string {
	if board == nil {
		return "{}"
	}
	segs := board.ExportSegments()
	out := make([]segJSON, len(segs))
	for i, s := range segs {
		out[i] = segJSON{Color: s.Color, Cells: s.Cells}
	}
	b, _ := json.Marshal(stateJSON{LevelIndex: levelIdx, Segs: out})
	return string(b)
}

func restoreState(raw string) int {
	if board == nil || mode != "daily" {
		return 0
	}
	var st stateJSON
	if json.Unmarshal([]byte(raw), &st) != nil {
		return 0
	}
	if st.LevelIndex != levelIdx {
		return 0
	}
	segs := make([]game.Segment, len(st.Segs))
	for i, s := range st.Segs {
		segs[i] = game.Segment{Color: s.Color, Cells: s.Cells}
	}
	resetInteraction()
	resetCompletion()
	board.ImportSegments(segs)
	pushHUD()
	return 1
}

func resetInteraction() {
	activePtr = -1
	hoverCell = -1
	setCursor("default")
}

func resetCompletion() {
	completed = false
	completeNotified = false
	completeAtMs = 0
}

func nowMs() float64 {
	perf := js.Global().Get("performance")
	if !perf.IsUndefined() && !perf.IsNull() {
		fn := perf.Get("now")
		if fn.Type() == js.TypeFunction {
			return perf.Call("now").Float()
		}
	}
	return js.Global().Get("Date").Call("now").Float()
}

func setCursor(cursor string) {
	if cursor == lastCursor || canvas.IsUndefined() || canvas.IsNull() {
		return
	}
	style := canvas.Get("style")
	if style.IsUndefined() || style.IsNull() {
		return
	}
	style.Set("cursor", cursor)
	lastCursor = cursor
}

func updateHoverCursor() {
	if activePtr != -1 {
		setCursor("grabbing")
		return
	}
	if board == nil || completed || hoverCell < 0 {
		setCursor("default")
		return
	}
	if board.IsPathEnd(hoverCell) {
		setCursor("grab")
	} else if board.ColorAt(hoverCell) != -1 {
		setCursor("pointer")
	} else {
		setCursor("default")
	}
}

func pushHUD() {
	if board == nil {
		return
	}
	callShell(
		"onHud",
		board.FlowsDone(),
		board.Level.K(),
		board.Coverage(),
		board.Moves(),
		board.CanUndo(),
		board.CanReset(),
	)
}

func checkComplete() {
	if completed || board == nil {
		return
	}
	if board.Completed() {
		completed = true
		completeNotified = false
		completeAtMs = nowMs()
		resetInteraction()
	}
}

func hintsUsed() int {
	if board == nil {
		return 0
	}
	return board.HintsUsed()
}

func boolInt(b bool) int {
	if b {
		return 1
	}
	return 0
}

// ---- Pointer-Eingabe -------------------------------------------------------

func finishDrag() {
	activePtr = -1
	if board == nil {
		setCursor("default")
		return
	}
	board.EndDrag()
	pushHUD()
	checkComplete()
	updateHoverCursor()
}

func registerEvents() {
	ptrDownFn = js.FuncOf(func(this js.Value, args []js.Value) any {
		if len(args) == 0 || activePtr != -1 || board == nil || completed {
			return nil
		}
		e := args[0]
		if e.Get("pointerType").String() == "mouse" && e.Get("button").Int() != 0 {
			return nil
		}
		cell, ok := eventCell(e)
		if !ok {
			return nil
		}
		e.Call("preventDefault")
		if e.Get("pointerType").String() == "mouse" {
			hoverCell = cell
		}
		if board.BeginDrag(cell) {
			activePtr = e.Get("pointerId").Int()
			if e.Get("pointerType").String() == "mouse" {
				setCursor("grabbing")
			}
		} else {
			board.Cut(cell)
			updateHoverCursor()
		}
		pushHUD()
		return nil
	})

	ptrMoveFn = js.FuncOf(func(this js.Value, args []js.Value) any {
		if len(args) == 0 || board == nil {
			return nil
		}
		e := args[0]
		isMouse := e.Get("pointerType").String() == "mouse"

		if activePtr == -1 {
			if isMouse && !completed {
				if cell, ok := eventCell(e); ok {
					hoverCell = cell
				} else {
					hoverCell = -1
				}
				updateHoverCursor()
			}
			return nil
		}

		if e.Get("pointerId").Int() != activePtr {
			return nil
		}
		if isMouse && e.Get("buttons").Int() == 0 {
			finishDrag()
			return nil
		}
		e.Call("preventDefault")
		cell, ok := eventCell(e)
		if !ok {
			return nil
		}
		if isMouse {
			hoverCell = cell
		}
		if board.DragTo(cell) {
			pushHUD()
		}
		return nil
	})

	ptrUpFn = js.FuncOf(func(this js.Value, args []js.Value) any {
		if len(args) == 0 || activePtr == -1 || board == nil {
			return nil
		}
		if args[0].Get("pointerId").Int() != activePtr {
			return nil
		}
		finishDrag()
		return nil
	})

	ptrLeaveFn = js.FuncOf(func(this js.Value, args []js.Value) any {
		if activePtr == -1 {
			hoverCell = -1
			setCursor("default")
		}
		return nil
	})

	blurFn = js.FuncOf(func(this js.Value, args []js.Value) any {
		hoverCell = -1
		if activePtr != -1 {
			finishDrag()
		} else {
			setCursor("default")
		}
		return nil
	})

	win := js.Global()
	canvas.Call("addEventListener", "pointerdown", ptrDownFn)
	canvas.Call("addEventListener", "pointerleave", ptrLeaveFn)
	win.Call("addEventListener", "pointermove", ptrMoveFn)
	win.Call("addEventListener", "pointerup", ptrUpFn)
	win.Call("addEventListener", "pointercancel", ptrUpFn)
	win.Call("addEventListener", "blur", blurFn)
}

func eventCell(e js.Value) (int, bool) {
	if board == nil || boardSize <= 0 {
		return 0, false
	}
	rect := canvas.Call("getBoundingClientRect")
	// Canvas-Koordinaten in CSS-Pixeln (identisch zu boardX/boardY/boardSize).
	x := e.Get("clientX").Float() - rect.Get("left").Float()
	y := e.Get("clientY").Float() - rect.Get("top").Float()

	if x < boardX || y < boardY || x > boardX+boardSize || y > boardY+boardSize {
		return 0, false
	}
	cellSize := boardSize / float64(board.Size())
	col := int((x - boardX) / cellSize)
	row := int((y - boardY) / cellSize)
	if col < 0 || col >= board.Size() || row < 0 || row >= board.Size() {
		return 0, false
	}
	return row*board.Size() + col, true
}

// ---- Rendering -------------------------------------------------------------

func frame(this js.Value, args []js.Value) any {
	cssW = canvas.Get("clientWidth").Float()
	cssH = canvas.Get("clientHeight").Float()
	if cssW > 0 && cssH > 0 {
		dpr = js.Global().Get("devicePixelRatio").Float()
		if dpr < 1 {
			dpr = 1
		}
		if dpr > 2 {
			dpr = 2
		}
		targetW := int(cssW * dpr)
		targetH := int(cssH * dpr)
		// Canvas-Größe nur bei Aenderung setzen; jedes Setzen leert den Puffer.
		if targetW != lastCanvasW || targetH != lastCanvasH {
			canvas.Set("width", targetW)
			canvas.Set("height", targetH)
			lastCanvasW = targetW
			lastCanvasH = targetH
		}
		draw()
	}
	if completed && !completeNotified && board != nil && nowMs()-completeAtMs >= completeDelayMs {
		completeNotified = true
		callShell("onLevelComplete", levelIdx, board.Moves(), hintsUsed())
	}
	js.Global().Call("requestAnimationFrame", frameFn)
	return nil
}

func draw() {
	ctx.Call("setTransform", dpr, 0, 0, dpr, 0, 0)
	ctx.Set("fillStyle", "#0b1020")
	ctx.Call("fillRect", 0, 0, cssW, cssH)

	if board == nil {
		return
	}

	// Zeichenflaeche: vom HUD gemeldeter Stage-Bereich, sonst ganzer Viewport.
	areaX, areaY, areaW, areaH := 0.0, 0.0, cssW, cssH
	if stageRectW > 0 && stageRectH > 0 {
		areaX, areaY, areaW, areaH = stageRectX, stageRectY, stageRectW, stageRectH
	}

	pad := 14.0
	boardSize = min(areaW, areaH) - 2*pad
	if boardSize < 60 {
		boardSize = min(areaW, areaH)
	}
	boardX = areaX + (areaW-boardSize)/2
	boardY = areaY + (areaH-boardSize)/2

	size := board.Size()
	cell := boardSize / float64(size)
	k := board.Level.K()

	solved := make([]bool, k)
	for c := 0; c < k; c++ {
		solved[c] = board.IsColorSolved(c)
	}

	// Sanfter Puls während der kurzen Abschluss-Pause.
	pulse := 0.0
	if completed {
		elapsed := nowMs() - completeAtMs
		pulse = 0.5 + 0.5*math.Sin(elapsed/completeDelayMs*math.Pi)
	}

	// 1. Kästchen (dunkles Gitter, Pfadzellen dezent getönt).
	inset := cell * 0.055
	cellR := cell * 0.20
	borderW := max(1.0, cell*0.018)
	for y := 0; y < size; y++ {
		for x := 0; x < size; x++ {
			idx := y*size + x
			c := board.ColorAt(idx)
			rx := boardX + float64(x)*cell + inset
			ry := boardY + float64(y)*cell + inset
			rs := cell - 2*inset

			fill := "#151c30"
			stroke := "rgba(255, 255, 255, 0.05)"
			if c >= 0 {
				if solved[c] {
					fill = rgba(c, 0.24+0.10*pulse)
					stroke = rgba(c, 0.44+0.26*pulse)
				} else {
					fill = rgba(c, 0.13)
					stroke = rgba(c, 0.22)
				}
			}

			roundRect(rx, ry, rs, rs, cellR)
			ctx.Set("fillStyle", fill)
			ctx.Call("fill")
			ctx.Set("strokeStyle", stroke)
			ctx.Set("lineWidth", borderW)
			ctx.Call("stroke")

			if idx == hoverCell && activePtr == -1 && !completed {
				roundRect(rx, ry, rs, rs, cellR)
				ctx.Set("fillStyle", "rgba(255, 255, 255, 0.06)")
				ctx.Call("fill")
				if board.IsPathEnd(idx) {
					ctx.Set("strokeStyle", "rgba(255, 255, 255, 0.34)")
				} else if c >= 0 {
					ctx.Set("strokeStyle", "rgba(255, 255, 255, 0.20)")
				} else {
					ctx.Set("strokeStyle", "rgba(255, 255, 255, 0.12)")
				}
				ctx.Set("lineWidth", max(1.2, cell*0.025))
				ctx.Call("stroke")
			}
		}
	}

	// 2. Pfad-Linien (abgerundete Rohre mit dunklem Schatten-Rand & Glow).
	ctx.Set("lineCap", "round")
	ctx.Set("lineJoin", "round")
	segs := board.ExportSegments()
	casingW := cell * 0.46
	pipeW := cell * 0.34
	glowW := cell * 0.54
	tipR := cell * 0.19
	tipRimR := cell * 0.24

	cellCenter := func(cellIdx int) (float64, float64) {
		col := cellIdx % size
		row := cellIdx / size
		return boardX + float64(col)*cell + cell/2, boardY + float64(row)*cell + cell/2
	}

	traceSeg := func(cells []int) {
		ctx.Call("beginPath")
		sx, sy := cellCenter(cells[0])
		ctx.Call("moveTo", sx, sy)
		for _, ci := range cells[1:] {
			px, py := cellCenter(ci)
			ctx.Call("lineTo", px, py)
		}
	}

	for _, s := range segs {
		if len(s.Cells) == 0 {
			continue
		}
		hex := game.Palette[s.Color].Hex
		isSolved := s.Color >= 0 && s.Color < k && solved[s.Color]

		if len(s.Cells) >= 2 {
			// Sanfter Glow hinter gelösten Linien (verstärkt beim Level-Abschluss).
			if isSolved {
				traceSeg(s.Cells)
				ctx.Set("strokeStyle", rgba(s.Color, 0.16+0.18*pulse))
				ctx.Set("lineWidth", glowW)
				ctx.Call("stroke")
			}

			// Dunkler Rand / Schatten für klare Trennung zwischen parallelen Bahnen.
			traceSeg(s.Cells)
			ctx.Set("strokeStyle", "rgba(5, 8, 18, 0.65)")
			ctx.Set("lineWidth", casingW)
			ctx.Call("stroke")

			// Eigentliche farbige Rohr-Linie.
			traceSeg(s.Cells)
			ctx.Set("strokeStyle", hex)
			ctx.Set("lineWidth", pipeW)
			ctx.Call("stroke")

			// Offene Nicht-Endpunkt-Spitzen als klar greifbare Kreise markieren.
			ends := [2]int{s.Cells[0], s.Cells[len(s.Cells)-1]}
			for _, tip := range ends {
				if board.IsEndpoint(tip) {
					continue
				}
				tx, ty := cellCenter(tip)
				fillCircle(tx, ty, tipRimR, "rgba(5, 8, 18, 0.65)")
				fillCircle(tx, ty, tipR, hex)
			}
		} else if !board.IsEndpoint(s.Cells[0]) {
			// Isolierte einzelne Pfadzelle (z. B. nach Cut).
			tx, ty := cellCenter(s.Cells[0])
			fillCircle(tx, ty, tipRimR, "rgba(5, 8, 18, 0.65)")
			fillCircle(tx, ty, tipR, hex)
		}
	}

	// 3. Endpunkte (Kreis + Buchstabe über den Linien).
	epR := cell * 0.32
	epRimR := epR + max(2.0, cell*0.04)
	epGlowR := epR + cell*0.10
	fontSize := max(10, int(cell*0.40))
	ctx.Set("font", fmt.Sprintf("700 %dpx %s", fontSize, fontStack))
	ctx.Set("textAlign", "center")
	ctx.Set("textBaseline", "middle")

	for c, ep := range board.Level.Endpoints() {
		hex := game.Palette[c].Hex
		fg := textColor(hex)
		isSolved := solved[c]
		for _, cellIdx := range ep {
			cx, cy := cellCenter(cellIdx)
			if isSolved {
				fillCircle(cx, cy, epGlowR, rgba(c, 0.22+0.20*pulse))
			}
			fillCircle(cx, cy, epRimR, "#0b1020")
			fillCircle(cx, cy, epR, hex)
			ctx.Set("fillStyle", fg)
			ctx.Call("fillText", game.Palette[c].Letter, cx, cy+1)
		}
	}
}

func fillCircle(cx, cy, r float64, style string) {
	ctx.Call("beginPath")
	ctx.Call("arc", cx, cy, r, 0, 2*math.Pi)
	ctx.Set("fillStyle", style)
	ctx.Call("fill")
}

func rgba(colorIdx int, alpha float64) string {
	if colorIdx < 0 || colorIdx >= len(paletteRGB) {
		return fmt.Sprintf("rgba(21, 28, 48, %.3f)", alpha)
	}
	c := paletteRGB[colorIdx]
	return fmt.Sprintf("rgba(%d, %d, %d, %.3f)", c.r, c.g, c.b, alpha)
}

func roundRect(x, y, w, h, r float64) {
	ctx.Call("beginPath")
	ctx.Call("moveTo", x+r, y)
	ctx.Call("lineTo", x+w-r, y)
	ctx.Call("quadraticCurveTo", x+w, y, x+w, y+r)
	ctx.Call("lineTo", x+w, y+h-r)
	ctx.Call("quadraticCurveTo", x+w, y+h, x+w-r, y+h)
	ctx.Call("lineTo", x+r, y+h)
	ctx.Call("quadraticCurveTo", x, y+h, x, y+h-r)
	ctx.Call("lineTo", x, y+r)
	ctx.Call("quadraticCurveTo", x, y, x+r, y)
	ctx.Call("closePath")
}

func textColor(hex string) string {
	var r, g, b int
	fmt.Sscanf(hex, "#%02x%02x%02x", &r, &g, &b)
	lum := 0.299*float64(r) + 0.587*float64(g) + 0.114*float64(b)
	if lum > 165 {
		return "#0b1020"
	}
	return "#ffffff"
}
