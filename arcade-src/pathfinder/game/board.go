package game

// Board ist der veränderliche Spielzustand. Die Pfade werden als geordnete
// Segmente (je Farbe eine Liste von Zellfolgen) geführt, damit U-Turns
// (2×2-Stellen) korrekt als gültige einfache Pfade erkannt werden — eine
// reine Zell→Farbe-Zuordnung wäre dort mehrdeutig (Zyklus vs. Pfad).
type Board struct {
	Level      Level
	grid       []int // Farbe je Zelle (-1 = leer), reine Render-/Abfragehilfe
	segs       []seg // alle Pfad-Segmente
	moves      int
	hintsUsed  int
	undo       []undoState

	dragging  bool
	dragColor int
	dragSeg   int
	dragHead  int
	base      undoState // Snapshot vor dem laufenden Zug
}

type seg struct {
	color int
	cells []int
}

type undoState struct {
	grid []int
	segs []seg
}

func NewBoard(lvl Level) *Board {
	b := &Board{Level: lvl}
	b.resetGrid()
	return b
}

func (b *Board) resetGrid() {
	b.grid = make([]int, b.Level.Size*b.Level.Size)
	for i := range b.grid {
		b.grid[i] = -1
	}
	b.segs = make([]seg, 0, b.Level.K()*2)
	for c, ep := range b.Level.Endpoints() {
		b.segs = append(b.segs, seg{color: c, cells: []int{ep[0]}})
		b.segs = append(b.segs, seg{color: c, cells: []int{ep[1]}})
		b.grid[ep[0]] = c
		b.grid[ep[1]] = c
	}
}

func (b *Board) Size() int         { return b.Level.Size }
func (b *Board) ColorAt(cell int) int { return b.grid[cell] }
func (b *Board) Moves() int        { return b.moves }
func (b *Board) HintsUsed() int    { return b.hintsUsed }
func (b *Board) IsDragging() bool  { return b.dragging }
func (b *Board) IsEndpoint(cell int) bool { return b.Level.isEndpointCell(cell) }
func (b *Board) IsColorSolved(c int) bool { return b.isColorSolved(c) }
func (b *Board) CanUndo() bool     { return len(b.undo) > 0 }
func (b *Board) CanReset() bool    { return b.moves > 0 || len(b.undo) > 0 || b.hasDrawnCell() }

// IsPathEnd meldet, ob cell am Anfang oder Ende ihres Segments liegt und damit
// per Drag weitergezeichnet oder gekürzt werden kann.
func (b *Board) IsPathEnd(cell int) bool {
	c := b.grid[cell]
	if c == -1 {
		return false
	}
	idx, pos := b.findSeg(c, cell)
	if idx < 0 {
		return false
	}
	return pos == 0 || pos == len(b.segs[idx].cells)-1
}

func (b *Board) hasDrawnCell() bool {
	for cell, c := range b.grid {
		if c != -1 && !b.Level.isEndpointCell(cell) {
			return true
		}
	}
	return false
}

func (l Level) isEndpointCell(cell int) bool {
	for _, ep := range l.Endpoints() {
		if ep[0] == cell || ep[1] == cell {
			return true
		}
	}
	return false
}

// cloneState kopiert Gitter und Segmente für Undo.
func (b *Board) cloneState() undoState {
	grid := append([]int(nil), b.grid...)
	segs := make([]seg, len(b.segs))
	for i, s := range b.segs {
		segs[i] = seg{color: s.color, cells: append([]int(nil), s.cells...)}
	}
	return undoState{grid: grid, segs: segs}
}

func (b *Board) restoreState(st undoState) {
	b.grid = st.grid
	b.segs = st.segs
	b.dragging = false
	b.dragHead = 0
}

// ---- Interaktion -----------------------------------------------------------

func (b *Board) BeginDrag(cell int) bool {
	if b.grid[cell] == -1 {
		return false
	}
	c := b.grid[cell]
	idx, pos := b.findSeg(c, cell)
	if idx < 0 {
		return false
	}
	if pos != 0 && pos != len(b.segs[idx].cells)-1 {
		return false // Zelle liegt mitten im Pfad → Cut statt Drag
	}

	// Wachstumsende ist immer das letzte Element.
	if pos == 0 {
		b.segs[idx].cells = reverse(b.segs[idx].cells)
	}

	b.dragging = true
	b.dragColor = c
	b.dragSeg = idx
	b.dragHead = cell
	b.base = b.cloneState()
	return true
}

func (b *Board) Cut(cell int) bool {
	if b.grid[cell] == -1 || b.Level.isEndpointCell(cell) {
		return false
	}
	b.undo = append(b.undo, b.cloneState())
	b.removeCell(cell)
	b.moves++
	return true
}

func (b *Board) DragTo(cell int) bool {
	if !b.dragging {
		return false
	}
	if cell == b.dragHead {
		return false
	}
	if !b.isAdjacent(b.dragHead, cell) {
		return false
	}

	segCells := b.segs[b.dragSeg].cells

	// Zurück über die eigene Spur: kürzen (nur Nicht-Endpunkte entfernen).
	if len(segCells) >= 2 && segCells[len(segCells)-2] == cell {
		if !b.Level.isEndpointCell(b.dragHead) {
			b.segs[b.dragSeg].cells = segCells[:len(segCells)-1]
			b.grid[b.dragHead] = -1
		}
		b.dragHead = cell
		return true
	}

	// Leere Nachbarzelle: erweitern.
	if b.grid[cell] == -1 {
		b.segs[b.dragSeg].cells = append(b.segs[b.dragSeg].cells, cell)
		b.grid[cell] = b.dragColor
		b.dragHead = cell
		return true
	}

	// Gleichfarbiger Endpunkt in anderem Segment: verbinden (Paar abschließen).
	if b.grid[cell] == b.dragColor && b.Level.isEndpointCell(cell) {
		other, _ := b.findSeg(b.dragColor, cell)
		if other >= 0 && other != b.dragSeg {
			b.segs[b.dragSeg].cells = append(b.segs[b.dragSeg].cells, cell)
			b.segs = removeSeg(b.segs, other)
			if b.dragSeg > other {
				b.dragSeg--
			}
			b.dragHead = cell
			return true
		}
		return false
	}

	// Fremde (Nicht-Endpunkt-) Zelle: fremden Pfad auftrennen und übernehmen.
	if b.grid[cell] != b.dragColor && !b.Level.isEndpointCell(cell) {
		b.removeCell(cell)
		b.segs[b.dragSeg].cells = append(b.segs[b.dragSeg].cells, cell)
		b.grid[cell] = b.dragColor
		b.dragHead = cell
		return true
	}

	return false
}

func (b *Board) EndDrag() {
	if !b.dragging {
		return
	}
	b.dragging = false
	now := b.cloneState()
	if !sameState(b.base, now) {
		b.undo = append(b.undo, b.base)
		b.moves++
	}
}

func (b *Board) Undo() bool {
	if b.dragging {
		b.EndDrag()
	}
	if len(b.undo) == 0 {
		return false
	}
	last := b.undo[len(b.undo)-1]
	b.undo = b.undo[:len(b.undo)-1]
	b.restoreState(last)
	if b.moves > 0 {
		b.moves--
	}
	return true
}

func (b *Board) Reset() {
	b.resetGrid()
	b.undo = nil
	b.moves = 0
	b.hintsUsed = 0
	b.dragging = false
}

// Hint deckt ein noch nicht korrekt gelöstes Farbpaar aus der Lösung auf.
func (b *Board) Hint() int {
	for c, path := range b.Level.Paths {
		if b.isColorSolved(c) {
			continue
		}
		b.undo = append(b.undo, b.cloneState())

		// Vorhandene Zellen dieser Farbe entfernen, dann Lösung eintragen.
		b.removeColor(c)
		b.segs = append(b.segs, seg{color: c, cells: append([]int(nil), path...)})
		for _, cell := range path {
			b.grid[cell] = c
		}

		b.moves++
		b.hintsUsed++
		return c
	}
	return -1
}

// ---- Auswertung ------------------------------------------------------------

func (b *Board) FlowsDone() int {
	done := 0
	for c := range b.Level.Paths {
		if b.isColorSolved(c) {
			done++
		}
	}
	return done
}

func (b *Board) Coverage() int {
	total := b.Level.Size * b.Level.Size
	filled := 0
	for _, c := range b.grid {
		if c != -1 {
			filled++
		}
	}
	return filled * 100 / total
}

func (b *Board) Completed() bool {
	for _, c := range b.grid {
		if c == -1 {
			return false
		}
	}
	for c := range b.Level.Paths {
		if !b.isColorSolved(c) {
			return false
		}
	}
	return true
}

// Segment ist die exportierte Form eines Pfad-Segments (für die WASM-Schicht).
type Segment struct {
	Color int
	Cells []int
}

// ExportSegments liefert eine Kopie der geordneten Segmente.
func (b *Board) ExportSegments() []Segment {
	out := make([]Segment, len(b.segs))
	for i, s := range b.segs {
		out[i] = Segment{Color: s.color, Cells: append([]int(nil), s.cells...)}
	}
	return out
}

// ImportSegments setzt den Zustand (Daily-Fortsetzung) aus geordneten
// Segmenten und baut das Gitter neu auf.
func (b *Board) ImportSegments(in []Segment) {
	b.resetGrid()
	b.undo = nil
	b.moves = 0
	b.hintsUsed = 0
	b.segs = make([]seg, len(in))
	for i, s := range in {
		b.segs[i] = seg{color: s.Color, cells: append([]int(nil), s.Cells...)}
		for _, cell := range s.Cells {
			b.grid[cell] = s.Color
		}
	}
}

func (b *Board) isColorSolved(c int) bool {
	count := 0
	var the *seg
	for i := range b.segs {
		if b.segs[i].color != c {
			continue
		}
		count++
		if count > 1 {
			return false
		}
		the = &b.segs[i]
	}
	if count != 1 || the == nil || len(the.cells) < 2 {
		return false
	}
	ep := b.Level.Endpoints()[c]
	first := the.cells[0]
	last := the.cells[len(the.cells)-1]
	return (first == ep[0] && last == ep[1]) || (first == ep[1] && last == ep[0])
}

// ---- Helfer ----------------------------------------------------------------

func (b *Board) findSeg(color, cell int) (int, int) {
	for i := range b.segs {
		if b.segs[i].color != color {
			continue
		}
		for pos, c := range b.segs[i].cells {
			if c == cell {
				return i, pos
			}
		}
	}
	return -1, -1
}

// removeCell entfernt eine Zelle aus ihrem Segment und trennt das Segment bei
// Bedarf in zwei Teile auf.
func (b *Board) removeCell(cell int) {
	color := b.grid[cell]
	if color == -1 {
		return
	}
	idx, pos := b.findSeg(color, cell)
	if idx < 0 {
		return
	}
	b.grid[cell] = -1
	s := b.segs[idx]
	if pos == 0 {
		b.segs[idx].cells = s.cells[1:]
	} else if pos == len(s.cells)-1 {
		b.segs[idx].cells = s.cells[:len(s.cells)-1]
	} else {
		left := append([]int(nil), s.cells[:pos]...)
		right := append([]int(nil), s.cells[pos+1:]...)
		b.segs[idx] = seg{color: color, cells: left}
		b.segs = append(b.segs, seg{color: color, cells: right})
	}
}

func (b *Board) removeColor(c int) {
	kept := b.segs[:0]
	for _, s := range b.segs {
		if s.color == c {
			for _, cell := range s.cells {
				if !b.Level.isEndpointCell(cell) {
					b.grid[cell] = -1
				}
			}
			continue
		}
		kept = append(kept, s)
	}
	b.segs = kept
}

func (b *Board) isAdjacent(a, cell int) bool {
	for _, nb := range b.Level.Adjacent(a) {
		if nb == cell {
			return true
		}
	}
	return false
}

func reverse(cells []int) []int {
	for i, j := 0, len(cells)-1; i < j; i, j = i+1, j-1 {
		cells[i], cells[j] = cells[j], cells[i]
	}
	return cells
}

func removeSeg(segs []seg, idx int) []seg {
	copy(segs[idx:], segs[idx+1:])
	return segs[:len(segs)-1]
}

func sameState(a, b undoState) bool {
	if len(a.grid) != len(b.grid) || len(a.segs) != len(b.segs) {
		return false
	}
	for i := range a.grid {
		if a.grid[i] != b.grid[i] {
			return false
		}
	}
	for i := range a.segs {
		if a.segs[i].color != b.segs[i].color || len(a.segs[i].cells) != len(b.segs[i].cells) {
			return false
		}
		for j := range a.segs[i].cells {
			if a.segs[i].cells[j] != b.segs[i].cells[j] {
				return false
			}
		}
	}
	return true
}
