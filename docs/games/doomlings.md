# Doomlings (Karriere & Tischrunden-Score-Rechner)

Analog zu [Bowling](./bowling.md) besitzt **Doomlings** eine eigene Karriere-Ansicht
unter `/karriere/doomlings` (**ohne** externen Spiele-Account). Sie vereint
Statistiken aus **Online-Partien** (`/arcade/doomlings`) und manuell über den
**Score-Rechner** eingetragenen **Tischrunden** (inkl. optionaler Gäste).

## Überblick

| Aspekt | Verhalten |
|--------|-----------|
| Account-Verknüpfung | Nicht erforderlich |
| Teilnehmer (Tischrunden) | Beyond-Nutzer (`userId`) **und/oder** optionale Gäste (`guestName`, nicht in Rangliste) |
| Eingabe-Modi | `cards` (Karten aus dem 1st-Ed.-Compendium wählen → automatische Berechnung aller *Drop of Life*- & *Final Catastrophe*-Boni) oder `quick` (direkte Punkteeingabe) |
| Datum & Zeitzone | `playedDate` (`YYYY-MM-DD`) + IANA `timezone` |
| Quellen-Filter | `source=all\|online\|tabletop` für Rangliste, Einzelstatistiken und Head-to-Head-Vergleich |
| Benachrichtigung | `doomlings_tabletop_added` an neu eingetragene Beyond-Mitspieler |

## Endpoints (JWT, Basis `/api/v2/games/doomlings`)

| Methode | Pfad | Beschreibung |
|---------|------|--------------|
| `POST` | `/score-preview` | Zustandslose Live-Berechnung eines Tischrunden-Endstands mit `DoomlingsScoreCalculator` |
| `GET` | `/tabletop-matches` | Gespeicherte Tischrunden (`limit`, `offset`, `userId`) |
| `POST` | `/tabletop-matches` | Neue Tischrunde speichern & in Karriere übernehmen |
| `GET` | `/tabletop-matches/{matchId}` | Einzelne Tischrunde inkl. aller Spieler und Karten |
| `PUT` | `/tabletop-matches/{matchId}` | Tischrunde bearbeiten (Ersteller, Mitspieler, Admin) |
| `DELETE` | `/tabletop-matches/{matchId}` | Tischrunde löschen (Ersteller, Admin) |
| `GET` | `/leaderboard` | Rangliste (`source=all\|online\|tabletop`, `sort=wins\|avg\|best\|matches\|win_rate`) |
| `GET` | `/stats/{userId}` | Einzelstatistiken (Partien, Siege, Ø Punkte, Rekord, Lieblingsfarbe, Historie) |
| `GET` | `/compare?userIds=a,b` | Head-to-Head-Vergleich zweier Beyond-Nutzer in gemeinsamen Partien |
