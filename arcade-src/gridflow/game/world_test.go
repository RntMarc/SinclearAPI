package game

import (
	"math"
	"testing"
)

func TestInitialSetupAndRouting(t *testing.T) {
	w := New(42)
	if w.GridSize() != 5 {
		t.Fatalf("expected initial 5x5 grid, got %d", w.GridSize())
	}
	if len(w.Portals) != 4 {
		t.Fatalf("expected 4 initial portals, got %d", len(w.Portals))
	}
	if !w.Grid[Center][Center].IsFourWay() {
		t.Fatalf("center tile must be a 4-way intersection")
	}

	// Jedes Portal muss jedes andere Portal erreichen können
	for i := range w.Portals {
		for j := range w.Portals {
			if i == j {
				continue
			}
			src := w.Portals[i]
			route := w.FindRoute(src.X, src.Y, src.Side, j)
			if len(route) == 0 {
				t.Fatalf("no route from portal %s to %s", src.Label, w.Portals[j].Label)
			}
		}
	}
}

func TestExpandGridMigratesPortalsAndRoutes(t *testing.T) {
	w := New(99)
	w.Start(99)

	// Ein paar Sekunden simulieren, damit Fahrzeuge unterwegs sind
	for i := 0; i < 240; i++ {
		w.Step(1.0 / 60.0)
	}
	if len(w.Vehicles) == 0 {
		t.Fatalf("expected active vehicles before expansion")
	}

	if !w.ExpandGrid() {
		t.Fatalf("expected ExpandGrid to succeed from 5x5 to 7x7")
	}
	if w.GridSize() != 7 {
		t.Fatalf("expected 7x7 grid after expansion, got %d", w.GridSize())
	}
	if len(w.Portals) != 6 {
		t.Fatalf("expected 6 portals after first expansion, got %d", len(w.Portals))
	}

	// Alte Portale A..D müssen weiterhin untereinander erreichbar sein
	for i := 0; i < 4; i++ {
		for j := 0; j < 4; j++ {
			if i == j {
				continue
			}
			src := w.Portals[i]
			if route := w.FindRoute(src.X, src.Y, src.Side, j); len(route) == 0 {
				t.Fatalf("migrated portal %s lost route to %s", src.Label, w.Portals[j].Label)
			}
		}
	}

	// Neue Portale E, F müssen eine Schonfrist haben
	if w.Portals[4].GraceTimer <= 0 || w.Portals[5].GraceTimer <= 0 {
		t.Fatalf("newly unlocked portals must start with a grace timer")
	}

	// Bis 11x11 erweitern, danach false
	if !w.ExpandGrid() || w.GridSize() != 9 {
		t.Fatalf("expected 9x9")
	}
	if !w.ExpandGrid() || w.GridSize() != 11 {
		t.Fatalf("expected 11x11")
	}
	if w.ExpandGrid() {
		t.Fatalf("expected no expansion beyond 11x11")
	}
}

func TestTrafficLight2And4Phases(t *testing.T) {
	w := New(7)
	w.Start(7)

	if !w.SetJunction(Center, Center, JunctionLight2) {
		t.Fatalf("expected placing JunctionLight2 on center to succeed")
	}
	lightsAfterPlace := w.Inv.Lights

	// Kostenloser Wechsel auf 4-Phasen-Ampel mit separater Linksabbieger-Phase
	if !w.SetJunction(Center, Center, JunctionLight4) {
		t.Fatalf("expected free toggle from Light2 to Light4")
	}
	if w.Inv.Lights != lightsAfterPlace {
		t.Fatalf("toggling between 2-phase and 4-phase should not consume extra light")
	}

	tile := &w.Grid[Center][Center]
	tile.LightPhase = 0
	tile.LightTimer = 0.2
	if w.SignalFor(tile, Center, Center, DirN, TurnStraight) != SignalGreen {
		t.Fatalf("phase 0 must give green to N straight")
	}
	if w.SignalFor(tile, Center, Center, DirN, TurnLeft) != SignalRed {
		t.Fatalf("phase 0 must hold N left-turn on red")
	}

	tile.LightPhase = 1
	tile.LightTimer = 0.2
	if w.SignalFor(tile, Center, Center, DirN, TurnLeft) != SignalGreen {
		t.Fatalf("phase 1 must give green to N left-turn")
	}
	if w.SignalFor(tile, Center, Center, DirS, TurnStraight) != SignalRed {
		t.Fatalf("phase 1 must hold S straight on red (no oncoming conflict)")
	}
}

func TestOverpassForbidsTurning(t *testing.T) {
	w := New(11)
	w.Start(11)
	w.Inv.Overpasses = 1

	if !w.SetJunction(Center, Center, JunctionOverpass) {
		t.Fatalf("expected placing overpass on 4-way center to succeed")
	}

	// Nord (0) -> Süd (2) geradeaus muss funktionieren
	n := w.Portals[0]
	if route := w.FindRoute(n.X, n.Y, n.Side, 2); len(route) == 0 {
		t.Fatalf("expected N->S straight route over overpass")
	}
	// Nord (0) -> Ost (1) abbiegen darf über reine Überführung ohne Bypass nicht funktionieren
	if route := w.FindRoute(n.X, n.Y, n.Side, 1); len(route) != 0 {
		t.Fatalf("overpass must forbid turning without a bypass road")
	}

	// Mit einer Umgehungsstraße im NO-Quadranten wird N->E wieder möglich
	w.Inv.Roads = 10
	w.BuildRoad(Center+1, Center-1)
	w.BuildRoad(Center+1, Center) // bereits vorhanden
	w.BuildRoad(Center, Center-1) // bereits vorhanden
	if route := w.FindRoute(n.X, n.Y, n.Side, 1); len(route) == 0 {
		t.Fatalf("expected N->E route via bypass ramp around overpass")
	}
}

func TestDemolishDrainingAndRefund(t *testing.T) {
	w := New(21)
	w.Start(21)
	w.Inv.Roads = 5
	w.Inv.LaneUpgrades = 2

	if !w.BuildRoad(Center+1, Center+1) {
		t.Fatalf("build road failed")
	}
	if !w.UpgradeLanes(Center+1, Center+1) {
		t.Fatalf("upgrade lanes failed")
	}
	if w.Inv.Roads != 4 || w.Inv.LaneUpgrades != 1 {
		t.Fatalf("unexpected inventory after build+upgrade: %+v", w.Inv)
	}

	// Leere Kachel wird sofort zurückerstattet
	if !w.Demolish(Center+1, Center+1) {
		t.Fatalf("demolish failed")
	}
	if w.Grid[Center+1][Center+1].HasRoad {
		t.Fatalf("empty tile should be demolished immediately")
	}
	if w.Inv.Roads != 5 || w.Inv.LaneUpgrades != 2 {
		t.Fatalf("expected full refund on demolish, got %+v", w.Inv)
	}

	// Portal-Kachel darf nicht abgerissen werden
	p := w.Portals[0]
	if w.Demolish(p.X, p.Y) {
		t.Fatalf("portal tile must be protected from demolition")
	}
}

func TestOneWayRoutingAndToggle(t *testing.T) {
	w := New(31)
	w.Start(31)
	// Kachel nördlich der Mitte (5, 4) ist eine gerade N/S-Straße
	if !w.ToggleOneWay(Center, Center-1) {
		t.Fatalf("expected ToggleOneWay on straight road to succeed")
	}
	tile := &w.Grid[Center-1][Center]
	if !tile.OneWay || tile.OneWayDir != DirN {
		t.Fatalf("expected one-way North, got %+v", tile)
	}
	// Von Süd (2) nach Nord (0) geht durch (5,4) nach Norden -> gültig
	s := w.Portals[2]
	if route := w.FindRoute(s.X, s.Y, s.Side, 0); len(route) == 0 {
		t.Fatalf("expected S->N route along northbound one-way")
	}
	// Von Nord (0) nach Süd (2) darf nicht gegen die Einbahnstraße fahren
	n := w.Portals[0]
	if route := w.FindRoute(n.X, n.Y, n.Side, 2); len(route) != 0 {
		t.Fatalf("route must not go against one-way direction")
	}
	// Nochmaliges Umschalten dreht Richtung auf Süd
	w.ToggleOneWay(Center, Center-1)
	if tile.OneWayDir != DirS {
		t.Fatalf("expected reversed one-way South")
	}
	if route := w.FindRoute(n.X, n.Y, n.Side, 2); len(route) == 0 {
		t.Fatalf("expected N->S route after reversing one-way")
	}
}

func TestWaveDraftAndZoomOut(t *testing.T) {
	w := New(55)
	w.Start(55)

	// Welle 1 abschließen -> Draft
	w.WaveDelivered = w.WaveTarget
	w.stepFlowAndWave(0.016)
	if w.State != StateDrafting || !w.HasDraft {
		t.Fatalf("expected StateDrafting after wave completion")
	}
	if !w.PickDraft(0) {
		t.Fatalf("PickDraft(0) failed")
	}
	if w.Wave != 2 || w.State != StateRunning {
		t.Fatalf("expected wave 2 running, got wave=%d state=%d", w.Wave, w.State)
	}

	// Welle 2 abschließen -> Welle 3 löst Zoom-Out auf 7x7 aus!
	w.WaveDelivered = w.WaveTarget
	w.stepFlowAndWave(0.016)
	if !w.PickDraft(1) {
		t.Fatalf("PickDraft(1) failed")
	}
	if w.Wave != 3 || w.GridSize() != 7 {
		t.Fatalf("expected wave 3 to expand grid to 7x7, got wave=%d size=%d", w.Wave, w.GridSize())
	}
}

func TestFlowDrainAndSlowRegen(t *testing.T) {
	w := New(77)
	w.Start(77)

	// Künstlich überfälliges Fahrzeug erzeugen -> Flow muss sinken
	w.Vehicles = append(w.Vehicles, Vehicle{
		ID: 99, Kind: VehicleCar, DstPortal: 2,
		Route: []RouteStep{{X: Center, Y: Center, InDir: DirN, OutDir: DirS}},
		Age: 20, Deadline: 10, Overdue: true, MaxSpeed: 1.0, Length: 0.22,
	})
	w.stepFlowAndWave(1.0)
	if w.Flow >= 100.0 {
		t.Fatalf("expected Flow to drain with overdue vehicle, got %.2f", w.Flow)
	}
	afterDrain := w.Flow

	// Überfälliges Fahrzeug entfernen und pünktliches Fahrzeug ausliefern -> langsame Regeneration
	w.Vehicles = w.Vehicles[:0]
	w.OverdueCount = 0
	w.BlockedPortals = 0
	w.Vehicles = append(w.Vehicles, Vehicle{
		ID: 100, Kind: VehicleCar, DstPortal: 2, Overdue: false,
	})
	w.deliverVehicle(0)
	if w.Flow <= afterDrain || w.Flow-afterDrain > 0.5 {
		t.Fatalf("expected slow regeneration after timely delivery: before=%.2f after=%.2f", afterDrain, w.Flow)
	}
}

func TestLongSimulationStability(t *testing.T) {
	w := New(20261223)
	w.Start(20261223)
	w.Inv.Roundabouts = 1
	w.SetJunction(Center, Center, JunctionRoundabout)

	// 90 Sekunden Simulation (5400 Frames bei 60 Hz)
	for i := 0; i < 5400; i++ {
		if w.State == StateDrafting {
			w.PickDraft(i % 3)
		}
		if w.State == StateDead {
			break
		}
		w.Step(1.0 / 60.0)
		for _, v := range w.Vehicles {
			if math.IsNaN(v.WorldX) || math.IsNaN(v.WorldY) || math.IsNaN(v.Angle) {
				t.Fatalf("NaN vehicle state detected: %+v", v)
			}
		}
	}
	if w.Delivered < 15 {
		t.Fatalf("expected healthy traffic throughput in 90s run, delivered=%d", w.Delivered)
	}
}
