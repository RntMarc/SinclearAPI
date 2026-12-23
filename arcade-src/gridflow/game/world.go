package game

import "math"

// LightSignal beschreibt den aktuellen Signalzustand einer Zufahrt.
type LightSignal uint8

const (
	SignalRed    LightSignal = 0
	SignalYellow LightSignal = 1
	SignalGreen  LightSignal = 2
)

// Konstanten für Ampelzyklen (Sekunden)
const (
	Light2Green   = 4.2
	Light2Yellow  = 0.65
	Light2AllRed  = 0.35
	Light2Phase   = Light2Green + Light2Yellow + Light2AllRed

	Light4StraightGreen = 3.5
	Light4LeftGreen     = 2.3
	Light4Yellow        = 0.60
	Light4AllRed        = 0.30
)

// Portal-Definitionen (A–J) über die 4 Ausbaustufen.
type portalBlueprint struct {
	label string
	color string
	side  Dir
	// Koordinate entlang der Kante (relativ zu Center=5), z. B. 0 = Mitte, +2 = 2 Felder rechts/unten
	offset int
	stage  int // ab welcher Ausbaustufe (0=5x5, 1=7x7, 2=9x9, 3=11x11)
}

var portalBlueprints = []portalBlueprint{
	// Stufe 0 (5x5, Radius 2)
	{label: "A", color: "#38bdf8", side: DirN, offset: 0, stage: 0},
	{label: "B", color: "#fb7185", side: DirE, offset: 0, stage: 0},
	{label: "C", color: "#34d399", side: DirS, offset: 0, stage: 0},
	{label: "D", color: "#fbbf24", side: DirW, offset: 0, stage: 0},
	// Stufe 1 (7x7, Radius 3)
	{label: "E", color: "#a78bfa", side: DirN, offset: 2, stage: 1},
	{label: "F", color: "#f97316", side: DirS, offset: -2, stage: 1},
	// Stufe 2 (9x9, Radius 4)
	{label: "G", color: "#2dd4bf", side: DirE, offset: 2, stage: 2},
	{label: "H", color: "#f472b6", side: DirW, offset: -2, stage: 2},
	// Stufe 3 (11x11, Radius 5)
	{label: "I", color: "#60a5fa", side: DirN, offset: -3, stage: 3},
	{label: "J", color: "#a3e635", side: DirS, offset: 3, stage: 3},
}

// World kapselt den kompletten Spielzustand – rein deterministisch, ohne Browser-Abhängigkeiten.
type World struct {
	State        State
	Grid         [MaxGrid][MaxGrid]Tile
	Radius       int     // 2..5 (5x5 .. 11x11)
	VisualRadius float64 // weich animierter Kameraradius

	Portals  []Portal
	Vehicles []Vehicle
	Inv      Inventory

	Score          int
	Delivered      int
	Wave           int
	WaveDelivered  int
	WaveTarget     int
	WaveTheme      WaveTheme
	RushPairA      int
	RushPairB      int
	Flow           float64 // Stau-Balken 0..100
	FlowDelta      float64 // aktuelle Änderungsrate %/s für UI-Feedback
	OverdueCount   int
	BlockedPortals int
	PeakVehicles   int
	Elapsed        float64 // Spielzeit in Sekunden

	DraftChoices [3]DraftCard
	HasDraft     bool

	BannerText  string
	BannerTimer float64

	SelectedX  int
	SelectedY  int
	HasSelect  bool
	SpeedMult  float64 // 1.0 oder 2.0

	rng        *RNG
	nextVehID  int
	spawnAccum float64
	regenCap   float64
}

func New(seed int64) *World {
	w := &World{
		rng:       NewRNG(seed),
		SpeedMult: 1.0,
		SelectedX: -1,
		SelectedY: -1,
	}
	w.Reset(seed)
	return w
}

// Reset initialisiert ein frisches 5x5-Startnetz im Idle-Zustand.
func (w *World) Reset(seed int64) {
	w.rng = NewRNG(seed)
	w.State = StateIdle
	w.Radius = MinRadius
	w.VisualRadius = float64(MinRadius)

	for y := 0; y < MaxGrid; y++ {
		for x := 0; x < MaxGrid; x++ {
			w.Grid[y][x] = Tile{
				PortalID:       -1,
				Lanes:          1,
				OverpassNSOver: true,
			}
		}
	}

	w.Portals = w.Portals[:0]
	w.Vehicles = w.Vehicles[:0]
	w.Score = 0
	w.Delivered = 0
	w.Wave = 1
	w.WaveDelivered = 0
	w.WaveTarget = waveGoal(1)
	w.WaveTheme = ThemeBalanced
	w.Flow = 100.0
	w.FlowDelta = 0
	w.OverdueCount = 0
	w.BlockedPortals = 0
	w.PeakVehicles = 0
	w.Elapsed = 0
	w.HasDraft = false
	w.BannerText = ""
	w.BannerTimer = 0
	w.HasSelect = false
	w.SelectedX = -1
	w.SelectedY = -1
	w.SpeedMult = 1.0
	w.nextVehID = 1
	w.spawnAccum = 0.65 // Erstes Auto rollt direkt nach Start los
	w.regenCap = 0

	// Start-Inventar: genug Spielraum für erste Verbesserungen
	w.Inv = Inventory{
		Roads:        8,
		LaneUpgrades: 1,
		OneWays:      1,
		Lights:       1,
		Roundabouts:  0,
		Turbos:       0,
		Overpasses:   0,
	}

	// 4 Start-Portale (A–D) auf Stufe 0 (Radius 2 -> 5x5)
	for _, bp := range portalBlueprints {
		if bp.stage == 0 {
			w.addPortal(bp, 0)
		}
	}

	// Startkreuzung A-C und D-B direkt verbinden (kostenloses Startnetz)
	for d := -w.Radius; d <= w.Radius; d++ {
		w.placeFreeRoad(Center, Center+d)
		w.placeFreeRoad(Center+d, Center)
	}
	w.recomputeConnections()
}

func (w *World) Start(seed int64) {
	w.Reset(seed)
	w.State = StateRunning
}

func waveGoal(wave int) int {
	return 16 + (wave-1)*10 + (wave-1)*(wave-1)*2
}

func (w *World) GridSize() int {
	return w.Radius*2 + 1
}

func (w *World) MinCoord() int { return Center - w.Radius }
func (w *World) MaxCoord() int { return Center + w.Radius }

func (w *World) InBounds(x, y int) bool {
	return x >= Center-w.Radius && x <= Center+w.Radius &&
		y >= Center-w.Radius && y <= Center+w.Radius
}

func (w *World) portalCoord(side Dir, offset int) (int, int) {
	switch side {
	case DirN:
		return Center + offset, Center - w.Radius
	case DirS:
		return Center + offset, Center + w.Radius
	case DirE:
		return Center + w.Radius, Center + offset
	case DirW:
		return Center - w.Radius, Center + offset
	}
	return Center, Center
}

func (w *World) addPortal(bp portalBlueprint, grace float64) {
	x, y := w.portalCoord(bp.side, bp.offset)
	id := len(w.Portals)
	p := Portal{
		ID:         id,
		Label:      bp.label,
		Color:      bp.color,
		X:          x,
		Y:          y,
		Side:       bp.side,
		Active:     true,
		GraceTimer: grace,
	}
	w.Portals = append(w.Portals, p)
	t := &w.Grid[y][x]
	t.HasRoad = true
	t.Draining = false
	if t.Lanes < 1 {
		t.Lanes = 1
	}
	t.PortalID = id
	t.PortalDir = bp.side
}

func (w *World) placeFreeRoad(x, y int) {
	if !w.InBounds(x, y) {
		return
	}
	t := &w.Grid[y][x]
	t.HasRoad = true
	t.Draining = false
	if t.Lanes < 1 {
		t.Lanes = 1
	}
}

// recomputeConnections aktualisiert alle orthogonalen Nachbar-Bitmasken und räumt
// ungültige Kreuzungs-Upgrades (z. B. Überführung ohne 4 Arme) sicher zurück ins Inventar.
func (w *World) recomputeConnections() {
	minC, maxC := w.MinCoord(), w.MaxCoord()
	for y := minC; y <= maxC; y++ {
		for x := minC; x <= maxC; x++ {
			t := &w.Grid[y][x]
			if !t.HasRoad {
				t.Conn = 0
				continue
			}
			var mask uint8
			if t.PortalID >= 0 {
				mask |= t.PortalDir.Bit()
			}
			for d := Dir(0); d < 4; d++ {
				nx, ny := x+DirDX[d], y+DirDY[d]
				if w.InBounds(nx, ny) && w.Grid[ny][nx].HasRoad {
					mask |= d.Bit()
				}
			}
			t.Conn = mask

			// Einbahnstraße nur auf geraden 2-Arm-Kacheln ohne Portal-Konflikt
			if t.OneWay {
				straight := (mask == (DirN.Bit()|DirS.Bit())) || (mask == (DirE.Bit()|DirW.Bit()))
				if !straight || t.PortalID >= 0 || t.ArmCount() != 2 {
					t.OneWay = false
					w.Inv.OneWays++
				} else if mask&t.OneWayDir.Bit() == 0 {
					// Richtung auf gültige Achse ausrichten
					if mask&DirN.Bit() != 0 {
						t.OneWayDir = DirN
					} else {
						t.OneWayDir = DirE
					}
				}
			}

			// Kreuzungs-Upgrade prüfen: bei < 3 Armen (bzw. < 4 für Überführung) zurückerstatten
			if t.Junction == JunctionOverpass && t.ArmCount() < 4 {
				w.refundJunction(t)
			} else if t.Junction != JunctionNone && t.ArmCount() < 3 {
				w.refundJunction(t)
			}
		}
	}
}

func (w *World) refundJunction(t *Tile) {
	switch t.Junction {
	case JunctionLight2, JunctionLight4:
		w.Inv.Lights++
	case JunctionRoundabout:
		w.Inv.Roundabouts++
	case JunctionTurboRoundabout:
		w.Inv.Turbos++
	case JunctionOverpass:
		w.Inv.Overpasses++
	}
	t.Junction = JunctionNone
	t.LightTimer = 0
	t.LightPhase = 0
}

// ExpandGrid vergrößert das Raster um +1 Ring auf allen 4 Seiten (5x5 -> 7x7 -> 9x9 -> 11x11).
// Bestehende Rand-Portale wandern nahtlos 1 Feld nach außen und erhalten 1 Gratis-Anschlusskachel.
func (w *World) ExpandGrid() bool {
	if w.Radius >= MaxRadius {
		return false
	}
	w.Radius++
	stage := w.Radius - MinRadius

	// Bestehende Portale um 1 Kachel nach außen verschieben
	for i := range w.Portals {
		p := &w.Portals[i]
		if !p.Active {
			continue
		}
		oldX, oldY := p.X, p.Y
		oldTile := &w.Grid[oldY][oldX]
		lanes := oldTile.Lanes
		if lanes < 1 {
			lanes = 1
		}
		oldTile.PortalID = -1

		nx := oldX + DirDX[p.Side]
		ny := oldY + DirDY[p.Side]
		p.X = nx
		p.Y = ny

		nt := &w.Grid[ny][nx]
		nt.HasRoad = true
		nt.Draining = false
		nt.Lanes = lanes
		nt.PortalID = p.ID
		nt.PortalDir = p.Side

		// Fahrzeuge, deren letzter Schritt noch am alten Rand-Portal endete,
		// nahtlos um die neue äußere Kachel verlängern!
		for vi := range w.Vehicles {
			v := &w.Vehicles[vi]
			if v.DstPortal == p.ID && len(v.Route) > 0 {
				last := v.Route[len(v.Route)-1]
				if last.X == oldX && last.Y == oldY && last.OutDir == p.Side {
					v.Route = append(v.Route, RouteStep{
						X:      nx,
						Y:      ny,
						InDir:  p.Side.Opposite(),
						OutDir: p.Side,
					})
				}
			}
		}
	}

	// Neue Portale dieser Ausbaustufe freischalten (mit Schonfrist zum Anschließen)
	for _, bp := range portalBlueprints {
		if bp.stage == stage {
			w.addPortal(bp, 14.0)
		}
	}

	w.recomputeConnections()
	w.BannerText = "Netz erweitert!"
	w.BannerTimer = 3.2
	return true
}

// --- Spieler-Aktionen (Bauen, Upgraden, Abreißen) ---

func (w *World) BuildRoad(x, y int) bool {
	if w.State == StateDead || !w.InBounds(x, y) {
		return false
	}
	t := &w.Grid[y][x]
	if t.HasRoad {
		if t.Draining {
			// Abriss abbrechen
			t.Draining = false
			return true
		}
		return false
	}
	if w.Inv.Roads <= 0 {
		return false
	}
	w.Inv.Roads--
	t.HasRoad = true
	t.Draining = false
	t.Lanes = 1
	t.OneWay = false
	t.Junction = JunctionNone
	w.recomputeConnections()
	return true
}

func (w *World) UpgradeLanes(x, y int) bool {
	if w.State == StateDead || !w.InBounds(x, y) {
		return false
	}
	t := &w.Grid[y][x]
	if !t.HasRoad || t.Draining || t.OneWay || t.Lanes >= 2 {
		return false
	}
	if w.Inv.LaneUpgrades <= 0 {
		return false
	}
	w.Inv.LaneUpgrades--
	t.Lanes = 2
	return true
}

// ToggleOneWay legt auf einer geraden 2-Arm-Kachel eine 2-spurige Einbahnstraße an
// oder dreht deren Richtung um.
func (w *World) ToggleOneWay(x, y int) bool {
	if w.State == StateDead || !w.InBounds(x, y) {
		return false
	}
	t := &w.Grid[y][x]
	if !t.HasRoad || t.Draining || t.PortalID >= 0 {
		return false
	}
	straightNS := t.Conn == (DirN.Bit() | DirS.Bit())
	straightEW := t.Conn == (DirE.Bit() | DirW.Bit())
	if !straightNS && !straightEW {
		return false
	}
	if t.OneWay {
		// Richtung umdrehen (kostenlos)
		t.OneWayDir = t.OneWayDir.Opposite()
		w.rerouteAffected(x, y)
		return true
	}
	if w.Inv.OneWays <= 0 {
		return false
	}
	w.Inv.OneWays--
	t.OneWay = true
	if straightNS {
		t.OneWayDir = DirN
	} else {
		t.OneWayDir = DirE
	}
	// Falls zuvor 2-Spur-Upgrade verbaut war, zurückerstatten (Einbahn hat inhärent 2 Spuren)
	if t.Lanes >= 2 {
		t.Lanes = 1
		w.Inv.LaneUpgrades++
	}
	w.rerouteAffected(x, y)
	return true
}

// ClearOneWay entfernt eine Einbahnstraße und erstattet das Upgrade zurück.
func (w *World) ClearOneWay(x, y int) bool {
	if w.State == StateDead || !w.InBounds(x, y) {
		return false
	}
	t := &w.Grid[y][x]
	if !t.OneWay {
		return false
	}
	t.OneWay = false
	w.Inv.OneWays++
	return true
}

// Demolish markiert eine Straßenkachel zum Rückbau (oder erstattet sofort, falls leer).
// Portal-Kacheln sind geschützt.
func (w *World) Demolish(x, y int) bool {
	if w.State == StateDead || !w.InBounds(x, y) {
		return false
	}
	t := &w.Grid[y][x]
	if !t.HasRoad || t.PortalID >= 0 {
		return false
	}
	// Falls nur ein Kreuzungs-Upgrade entfernt werden soll? Nein: Abriss-Tool reißt Kachel ab;
	// Kreuzungs-Rückbau geht direkt über SetJunction(..., JunctionNone).
	if w.tileOccupied(x, y) {
		t.Draining = true
		w.rerouteAffected(x, y)
		return true
	}
	w.completeDemolish(x, y)
	return true
}

func (w *World) completeDemolish(x, y int) {
	t := &w.Grid[y][x]
	if !t.HasRoad || t.PortalID >= 0 {
		return
	}
	w.refundJunction(t)
	if t.Lanes >= 2 {
		w.Inv.LaneUpgrades++
	}
	if t.OneWay {
		w.Inv.OneWays++
	}
	w.Inv.Roads++
	t.HasRoad = false
	t.Draining = false
	t.Conn = 0
	t.Lanes = 1
	t.OneWay = false
	if w.HasSelect && w.SelectedX == x && w.SelectedY == y {
		w.HasSelect = false
	}
	w.recomputeConnections()
	w.rerouteAffected(x, y)
}

func (w *World) tileOccupied(x, y int) bool {
	for i := range w.Vehicles {
		v := &w.Vehicles[i]
		if v.StepIdx < len(v.Route) {
			s := v.Route[v.StepIdx]
			if s.X == x && s.Y == y {
				return true
			}
		}
	}
	return false
}

// SetJunction rüstet eine Kreuzung um (mit fairer Rückerstattung des vorherigen Typs).
func (w *World) SetJunction(x, y int, kind JunctionType) bool {
	if w.State == StateDead || !w.InBounds(x, y) {
		return false
	}
	t := &w.Grid[y][x]
	if !t.HasRoad || t.Draining {
		return false
	}
	if kind == t.Junction {
		return true
	}
	if kind == JunctionOverpass && !t.IsFourWay() {
		return false
	}
	if kind != JunctionNone && !t.IsIntersection() {
		return false
	}

	// Wechsel zwischen Ampel 2-Phasen und 4-Phasen ist kostenlos (selbe Ampel-Hardware!)
	if (t.Junction == JunctionLight2 && kind == JunctionLight4) ||
		(t.Junction == JunctionLight4 && kind == JunctionLight2) {
		t.Junction = kind
		t.LightTimer = 0
		t.LightPhase = 0
		return true
	}

	// Prüfen, ob das neue Upgrade im Inventar vorhanden ist
	switch kind {
	case JunctionLight2, JunctionLight4:
		if w.Inv.Lights <= 0 {
			return false
		}
	case JunctionRoundabout:
		if w.Inv.Roundabouts <= 0 {
			return false
		}
	case JunctionTurboRoundabout:
		if w.Inv.Turbos <= 0 {
			return false
		}
	case JunctionOverpass:
		if w.Inv.Overpasses <= 0 {
			return false
		}
	}

	// Altes Upgrade erstatten, neues abbuchen
	w.refundJunction(t)
	switch kind {
	case JunctionLight2, JunctionLight4:
		w.Inv.Lights--
	case JunctionRoundabout:
		w.Inv.Roundabouts--
	case JunctionTurboRoundabout:
		w.Inv.Turbos--
	case JunctionOverpass:
		w.Inv.Overpasses--
	}
	t.Junction = kind
	t.LightTimer = float64((x+y)%3) * 1.1 // leichte Versetzung für flüssige Wellen
	t.LightPhase = 0

	if kind == JunctionOverpass {
		w.rerouteAffected(x, y)
	}
	return true
}

// SwitchLightPhase schaltet eine Ampel manuell direkt auf die nächste Phase.
func (w *World) SwitchLightPhase(x, y int) bool {
	if w.State == StateDead || !w.InBounds(x, y) {
		return false
	}
	t := &w.Grid[y][x]
	if t.Junction == JunctionLight2 {
		t.LightPhase = (t.LightPhase + 1) % 2
		t.LightTimer = 0
		return true
	}
	if t.Junction == JunctionLight4 {
		t.LightPhase = (t.LightPhase + 1) % 4
		t.LightTimer = 0
		return true
	}
	return false
}

// rerouteAffected berechnet Routen für Fahrzeuge neu, deren noch bevorstehender Weg
// durch eine Änderung auf (cx, cy) ungültig geworden ist.
func (w *World) rerouteAffected(cx, cy int) {
	for i := range w.Vehicles {
		v := &w.Vehicles[i]
		invalid := false
		for k := v.StepIdx + 1; k < len(v.Route); k++ {
			s := v.Route[k]
			if s.X == cx && s.Y == cy || !w.canTraverse(s.X, s.Y, s.InDir, s.OutDir, false) {
				invalid = true
				break
			}
		}
		if !invalid {
			continue
		}
		if v.StepIdx >= len(v.Route) {
			continue
		}
		cur := v.Route[v.StepIdx]
		// Versuch ab der nächsten Kachel entlang der aktuellen Ausfahrtrichtung
		nx := cur.X + DirDX[cur.OutDir]
		ny := cur.Y + DirDY[cur.OutDir]
		if w.InBounds(nx, ny) && w.Grid[ny][nx].HasRoad && !w.Grid[ny][nx].Draining {
			if rest := w.FindRoute(nx, ny, cur.OutDir.Opposite(), v.DstPortal); len(rest) > 0 {
				v.Route = append(v.Route[:v.StepIdx+1], rest...)
				continue
			}
		}
		// Fallback: ab aktueller Kachel (falls noch vor Kreuzungsmitte)
		if v.Progress < 0.35 {
			if alt := w.FindRoute(cur.X, cur.Y, cur.InDir, v.DstPortal); len(alt) > 0 {
				v.Route = append(v.Route[:v.StepIdx], alt...)
			}
		}
	}
}

func (w *World) SelectTile(x, y int) {
	if !w.InBounds(x, y) || !w.Grid[y][x].HasRoad {
		w.HasSelect = false
		return
	}
	w.SelectedX = x
	w.SelectedY = y
	w.HasSelect = true
}

func (w *World) ClearSelection() {
	w.HasSelect = false
}

// --- Ampel-Logik ---

func (w *World) light4Duration(phase int, x, y int) (green, yellow, allRed float64) {
	yellow = Light4Yellow
	allRed = Light4AllRed
	if phase == 0 || phase == 2 {
		return Light4StraightGreen, yellow, allRed
	}
	// Linksabbieger-Phase: wenn niemand links abbiegen will, intelligent verkürzen
	wantLeft := false
	for i := range w.Vehicles {
		v := &w.Vehicles[i]
		if v.StepIdx >= len(v.Route) {
			continue
		}
		s := v.Route[v.StepIdx]
		if s.X != x || s.Y != y || v.Progress > 0.32 {
			continue
		}
		if ClassifyTurn(s.InDir, s.OutDir) != TurnLeft {
			continue
		}
		isNS := s.InDir == DirN || s.InDir == DirS
		if (phase == 1 && isNS) || (phase == 3 && !isNS) {
			wantLeft = true
			break
		}
	}
	if !wantLeft {
		return 0.75, 0.35, 0.20
	}
	return Light4LeftGreen, yellow, allRed
}

// SignalFor liefert das aktuelle Ampelsignal für ein Fahrzeug aus inDir mit Abbiegewunsch turn.
func (w *World) SignalFor(t *Tile, x, y int, inDir Dir, turn TurnKind) LightSignal {
	isNS := inDir == DirN || inDir == DirS
	switch t.Junction {
	case JunctionLight2:
		active := (t.LightPhase == 0 && isNS) || (t.LightPhase == 1 && !isNS)
		if !active {
			return SignalRed
		}
		if t.LightTimer < Light2Green {
			return SignalGreen
		}
		if t.LightTimer < Light2Green+Light2Yellow {
			return SignalYellow
		}
		return SignalRed

	case JunctionLight4:
		green, yellow, _ := w.light4Duration(t.LightPhase, x, y)
		var active bool
		switch t.LightPhase {
		case 0:
			active = isNS && turn != TurnLeft
		case 1:
			active = isNS && turn == TurnLeft
		case 2:
			active = !isNS && turn != TurnLeft
		case 3:
			active = !isNS && turn == TurnLeft
		}
		if !active {
			return SignalRed
		}
		if t.LightTimer < green {
			return SignalGreen
		}
		if t.LightTimer < green+yellow {
			return SignalYellow
		}
		return SignalRed
	}
	return SignalGreen
}

// --- Simulations-Step ---

func (w *World) Step(dt float64) {
	if dt <= 0 {
		return
	}
	// Kamera-Zoom animiert auch während Pause/Draft weich weiter
	diff := float64(w.Radius) - w.VisualRadius
	if math.Abs(diff) < 0.002 {
		w.VisualRadius = float64(w.Radius)
	} else {
		w.VisualRadius += diff * math.Min(1.0, dt*4.5)
	}

	if w.BannerTimer > 0 {
		w.BannerTimer -= dt
		if w.BannerTimer < 0 {
			w.BannerTimer = 0
		}
	}

	if w.State != StateRunning {
		return
	}

	simDt := dt * w.SpeedMult
	w.Elapsed += simDt
	w.regenCap = math.Max(0, w.regenCap-simDt*1.05)

	w.stepLights(simDt)
	w.stepPortalsAndSpawns(simDt)
	w.stepVehicles(simDt)
	w.cleanupDrainingTiles()
	w.stepFlowAndWave(simDt)
}

func (w *World) stepLights(dt float64) {
	minC, maxC := w.MinCoord(), w.MaxCoord()
	for y := minC; y <= maxC; y++ {
		for x := minC; x <= maxC; x++ {
			t := &w.Grid[y][x]
			if !t.HasRoad {
				continue
			}
			switch t.Junction {
			case JunctionLight2:
				t.LightTimer += dt
				if t.LightTimer >= Light2Phase {
					t.LightTimer -= Light2Phase
					t.LightPhase = (t.LightPhase + 1) % 2
				}
			case JunctionLight4:
				t.LightTimer += dt
				g, yel, ar := w.light4Duration(t.LightPhase, x, y)
				if t.LightTimer >= g+yel+ar {
					t.LightTimer = 0
					t.LightPhase = (t.LightPhase + 1) % 4
				}
			}
		}
	}
}

func (w *World) currentSpawnRate() float64 {
	// Sanfter Einstieg in Welle 1, spürbare Eskalation bis hin zum Kollaps in späten Wellen.
	base := 0.52 + float64(w.Wave-1)*0.17 + float64(w.Wave-1)*float64(w.Wave-1)*0.008
	// Leichte Stoßzeiten-Welle innerhalb jeder Runde (Sinus-Modulation +/- 16%)
	pulse := 1.0 + 0.16*math.Sin(w.Elapsed*0.22)
	rate := base * pulse
	if rate > 4.2 {
		rate = 4.2
	}
	return rate
}

func (w *World) stepPortalsAndSpawns(dt float64) {
	for i := range w.Portals {
		p := &w.Portals[i]
		if !p.Active {
			continue
		}
		if p.GraceTimer > 0 {
			p.GraceTimer -= dt
			if p.GraceTimer < 0 {
				p.GraceTimer = 0
			}
		}
		if p.Pending {
			if w.tryEnterPortal(p) {
				p.Pending = false
				p.BlockedFor = 0
			} else {
				p.BlockedFor += dt
			}
		} else {
			p.BlockedFor = 0
		}
	}

	w.spawnAccum += dt * w.currentSpawnRate()
	for w.spawnAccum >= 1.0 {
		w.spawnAccum -= 1.0
		w.queueNewSpawn()
	}
}

func (w *World) queueNewSpawn() {
	// Nur aktive Portale ohne laufende Schonfrist sammeln
	ready := make([]int, 0, len(w.Portals))
	for i := range w.Portals {
		if w.Portals[i].Active && w.Portals[i].GraceTimer <= 0 {
			ready = append(ready, i)
		}
	}
	if len(ready) < 2 {
		return
	}

	var srcIdx, dstIdx int
	// Berufsverkehr-Thema: 52 % auf einer Hauptachse zwischen zwei Portalen
	if w.WaveTheme == ThemeRushHour && w.RushPairA < len(w.Portals) && w.RushPairB < len(w.Portals) &&
		w.Portals[w.RushPairA].GraceTimer <= 0 && w.Portals[w.RushPairB].GraceTimer <= 0 &&
		w.rng.Float64() < 0.52 {
		if w.rng.Intn(2) == 0 {
			srcIdx, dstIdx = w.RushPairA, w.RushPairB
		} else {
			srcIdx, dstIdx = w.RushPairB, w.RushPairA
		}
	} else {
		srcIdx = ready[w.rng.Intn(len(ready))]
		dstIdx = ready[w.rng.Intn(len(ready)-1)]
		if dstIdx >= srcIdx {
			// Nächstes gültiges Ziel aus ready wählen
			for _, id := range ready {
				if id != srcIdx {
					dstIdx = id
					break
				}
			}
			// Echte Gleichverteilung über ready \ {srcIdx}
			pick := w.rng.Intn(len(ready) - 1)
			c := 0
			for _, id := range ready {
				if id == srcIdx {
					continue
				}
				if c == pick {
					dstIdx = id
					break
				}
				c++
			}
		}
	}

	src := &w.Portals[srcIdx]
	if src.Pending {
		// Portal staut bereits zurück -> nicht doppelt überschreiben
		return
	}

	kind := w.rollVehicleKind()
	src.Pending = true
	src.PendingDst = dstIdx
	src.PendingKnd = kind

	if w.tryEnterPortal(src) {
		src.Pending = false
		src.BlockedFor = 0
	}
}

func (w *World) rollVehicleKind() VehicleKind {
	r := w.rng.Float64()
	truckChance := 0.0
	expressChance := 0.0
	if w.Wave >= 4 {
		truckChance = 0.14
	}
	if w.WaveTheme == ThemeHeavyLoad {
		truckChance = 0.30
	}
	if w.Wave >= 6 {
		expressChance = 0.08
	}
	if w.WaveTheme == ThemeExpress {
		expressChance = 0.18
	}
	if r < expressChance {
		return VehicleExpress
	}
	if r < expressChance+truckChance {
		return VehicleTruck
	}
	return VehicleCar
}

func (w *World) tryEnterPortal(src *Portal) bool {
	if len(w.Vehicles) >= 160 {
		return false
	}
	route := w.FindRoute(src.X, src.Y, src.Side, src.PendingDst)
	if len(route) == 0 {
		return false
	}

	t := &w.Grid[src.Y][src.X]
	// Passende Startspur prüfen (bei 2-Spur auch zweite Spur nutzbar)
	laneCount := 1
	if t.Lanes >= 2 || t.OneWay {
		laneCount = 2
	}
	chosenLane := -1
	for l := 0; l < laneCount; l++ {
		clear := true
		for i := range w.Vehicles {
			v := &w.Vehicles[i]
			if v.StepIdx < len(v.Route) {
				s := v.Route[v.StepIdx]
				if s.X == src.X && s.Y == src.Y && s.InDir == src.Side && v.Lane == l && v.Progress < 0.42 {
					clear = false
					break
				}
			}
		}
		if clear {
			chosenLane = l
			break
		}
	}
	if chosenLane < 0 {
		return false
	}

	var maxSpd, length, deadlineMult float64
	switch src.PendingKnd {
	case VehicleTruck:
		maxSpd = 0.72
		length = 0.33
		deadlineMult = 2.8
	case VehicleExpress:
		maxSpd = 1.38
		length = 0.23
		deadlineMult = 1.85
	default:
		maxSpd = 1.08 + w.rng.Float64()*0.10
		length = 0.22
		deadlineMult = 2.45
	}

	baseTime := float64(len(route)) / maxSpd
	deadline := baseTime*deadlineMult + 4.8

	v := Vehicle{
		ID:        w.nextVehID,
		Kind:      src.PendingKnd,
		SrcPortal: src.ID,
		DstPortal: src.PendingDst,
		Color:     w.Portals[src.PendingDst].Color,
		Route:     route,
		StepIdx:   0,
		Lane:      chosenLane,
		Progress:  0.04,
		Speed:     maxSpd * 0.75,
		MaxSpeed:  maxSpd,
		Length:    length,
		Deadline:  deadline,
	}
	w.nextVehID++
	v.WorldX, v.WorldY, v.Angle = TilePosition(t, route[0], v.Lane, v.Progress)
	w.Vehicles = append(w.Vehicles, v)
	if len(w.Vehicles) > w.PeakVehicles {
		w.PeakVehicles = len(w.Vehicles)
	}
	return true
}

func (w *World) stepVehicles(dt float64) {
	// Zuerst gewünschte Spur auf 2-spurigen Straßen und Zielgeschwindigkeit bestimmen
	for i := len(w.Vehicles) - 1; i >= 0; i-- {
		v := &w.Vehicles[i]
		v.Age += dt
		v.FlashPhase += dt * 10.0

		if v.StepIdx >= len(v.Route) {
			w.deliverVehicle(i)
			continue
		}

		step := v.Route[v.StepIdx]
		t := &w.Grid[step.Y][step.X]

		// Falls Kachel plötzlich verschwunden ist (sollte durch Draining nicht passieren)
		if !t.HasRoad {
			w.Vehicles = append(w.Vehicles[:i], w.Vehicles[i+1:]...)
			continue
		}

		// Layer für Rendering (Überführung: N/S über O/W)
		if t.Junction == JunctionOverpass {
			isNS := step.InDir == DirN || step.InDir == DirS
			if (isNS && t.OverpassNSOver) || (!isNS && !t.OverpassNSOver) {
				v.Layer = 1
			} else {
				v.Layer = 0
			}
		} else {
			v.Layer = 0
		}

		// Spurwahl auf 2-spurigen Kacheln (Überholen langsamer LKW + Linksabbieger-Einordnen)
		w.adjustLane(i, t, step)

		targetSpeed := v.MaxSpeed
		if t.Lanes >= 2 || t.OneWay {
			targetSpeed *= 1.12
		}

		// 1. Kreuzungs-Haltelinie prüfen (vor Eintritt in die Mitte: Progress ~ 0.08..0.24)
		if t.IsIntersection() && !v.InCenter && v.Progress >= 0.06 && v.Progress <= 0.26 {
			if !w.canEnterJunction(i, t, step) {
				targetSpeed = 0
			}
		}

		// 2. Abstandsphysik (Vordermann auf gleicher oder nächster Kachel)
		leadSpeed, gap := w.nearestLeader(i)
		safeGap := v.Length*1.35 + 0.14
		if gap < safeGap {
			targetSpeed = 0
		} else if gap < safeGap*2.3 {
			factor := (gap - safeGap) / (safeGap * 1.3)
			capped := leadSpeed + (targetSpeed-leadSpeed)*factor
			if capped < targetSpeed {
				targetSpeed = capped
			}
		}

		// Sanfte Beschleunigung / Bremsung
		if targetSpeed < v.Speed {
			v.Braking = (v.Speed - targetSpeed) > 0.15
			v.Speed -= 3.6 * dt
			if v.Speed < targetSpeed {
				v.Speed = targetSpeed
			}
		} else {
			v.Braking = false
			accel := 1.65
			if v.Kind == VehicleTruck {
				accel = 1.05
			} else if v.Kind == VehicleExpress {
				accel = 2.4
			}
			v.Speed += accel * dt
			if v.Speed > targetSpeed {
				v.Speed = targetSpeed
			}
		}

		if v.Speed < 0.08 {
			v.WaitTime += dt
		} else {
			v.WaitTime = math.Max(0, v.WaitTime-dt*0.5)
		}

		// Fortschritt entlang der Kachel
		lenFactor := SegmentLengthFactor(t, step)
		v.Progress += (v.Speed * dt) / lenFactor

		if v.Progress > 0.24 && t.IsIntersection() {
			v.InCenter = true
		}

		// Übergang zur nächsten Kachel
		if v.Progress >= 1.0 {
			v.Progress -= 1.0
			v.StepIdx++
			v.InCenter = false
			if v.StepIdx >= len(v.Route) {
				w.deliverVehicle(i)
				continue
			}
			nextStep := v.Route[v.StepIdx]
			nt := &w.Grid[nextStep.Y][nextStep.X]
			if nt.Lanes < 2 && !nt.OneWay && nt.Junction != JunctionTurboRoundabout {
				v.Lane = 0
			}
			step = nextStep
			t = nt
		}

		v.Overdue = v.Age > v.Deadline
		v.WorldX, v.WorldY, v.Angle = TilePosition(t, step, v.Lane, v.Progress)
	}
}

func (w *World) adjustLane(idx int, t *Tile, step RouteStep) {
	v := &w.Vehicles[idx]
	multi := t.Lanes >= 2 || t.OneWay || t.Junction == JunctionTurboRoundabout
	if !multi {
		v.Lane = 0
		return
	}
	if v.Progress > 0.35 || v.InCenter {
		return
	}

	desired := v.Lane
	// Vor Linksabbiegen innere Spur (1) bevorzugen, vor Rechtsabbiegen äußere Spur (0)
	turn := ClassifyTurn(step.InDir, step.OutDir)
	if !t.IsIntersection() && v.StepIdx+1 < len(v.Route) {
		ns := v.Route[v.StepIdx+1]
		if w.Grid[ns.Y][ns.X].IsIntersection() {
			turn = ClassifyTurn(ns.InDir, ns.OutDir)
		}
	}
	if turn == TurnLeft {
		desired = 1
	} else if turn == TurnRight {
		desired = 0
	} else if v.Kind != VehicleTruck {
		// Auf gerader 2-Spur-Strecke langsamen Vordermann überholen
		leadSpd, gap := w.nearestLeader(idx)
		if gap < 0.55 && leadSpd < v.MaxSpeed*0.75 {
			desired = 1 - v.Lane
		}
	}

	if desired == v.Lane {
		return
	}
	// Prüfen ob Zielspur frei ist
	for j := range w.Vehicles {
		if j == idx {
			continue
		}
		o := &w.Vehicles[j]
		if o.StepIdx >= len(o.Route) {
			continue
		}
		os := o.Route[o.StepIdx]
		if os.X == step.X && os.Y == step.Y && os.InDir == step.InDir && o.Lane == desired {
			if math.Abs(o.Progress-v.Progress) < 0.34 {
				return
			}
		}
	}
	v.Lane = desired
}

func (w *World) canEnterJunction(idx int, t *Tile, step RouteStep) bool {
	v := &w.Vehicles[idx]

	// 1. Überführung: immer frei (keine Konflikte zwischen N/S und O/W)
	if t.Junction == JunctionOverpass {
		return true
	}

	// Anti-Blockade: prüfe ob die Ausfahrtkachel komplett verstopft ist (wichtig für realistischen Kreisel-Gridlock
	// und Ampel-Räumung, aber nach längerem Warten nicht dauerhaft einfrieren)
	turn := ClassifyTurn(step.InDir, step.OutDir)

	// 2. Ampeln (2-Phasen oder 4-Phasen mit separater Linksabbieger-Phase)
	if t.Junction == JunctionLight2 || t.Junction == JunctionLight4 {
		sig := w.SignalFor(t, step.X, step.Y, step.InDir, turn)
		if sig != SignalGreen {
			return false
		}
		// Bei 2-Phasen-Ampel: Linksabbieger gewähren Gegenverkehr (Geradeaus/Rechts) Vorfahrt
		if t.Junction == JunctionLight2 && turn == TurnLeft && v.WaitTime < 2.2 {
			opp := step.InDir.Opposite()
			for j := range w.Vehicles {
				if j == idx {
					continue
				}
				o := &w.Vehicles[j]
				if o.StepIdx >= len(o.Route) {
					continue
				}
				os := o.Route[o.StepIdx]
				if os.X == step.X && os.Y == step.Y && os.InDir == opp {
					oTurn := ClassifyTurn(os.InDir, os.OutDir)
					if oTurn != TurnLeft && o.Progress > 0.12 && o.Progress < 0.72 {
						return false
					}
				}
			}
		}
		return true
	}

	// 3. Kreisverkehr / Turbo-Kreisel: einfädeln, wenn im Ring unmittelbar vor der Einfahrt frei ist
	if t.Junction == JunctionRoundabout || t.Junction == JunctionTurboRoundabout {
		// Wenn das nächste Feld (Ausfahrt) voll ist, darf das Auto zwar einfahren, kann aber
		// im Ring steckenbleiben -> echte Kreisel-Überlastung!
		entryX, entryY, _ := TilePosition(t, step, v.Lane, 0.22)
		for j := range w.Vehicles {
			if j == idx {
				continue
			}
			o := &w.Vehicles[j]
			if o.StepIdx >= len(o.Route) {
				continue
			}
			os := o.Route[o.StepIdx]
			if os.X != step.X || os.Y != step.Y {
				continue
			}
			if !o.InCenter || o.Progress > 0.84 {
				continue
			}
			// Beim Turbo-Kreisel blockiert nur dieselbe Ring-Spur
			if t.Junction == JunctionTurboRoundabout && o.Lane != v.Lane {
				continue
			}
			dist := math.Hypot(o.WorldX-entryX, o.WorldY-entryY)
			if dist < 0.30 {
				return false
			}
		}
		return true
	}

	// 4. Ungeregelte Kreuzung: vorsichtiges Einfahren (max. nicht-konfliktbehaftete Fahrzeuge gleichzeitig)
	for j := range w.Vehicles {
		if j == idx {
			continue
		}
		o := &w.Vehicles[j]
		if o.StepIdx >= len(o.Route) {
			continue
		}
		os := o.Route[o.StepIdx]
		if os.X != step.X || os.Y != step.Y {
			continue
		}
		if o.InCenter && o.Progress < 0.78 {
			// Parallel-Geradeaus in Gegenrichtung ist konfliktfrei
			if os.InDir == step.InDir.Opposite() &&
				turn == TurnStraight &&
				ClassifyTurn(os.InDir, os.OutDir) == TurnStraight {
				continue
			}
			return false
		}
		// Rechts-vor-Links bei gleichzeitig Wartenden
		if !o.InCenter && o.Progress >= 0.08 && o.Progress <= 0.26 {
			// Wer von rechts kommt (step.InDir.Left()), hat Vorfahrt, sofern nicht selbst ewig wartend
			if os.InDir == step.InDir.Left() && v.WaitTime < o.WaitTime+1.5 {
				return false
			}
		}
	}
	return true
}

func (w *World) nearestLeader(idx int) (leadSpeed float64, minGap float64) {
	v := &w.Vehicles[idx]
	step := v.Route[v.StepIdx]
	t := &w.Grid[step.Y][step.X]

	minGap = 999.0
	leadSpeed = v.MaxSpeed

	var nextStep RouteStep
	hasNext := v.StepIdx+1 < len(v.Route)
	if hasNext {
		nextStep = v.Route[v.StepIdx+1]
	}

	for j := range w.Vehicles {
		if j == idx {
			continue
		}
		o := &w.Vehicles[j]
		if o.StepIdx >= len(o.Route) {
			continue
		}
		os := o.Route[o.StepIdx]

		// Auf Überführungen ignorieren sich die beiden Ebenen komplett
		if t.Junction == JunctionOverpass && os.X == step.X && os.Y == step.Y && o.Layer != v.Layer {
			continue
		}

		// Fall A: Gleiche Kachel, gleicher Fahrstreifen/Richtung
		if os.X == step.X && os.Y == step.Y {
			sameStream := (os.InDir == step.InDir && os.LaneMatch(o.Lane, v.Lane, t)) ||
				(os.OutDir == step.OutDir && o.Progress > 0.55 && v.Progress > 0.45 && os.LaneMatch(o.Lane, v.Lane, t))
			if sameStream && o.Progress > v.Progress {
				g := o.Progress - v.Progress
				if g < minGap {
					minGap = g
					leadSpeed = o.Speed
				}
			} else if t.Junction == JunctionRoundabout || t.Junction == JunctionTurboRoundabout {
				// Im Kreisverkehr: räumlicher Abstand voraus prüfen
				if o.InCenter && v.InCenter {
					if t.Junction == JunctionTurboRoundabout && o.Lane != v.Lane {
						continue
					}
					dx := o.WorldX - v.WorldX
					dy := o.WorldY - v.WorldY
					fwd := dx*math.Cos(v.Angle) + dy*math.Sin(v.Angle)
					side := math.Abs(-dx*math.Sin(v.Angle) + dy*math.Cos(v.Angle))
					if fwd > 0 && side < 0.14 && fwd < minGap {
						minGap = fwd
						leadSpeed = o.Speed
					}
				}
			}
		}

		// Fall B: Vordermann befindet sich bereits am Anfang der nächsten Kachel
		if hasNext && os.X == nextStep.X && os.Y == nextStep.Y && os.InDir == nextStep.InDir {
			nt := &w.Grid[nextStep.Y][nextStep.X]
			if os.LaneMatch(o.Lane, v.Lane, nt) {
				g := (1.0 - v.Progress) + o.Progress
				if g < minGap {
					minGap = g
					leadSpeed = o.Speed
				}
			}
		}
	}
	return leadSpeed, minGap
}

func (s RouteStep) LaneMatch(a, b int, t *Tile) bool {
	if t.Lanes < 2 && !t.OneWay && t.Junction != JunctionTurboRoundabout {
		return true
	}
	return a == b
}

func (w *World) deliverVehicle(idx int) {
	v := w.Vehicles[idx]
	w.Vehicles = append(w.Vehicles[:idx], w.Vehicles[idx+1:]...)

	pts := 1
	regen := 0.24
	switch v.Kind {
	case VehicleTruck:
		pts = 2
		regen = 0.35
	case VehicleExpress:
		pts = 3
		regen = 1.35
	}

	w.Score += pts
	w.Delivered++
	w.WaveDelivered++

	// Schwer erarbeitete Regeneration: nur wenn kein Fahrzeug überfällig ist und kein Portal staut
	if !v.Overdue && w.OverdueCount == 0 && w.BlockedPortals == 0 && w.Flow < 100.0 {
		// Express-Bonus greift auch leicht über dem normalen Regen-Cap hinaus
		if v.Kind == VehicleExpress || w.regenCap < 0.9 {
			w.Flow = math.Min(100.0, w.Flow+regen)
			w.regenCap += regen
		}
	}
}

func (w *World) cleanupDrainingTiles() {
	minC, maxC := w.MinCoord(), w.MaxCoord()
	for y := minC; y <= maxC; y++ {
		for x := minC; x <= maxC; x++ {
			if w.Grid[y][x].Draining && !w.tileOccupied(x, y) {
				w.completeDemolish(x, y)
			}
		}
	}
}

func (w *World) stepFlowAndWave(dt float64) {
	overdue := 0
	drainRate := 0.0
	for i := range w.Vehicles {
		v := &w.Vehicles[i]
		if v.Overdue {
			overdue++
			lateBy := v.Age - v.Deadline
			perCar := 0.85 + math.Min(1.05, lateBy*0.11)
			if v.Kind == VehicleExpress {
				perCar *= 1.35
			}
			drainRate += perCar
		}
	}

	blocked := 0
	for i := range w.Portals {
		p := &w.Portals[i]
		if p.Active && p.Pending && p.BlockedFor > 2.5 {
			blocked++
			drainRate += 1.45
		}
	}

	w.OverdueCount = overdue
	w.BlockedPortals = blocked

	prevFlow := w.Flow
	if drainRate > 0 {
		w.Flow -= drainRate * dt
	}
	if dt > 0 {
		w.FlowDelta = (w.Flow - prevFlow) / dt
	}

	if w.Flow <= 0 {
		w.Flow = 0
		w.State = StateDead
		return
	}

	// Wellen-Abschluss -> Draft öffnen!
	if w.WaveDelivered >= w.WaveTarget {
		w.prepareWaveDraft()
	}
}

// --- Wellen & Draft-System ---

func (w *World) prepareWaveDraft() {
	nextWave := w.Wave + 1
	// Erweiterungs-Wellen: 3 (7x7), 6 (9x9), 10 (11x11)
	isExpandWave := (nextWave == 3 && w.Radius == 2) ||
		(nextWave == 6 && w.Radius == 3) ||
		(nextWave == 10 && w.Radius == 4)

	pool := []DraftCard{
		{
			ID: "roads_light", Title: "Kreuzungs-Takt",
			Description: "+6 Straßen · +1 Ampel", Icon: "light",
			Grant: Inventory{Roads: 6, Lights: 1},
		},
		{
			ID: "roundabout", Title: "Kreisverkehr-Kit",
			Description: "+4 Straßen · +1 Kreisverkehr", Icon: "roundabout",
			Grant: Inventory{Roads: 4, Roundabouts: 1},
		},
		{
			ID: "lanes", Title: "Spur-Offensive",
			Description: "+4 Straßen · +3 Spur-Ausbauten", Icon: "lane",
			Grant: Inventory{Roads: 4, LaneUpgrades: 3},
		},
		{
			ID: "oneway", Title: "Ring-Bypass",
			Description: "+6 Straßen · +2 Einbahnstraßen", Icon: "oneway",
			Grant: Inventory{Roads: 6, OneWays: 2},
		},
		{
			ID: "roads_big", Title: "Straßenbau-Paket",
			Description: "+10 Straßen · +1 Spur-Ausbau", Icon: "road",
			Grant: Inventory{Roads: 10, LaneUpgrades: 1},
		},
	}

	if nextWave >= 3 {
		pool = append(pool, DraftCard{
			ID: "overpass", Title: "Überführung",
			Description: "+3 Straßen · +1 Brücke", Icon: "overpass",
			Grant: Inventory{Roads: 3, Overpasses: 1},
		})
	}
	if nextWave >= 5 {
		pool = append(pool, DraftCard{
			ID: "turbo", Title: "Turbo-Kreisel",
			Description: "+3 Straßen · +1 Turbo-Kreisel", Icon: "turbo",
			Grant: Inventory{Roads: 3, Turbos: 1},
		})
	}
	if nextWave >= 4 {
		pool = append(pool, DraftCard{
			ID: "lights_double", Title: "Grüne Achse",
			Description: "+2 Ampeln · +2 Spur-Ausbauten", Icon: "light",
			Grant: Inventory{Lights: 2, LaneUpgrades: 2, Roads: 2},
		})
	}

	// 3 eindeutige Karten per Fisher-Yates ziehen
	for i := len(pool) - 1; i > 0; i-- {
		j := w.rng.Intn(i + 1)
		pool[i], pool[j] = pool[j], pool[i]
	}

	for i := 0; i < 3; i++ {
		c := pool[i]
		// Bei Erweiterungs-Wellen garantiert jede Karte genug Straßen zum Anschließen neuer Portale
		if isExpandWave && c.Grant.Roads < 6 {
			extra := 6 - c.Grant.Roads
			c.Grant.Roads += extra
			c.Description = "+" + itoa(c.Grant.Roads) + " Straßen" + suffixWithoutRoads(c)
		}
		w.DraftChoices[i] = c
	}

	w.HasDraft = true
	w.State = StateDrafting
}

func suffixWithoutRoads(c DraftCard) string {
	s := ""
	if c.Grant.Lights > 0 {
		s += " · +" + itoa(c.Grant.Lights) + " Ampel"
		if c.Grant.Lights > 1 {
			s += "n"
		}
	}
	if c.Grant.Roundabouts > 0 {
		s += " · +" + itoa(c.Grant.Roundabouts) + " Kreisel"
	}
	if c.Grant.Turbos > 0 {
		s += " · +" + itoa(c.Grant.Turbos) + " Turbo-Kreisel"
	}
	if c.Grant.Overpasses > 0 {
		s += " · +" + itoa(c.Grant.Overpasses) + " Brücke"
	}
	if c.Grant.LaneUpgrades > 0 {
		s += " · +" + itoa(c.Grant.LaneUpgrades) + " Spur-Ausbau"
		if c.Grant.LaneUpgrades > 1 {
			s += "ten"
		}
	}
	if c.Grant.OneWays > 0 {
		s += " · +" + itoa(c.Grant.OneWays) + " Einbahn"
	}
	return s
}

func itoa(n int) string {
	if n == 0 {
		return "0"
	}
	neg := n < 0
	if neg {
		n = -n
	}
	var buf [12]byte
	i := len(buf)
	for n > 0 {
		i--
		buf[i] = byte('0' + n%10)
		n /= 10
	}
	if neg {
		i--
		buf[i] = '-'
	}
	return string(buf[i:])
}

// PickDraft wendet die gewählte Upgrade-Karte (0..2) an, startet die nächste Welle
// und löst bei Bedarf die Raster-Erweiterung (Zoom-Out) aus.
func (w *World) PickDraft(idx int) bool {
	if w.State != StateDrafting || !w.HasDraft || idx < 0 || idx > 2 {
		return false
	}
	g := w.DraftChoices[idx].Grant
	w.Inv.Roads += g.Roads
	w.Inv.LaneUpgrades += g.LaneUpgrades
	w.Inv.OneWays += g.OneWays
	w.Inv.Lights += g.Lights
	w.Inv.Roundabouts += g.Roundabouts
	w.Inv.Turbos += g.Turbos
	w.Inv.Overpasses += g.Overpasses

	w.HasDraft = false
	w.Wave++
	w.WaveDelivered = 0
	w.WaveTarget = waveGoal(w.Wave)

	// Schrittweises Herauszoomen an festen Meilenstein-Wellen
	expanded := false
	if (w.Wave == 3 && w.Radius == 2) ||
		(w.Wave == 6 && w.Radius == 3) ||
		(w.Wave == 10 && w.Radius == 4) {
		expanded = w.ExpandGrid()
	}

	// Wellen-Thema würfeln (ab Welle 3)
	w.WaveTheme = ThemeBalanced
	if w.Wave >= 3 {
		switch w.rng.Intn(4) {
		case 1:
			w.WaveTheme = ThemeRushHour
			w.pickRushPair()
		case 2:
			if w.Wave >= 4 {
				w.WaveTheme = ThemeHeavyLoad
			}
		case 3:
			if w.Wave >= 6 {
				w.WaveTheme = ThemeExpress
			}
		}
	}

	if !expanded {
		w.BannerText = "Welle " + itoa(w.Wave) + " · " + w.WaveTheme.Label()
		w.BannerTimer = 2.6
	}
	w.State = StateRunning
	return true
}

func (w *World) pickRushPair() {
	if len(w.Portals) < 2 {
		return
	}
	a := w.rng.Intn(len(w.Portals))
	b := (a + 1 + w.rng.Intn(len(w.Portals)-1)) % len(w.Portals)
	w.RushPairA = a
	w.RushPairB = b
}

func (w *World) DurationMs() int {
	return int(math.Round(w.Elapsed * 1000.0))
}
