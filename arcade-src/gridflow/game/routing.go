package game

import "container/heap"

type routeNode struct {
	x, y  int
	inDir Dir
}

type pqItem struct {
	node routeNode
	cost float64
	idx  int
}

type routePQ []pqItem

func (pq routePQ) Len() int           { return len(pq) }
func (pq routePQ) Less(i, j int) bool { return pq[i].cost < pq[j].cost }
func (pq routePQ) Swap(i, j int) {
	pq[i], pq[j] = pq[j], pq[i]
	pq[i].idx = i
	pq[j].idx = j
}
func (pq *routePQ) Push(x any) {
	it := x.(pqItem)
	it.idx = len(*pq)
	*pq = append(*pq, it)
}
func (pq *routePQ) Pop() any {
	old := *pq
	n := len(old)
	it := old[n-1]
	*pq = old[:n-1]
	return it
}

// canTraverse prüft, ob ein Fahrzeug auf Kachel (x,y) von inDir kommend nach outDir ausfahren darf.
func (w *World) canTraverse(x, y int, inDir, outDir Dir, allowDraining bool) bool {
	if !w.InBounds(x, y) {
		return false
	}
	t := &w.Grid[y][x]
	if !t.HasRoad {
		return false
	}
	if t.Draining && !allowDraining {
		return false
	}
	if inDir == outDir {
		return false
	}
	if t.Conn&inDir.Bit() == 0 || t.Conn&outDir.Bit() == 0 {
		return false
	}
	// Einbahnstraße: erlaubt nur Bewegung in OneWayDir (d. h. inDir == OneWayDir.Opposite() -> outDir == OneWayDir).
	if t.OneWay {
		if outDir != t.OneWayDir || inDir != t.OneWayDir.Opposite() {
			return false
		}
	}
	// Überführung: nur Geradeausverkehr erlaubt, kein Abbiegen zwischen den Ebenen.
	if t.Junction == JunctionOverpass && outDir != inDir.Opposite() {
		return false
	}
	return true
}

// FindRoute berechnet eine stau-gewichtete Route von (startX, startY, startInDir)
// zum Ziel-Portal dstPortalID. Gibt nil zurück, wenn kein gültiger Weg existiert.
func (w *World) FindRoute(startX, startY int, startInDir Dir, dstPortalID int) []RouteStep {
	if dstPortalID < 0 || dstPortalID >= len(w.Portals) {
		return nil
	}
	dst := &w.Portals[dstPortalID]
	if !dst.Active || !w.InBounds(startX, startY) {
		return nil
	}
	if !w.Grid[startY][startX].HasRoad {
		return nil
	}

	// Stau-Zähler je Kachel für realistisches Ausweichen auf freie Bypässe.
	var load [MaxGrid][MaxGrid]int
	for i := range w.Vehicles {
		v := &w.Vehicles[i]
		if v.StepIdx < len(v.Route) {
			s := v.Route[v.StepIdx]
			if s.X >= 0 && s.X < MaxGrid && s.Y >= 0 && s.Y < MaxGrid {
				load[s.Y][s.X]++
				if v.Speed < v.MaxSpeed*0.35 {
					load[s.Y][s.X]++
				}
			}
		}
	}

	const maxNodes = MaxGrid * MaxGrid * 4
	nodeIdx := func(n routeNode) int {
		return (n.y*MaxGrid+n.x)*4 + int(n.inDir)
	}

	var dist [maxNodes]float64
	var visited [maxNodes]bool
	var prev [maxNodes]routeNode
	var prevOut [maxNodes]Dir
	var hasPrev [maxNodes]bool

	for i := range dist {
		dist[i] = 1e18
	}

	start := routeNode{x: startX, y: startY, inDir: startInDir}
	si := nodeIdx(start)
	dist[si] = 0

	pq := &routePQ{}
	heap.Init(pq)
	heap.Push(pq, pqItem{node: start, cost: 0})

	var goalNode routeNode
	var goalOut Dir
	found := false

	for pq.Len() > 0 {
		cur := heap.Pop(pq).(pqItem)
		ci := nodeIdx(cur.node)
		if visited[ci] {
			continue
		}
		visited[ci] = true

		t := &w.Grid[cur.node.y][cur.node.x]
		allowDrain := cur.node.x == startX && cur.node.y == startY

		// Prüfen, ob wir direkt über das Ziel-Portal ausfahren können.
		if cur.node.x == dst.X && cur.node.y == dst.Y && t.PortalID == dstPortalID {
			if w.canTraverse(cur.node.x, cur.node.y, cur.node.inDir, dst.Side, allowDrain) {
				goalNode = cur.node
				goalOut = dst.Side
				found = true
				break
			}
		}

		for outDir := Dir(0); outDir < 4; outDir++ {
			if !w.canTraverse(cur.node.x, cur.node.y, cur.node.inDir, outDir, allowDrain) {
				continue
			}
			nx := cur.node.x + DirDX[outDir]
			ny := cur.node.y + DirDY[outDir]
			if !w.InBounds(nx, ny) {
				continue
			}
			nt := &w.Grid[ny][nx]
			if !nt.HasRoad || nt.Draining {
				continue
			}
			nextIn := outDir.Opposite()
			if nt.Conn&nextIn.Bit() == 0 {
				continue
			}
			if nt.OneWay && nextIn != nt.OneWayDir.Opposite() {
				continue
			}

			stepCost := 1.0
			if t.Lanes >= 2 || t.OneWay {
				stepCost *= 0.80
			}
			if t.Junction == JunctionOverpass {
				stepCost *= 0.85
			} else if t.Junction == JunctionRoundabout || t.Junction == JunctionTurboRoundabout {
				stepCost *= 0.92
			}
			if t.IsIntersection() && ClassifyTurn(cur.node.inDir, outDir) == TurnLeft {
				if t.Junction == JunctionNone || t.Junction == JunctionLight2 {
					stepCost += 0.25
				}
			}
			// Leichte Stau-Gewichtung der Zielkachel
			stepCost += float64(load[ny][nx]) * 0.28

			nn := routeNode{x: nx, y: ny, inDir: nextIn}
			ni := nodeIdx(nn)
			cand := cur.cost + stepCost
			if cand < dist[ni] {
				dist[ni] = cand
				prev[ni] = cur.node
				prevOut[ni] = outDir
				hasPrev[ni] = true
				heap.Push(pq, pqItem{node: nn, cost: cand})
			}
		}
	}

	if !found {
		return nil
	}

	// Route rückwärts rekonstruieren
	rev := make([]RouteStep, 0, 24)
	rev = append(rev, RouteStep{
		X:      goalNode.x,
		Y:      goalNode.y,
		InDir:  goalNode.inDir,
		OutDir: goalOut,
	})
	cur := goalNode
	for {
		ci := nodeIdx(cur)
		if !hasPrev[ci] {
			break
		}
		p := prev[ci]
		rev = append(rev, RouteStep{
			X:      p.x,
			Y:      p.y,
			InDir:  p.inDir,
			OutDir: prevOut[ci],
		})
		cur = p
	}
	// Umdrehen
	for i, j := 0, len(rev)-1; i < j; i, j = i+1, j-1 {
		rev[i], rev[j] = rev[j], rev[i]
	}
	return rev
}
