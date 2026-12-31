# Bowling (Karriere)

**Bowling** ist ein analoges Karriere-Spiel für manuell eingereichte Bowling-Abende. Im Gegensatz zu Deadlock, Minecraft und Rainbow Six Siege ist **kein externer Spiele-Account** erforderlich — jeder Beyond-Nutzer kann sofort Matches eintragen, ansehen und vergleichen.

## Überblick

| Aspekt | Verhalten |
|--------|-----------|
| Account-Verknüpfung | Nicht erforderlich (`GameAccount` wird nicht genutzt) |
| Teilnehmer | Beyond-Nutzer (`userId`) **und/oder** optionale Gäste (`guestName`, nicht in Rangliste) |
| Eingabe-Modi | `frames` (exakt 10 Frames, inkl. Bonuswürfe im 10. Frame) **oder** `quick` (nur Endscore 0–300) |
| Datum & Zeit | `playedDate` (`YYYY-MM-DD`, Pflicht), `startTime`/`endTime` (`HH:MM`, optional) + IANA `timezone` |
| Zusatzinfos | Optionaler Ort (`placeId` aus `DiscoverPlace` oder Freitext `locationName`), Modus-Tag (`standard`, `disco`, `handicap`, `team`), optionales Belegfoto (`photoBase64`, Low-Data-Thumbnail via `MediaService`) |
| Berechtigungen | Lesen/Erstellen: alle authentifizierten Nutzer · Bearbeiten: Ersteller, eingetragene Mitspieler & Admins · Löschen: Ersteller & Admins |
| Benachrichtigung | `bowling_match_added` an neu eingetragene Beyond-Mitspieler (kein Self-Trigger, dedupliziert) |

## Endpoints

Alle Endpoints erfordern ein gültiges JWT (`Authorization: Bearer <token>`).

| Methode | Pfad | Beschreibung |
|---------|------|--------------|
| `GET` | `/games/bowling/matches` | Liste aller Matches mit Filtern (`mode`, `userId`, `placeId`, `from`, `to`, `sort=date_desc\|date_asc\|high_score\|rounds`, `limit`, `offset`) |
| `POST` | `/games/bowling/matches` | Neues Match (1–20 Runden, 1–12 Spieler pro Runde) erstellen |
| `GET` | `/games/bowling/matches/{matchId}` | Einzelnes Match inkl. aller Runden, Frames und `hasPhoto` |
| `PUT` | `/games/bowling/matches/{matchId}` | Match aktualisieren (Ersteller, Mitspieler, Admin). Foto wird nur geändert, wenn `photoBase64` im Body enthalten ist |
| `DELETE` | `/games/bowling/matches/{matchId}` | Match löschen (Ersteller, Admin) |
| `GET` | `/games/bowling/matches/{matchId}/photo` | Belegfoto (unterstützt Low-Data-Thumbnail via `X-Media-Quality: low` / `?media=low`) |
| `GET` | `/games/bowling/leaderboard` | Rangliste nur für Beyond-Nutzer (`mode`, `placeId`, `from`, `to`, `minRounds`, `sort=avg\|best\|total_pins\|rounds\|strikes\|strike_rate\|spare_rate\|wins`) |
| `GET` | `/games/bowling/stats/{userId}` | Einzelstatistiken, Score-Histogramm und Runden-Historie (inkl. Frames für lokale Achievements) |
| `GET` | `/games/bowling/compare?userIds=a,b` | Direkter Vergleich zweier Beyond-Nutzer inkl. Head-to-Head in gemeinsamen Runden |

## Kanonisches Frame-Format (`entryMode: "frames"`)

Jeder Eintrag besitzt exakt 10 Frame-Objekte. Die API berechnet `score`, `totalScore`, `strikes`, `spares`, `fouls`, `gutters` und `splits` serverseitig über `BowlingScoreCalculator` neu und ignoriert übermittelte Summen:

```json
[
  { "rolls": ["X"], "splits": [], "score": 29 },
  { "rolls": ["7", "/"], "splits": [0], "score": 49 },
  { "rolls": ["X", "9", "/"], "splits": [], "score": 214 }
]
```

Gültige Wurf-Symbole: `X` (Strike), `/` (Spare), `-` (Gutter/0, `0` wird auf `-` normalisiert), `F` (Foul/0), `1`–`9` (Pins). `splits` enthält die 0-basierten Wurfindizes, bei denen ein Split vorlag (nur bei vollem Rack und 1–8 gefallenen Pins zulässig).

## Datenbanktabellen

Migration: `database/migrations/20261231214500_create_bowling_tables.sql`.

- `BowlingMatch`: Match-/Abend-Metadaten, optionales Belegfoto (`createdByUserId` → `User.id ON DELETE SET NULL`, `placeId` → `DiscoverPlace.id ON DELETE SET NULL`).
- `BowlingRound`: einzelne Runde (`matchId` → `BowlingMatch.id ON DELETE CASCADE`).
- `BowlingPlayerEntry`: Spielerzeile (`roundId` → `BowlingRound.id ON DELETE CASCADE`, `userId` → `User.id ON DELETE SET NULL`). Genau eines von `userId` / `guestName` ist gesetzt.
