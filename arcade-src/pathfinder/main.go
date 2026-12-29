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
	"syscall/js"

	"sinclear.de/arcade/pathfinder/game"
)

var (
	document js.Value
	canvas   js.Value
	ctx      js.Value
	shell    js.Value

	board     *game.Board
	mode      string // "free" | "daily"
	levelIdx  int
	hintsOK   bool
	completed bool

	// Canvas-Metriken (CSS-Pixel)
	cssW, cssH     float64
	dpr            float64
	lastCanvasW    int
	lastCanvasH    int
	stageRectX     float64
	stageRectY     float64
	stageRectW     float64
	stageRectH     float64
	boardX         float64
	boardY         float64
	boardSize      float64

	frameFn   js.Func
	ptrDownFn js.Func
	ptrMoveFn js.Func
	ptrUpFn   js.Func
	blurFn    js.Func
	apiFuncs  []js.Func

	activePtr int = -1
)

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
		activePtr = -1
		ok := board.Undo()
		pushHUD()
		return boolInt(ok)
	})

	add("reset", func(this js.Value, args []js.Value) any {
		if board == nil {
			return 0
		}
		activePtr = -1
		board.Reset()
		completed = false
		pushHUD()
		return 1
	})

	add("hint", func(this js.Value, args []js.Value) any {
		if board == nil || !hintsOK {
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
	activePtr = -1
	board = game.NewBoard(lvl)
	completed = false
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
	activePtr = -1
	board = game.NewBoard(lvl)
	completed = false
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
	activePtr = -1
	board.ImportSegments(segs)
	completed = false
	pushHUD()
	return 1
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
	)
}

func checkComplete() {
	if completed || board == nil {
		return
	}
	if board.Completed() {
		completed = true
		callShell("onLevelComplete", levelIdx, board.Moves(), hintsUsed())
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
		return
	}
	board.EndDrag()
	pushHUD()
	checkComplete()
}

func registerEvents() {
	ptrDownFn = js.FuncOf(func(this js.Value, args []js.Value) any {
		if len(args) == 0 || activePtr != -1 || board == nil {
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
		if board.BeginDrag(cell) {
			activePtr = e.Get("pointerId").Int()
		} else {
			board.Cut(cell)
		}
		pushHUD()
		return nil
	})

	ptrMoveFn = js.FuncOf(func(this js.Value, args []js.Value) any {
		if len(args) == 0 || activePtr == -1 || board == nil {
			return nil
		}
		e := args[0]
		if e.Get("pointerId").Int() != activePtr {
			return nil
		}
		if e.Get("pointerType").String() == "mouse" && e.Get("buttons").Int() == 0 {
			finishDrag()
			return nil
		}
		e.Call("preventDefault")
		cell, ok := eventCell(e)
		if !ok {
			return nil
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

	blurFn = js.FuncOf(func(this js.Value, args []js.Value) any {
		if activePtr != -1 {
			finishDrag()
		}
		return nil
	})

	win := js.Global()
	canvas.Call("addEventListener", "pointerdown", ptrDownFn)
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

	// Zellen.
	inset := cell * 0.07
	for y := 0; y < size; y++ {
		for x := 0; x < size; x++ {
			c := board.ColorAt(y*size + x)
			fill := "#151c30"
			if c >= 0 {
				fill = game.Palette[c].Hex
			}
			rx := boardX + float64(x)*cell + inset
			ry := boardY + float64(y)*cell + inset
			rs := cell - 2*inset
			roundRect(rx, ry, rs, rs, cell*0.22)
			ctx.Set("fillStyle", fill)
			ctx.Call("fill")
		}
	}

	// Endpunkte (Kreis + Buchstabe).
	for c, ep := range board.Level.Endpoints() {
		for _, cellIdx := range ep {
			col := cellIdx % size
			row := cellIdx / size
			cx := boardX + float64(col)*cell + cell/2
			cy := boardY + float64(row)*cell + cell/2
			r := cell * 0.32

			ctx.Call("beginPath")
			ctx.Call("arc", cx, cy, r+2, 0, 2*3.141592653589793)
			ctx.Set("fillStyle", "#0b1020")
			ctx.Call("fill")

			ctx.Call("beginPath")
			ctx.Call("arc", cx, cy, r, 0, 2*3.141592653589793)
			ctx.Set("fillStyle", game.Palette[c].Hex)
			ctx.Call("fill")

			ctx.Set("fillStyle", textColor(game.Palette[c].Hex))
			ctx.Set("font", fmt.Sprintf("700 %dpx Chivo, sans-serif", int(cell*0.42)))
			ctx.Set("textAlign", "center")
			ctx.Set("textBaseline", "middle")
			ctx.Call("fillText", game.Palette[c].Letter, cx, cy+1)
		}
	}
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
