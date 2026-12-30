package game

import "testing"

func TestGenerateCoverage(t *testing.T) {
	for _, size := range []int{5, 7, 9} {
		for seed := uint64(1); seed <= 5; seed++ {
			lvl, err := Generate(seed*0x9e3779b9, size)
			if err != nil {
				t.Fatalf("size %d seed %d: %v", size, seed, err)
			}
			if lvl.K() == 0 {
				t.Fatalf("size %d: no paths", size)
			}
			owner := lvl.Owner()
			seen := map[int]bool{}
			for c, p := range lvl.Paths {
				if len(p) < 3 {
					t.Fatalf("size %d: path %d too short (%d)", size, c, len(p))
				}
				for _, cell := range p {
					if owner[cell] != c {
						t.Fatalf("size %d: owner mismatch", size)
					}
					seen[cell] = true
				}
			}
			if len(seen) != size*size {
				t.Fatalf("size %d: not all cells covered", size)
			}
			if hasTrivialBlock(lvl) {
				t.Fatalf("size %d: trivial 2x2 path present", size)
			}
		}
	}
}

func TestGenerateDeterministic(t *testing.T) {
	a, _ := Generate(12345, 5)
	b, _ := Generate(12345, 5)
	for i := range a.Paths {
		if len(a.Paths[i]) != len(b.Paths[i]) {
			t.Fatal("non-deterministic generation")
		}
		for j := range a.Paths[i] {
			if a.Paths[i][j] != b.Paths[i][j] {
				t.Fatal("non-deterministic generation")
			}
		}
	}
}

func TestSolverFindsSolution(t *testing.T) {
	// Handgebautes 4×4-Rätsel aus vier parallelen Geraden (2×2-frei):
	// jede Zeile ist eine Farbe, Endpunkte an beiden Zeilenenden.
	lvl := Level{Size: 4, Paths: [][]int{
		{0, 1, 2, 3},
		{4, 5, 6, 7},
		{8, 9, 10, 11},
		{12, 13, 14, 15},
	}}
	if countSolutions(lvl, 1, 200000) < 1 {
		t.Fatal("solver did not find the known solution")
	}
}

func TestBoardLifecycle(t *testing.T) {
	lvl, _ := Generate(42, 5)
	b := NewBoard(lvl)

	if b.Completed() {
		t.Fatal("empty board must not be complete")
	}
	if b.Coverage() == 100 {
		t.Fatal("empty board must not be fully covered")
	}

	// Solution direkt eintragen (geordnete Segmente).
	segs := make([]Segment, 0, lvl.K())
	for c, p := range lvl.Paths {
		segs = append(segs, Segment{Color: c, Cells: p})
	}
	b.ImportSegments(segs)
	if !b.Completed() {
		t.Fatal("board should be complete after filling solution")
	}
	if b.FlowsDone() != lvl.K() {
		t.Fatalf("expected %d flows, got %d", lvl.K(), b.FlowsDone())
	}
	if b.Coverage() != 100 {
		t.Fatalf("expected 100 coverage, got %d", b.Coverage())
	}
}

func TestBoardUndoResetHint(t *testing.T) {
	lvl, _ := Generate(7, 5)
	b := NewBoard(lvl)

	// Einen Endpunkt mit leerem Nachbarn finden.
	var start, target int
	found := false
	for c, ep := range lvl.Endpoints() {
		for _, cell := range ep {
			for _, nb := range lvl.Adjacent(cell) {
				if b.grid[nb] == -1 {
					start, target = cell, nb
					found = true
					break
				}
			}
			if found {
				break
			}
		}
		_ = c
		if found {
			break
		}
	}
	if !found {
		t.Skip("no endpoint with empty neighbor")
	}

	if !b.BeginDrag(start) {
		t.Fatal("begin drag on endpoint failed")
	}
	b.DragTo(target)
	b.EndDrag()
	if b.Moves() != 1 {
		t.Fatalf("expected 1 move, got %d", b.Moves())
	}
	if b.ColorAt(target) == -1 {
		t.Fatal("expected extended cell to be colored")
	}

	b.Undo()
	if b.ColorAt(target) != -1 {
		t.Fatal("undo should clear extended cell")
	}

	if b.Hint() < 0 {
		t.Fatal("hint should reveal a color")
	}
	if b.FlowsDone() < 1 {
		t.Fatal("hint should complete at least one flow")
	}

	b.Reset()
	if b.FlowsDone() != 0 || b.Moves() != 0 {
		t.Fatal("reset should clear everything")
	}
	if b.CanUndo() || b.CanReset() {
		t.Fatal("freshly reset board should not allow undo or reset")
	}
}

func TestBoardUIHelpers(t *testing.T) {
	lvl, _ := Generate(9, 5)
	b := NewBoard(lvl)

	if b.CanUndo() || b.CanReset() {
		t.Fatal("empty board should have CanUndo=false and CanReset=false")
	}
	ep := lvl.Endpoints()[0][0]
	if !b.IsPathEnd(ep) {
		t.Fatal("endpoint should be a path end")
	}

	// Einen Pfad komplett importieren und Hilfsfunktionen prüfen.
	segs := make([]Segment, 0, lvl.K())
	for c, p := range lvl.Paths {
		segs = append(segs, Segment{Color: c, Cells: p})
	}
	b.ImportSegments(segs)

	if !b.IsColorSolved(0) {
		t.Fatal("color 0 should be solved after importing full solution")
	}
	if !b.CanReset() {
		t.Fatal("board with drawn cells should allow reset even with 0 moves")
	}
	if mid := lvl.Paths[0][1]; b.IsPathEnd(mid) {
		t.Fatal("middle cell of a solved path should not be a path end")
	}
}

// Prüft alle gemeldeten Spielfeld-Invarianten:
// - Keine diagonalen Linien beim Zurückziehen / Weiterzeichnen über Endpunkte
// - Höchstens ein einfacher Pfad pro Farbe (keine Abzweigungen / Fragmente)
// - Tipp auf Start-/Endpunkt setzt die Farbe zurück
// - Überzeichnen einer fremden Farbe trennt deren Rest sauber ab (keine Inseln)
func TestBoardPathInvariants(t *testing.T) {
	// 4×4-Brett:
	//  0(A)  1  2  3(A)
	//  4(B)  5  6  7(B)
	//  8(C)  9 10 11(C)
	// 12(D) 13 14 15(D)
	lvl := Level{Size: 4, Paths: [][]int{
		{0, 1, 2, 3},
		{4, 5, 6, 7},
		{8, 9, 10, 11},
		{12, 13, 14, 15},
	}}
	b := NewBoard(lvl)

	assertValidBoard := func(step string) {
		t.Helper()
		seenByColor := map[int]int{}
		for _, s := range b.ExportSegments() {
			seenByColor[s.Color]++
			if seenByColor[s.Color] > 1 {
				t.Fatalf("%s: color %d has %d segments (max 1 allowed)", step, s.Color, seenByColor[s.Color])
			}
			if !b.IsEndpoint(s.Cells[0]) {
				t.Fatalf("%s: segment for color %d does not start at endpoint: %v", step, s.Color, s.Cells)
			}
			for i := 1; i < len(s.Cells); i++ {
				if !b.isAdjacent(s.Cells[i-1], s.Cells[i]) {
					t.Fatalf("%s: non-adjacent (diagonal/jump) edge %d->%d in %v", step, s.Cells[i-1], s.Cells[i], s.Cells)
				}
				if i < len(s.Cells)-1 && b.IsEndpoint(s.Cells[i]) {
					t.Fatalf("%s: endpoint %d in middle of path %v", step, s.Cells[i], s.Cells)
				}
			}
		}
	}

	// 1. Farbe A (0 -> 1 -> 2 -> 3) komplett verbinden.
	if !b.BeginDrag(0) {
		t.Fatal("BeginDrag(0) failed")
	}
	for _, c := range []int{1, 2, 3} {
		if !b.DragTo(c) {
			t.Fatalf("DragTo(%d) failed", c)
		}
	}
	// Versuch, über Ziel-Endpunkt 3 hinaus nach 7 (Endpunkt B) oder 6 zu ziehen, muss blockiert werden.
	if b.DragTo(7) {
		t.Fatal("must not drag past solved endpoint onto foreign endpoint")
	}
	// Zurückziehen von 3 nach 2 und weiter nach 6 darf KEINE Diagonale 3->6 erzeugen!
	if !b.DragTo(2) {
		t.Fatal("backtracking from target endpoint 3 to 2 should succeed")
	}
	if !b.DragTo(6) {
		t.Fatal("dragging from 2 to 6 after backtrack should succeed")
	}
	b.EndDrag()
	assertValidBoard("after backtrack off solved endpoint")
	if b.IsColorSolved(0) {
		t.Fatal("color 0 should no longer be solved after backtracking off endpoint 3")
	}

	// 2. Tipp auf Endpunkt 0 setzt Farbe A komplett zurück (und zählt als 1 Undo-Schritt).
	movesBefore := b.Moves()
	if !b.BeginDrag(0) {
		t.Fatal("BeginDrag(0) for reset failed")
	}
	b.EndDrag()
	assertValidBoard("after endpoint tap reset")
	if b.ColorAt(1) != -1 || b.ColorAt(2) != -1 || b.ColorAt(6) != -1 {
		t.Fatal("tapping endpoint 0 should clear all non-endpoint cells of color 0")
	}
	if b.Moves() != movesBefore+1 {
		t.Fatalf("expected move count %d after reset tap, got %d", movesBefore+1, b.Moves())
	}

	// 3. Farbe A neu verbinden (0-1-2-3), dann Farbe B kreuzen (4-5-1):
	//    Farbe A muss sauber vor Zelle 1 abgeschnitten werden (keine schwebende Insel [2, 3]!).
	b.BeginDrag(0)
	b.DragTo(1)
	b.DragTo(2)
	b.DragTo(3)
	b.EndDrag()
	if !b.IsColorSolved(0) {
		t.Fatal("color 0 should be solved")
	}

	b.BeginDrag(4)
	b.DragTo(5)
	b.DragTo(1) // kreuzt Farbe A
	b.EndDrag()
	assertValidBoard("after crossing color 0 with color 1")
	if b.ColorAt(2) != -1 {
		t.Fatalf("cell 2 should have been cleared when color 0 was cut at 1, got color %d", b.ColorAt(2))
	}
	if b.ColorAt(0) != 0 || b.ColorAt(3) != 0 {
		t.Fatal("endpoints of color 0 must remain owned by color 0")
	}

	// 4. Klick mitten auf Pfad B (Zelle 5) kürzt ab dort und startet Drag.
	if !b.BeginDrag(5) {
		t.Fatal("BeginDrag(5) on middle of path B should succeed")
	}
	b.EndDrag()
	assertValidBoard("after middle-cell truncate")
	if b.ColorAt(1) != -1 || b.ColorAt(5) != 1 {
		t.Fatal("middle click on 5 should keep 4-5 and clear 1")
	}
}

func TestSizeForDailyIndex(t *testing.T) {
	want := []int{5, 5, 7, 7, 9}
	if DailyLevelCount != len(want) {
		t.Fatalf("expected DailyLevelCount=%d, got %d", len(want), DailyLevelCount)
	}
	for i, w := range want {
		if got := SizeForDailyIndex(i); got != w {
			t.Fatalf("SizeForDailyIndex(%d) = %d, want %d", i, got, w)
		}
	}
}
