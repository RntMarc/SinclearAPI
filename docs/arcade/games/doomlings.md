# Doomlings (1st Edition Base Game – Arcade)

**Doomlings** ist ein **Flutter-natives Arcade-Spiel** (`launchMode: flutter`,
`flutterRoute: /arcade/doomlings`) nach den offiziellen **First-Edition-Grundregeln**
(162 Basisspiel-Karten ohne Erweiterungen und ohne Kickstarter-Exklusiv-Ages).
Zusätzlich bietet es ein jederzeit erreichbares **Karten-Compendium**, einen
**Score-Rechner für Tischrunden** sowie **Karriere-Statistiken** (siehe
[../../games/doomlings.md](../../games/doomlings.md)).

## Funktionsumfang

- **Online-Multiplayer (Live & Asynchron):** 2–8 Beyond-Nutzer (keine KI-Bots,
  kein Solo-Modus, strikt offizielle Standard-Variante).
  - **Live:** Echtzeit-Synchronisation über Centrifugo (`doomlings:<matchId>` +
    `user:<userId>`). Solange ein Spieler im Match-Channel anwesend ist
    (Centrifugo-Presence), werden redundante `doomlings_your_turn`-Pushs
    analog zum Chat unterdrückt.
  - **Asynchron:** Nutzt bei geöffnetem Spieltisch ebenfalls dieselbe
    Centrifugo-Echtzeit-Synchronisation; zusätzlich versendet der stündliche
    Erinnerungs-Cron (`doomlings_async_reminder`) nach 24 h Wartezeit eine
    Erinnerungs-Push (`doomlings_your_turn`), wenn der Spieler nicht am Zug war.
- **Server-autoritative 1st-Edition-Engine:** Alle 162 Basisspiel-Karten (26 Ages
  inkl. *The Birth of Life*, 15 Katastrophen, 121 Traits inkl. 15 Dominants,
  *Play When*-Reaktionen, *World's End*-Kette und *Drop of Life*-Wertung) laufen
  deterministisch in `src/Services/Doomlings/Engine/`. Fremde Handkarten und das
  verdeckte Age-Deck werden niemals an Clients ausgeliefert (`DoomlingsStateProjector`).
- **Geschützte Kartenbilder & Lokales Caching:**
  - Original-Kartenbilder liegen **außerhalb von Git** in `var/doomlings/pack/`
    (gesperrt in `.htaccess`, ausgeschlossen in `.gitignore`) und werden beim
    Deploy über `update.sh` optional mitübertragen.
  - Auslieferung erfolgt ausschließlich mit gültigem JWT über
    `GET /api/v2/arcade/doomlings/cards/{cardKey}/image` (`ETag`, `Cache-Control: private`,
    optional `?variant=thumb`).
  - Die App cached Katalog und Bilder lokal und prüft `cacheGeneration` über
    `GET /api/v2/arcade/doomlings/pack-meta`. Erhöht ein Admin `cacheGeneration`
    (automatisch beim ZIP-Import oder manuell über `invalidate-cache`), löscht
    die App ihren lokalen Karten-Cache vollständig und lädt neu.
- **Sprache:** App-UI immer Deutsch; Kartennamen und -texte standardmäßig
  Englisch (Original), in den Doomlings-Einstellungen auf Deutsch umschaltbar.
- **Admin-ZIP-Export & -Import:** Vollständige Struktur-, JSON- und Namensregeln
  sind in [doomlings-card-pack.md](./doomlings-card-pack.md) dokumentiert.

## Endpunkte (JWT, Basis `/api/v2/arcade/doomlings`)

| Methode | Pfad | Beschreibung |
|---------|------|--------------|
| `GET` | `/pack-meta` | Aktuelle Paket-Metadaten inkl. `cacheGeneration` & `packHash` für Remote-Cache-Check |
| `GET` | `/cards` | Vollständiger Kartenkatalog (EN + DE + Metadaten) inkl. `meta` |
| `GET` | `/cards/{cardKey}/image?variant=full\|thumb` | Geschütztes Kartenbild (`ETag`, `X-Doomlings-Cache-Generation`) |
| `GET` | `/assets/{assetKey}` | Optionale Kartenrücken (`back-trait`, `back-age`) |
| `GET` | `/matches?filter=mine\|open\|finished&page=1&limit=20` | Paginierte Übersicht der Lobbys & Partien |
| `POST` | `/matches` | Neue Live- oder Async-Lobby erstellen (`title`, `mode`, `timezone`, `inviteUserIds`) |
| `GET` | `/matches/{matchId}` | Partie-Detail inkl. anti-cheat projiziertem Spielzustand (inkl. vollständigem `discardPile` und Weltende-Wahlen) & chronologischem Event-Log (auch für beendete Partien aus der Karriere abrufbar) |
| `POST` | `/matches/{matchId}/join` | Lobby beitreten |
| `POST` | `/matches/{matchId}/decline` | Einladung ablehnen |
| `POST` | `/matches/{matchId}/leave` | Lobby verlassen |
| `POST` | `/matches/{matchId}/invite` | Weitere Nutzer einladen (Ersteller/Admin) |
| `POST` | `/matches/{matchId}/start` | Partie starten (ab 2 beigetretenen Spielern) |
| `POST` | `/matches/{matchId}/actions` | Zug/Reaktion/Prompt ausführen (`expectedVersion`, `type`, `cardKey`, `selection`) |
| `DELETE` | `/matches/{matchId}` | Partie/Lobby löschen (Ersteller/Admin) |

## Admin-Endpunkte (`/api/v2/admin-api/doomlings` & Web-Dashboard `/api/v2/admin/doomlings`)

| Methode | Pfad | Beschreibung |
|---------|------|--------------|
| `GET` | `/admin-api/doomlings/pack/status` | Paket-Status (Kartenanzahl, Größe, fehlende Bilder, `cacheGeneration`) |
| `GET` | `/admin-api/doomlings/pack/export` | ZIP-Download des kompletten Kartenpakets inkl. `manifest.json` & `cards.json` |
| `POST` | `/admin-api/doomlings/pack/import` | Validierter, atomarer ZIP-Import (`file` Multipart, raw `application/zip` oder `zipBase64`); erhöht `cacheGeneration` |
| `POST` | `/admin-api/doomlings/pack/invalidate-cache` | Markiert alle Client-Caches remote zum Löschen (`cacheGeneration + 1`) |

## Datenbank, Cron, On Fire & Benachrichtigungen

- **Migration:** `database/migrations/20270101230000_create_doomlings_tables.sql`
  (`DoomlingsPackMeta`, `DoomlingsCard`, `DoomlingsMatch`, `DoomlingsMatchPlayer`,
  `DoomlingsMatchEvent`, `DoomlingsTabletopMatch`, `DoomlingsTabletopPlayer`).
- **Cron-Task:** `doomlings_async_reminder` (stündlich) erinnert wartende Spieler
  in asynchronen Partien nach 24 h und räumt 7 Tage alte Lobbys auf.
- **Notifications:** `doomlings_invite`, `doomlings_your_turn`,
  `doomlings_match_ended`, `doomlings_tabletop_added` (alle in
  `NotificationPreferenceService::KNOWN_TYPES`).
- **On Fire:** Regel `doomlings_match_completed` (4 Punkte, max. 3×/Tag).
