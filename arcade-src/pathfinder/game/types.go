package game

// Palette definiert die visuell unterscheidbaren Farben der Pfade. Die
// Buchstaben dienen als barrierefreies Zusatzmerkmal auf den Endpunkten.
type Color struct {
	Hex    string // "#RRGGBB"
	Letter string
}

var Palette = []Color{
	{Hex: "#E6194B", Letter: "A"},
	{Hex: "#3CB44B", Letter: "B"},
	{Hex: "#4363D8", Letter: "C"},
	{Hex: "#F58231", Letter: "D"},
	{Hex: "#911EB4", Letter: "E"},
	{Hex: "#46F0F0", Letter: "F"},
	{Hex: "#F032E6", Letter: "G"},
	{Hex: "#BCFC48", Letter: "H"},
	{Hex: "#008080", Letter: "I"},
	{Hex: "#FFD600", Letter: "J"},
}

// Level beschreibt ein vollstaendig geloestes Raetsel: K Pfade, jeder Pfad
// ist eine geordnete Zellfolge von Endpunkt zu Endpunkt.
type Level struct {
	Size  int
	Paths [][]int
}

// K liefert die Anzahl der Farbpaare.
func (l Level) K() int {
	return len(l.Paths)
}

// Index wandelt (x, y) in einen Zellindex um.
func (l Level) Index(x, y int) int {
	return y*l.Size + x
}

// X/Y zerlegen einen Zellindex in Koordinaten.
func (l Level) X(cell int) int { return cell % l.Size }
func (l Level) Y(cell int) int { return cell / l.Size }

// Endpoints liefert die beiden Endpunkt-Zellen jeder Farbe (Reihenfolge wie
// Palette/Pfad-Index).
func (l Level) Endpoints() [][2]int {
	out := make([][2]int, l.K())
	for i, p := range l.Paths {
		out[i] = [2]int{p[0], p[len(p)-1]}
	}
	return out
}

// Owner baut eine Zelle→Farbe-Zuordnung (-1 = leer).
func (l Level) Owner() []int {
	owner := make([]int, l.Size*l.Size)
	for i := range owner {
		owner[i] = -1
	}
	for c, p := range l.Paths {
		for _, cell := range p {
			owner[cell] = c
		}
	}
	return owner
}

// Adjacent liefert die orthogonalen Nachbarzellen innerhalb des Gitters.
func (l Level) Adjacent(cell int) []int {
	x, y := l.X(cell), l.Y(cell)
	out := make([]int, 0, 4)
	if x > 0 {
		out = append(out, l.Index(x-1, y))
	}
	if x < l.Size-1 {
		out = append(out, l.Index(x+1, y))
	}
	if y > 0 {
		out = append(out, l.Index(x, y-1))
	}
	if y < l.Size-1 {
		out = append(out, l.Index(x, y+1))
	}
	return out
}
