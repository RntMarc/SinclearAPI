package game

// Raster-Konstanten: intern immer 11x11 (Index 0..10), zentriert bei (5,5).
// Über Radius (2..5) wächst das aktive Spielfeld stufenweise:
// 5x5 -> 7x7 -> 9x9 -> 11x11, ohne dass bestehende Koordinaten springen.
const (
	MaxGrid = 11
	Center  = MaxGrid / 2 // 5

	MinRadius = 2 // 5x5
	MaxRadius = 5 // 11x11
)

type Dir uint8

const (
	DirN Dir = 0
	DirE Dir = 1
	DirS Dir = 2
	DirW Dir = 3
)

func (d Dir) Opposite() Dir {
	return (d + 2) & 3
}

func (d Dir) Right() Dir {
	return (d + 1) & 3
}

func (d Dir) Left() Dir {
	return (d + 3) & 3
}

func (d Dir) Bit() uint8 {
	return 1 << d
}

var (
	DirDX = [4]int{0, 1, 0, -1}
	DirDY = [4]int{-1, 0, 1, 0}
)

type JunctionType uint8

const (
	JunctionNone            JunctionType = 0
	JunctionLight2          JunctionType = 1 // 2-Phasen: N/S <-> O/W
	JunctionLight4          JunctionType = 2 // 4-Phasen: separate Linksabbieger-Phase
	JunctionRoundabout      JunctionType = 3 // 1-spuriger Kompakt-Kreisel
	JunctionTurboRoundabout JunctionType = 4 // 2-spuriger Turbo-Kreisel
	JunctionOverpass        JunctionType = 5 // Höhenfrei: N/S über O/W, kein Abbiegen
)

type VehicleKind uint8

const (
	VehicleCar     VehicleKind = 0
	VehicleTruck   VehicleKind = 1
	VehicleExpress VehicleKind = 2
)

type WaveTheme uint8

const (
	ThemeBalanced  WaveTheme = 0
	ThemeRushHour  WaveTheme = 1
	ThemeHeavyLoad WaveTheme = 2
	ThemeExpress   WaveTheme = 3
)

func (t WaveTheme) Label() string {
	switch t {
	case ThemeRushHour:
		return "Berufsverkehr"
	case ThemeHeavyLoad:
		return "Schwerlast"
	case ThemeExpress:
		return "Express-Welle"
	default:
		return "Normalverkehr"
	}
}

type State uint8

const (
	StateIdle     State = 0
	StateRunning  State = 1
	StateDrafting State = 2
	StateDead     State = 3
)

type Tile struct {
	HasRoad        bool
	Draining       bool
	Conn           uint8 // Bitmask aus Dir.Bit()
	Lanes          uint8 // 1 oder 2 Spuren pro Richtung
	OneWay         bool
	OneWayDir      Dir
	Junction       JunctionType
	LightTimer     float64
	LightPhase     int
	OverpassNSOver bool
	PortalID       int // -1 wenn kein Portal auf dieser Kachel liegt
	PortalDir      Dir
}

func (t *Tile) ArmCount() int {
	c := 0
	for d := Dir(0); d < 4; d++ {
		if t.Conn&d.Bit() != 0 {
			c++
		}
	}
	return c
}

// IsIntersection meldet, ob sich auf der Kachel mindestens 3 Arme treffen.
func (t *Tile) IsIntersection() bool {
	return t.HasRoad && t.ArmCount() >= 3
}

// IsFourWay meldet, ob alle 4 Richtungen angeschlossen sind (Voraussetzung für Überführung).
func (t *Tile) IsFourWay() bool {
	return t.HasRoad && t.ArmCount() == 4
}

type Portal struct {
	ID         int
	Label      string
	Color      string
	X, Y       int
	Side       Dir // äußere Kante (N/E/S/W)
	Active     bool
	GraceTimer float64 // Schonfrist nach Freischaltung
	BlockedFor float64 // Sekunden, die ein wartender Spawn nicht einfahren konnte
	Pending    bool    // wartet ein Fahrzeug auf Einfahrt?
	PendingDst int
	PendingKnd VehicleKind
}

type RouteStep struct {
	X, Y   int
	InDir  Dir // Kante, über die das Fahrzeug einfährt
	OutDir Dir // Kante, über die das Fahrzeug ausfährt
}

type Vehicle struct {
	ID          int
	Kind        VehicleKind
	SrcPortal   int
	DstPortal   int
	Color       string
	Route       []RouteStep
	StepIdx     int
	Lane        int     // 0 = rechts/außen, 1 = links/innen
	Progress    float64 // 0..1 innerhalb der aktuellen Kachel
	Speed       float64 // Kacheln pro Sekunde
	MaxSpeed    float64
	Length      float64 // in Kachel-Einheiten (PKW ~0.22, LKW ~0.34)
	Age         float64
	Deadline    float64
	WaitTime    float64
	InCenter    bool // befindet sich bereits innerhalb der Kreuzungs-Konfliktzone
	Layer       int  // 0 = normal/unten, 1 = oben (Überführung)
	WorldX      float64
	WorldY      float64
	Angle       float64
	Braking     bool
	Overdue     bool
	FlashPhase  float64
}

type Inventory struct {
	Roads        int
	LaneUpgrades int
	OneWays      int
	Lights       int
	Roundabouts  int
	Turbos       int
	Overpasses   int
}

type DraftCard struct {
	ID          string
	Title       string
	Description string
	Icon        string
	Grant       Inventory
}

type TurnKind uint8

const (
	TurnStraight TurnKind = 0
	TurnRight    TurnKind = 1
	TurnLeft     TurnKind = 2
	TurnUTurn    TurnKind = 3
)

// ClassifyTurn berechnet die Abbiegerichtung (Rechtsverkehr) aus Einfahr- und Ausfahrkante.
// Beispiel: Einfahrt von Nord (InDir=DirN, fährt nach Süden) -> Ausfahrt nach Süd (DirS) = Geradeaus.
// Ausfahrt nach West (DirW) = Rechtsabbiegen; Ausfahrt nach Ost (DirE) = Linksabbiegen.
func ClassifyTurn(inDir, outDir Dir) TurnKind {
	if outDir == inDir {
		return TurnUTurn
	}
	if outDir == inDir.Opposite() {
		return TurnStraight
	}
	// Fahrtrichtung ist inDir.Opposite().
	// Rechts von der Fahrtrichtung = inDir.Opposite().Right() = inDir.Left().
	if outDir == inDir.Left() {
		return TurnRight
	}
	return TurnLeft
}
