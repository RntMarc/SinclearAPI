package game

// Board ist der veränderliche Spielzustand. Jede Farbe besitzt höchstens einen
// einzigen einfachen Pfad (geordnete Zellfolge ab einem ihrer beiden Endpunkte).
// Dadurch sind U-Turns (2×2-Stellen) eindeutig, und Verzweigungen, Diagonalen
// oder abgetrennte Restsegmente sind strukturell ausgeschlossen.
type Board struct {
	Level     Level
	grid      []int   // Farbe je Zelle (-1 = leer)
	paths     [][]int // aktiver Pfad je Farbe (nil oder [epStart, ..., head])
	moves     int
	hintsUsed int
	undo      []undoState

	dragging  bool
	dragColor int
	dragHead  int
	base      undoState // Snapshot vor dem laufenden Zug
}

type undoState struct {
	grid  []int
	paths [][]int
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
	b.paths = make([][]int, b.Level.K())
	for c, ep := range b.Level.Endpoints() {
		b.grid[ep[0]] = c
		b.grid[ep[1]] = c
	}
}

func (b *Board) Size() int                { return b.Level.Size }
func (b *Board) ColorAt(cell int) int     { return b.grid[cell] }
func (b *Board) Moves() int               { return b.moves }
func (b *Board) HintsUsed() int           { return b.hintsUsed }
func (b *Board) IsDragging() bool         { return b.dragging }
func (b *Board) IsEndpoint(cell int) bool { return b.Level.isEndpointCell(cell) }
func (b *Board) IsColorSolved(c int) bool { return b.isColorSolved(c) }
func (b *Board) CanUndo() bool            { return len(b.undo) > 0 }
func (b *Board) CanReset() bool           { return b.moves > 0 || len(b.undo) > 0 || b.hasDrawnCell() }

// IsPathEnd meldet, ob cell ein Endpunkt oder die offene Spitze eines Pfads ist
// und damit direkt per Drag gegriffen werden kann.
func (b *Board) IsPathEnd(cell int) bool {
	c := b.grid[cell]
	if c == -1 {
		return false
	}
	if b.Level.isEndpointCell(cell) {
		return true
	}
	p := b.paths[c]
	return len(p) > 0 && p[len(p)-1] == cell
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

// cloneState kopiert Gitter und Pfade für Undo.
func (b *Board) cloneState() undoState {
	grid := append([]int(nil), b.grid...)
	paths := make([][]int, len(b.paths))
	for i, p := range b.paths {
		if len(p) > 0 {
			paths[i] = append([]int(nil), p...)
		}
	}
	return undoState{grid: grid, paths: paths}
}

func (b *Board) restoreState(st undoState) {
	b.grid = st.grid
	b.paths = st.paths
	b.dragging = false
	b.dragColor = -1
	b.dragHead = -1
}

// ---- Interaktion -----------------------------------------------------------

// BeginDrag startet einen Zug auf einem Endpunkt oder einer Pfadzelle:
//   - Endpunkt: setzt den bisherigen Pfad dieser Farbe zurück und startet neu.
//   - Pfadzelle: kürzt den Pfad bis zu dieser Zelle und zieht von dort weiter.
func (b *Board) BeginDrag(cell int) bool {
	if cell < 0 || cell >= len(b.grid) || b.grid[cell] == -1 {
		return false
	}
	c := b.grid[cell]

	b.base = b.cloneState()

	if b.Level.isEndpointCell(cell) {
		b.clearPath(c)
		b.paths[c] = []int{cell}
	} else {
		pos := indexOf(b.paths[c], cell)
		if pos < 0 {
			return false
		}
		b.truncatePath(c, pos+1)
	}

	b.dragging = true
	b.dragColor = c
	b.dragHead = cell
	return true
}

// Cut trennt einen Pfad vor cell auf (entfernt cell und alle folgenden Zellen).
func (b *Board) Cut(cell int) bool {
	if cell < 0 || cell >= len(b.grid) || b.grid[cell] == -1 || b.Level.isEndpointCell(cell) {
		return false
	}
	c := b.grid[cell]
	pos := indexOf(b.paths[c], cell)
	if pos < 0 {
		return false
	}
	b.undo = append(b.undo, b.cloneState())
	b.truncatePath(c, pos)
	b.moves++
	return true
}

func (b *Board) DragTo(cell int) bool {
	if !b.dragging || cell < 0 || cell >= len(b.grid) {
		return false
	}
	if cell == b.dragHead {
		return false
	}
	if !b.isAdjacent(b.dragHead, cell) {
		return false
	}

	c := b.dragColor
	p := b.paths[c]
	if len(p) == 0 {
		return false
	}

	// Auf eine frühere Zelle des eigenen Pfads zurückziehen: bis dorthin kürzen.
	if pos := indexOf(p, cell); pos >= 0 {
		b.truncatePath(c, pos+1)
		b.dragHead = cell
		return true
	}

	// Wenn der Pfad bereits am Ziel-Endpunkt abgeschlossen ist, nicht über ihn
	// hinaus weiterzeichnen (nur Zurückziehen ist erlaubt).
	if len(p) >= 2 && b.Level.isEndpointCell(b.dragHead) {
		return false
	}

	// Leere Nachbarzelle: erweitern.
	if b.grid[cell] == -1 {
		b.paths[c] = append(p, cell)
		b.grid[cell] = c
		b.dragHead = cell
		return true
	}

	// Gleichfarbiger Ziel-Endpunkt: Paar abschließen.
	if b.grid[cell] == c && b.Level.isEndpointCell(cell) {
		b.paths[c] = append(p, cell)
		b.dragHead = cell
		return true
	}

	// Fremde Nicht-Endpunkt-Zelle: fremden Pfad dort abtrennen und Zelle übernehmen.
	if b.grid[cell] != c && !b.Level.isEndpointCell(cell) {
		other := b.grid[cell]
		if pos := indexOf(b.paths[other], cell); pos >= 0 {
			b.truncatePath(other, pos)
		} else {
			b.grid[cell] = -1
		}
		b.paths[c] = append(p, cell)
		b.grid[cell] = c
		b.dragHead = cell
		return true
	}

	return false
}

func (b *Board) EndDrag() {
	if !b.dragging {
		return
	}
	c := b.dragColor
	b.dragging = false
	b.dragColor = -1
	b.dragHead = -1

	// Ein einzelner angetippter Endpunkt ist noch kein gezeichneter Pfad.
	if c >= 0 && c < len(b.paths) && len(b.paths[c]) <= 1 {
		b.paths[c] = nil
	}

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
	b.dragColor = -1
	b.dragHead = -1
}

// Hint deckt ein noch nicht korrekt gelöstes Farbpaar aus der Lösung auf.
func (b *Board) Hint() int {
	for c, path := range b.Level.Paths {
		if b.isColorSolved(c) {
			continue
		}
		b.undo = append(b.undo, b.cloneState())

		// Vorhandenen Pfad dieser Farbe entfernen und fremde Pfade auf den
		// Lösungszellen sauber kürzen.
		b.clearPath(c)
		for _, cell := range path {
			other := b.grid[cell]
			if other != -1 && other != c && !b.Level.isEndpointCell(cell) {
				if pos := indexOf(b.paths[other], cell); pos >= 0 {
					b.truncatePath(other, pos)
				} else {
					b.grid[cell] = -1
				}
			}
		}

		b.paths[c] = append([]int(nil), path...)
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

// ExportSegments liefert eine Kopie aller aktiven Pfade (mind. 2 Zellen).
func (b *Board) ExportSegments() []Segment {
	out := make([]Segment, 0, len(b.paths))
	for c, p := range b.paths {
		if len(p) < 2 {
			continue
		}
		out = append(out, Segment{Color: c, Cells: append([]int(nil), p...)})
	}
	return out
}

// ImportSegments setzt den Zustand (Daily-Fortsetzung) aus geordneten
// Segmenten und baut das Gitter regelkonform neu auf.
func (b *Board) ImportSegments(in []Segment) {
	b.resetGrid()
	b.undo = nil
	b.moves = 0
	b.hintsUsed = 0
	b.dragging = false
	b.dragColor = -1
	b.dragHead = -1

	eps := b.Level.Endpoints()
	for _, s := range in {
		if s.Color < 0 || s.Color >= len(b.paths) || len(s.Cells) < 2 {
			continue
		}
		cells := append([]int(nil), s.Cells...)
		ep := eps[s.Color]
		if cells[0] != ep[0] && cells[0] != ep[1] {
			if cells[len(cells)-1] == ep[0] || cells[len(cells)-1] == ep[1] {
				reverse(cells)
			} else {
				continue // abgetrenntes Segment ohne Endpunkt verwerfen
			}
		}
		if !b.isValidPath(s.Color, cells) {
			continue
		}
		b.clearPath(s.Color)
		b.paths[s.Color] = cells
		for _, cell := range cells {
			b.grid[cell] = s.Color
		}
	}
}

func (b *Board) isValidPath(color int, cells []int) bool {
	if len(cells) < 2 {
		return false
	}
	seen := make(map[int]bool, len(cells))
	for i, cell := range cells {
		if cell < 0 || cell >= len(b.grid) || seen[cell] {
			return false
		}
		seen[cell] = true
		if i > 0 && !b.isAdjacent(cells[i-1], cell) {
			return false
		}
		if i > 0 && i < len(cells)-1 && b.Level.isEndpointCell(cell) {
			return false
		}
		if b.grid[cell] != -1 && b.grid[cell] != color {
			return false
		}
	}
	return true
}

func (b *Board) isColorSolved(c int) bool {
	if c < 0 || c >= len(b.paths) {
		return false
	}
	p := b.paths[c]
	if len(p) < 2 {
		return false
	}
	ep := b.Level.Endpoints()[c]
	first := p[0]
	last := p[len(p)-1]
	return (first == ep[0] && last == ep[1]) || (first == ep[1] && last == ep[0])
}

// ---- Helfer ----------------------------------------------------------------

// clearPath entfernt alle gezeichneten Nicht-Endpunkt-Zellen der Farbe c.
func (b *Board) clearPath(c int) {
	for _, cell := range b.paths[c] {
		if !b.Level.isEndpointCell(cell) {
			b.grid[cell] = -1
		}
	}
	b.paths[c] = nil
}

// truncatePath kürzt den Pfad von Farbe c auf die ersten keepLen Zellen und
// räumt alle abgeschnittenen Nicht-Endpunkt-Zellen im Gitter frei.
func (b *Board) truncatePath(c, keepLen int) {
	p := b.paths[c]
	if keepLen < 0 {
		keepLen = 0
	}
	if keepLen > len(p) {
		return
	}
	for _, cell := range p[keepLen:] {
		if !b.Level.isEndpointCell(cell) {
			b.grid[cell] = -1
		}
	}
	if keepLen == 0 || (keepLen == 1 && (!b.dragging || b.dragColor != c)) {
		b.paths[c] = nil
		return
	}
	b.paths[c] = p[:keepLen]
}

func (b *Board) isAdjacent(a, cell int) bool {
	for _, nb := range b.Level.Adjacent(a) {
		if nb == cell {
			return true
		}
	}
	return false
}

func indexOf(cells []int, target int) int {
	for i, c := range cells {
		if c == target {
			return i
		}
	}
	return -1
}

func reverse(cells []int) []int {
	for i, j := 0, len(cells)-1; i < j; i, j = i+1, j-1 {
		cells[i], cells[j] = cells[j], cells[i]
	}
	return cells
}

func sameState(a, b undoState) bool {
	if len(a.grid) != len(b.grid) || len(a.paths) != len(b.paths) {
		return false
	}
	for i := range a.grid {
		if a.grid[i] != b.grid[i] {
			return false
		}
	}
	for i := range a.paths {
		if len(a.paths[i]) != len(b.paths[i]) {
			return false
		}
		for j := range a.paths[i] {
			if a.paths[i][j] != b.paths[i][j] {
				return false
			}
		}
	}
	return true
}
