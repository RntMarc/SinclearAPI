package game

import (
	"errors"
	"sort"
)

// Version des Generators. Geht in die Seed-Ableitung ein, damit Änderungen
// am Algorithmus keine gespeicherten Level-/Fortschrittszuordnungen brechen.
const GeneratorVersion = 1

var ErrGenerationFailed = errors.New("level generation failed")

// colorsForSize legt die Farbpaar-Anzahl je Gittergröße fest.
func colorsForSize(size int) int {
	switch size {
	case 5:
		return 4
	case 7:
		return 6
	case 9:
		return 8
	default:
		return 4
	}
}

// DailyLevelCount ist die Anzahl der Level in der täglichen Challenge.
const DailyLevelCount = 5

// sizeForDailyIndex bildet die 5-Level-Daily-Folge auf Gittergrößen ab:
// 2× 5×5, 2× 7×7, 1× 9×9.
func sizeForDailyIndex(index int) int {
	switch {
	case index < 2:
		return 5
	case index < 4:
		return 7
	default:
		return 9
	}
}

// SizeForDailyIndex ist die exportierte Variante für die WASM-Schicht.
func SizeForDailyIndex(index int) int { return sizeForDailyIndex(index) }

// Generate erzeugt ein lösbares Rätsel nach dem Solution-First-Ansatz.
//
// Eindeutigkeit wird bewusst nicht erzwungen (Best-Effort): Lösungsexistenz
// ist per Konstruktion garantiert, der 2×2-Filter entfernt optisch triviale
// Muster. Der Backtracking-Solver (solver.go) dient nur Tests und optionaler
// Qualitätsprüfung, nicht dem Generierungspfad.
func Generate(seed uint64, size int) (Level, error) {
	for attempt := 0; attempt < 400; attempt++ {
		// Pro Versuch frisches RNG, damit auch ein deterministisch scheiternder
		// Pfad-Finder nicht in einer Endlosschleife identischer Kandidaten
		// festhängt.
		rng := NewRNG64(mix64(seed, uint64(attempt)))
		hp := hamiltonianPath(size, rng)
		lvl, ok := cutIntoPaths(size, hp, colorsForSize(size), rng)
		if !ok {
			continue
		}
		if hasTrivialBlock(lvl) {
			continue
		}
		return lvl, nil
	}

	return Level{}, ErrGenerationFailed
}

// hamiltonianPath liefert einen zufälligen Hamiltonpfad über alle Zellen.
// Warnsdorff-Heuristik mit randomisierter Tie-Break-Wahl; Fallback ist ein
// deterministischer Zick-Zack-Pfad, damit die Generierung nie scheitert.
func hamiltonianPath(size int, rng *RNG) []int {
	n := size * size
	order := cellOrder(size, rng)

	for retry := 0; retry < 6; retry++ {
		visited := make([]bool, n)
		path := make([]int, 0, n)
		budget := n * n * 10
		start := order[rng.Intn(n)]
		if dfsHamiltonian(size, start, visited, &path, rng, &budget) {
			return path
		}
	}

	return snakePath(size)
}

// cellOrder liefert die Zellen in randomisierter Reihenfolge als Start-
// Kandidaten für die DFS (Warnsdorff).
func cellOrder(size int, rng *RNG) []int {
	n := size * size
	order := make([]int, n)
	for i := range order {
		order[i] = i
	}
	for i := n - 1; i > 0; i-- {
		j := rng.Intn(i + 1)
		order[i], order[j] = order[j], order[i]
	}
	return order
}

func dfsHamiltonian(size, cell int, visited []bool, path *[]int, rng *RNG, budget *int) bool {
	*budget--
	if *budget < 0 {
		return false
	}

	visited[cell] = true
	*path = append(*path, cell)
	if len(*path) == len(visited) {
		return true
	}

	neighbors := sortedNeighbors(size, cell, visited, rng)
	for _, nb := range neighbors {
		if dfsHamiltonian(size, nb, visited, path, rng, budget) {
			return true
		}
	}

	visited[cell] = false
	*path = (*path)[:len(*path)-1]
	return false
}

// sortedNeighbors sortiert die unbesuchten Nachbarn nach der Anzahl ihrer
// eigenen unbesuchten Nachbarn (Warnsdorff), mit zufälliger Tie-Break-Reihenfolge.
func sortedNeighbors(size, cell int, visited []bool, rng *RNG) []int {
	type cand struct {
		cell  int
		score int
		order float64
	}

	x, y := cell%size, cell/size
	list := make([]cand, 0, 4)

	add := func(nx, ny int) {
		if nx < 0 || ny < 0 || nx >= size || ny >= size {
			return
		}
		nb := ny*size + nx
		if visited[nb] {
			return
		}
		list = append(list, cand{nb, unvisitedNeighborCount(size, nb, visited), rng.Float64()})
	}
	add(x-1, y)
	add(x+1, y)
	add(x, y-1)
	add(x, y+1)

	sort.SliceStable(list, func(i, j int) bool {
		if list[i].score != list[j].score {
			return list[i].score < list[j].score
		}
		return list[i].order < list[j].order
	})

	out := make([]int, len(list))
	for i, c := range list {
		out[i] = c.cell
	}
	return out
}

func unvisitedNeighborCount(size, cell int, visited []bool) int {
	x, y := cell%size, cell/size
	count := 0
	check := func(nx, ny int) {
		if nx < 0 || ny < 0 || nx >= size || ny >= size {
			return
		}
		if !visited[ny*size+nx] {
			count++
		}
	}
	check(x-1, y)
	check(x+1, y)
	check(x, y-1)
	check(x, y+1)
	return count
}

// snakePath erzeugt einen garantiert gültigen Zick-Zack-Hamiltonpfad.
func snakePath(size int) []int {
	n := size * size
	path := make([]int, n)
	idx := 0
	for y := 0; y < size; y++ {
		if y%2 == 0 {
			for x := 0; x < size; x++ {
				path[idx] = y*size + x
				idx++
			}
		} else {
			for x := size - 1; x >= 0; x-- {
				path[idx] = y*size + x
				idx++
			}
		}
	}
	return path
}

// cutIntoPaths zerschneidet den Hamiltonpfad in K Teilpfade mit Mindestlänge.
func cutIntoPaths(size int, hp []int, k int, rng *RNG) (Level, bool) {
	l := len(hp)
	minLen := 3

	// Zufällige, paarweise genügend entfernte Schnittpositionen wählen.
	lo := minLen
	hi := l - minLen
	points := make([]int, 0, k-1)

	for attempt := 0; attempt < 200; attempt++ {
		points = points[:0]
		ok := true
		for i := 0; i < k-1; i++ {
			p := lo + rng.Intn(hi-lo+1)
			for _, q := range points {
				if abs(p-q) < minLen {
					ok = false
					break
				}
			}
			if !ok {
				break
			}
			points = append(points, p)
		}
		if ok {
			break
		}
	}

	if len(points) != k-1 {
		return Level{}, false
	}

	sort.Ints(points)

	paths := make([][]int, 0, k)
	prev := 0
	for _, p := range points {
		if p-prev < minLen {
			return Level{}, false
		}
		paths = append(paths, append([]int(nil), hp[prev:p]...))
		prev = p
	}
	if l-prev < minLen {
		return Level{}, false
	}
	paths = append(paths, append([]int(nil), hp[prev:]...))

	return Level{Size: size, Paths: paths}, true
}

// hasTrivialBlock erkennt ein triviales Rätsel: eine Farbe, deren gesamter
// Pfad nur ein 2×2-Quadrat ist. Größere Pfade mit U-Turns sind erlaubt, da
// sich 2×2-Stellen bei Hamiltonpfad-Zerlegungen kaum vollständig vermeiden
// lassen und für die Lösbarkeit unkritisch sind.
func hasTrivialBlock(lvl Level) bool {
	for _, p := range lvl.Paths {
		if len(p) != 4 {
			continue
		}
		minX, maxX := lvl.X(p[0]), lvl.X(p[0])
		minY, maxY := lvl.Y(p[0]), lvl.Y(p[0])
		for _, cell := range p[1:] {
			x, y := lvl.X(cell), lvl.Y(cell)
			minX = min(minX, x)
			maxX = max(maxX, x)
			minY = min(minY, y)
			maxY = max(maxY, y)
		}
		if maxX-minX == 1 && maxY-minY == 1 {
			return true
		}
	}
	return false
}

func abs(v int) int {
	if v < 0 {
		return -v
	}
	return v
}
