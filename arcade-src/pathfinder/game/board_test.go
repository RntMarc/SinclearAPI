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
