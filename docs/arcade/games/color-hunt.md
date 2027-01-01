# Color Hunt (Farbenjagd)

**Color Hunt** ist ein **Flutter-natives Arcade-Spiel** (`launchMode: flutter`,
`flutterRoute: /arcade/color-hunt`). Spieler fotografieren Alltagsgegenstände
in einer zugewiesenen Zielfarbe live per Kamera, füllen ihr quadratisches
Raster (`3×3`, `4×4` oder `5×5`) und messen sich allein (`solo`) oder in
Gruppen-Runden (`private` per Einladung, `open` für alle Beyond-Nutzer).

## Regeln & Rahmenbedingungen

- **Nur Live-Kamera:** Galerie-Uploads sind clientseitig deaktiviert. Fotos
  werden auf 1:1 zugeschnitten und mit hoher Qualität (max. **1080×1080 px**,
  Ziel **150–250 KB**, Server-Limit **350 KB**) hochgeladen.
- **Farbpalette & Vergabe:** Kuratierte Palette aus 10 klaren Zielfarben
  (`red`, `orange`, `yellow`, `green`, `cyan`, `blue`, `indigo`, `purple`,
  `pink`, `brown`). Bei `colorMode = individual` wird jedem Spieler zufällig
  eine möglichst freie Farbe zugewiesen (1× Neu-Würfeln vor dem ersten Foto
  erlaubt); bei `colorMode = shared` jagen alle dieselbe Zielfarbe.
- **Soft-Farbcheck & Punktesystem:**
  - Clientseitig liefert eine lokale HSV-Analyse sofortiges Feedback (Warnung
    bei < 20 % Farbanteil, Speichern bleibt möglich).
  - Serverseitig berechnet `ColorHuntColorAnalyzer` über PHP GD auf dem
    200-px-Thumbnail den finalen `colorMatchPercent` (0–100) und vergibt
    **1–10 Punkte pro Feld** (mindestens 1 Punkt).
  - **Board-Boni:** +5 Punkte pro vollständiger Reihe, Spalte oder Diagonale
    plus **+20 Punkte** für ein komplett gefülltes Board.
- **Nachbessern:** Eigene Felder dürfen während einer aktiven Runde jederzeit
  ersetzt oder gelöscht werden.
- **Anti-Spoiler:** Während einer laufenden Runde zeigen Rangliste und
  Runden-Übersicht für fremde Spieler nur Name, Avatar, Zielfarbe, Punkte und
  die Slot-Belegungsmaske (`filledSlots` für das farbige Mini-Grid). Abrufe
  fremder Fotos über `GET /entries/{entryId}/photo` liefern `403 round_still_active`.
  Erst nach Rundenende werden fremde Boards inkl. Fotos und Melden-Funktion
  (`objectType = color_hunt_entry`) freigeschaltet.
- **60-Tage-Retention:** Fotos werden binär (`MEDIUMBLOB` + 200-px-Thumbnail
  `BLOB`) in `ColorHuntEntryPhoto` gespeichert und 60 Tage nach Rundenende vom
  Cron-Task `cleanup_color_hunt_photos` gelöscht (`photosPurgedAt` wird gesetzt;
  Photo-Abrufe liefern danach `410 photos_purged`). Runden, Ranglisten, Punkte
  und Mini-Grids bleiben dauerhaft erhalten.

## Datenmodell

Migration: `database/migrations/20270101120000_create_color_hunt_tables.sql`

- `ColorHuntRound` (Runden-Metadaten, Modus, Farbmodus, Rastergröße, Zeitlimit, `timezone`, `photosPurgedAt`)
- `ColorHuntParticipant` (Teilnehmer-Status `invited|joined|declined`, `colorKey`, `rerollUsed`, gecachte Punkte & `filledCount`, FK `ON DELETE CASCADE`)
- `ColorHuntEntry` (Slot-Metadaten, `colorMatchPercent`, `points`, `capturedAt` + `timezone`, FK `ON DELETE CASCADE`)
- `ColorHuntEntryPhoto` (1:1 ausgelagerte Binär-BLOBs `photoData` + `thumbData`, FK `ON DELETE CASCADE`)

## Endpunkte (JWT, Basis `/api/v2/arcade/color-hunt`)

| Methode | Pfad | Beschreibung |
|---------|------|--------------|
| `GET` | `/palette` | Kuratierte Zielfarben (`key`, `name`, `hex`) |
| `GET` | `/rounds?filter=mine\|open\|ended&page=1&limit=20` | Paginierte Runden-Übersicht inkl. Einladungen & Mini-Grid-Masken |
| `POST` | `/rounds` | Neue Runde erstellen (`title`, `mode`, `colorMode`, `sharedColorKey`, `gridSize`, `durationHours`, `timezone`, `inviteUserIds`) |
| `GET` | `/rounds/{roundId}` | Runden-Detail inkl. eigenem Board und Leaderboard |
| `POST` | `/rounds/{roundId}/join` | Offener Runde oder Einladung beitreten |
| `POST` | `/rounds/{roundId}/decline` | Einladung ablehnen |
| `POST` | `/rounds/{roundId}/invite` | Weitere Nutzer einladen (Ersteller/Admin) |
| `POST` | `/rounds/{roundId}/reroll-color` | Eigene Zielfarbe 1× neu würfeln (nur `individual`, vor erstem Foto) |
| `POST` | `/rounds/{roundId}/finish` | Runde manuell beenden (Solo oder Ersteller/Admin) |
| `DELETE` | `/rounds/{roundId}` | Runde löschen (Ersteller/Admin) |
| `PUT` | `/rounds/{roundId}/slots/{slotIndex}` | Slot-Foto hochladen/ersetzen (`image` Base64, `capturedAt`, `timezone`) |
| `DELETE` | `/rounds/{roundId}/slots/{slotIndex}` | Eigenes Slot-Foto während laufender Runde löschen |
| `GET` | `/rounds/{roundId}/players/{userId}` | Fremdes Board inkl. Slot-Metadaten (erst nach Rundenende) |
| `GET` | `/entries/{entryId}/photo?variant=thumb\|full` | On-Demand-Fotoabruf (ausgenommen von `MediaQualityMiddleware`) |

## Cron-Tasks, Benachrichtigungen, On Fire & Arcade-Score

- **Cron-Tasks:** `finalize_color_hunt_rounds` (alle 5 Min.) schließt abgelaufene
  Runden ab, synchronisiert die Summe abgeschlossener Rundenpunkte in
  `ArcadeScore`, triggert On-Fire und versendet `color_hunt_ended`.
  `cleanup_color_hunt_photos` (täglich) bereinigt Fotos 60 Tage nach Rundenende.
- **Notifications:** `color_hunt_invite` (Einladung zu privater Runde) und
  `color_hunt_ended` (Boards nach Rundenende freigeschaltet), beide in
  `NotificationPreferenceService::KNOWN_TYPES`.
- **On Fire:** Regel `color_hunt_round_completed` (3 Punkte, max. 3×/Tag,
  mindestens 3 Fotos in der abgeschlossenen Runde).
