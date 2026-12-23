package game

import "math"

// LaneOffset liefert den seitlichen Versatz (rechts der Fahrtrichtung) in Kachel-Einheiten.
func LaneOffset(t *Tile, lane int) float64 {
	if t.OneWay {
		if lane == 1 {
			return -0.13
		}
		return 0.13
	}
	if t.Lanes >= 2 {
		if lane == 1 {
			return 0.085
		}
		return 0.215
	}
	return 0.145
}

// edgePoint gibt den Ein- oder Ausfahrpunkt auf einer Kachelkante im lokalen Raum [0..1]x[0..1] zurück.
// entering=true: Fahrzeug fährt über edge hinein (Fahrtrichtung = edge.Opposite()).
// entering=false: Fahrzeug fährt über edge hinaus (Fahrtrichtung = edge).
func edgePoint(edge Dir, offset float64, entering bool) (float64, float64) {
	// Rechtsvektor relativ zur Fahrtrichtung
	travel := edge
	if entering {
		travel = edge.Opposite()
	}
	// Rechts von travel:
	// N (0,-1) -> right (+1,0)
	// E (1,0)  -> right (0,+1)
	// S (0,1)  -> right (-1,0)
	// W (-1,0) -> right (0,-1)
	var rx, ry float64
	switch travel {
	case DirN:
		rx, ry = 1, 0
	case DirE:
		rx, ry = 0, 1
	case DirS:
		rx, ry = -1, 0
	case DirW:
		rx, ry = 0, -1
	}

	var bx, by float64
	switch edge {
	case DirN:
		bx, by = 0.5, 0.0
	case DirE:
		bx, by = 1.0, 0.5
	case DirS:
		bx, by = 0.5, 1.0
	case DirW:
		bx, by = 0.0, 0.5
	}
	return bx + rx*offset, by + ry*offset
}

// roundaboutEntryAngle liefert den Winkel auf dem Kreisverkehr-Ring (Screen-Koordinaten: +x Ost, +y Süd).
func roundaboutEntryAngle(inDir Dir) float64 {
	// Rechtsverkehr: Einfahrt liegt leicht gegen den Uhrzeigersinn vor der Achse.
	switch inDir {
	case DirN:
		return -math.Pi/2 - 0.36
	case DirW:
		return -math.Pi - 0.36
	case DirS:
		return -3*math.Pi/2 - 0.36
	case DirE:
		return -0.36
	}
	return 0
}

func roundaboutExitAngle(outDir Dir) float64 {
	switch outDir {
	case DirN:
		return -math.Pi/2 + 0.36
	case DirW:
		return -math.Pi + 0.36
	case DirS:
		return -3*math.Pi/2 + 0.36
	case DirE:
		return 0.36
	}
	return 0
}

// TilePosition berechnet Weltkoordinaten (in Kachel-Einheiten) und Ausrichtungswinkel
// eines Fahrzeugs auf Schritt step bei Fortschritt u in [0..1].
func TilePosition(t *Tile, step RouteStep, lane int, u float64) (wx, wy, angle float64) {
	if u < 0 {
		u = 0
	} else if u > 1 {
		u = 1
	}

	off := LaneOffset(t, lane)
	sx, sy := edgePoint(step.InDir, off, true)
	ex, ey := edgePoint(step.OutDir, off, false)

	// Kreisverkehr / Turbo-Kreisel: sanfte Einfahrt -> Gegenuhrzeiger-Bogen -> Ausfahrt
	if t.Junction == JunctionRoundabout || t.Junction == JunctionTurboRoundabout {
		r := 0.25
		if t.Junction == JunctionTurboRoundabout {
			if lane == 1 {
				r = 0.195
			} else {
				r = 0.295
			}
		}
		a0 := roundaboutEntryAngle(step.InDir)
		a1 := roundaboutExitAngle(step.OutDir)
		// Im Rechtsverkehr fahren wir im Gegenuhrzeigersinn = Winkel sinkt (Screen-Y nach unten).
		delta := a0 - a1
		for delta <= 0.15 {
			delta += 2 * math.Pi
		}
		for delta > 2*math.Pi+0.15 {
			delta -= 2 * math.Pi
		}

		rx0 := 0.5 + math.Cos(a0)*r
		ry0 := 0.5 + math.Sin(a0)*r
		rx1 := 0.5 + math.Cos(a0-delta)*r
		ry1 := 0.5 + math.Sin(a0-delta)*r

		const segIn = 0.18
		const segOut = 0.82
		var lx, ly, tx, ty float64
		if u < segIn {
			p := u / segIn
			lx = sx + (rx0-sx)*p
			ly = sy + (ry0-sy)*p
			tx = rx0 - sx
			ty = ry0 - sy
		} else if u <= segOut {
			p := (u - segIn) / (segOut - segIn)
			ang := a0 - delta*p
			lx = 0.5 + math.Cos(ang)*r
			ly = 0.5 + math.Sin(ang)*r
			// Tangente bei fallendem Winkel: (sin(ang), -cos(ang))
			tx = math.Sin(ang)
			ty = -math.Cos(ang)
		} else {
			p := (u - segOut) / (1.0 - segOut)
			lx = rx1 + (ex-rx1)*p
			ly = ry1 + (ey-ry1)*p
			tx = ex - rx1
			ty = ey - ry1
		}
		return float64(step.X) + lx, float64(step.Y) + ly, math.Atan2(ty, tx)
	}

	// Geradeaus: lineare Interpolation
	if step.OutDir == step.InDir.Opposite() {
		lx := sx + (ex-sx)*u
		ly := sy + (ey-sy)*u
		return float64(step.X) + lx, float64(step.Y) + ly, math.Atan2(ey-sy, ex-sx)
	}

	// Kurve / Abbiegen: quadratische Bezier-Kurve über Schnittpunkt der Ein- und Ausfahrlinie
	var cx, cy float64
	if step.InDir == DirN || step.InDir == DirS {
		cx = sx
		cy = ey
	} else {
		cx = ex
		cy = sy
	}
	om := 1 - u
	lx := om*om*sx + 2*om*u*cx + u*u*ex
	ly := om*om*sy + 2*om*u*cy + u*u*ey
	tx := 2*om*(cx-sx) + 2*u*(ex-cx)
	ty := 2*om*(cy-sy) + 2*u*(ey-cy)
	return float64(step.X) + lx, float64(step.Y) + ly, math.Atan2(ty, tx)
}

// SegmentLengthFactor liefert einen ungefähren Längenfaktor für gleichmäßige Fahrgeschwindigkeit
// (enge Rechtskurven kürzer, Kreisverkehr länger).
func SegmentLengthFactor(t *Tile, step RouteStep) float64 {
	if t.Junction == JunctionRoundabout || t.Junction == JunctionTurboRoundabout {
		switch ClassifyTurn(step.InDir, step.OutDir) {
		case TurnRight:
			return 0.95
		case TurnStraight:
			return 1.25
		case TurnLeft:
			return 1.55
		}
	}
	switch ClassifyTurn(step.InDir, step.OutDir) {
	case TurnRight:
		return 0.72
	case TurnLeft:
		return 1.12
	default:
		return 1.0
	}
}
