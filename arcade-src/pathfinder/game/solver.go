package game

// Solver: zählt Lösungen eines Numberlink-Rätsels mit Rechenbudget.
//
// Bewusst *sound* (zählt nur echte, vollständig gültige Lösungen), aber
// potenziell *inkomplett*: bricht das Budget ab, bevor alle Lösungen
// durchsucht sind. Das reicht für die Best-Effort-Qualitätssicherung des
// Generators, der nur dann verwirft, wenn er eine echte Mehrfachlösung findet.

type solverState struct {
	lvl    Level
	owner  []int
	budget int
}

func hasMultipleSolutions(lvl Level, limit, budget int) bool {
	return countSolutions(lvl, limit, budget) >= 2
}

func countSolutions(lvl Level, limit, budget int) int {
	s := &solverState{lvl: lvl, owner: lvl.Owner(), budget: budget}
	count := 0
	s.search(&count, limit)
	return count
}

// search befüllt leere Zellen und zählt gültige Komplettierungen bis limit.
func (s *solverState) search(count *int, limit int) bool {
	if *count >= limit {
		return true
	}
	s.budget--
	if s.budget < 0 {
		return false
	}

	cell, legal := s.mostConstrained()
	if cell == -1 {
		if s.validSolution() {
			*count++
		}
		return *count >= limit
	}
	if len(legal) == 0 {
		return false
	}

	for _, c := range legal {
		s.owner[cell] = c
		if s.search(count, limit) {
			return true
		}
		s.owner[cell] = -1
	}
	return false
}

// mostConstrained liefert die leere Zelle mit den wenigsten legalen Farben.
func (s *solverState) mostConstrained() (int, []int) {
	n := s.lvl.Size * s.lvl.Size
	best := -1
	var bestLegal []int
	for cell := 0; cell < n; cell++ {
		if s.owner[cell] != -1 {
			continue
		}
		legal := s.legalColors(cell)
		if best == -1 || len(legal) < len(bestLegal) {
			best = cell
			bestLegal = legal
			if len(bestLegal) <= 1 {
				break
			}
		}
	}
	return best, bestLegal
}

func (s *solverState) legalColors(cell int) []int {
	out := make([]int, 0, s.lvl.K())
	for c := 0; c < s.lvl.K(); c++ {
		if s.canAssign(cell, c) {
			out = append(out, c)
		}
	}
	return out
}

func (s *solverState) canAssign(cell, c int) bool {
	if s.colorComplete(c) {
		return false
	}

	neighbors := s.sameColorNeighbors(cell, c)
	if len(neighbors) == 0 {
		return false
	}
	if len(neighbors) > 2 {
		return false
	}

	// Grad-Obergrenze nach dem Setzen prüfen.
	for _, nb := range neighbors {
		if s.degree(nb, c)+1 > 2 {
			return false
		}
	}

	// Zwei Nachbarn aus derselben Komponente würden einen Zyklus schließen.
	if len(neighbors) == 2 && s.sameComponent(neighbors[0], neighbors[1], c) {
		return false
	}

	return true
}

func (s *solverState) colorComplete(c int) bool {
	ep := s.lvl.Endpoints()[c]
	return s.sameComponent(ep[0], ep[1], c)
}

func (s *solverState) sameColorNeighbors(cell, c int) []int {
	out := make([]int, 0, 4)
	for _, nb := range s.lvl.Adjacent(cell) {
		if s.owner[nb] == c {
			out = append(out, nb)
		}
	}
	return out
}

func (s *solverState) degree(cell, c int) int {
	return len(s.sameColorNeighbors(cell, c))
}

func (s *solverState) sameComponent(a, b, c int) bool {
	if a == b {
		return true
	}
	seen := map[int]bool{a: true}
	stack := []int{a}
	for len(stack) > 0 {
		cur := stack[len(stack)-1]
		stack = stack[:len(stack)-1]
		for _, nb := range s.sameColorNeighbors(cur, c) {
			if nb == b {
				return true
			}
			if !seen[nb] {
				seen[nb] = true
				stack = append(stack, nb)
			}
		}
	}
	return false
}

// validSolution prüft die Komplettierung: alle Zellen belegt, jede Farbe ein
// einziger zusammenhängender Pfad, dessen Enden genau die beiden Endpunkte sind.
func (s *solverState) validSolution() bool {
	for c := 0; c < s.lvl.K(); c++ {
		ep := s.lvl.Endpoints()[c]

		cells := make(map[int]bool)
		for cell, owner := range s.owner {
			if owner == c {
				cells[cell] = true
			}
		}
		if len(cells) < 2 {
			return false
		}

		// BFS ab Endpunkt A; muss alle Zellen und Endpunkt B erreichen.
		seen := map[int]bool{ep[0]: true}
		stack := []int{ep[0]}
		for len(stack) > 0 {
			cur := stack[len(stack)-1]
			stack = stack[:len(stack)-1]
			for _, nb := range s.lvl.Adjacent(cur) {
				if s.owner[nb] == c && !seen[nb] {
					seen[nb] = true
					stack = append(stack, nb)
				}
			}
		}
		if len(seen) != len(cells) || !seen[ep[1]] {
			return false
		}

		// Gradprofil: Endpunkte Grad 1, alle anderen Grad 2.
		for cell := range cells {
			d := s.degree(cell, c)
			if cell == ep[0] || cell == ep[1] {
				if d != 1 {
					return false
				}
			} else if d != 2 {
				return false
			}
		}
	}
	return true
}
