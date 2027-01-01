# Spiele-Statistiken

Nutzer verknüpfen ihre Accounts für verschiedene Spiele und rufen die zugehörigen
Statistiken ab. Die erste Integration ist **Deadlock** (Valve) über die
inoffizielle [Deadlock API](https://api.deadlock-api.com/docs). Das Grundgerüst
ist so aufgebaut, dass weitere Spiele mit eigenen APIs und eigenen Statistiken
ergänzt werden können, ohne die gemeinsame Struktur zu ändern.

> **Abgrenzung:** Selbst gehostete Browser-Spiele mit Highscores laufen unter
> `/arcade` und sind in [arcade/readme.md](../arcade/readme.md) dokumentiert.
> Dieses Dokument beschreibt ausschließlich extern verknüpfte Spiele-Accounts
> und deren Statistiken.

> **Minecraft:** Statistiken eines Minecraft-Servers werden nicht abgefragt, sondern vom Server-Plugin per
> Push an die API gesendet und dauerhaft in der Datenbank gespeichert. Die Verknüpfung mit Beyond-Nutzern und
> der Statistik-Abruf laufen über dieselben Endpoints wie Deadlock (siehe Abschnitt
> [Minecraft](#minecraft)). Details: [minecraft/readme.md](../minecraft/readme.md).

> **Bowling:** Manuell eingereichte Bowling-Matches (ohne externen Account, inkl. Gästen, 10-Frame- & Schnell-Modus, Rangliste und Vergleich) laufen unter `/games/bowling/*` und sind in [bowling.md](./bowling.md) dokumentiert.

> **Doomlings:** Karriere-Statistiken (Online-Partien + Tischrunden-Score-Rechner, ohne externen Account) laufen unter `/games/doomlings/*` und sind in [doomlings.md](./doomlings.md) dokumentiert.

## Überblick

| Aspekt | Verhalten |
|--------|-----------|
| Verknüpfung | Deadlock: `SteamID3` · Minecraft: Mojang-UUID oder -Username · Siege: PC-Ubisoft-Username oder Profile-UUID |
| Datenhaltung | Deadlock & Siege: nur Profildaten in der DB, Statistiken im Cache · Minecraft: Statistiken dauerhaft in der DB |
| Aktualisierung | Deadlock: Cronjob stündlich · Siege: Cronjob alle 3 h (Delta + Quota-Guard) · Minecraft: Push durch das Plugin |
| Abruf | Client liest Einzel- oder Batch-Statistiken |
| Cache-Meta | Endpoint liefert den Zeitpunkt der letzten/nächsten Cache-Erneuerung |
| Vergleich/Scoreboard | Ausschließlich zwischen Beyond-Nutzern, die in der DB liegen |
| Sichtbarkeit | Statistiken sind öffentlich (Endpoint erfordert dennoch ein JWT) |

## Authentifizierung

Alle Endpoints erfordern ein gültiges JWT im
`Authorization: Bearer <token>`-Header.

## Endpoints

### Eigene verknüpfte Accounts

| Methode | Pfad | Beschreibung |
|---------|------|--------------|
| `GET` | `/user/me/games` | Eigene verknüpfte Spiele-Accounts auflisten |
| `PUT` | `/user/me/games/{game}` | Account verknüpfen/ersetzen (Body: `{ "accountId": "179673173" }`) |
| `DELETE` | `/user/me/games/{game}` | Verknüpfung lösen |

Beim Verknüpfen wird die Account-ID validiert, das Profil (Name/Avatar) über die
Spiele-API aufgelöst und in `GameAccount` gespeichert. Eine ungültige oder nicht
auflösbare ID wird abgelehnt (`400 invalid_account_id` bzw.
`400 account_not_found`). Ein unbekanntes Spiel liefert `404 unknown_game`.
Ist die Spiele-API vorübergehend nicht verfügbar (Rate-Limit, Load Shedding,
Netzwerkfehler), antwortet der Endpoint mit `503 game_api_unavailable`.

### Verknüpfte Accounts anderer Beyond-Nutzer

| Methode | Pfad | Beschreibung |
|---------|------|--------------|
| `GET` | `/user/{userId}/games` | Öffentliche Liste der verknüpften Accounts (inkl. `accountId`, Name, Avatar) |

### Statistiken

| Methode | Pfad | Beschreibung |
|---------|------|--------------|
| `GET` | `/games/{game}/stats/{userId}` | Einzelprofil eines Beyond-Nutzers (aus Cache) |
| `GET` | `/games/{game}/stats?userIds=a,b,c` | Batch für mehrere Beyond-Nutzer |
| `GET` | `/games/{game}/cache-meta` | Zeitpunkt der Cache-Erneuerung |
| `GET` | `/games/deadlock/matches/{matchId}` | On-Demand Match-Details (Scoreboard, Team-Werte, Item-Builds, Beyond-Matching; 7 Tage Cache) |
| `GET` | `/games/siege/matches/{matchId}` | On-Demand Match-Details für Rainbow Six Siege (Scoreboard, Runden, Operator-Picks, Beyond-Matching; 30 Tage Cache) |

Hinweise:

- Statische Routen (`cache-meta`) sind vor parametrisierten Routen registriert.
- `{game}` wird gegen die `GameRegistry` validiert; unbekannte Spiele liefern
  `404 unknown_game`.
- Die Batch-Antwort enthält nur Nutzer, die in der DB existieren und einen
  verknüpften Account für das Spiel besitzen. Fremde Steam-Nutzer oder
  Match-Teilnehmer werden nicht aufgelöst.
- Die Statistik-Antwort enthält Statistiken und `accountId`; Anzeigename/Avatar
  kommen aus dem Profil-Endpoint (`/user/{userId}/games`), um Statistik- und
  Profildaten sauber zu trennen.
- `stats` ist `null`, solange der Cronjob den Cache für den Account noch nicht
  gefüllt hat.

### Beispiel: Cache-Meta

```json
{
  "game": "deadlock",
  "lastRefreshedAt": "2026-10-25T14:00:00Z",
  "nextRefreshAt": "2026-10-25T15:00:00Z",
  "intervalSeconds": 3600
}
```

### Beispiel: Einzel-Statistik

```json
{
  "data": {
    "game": "deadlock",
    "userId": "0199…",
    "accountId": "179673173",
    "stats": {
      "accountId": "179673173",
      "rank": { "badge": 12, "rank": 1, "subrank": 2, "lastMatch": null },
      "heroStats": [],
      "matchHistory": [],
      "syncedAt": "2026-10-25T14:00:00Z"
    },
    "lastRefreshedAt": "2026-10-25T14:00:00Z",
    "nextRefreshAt": "2026-10-25T15:00:00Z"
  }
}
```

## Datenmodell

**Tabelle `GameAccount`** (Migration
`database/migrations/20261025120000_create_game_account.sql`):

| Spalte | Typ | Bedeutung |
|--------|-----|-----------|
| `id` | varchar(191) | Primärschlüssel (UUIDv7) |
| `userId` | varchar(191) | Beyond-Nutzer-ID |
| `game` | varchar(50) | Spiel-Slug (z.B. `deadlock`, `minecraft`) |
| `accountId` | varchar(191) | Primärer Identifier der Spiele-API (Deadlock: `SteamID3`, Minecraft: UUID) |
| `displayName` | varchar(191) | Anzeigename (Steam-Persona bzw. Mojang-Name) |
| `avatarUrl` | varchar(1024) | Avatar (Steam bzw. `{MINECRAFT_AVATAR_BASE_URL}/{uuid}/64`) |
| `profile` | JSON | Spielspezifische Zusatzdaten, z.B. `{"steamId64": "…"}` bzw. `{"username": "…"}` |
| `lastSyncedAt` | datetime(3) | Zeitpunkt der letzten Statistik-Synchronisierung |
| `createdAt` / `updatedAt` | datetime(3) | Zeitstempel |

`UNIQUE (userId, game)` stellt sicher, dass ein Nutzer pro Spiel genau einen
Account verknüpft. `UNIQUE (game, accountId)` erzwingt die exklusive Bindung
einer Account-ID (Migration `20261127120000_game_account_unique_account.sql`).

In der DB liegen die Profil-/Identitätsdaten. Die **Statistiken** von Deadlock
werden im Dateisystem gecacht; die Minecraft-Statistiken liegen dauerhaft in
den Ingest-Tabellen (siehe [minecraft/readme.md](../minecraft/readme.md)).

## Architektur

```
src/Services/Games/
  GameStatsIntegrationInterface.php   // Vertrag für Spiele-Integrationen
  GameRegistry.php                    // game-Slug → Integration
  GameStatsCache.php                  // Dateisystem-Cache (Statistiken + Aux-Assets)
  Deadlock/
    DeadlockClient.php                // schlanker Guzzle-8-HTTP-Client
    DeadlockIntegration.php           // implementiert GameStatsIntegrationInterface
    DeadlockApiException.php          // Fehler inkl. Retry-After

src/Repository/GameAccountRepository.php
src/Services/GameAccountService.php
src/Services/GameStatsService.php     // Orchestrierung (Cache lesen, Meta, Koordination)
src/Security/Policy/GameAccountPolicy.php
src/Controllers/GameAccountController.php
src/Controllers/GameStatsController.php
src/Services/Cron/Tasks/GameStatsRefreshTask.php
```

`GameStatsIntegrationInterface` legt fest:

- `refreshAll(array $accounts): void` — Cache für alle Accounts aktualisieren (No-op bei Push-Spielen)
- `getCachedStats(string $accountId): ?array` — Statistiken aus dem Cache (bzw. der DB) lesen
- `getCacheMeta(): array` — Zeitpunkt der letzten/nächsten Erneuerung
- `resolveProfile(string $input): array` — Eingabe auflösen und kanonische `accountId` + Profil (Name/Avatar) liefern
- `isPushBased(): bool` — `true`, wenn die Statistiken per Push angeliefert werden (kein Cron-Pull)

Ein neues Spiel ergänzt nur eine neue Integration und einen
`GameRegistry`-Eintrag; Controller, Cache und Endpoints bleiben unverändert.

## Deadlock-Client

| Methode | Deadlock-Endpoint | Zweck |
|---------|-------------------|-------|
| `rankBatch($accountIds)` | `GET /v1/players/rank` | Rang/Badge (Batch) |
| `heroStats($accountIds)` | `GET /v1/players/hero-stats` | Helden-Statistiken (Batch) |
| `matchHistory($accountId)` | `GET /v1/players/{id}/match-history` | Letzte Matches (bis zu 150) |
| `mmrHistory($accountId)` | `GET /v1/players/{id}/mmr-history` | MMR- und Rangverlauf (bis zu 150) |
| `matchMetadata($matchId)` | `GET /v1/matches/{id}/metadata` | On-Demand Match-Details (Scoreboard, Team-Werte, Items) |
| `heroAssets()` | `GET /v1/assets/heroes` | Helden-Namen, Rollen/Tags und Bild-URLs (Aux-Cache, 24 h) |
| `rankAssets()` | `GET /v1/assets/ranks` | Rang-Namen und Bild-URLs (Aux-Cache, 24 h) |
| `itemAssets()` | `GET /v1/assets/items` | Item-Namen, Shop-Icons, Slot-Kategorien und Tiers (Aux-Cache, 24 h) |
| `steamProfiles($accountIds)` | `GET /v1/players/steam` | Name/Avatar (beim Verknüpfen mit `refresh=true`) |

Der Client nutzt Guzzle 8, den User-Agent `SinclearBeyondAPI/2.0`, ein Timeout
von 15 Sekunden und einen optionalen API-Key-Header (`X-API-KEY`). Antwortet die
API mit `503 Service Unavailable` (Load Shedding), wird der
`Retry-After`-Header ausgewertet und der Vorgang beim nächsten Cron-Lauf
wiederholt.

### Normalisierte Deadlock-Statistiken

Pro Account wird folgende Struktur gecacht:

```json
{
  "accountId": "179673173",
  "rank": {
    "badge": 12,
    "rank": 1,
    "subrank": 2,
    "name": "Initiate",
    "iconUrl": "https://assets-bucket.deadlock-api.com/assets-api-res/images/ranks/rank01_lg.png",
    "lastMatch": { "matchId": "…", "startTime": "…" }
  },
  "heroStats": [
    {
      "heroId": 2,
      "heroName": "Seven",
      "heroIconUrl": "https://assets-bucket.deadlock-api.com/assets-api-res/images/heroes/gigawatt_sm.png",
      "matchesPlayed": 2,
      "wins": 0,
      "losses": 2,
      "winRate": 0.0,
      "lastPlayed": "2026-10-18T20:14:56Z",
      "timePlayedSeconds": 3118,
      "endingLevel": 21.5,
      "kills": 3,
      "deaths": 17,
      "assists": 8,
      "killsPerMin": 0.0577,
      "deathsPerMin": 0.3271,
      "assistsPerMin": 0.1539,
      "networthPerMin": 771.82,
      "lastHitsPerMin": 3.27,
      "deniesPerMin": 0.0,
      "damagePerMin": 401.47,
      "damageTakenPerMin": 804.96,
      "accuracy": 0.4893
    }
  ],
  "matchHistory": [
    {
      "matchId": "124029819",
      "heroId": 87,
      "heroName": "Nurse Harrow",
      "heroIconUrl": "https://assets-bucket.deadlock-api.com/assets-api-res/images/heroes/nurse_sm.png",
      "heroLevel": 36,
      "startTime": "2026-10-24T20:02:14Z",
      "gameMode": 1,
      "matchMode": 1,
      "playerTeam": 0,
      "kills": 7,
      "deaths": 4,
      "assists": 23,
      "netWorth": 58231,
      "lastHits": 185,
      "denies": 1,
      "matchDurationSeconds": 2852,
      "matchResult": 0,
      "playerMatchOutcome": 1,
      "abandonedTimeSeconds": 0
    }
  ],
  "syncedAt": "2026-10-25T14:00:00Z"
}
```

`matchHistory` enthält maximal 150 Matches, absteigend nach `startTime`.
`mmrHistory` enthält maximal 150 jüngste Einträge, chronologisch aufsteigend nach `startTime`.
Zusätzlich enthalten Einträge in `heroStats` optionale Asset-Metadaten (`heroCardUrl`, `heroRole`, `heroTags`).

`rank.name`/`rank.iconUrl` sowie `heroName`/`heroIconUrl` werden aus den
Asset-Endpunkten der Deadlock API angereichert (Rang-Tier bzw. Helden-ID).
Ist der Asset-Abruf nicht verfügbar, werden die Statistiken trotzdem
geschrieben und die Asset-Felder bleiben `null`; Clients können dann auf
lokale Fallback-Namen (z. B. `Held #87`) zurückgreifen.

### On-Demand Match-Details (`GET /games/deadlock/matches/{matchId}`)

Liefert das normalisierte 12-Spieler-Scoreboard (`players`), Team-Summen inkl. durchschnittlichem Lobby-Rang (`teams`) sowie die gekauften Shop-Upgrades (`items`, angereichert aus `_items.json`). Teilnehmer mit verknüpftem Beyond-Account werden dynamisch mit `beyondUserId`, `beyondDisplayName` und `beyondAvatarUrl` versehen. Zum Schutz der Upstream-Quota werden nur Matches abgerufen, die bereits gecacht sind oder in den Statistiken mindestens eines Beyond-Accounts vorkommen.

## Caching

```
var/cache/game-stats/
  deadlock/
    _meta.json              // { lastRefreshedAt, nextRefreshAt, intervalSeconds }
    _heroes.json            // { "7": { name, iconUrl, cardUrl, role, tags }, … }  (TTL 24 h)
    _ranks.json             // { "1": { name, iconUrl }, … }  (TTL 24 h)
    _items.json             // { "101": { name, iconUrl, slotType, tier, cost, type }, … }  (TTL 24 h)
    {accountId}.json        // normalisierte Statistiken (rank, heroStats, matchHistory, mmrHistory)
    matches/
      {matchId}.json        // On-Demand normalisierte Match-Details (TTL 7 Tage)
```

- TTL standardmäßig 3600 Sekunden (`GAMES_CACHE_TTL`); der Cronjob überschreibt
  den Cache im selben Intervall, damit `nextRefreshAt` und der Cron-Takt
  übereinstimmen.
- `_meta.json` speist den Cache-Meta-Endpoint.
- `_heroes.json` und `_ranks.json` sind Aux-Caches für Stammdaten mit eigener
  TTL von 24 Stunden. Die Helden-Antwort ist rund 2 MB groß und wird deshalb
  nicht stündlich geladen. `clean()` lässt Dateien mit führendem Unterstrich
  unangetastet.
- Einträge, die älter als die TTL sind, werden nicht mehr ausgeliefert; die
  Cache-Metadaten zeigen den Zeitpunkt der letzten Erneuerung.
- `var/` liegt außerhalb von `public/` und ist damit nicht öffentlich erreichbar
  (siehe `.htaccess`).

## Cronjob

`src/Services/Cron/Tasks/GameStatsRefreshTask.php` (Intervall = `GAMES_CACHE_TTL`,
Default 3600 Sekunden), registriert in `bin/cron.php`:

1. Alle `GameAccount`-Einträge je Spiel laden.
2. Für Deadlock: Helden- und Rang-Assets cache-first laden (Aux-Cache, TTL 24 h)
   und daraus die Anzeigenamen/Bild-URLs aufbauen.
3. Batch-Rang, Batch-Helden-Statistiken und Match-History abrufen.
4. Normalisieren und pro Account nach `var/cache/game-stats/{game}/{accountId}.json`
   schreiben; `_meta.json` aktualisieren.
5. Bei `503` (Load Shedding) abbrechen und beim nächsten Lauf wiederholen.
   Andere Fehler der Rang-/Helden-Batches werden protokolliert, ohne die übrigen
   Daten zu verwerfen. Schlägt der Asset-Abruf fehl, werden die Statistiken
   trotzdem geschrieben (Asset-Felder `null`).

Siehe auch [CRON.md](../CRON.md).

## Konfiguration

`config/settings.php`:

```php
$settings['games'] = [
    'deadlock_base_url' => $_ENV['DEADLOCK_BASE_URL'] ?? 'https://api.deadlock-api.com',
    'deadlock_api_key'  => $_ENV['DEADLOCK_API_KEY'] ?? '',
    'cache_ttl'         => (int)($_ENV['GAMES_CACHE_TTL'] ?? 3600),
];
```

`.env.example`:

```dotenv
DEADLOCK_BASE_URL=https://api.deadlock-api.com
DEADLOCK_API_KEY=
GAMES_CACHE_TTL=3600
```

Der API-Key ist optional. Ist er leer, werden die öffentlichen Rate-Limits
genutzt.

## Weitere Spiele ergänzen

1. Neue Integration unter `src/Services/Games/<Game>/` implementieren
   (`GameStatsIntegrationInterface`).
2. Integration in der `GameRegistry` unter dem Spiel-Slug registrieren
   (`config/dependencies.php`).
3. Eigenen Cache-Ordner `var/cache/game-stats/<game>/` verwenden.
4. Normalisierte Statistikstruktur dokumentieren.

Die gemeinsamen Endpoints, der Cron-Rahmen und das `GameAccount`-Schema bleiben
unverändert.

## Minecraft

Minecraft ist als zweite Integration (`game = 'minecraft'`) registriert und
arbeitet im **Push-Modell**: Die Vanilla-Statistiken werden vom Plugin an
`POST /minecraft/stats` gesendet und dauerhaft in der Datenbank gespeichert.
Es gibt keinen Cron-Pull (`isPushBased() === true`).

### Verknüpfung

| Methode | Pfad | Beschreibung |
|---------|------|--------------|
| `PUT` | `/user/me/games/minecraft` | Account verknüpfen (Body: `{ "accountId": "<UUID|Username>" }`) |

- Als `accountId` wird entweder die **Minecraft-UUID** (mit oder ohne Bindestriche,
  Groß-/Kleinschreibung egal) oder der **Mojang-Username** (`^[A-Za-z0-9_]{3,16}$`)
  akzeptiert.
- Beide Varianten werden über die Mojang-API aufgelöst: Username über
  `api.mojang.com/users/profiles/minecraft/{name}`, UUID über
  `sessionserver.mojang.com/session/minecraft/profile/{uuid}`.
- Gespeichert wird die kanonische UUID (lowercase, mit Bindestrichen) in
  `accountId`, der Anzeigename aus Mojang sowie die Avatar-URL
  `{MINECRAFT_AVATAR_BASE_URL}/{uuid}/64` (Default `https://mc-heads.net/avatar`).
- Die UUID ist **exklusiv**: `UNIQUE (game, accountId)`. Verknüpft bereits ein
  anderer Nutzer dieselbe UUID, antwortet der Endpoint mit
  `409 account_already_linked`.
- Fehler: `400 invalid_account_id` (Syntax), `400 account_not_found` (Mojang
  204/404), `503 game_api_unavailable` (Mojang 429/5xx/Netzwerk).

### Statistiken

Die gemeinsamen Endpoints liefern die Daten direkt aus `MinecraftStatCurrent`,
gruppiert je Server/Welt (Vanilla-Statistiken gelten pro Welt):

```json
{
  "accountId": "ca48cfb5-bfcb-4f25-bbbf-966cb5892c80",
  "player": { "uuid": "ca48cfb5-bfcb-4f25-bbbf-966cb5892c80", "name": "Notch" },
  "sources": [
    {
      "serverId": "survival-1",
      "world": "world",
      "address": "play.survival-1.example:25565",
      "collectedAt": "2026-11-27T21:00:00Z",
      "stats": {
        "minecraft:custom": {
          "minecraft:play_time": 14288,
          "minecraft:walk_one_cm": 7845
        }
      }
    }
  ],
  "syncedAt": "2026-11-27T21:00:00Z"
}
```

- `stats` ist `null`, solange der Spieler noch in keinem Snapshot vorkam.
- `sources[].address` ist die optionale öffentliche Serveradresse
  (`MINECRAFT_SERVER_ADDRESSES`, sonst `null`). Sie dient nur dem Client für
  den Live-Status (Abfrage direkt bei `mcstatus.io`); die API fragt sie nie ab.
- `GET /games/minecraft/cache-meta`: `lastRefreshedAt` = jüngstes `collectedAt`
  aus `MinecraftStatCurrent`, `nextRefreshAt = null`, `intervalSeconds = 0`.
- `GameAccount.lastSyncedAt` wird beim Ingest nach jedem erfolgreichen Snapshot
  gesetzt (mit `GREATEST`, Nachzügler setzen ihn nicht zurück).
- `GET /minecraft/sources` liefert zusätzlich eine aggregierte Quellen-Übersicht
  (Summen aller Zähler, Spieleranzahl, Rangliste inkl. unverknüpfter Spieler),
  optional auf einen Server gefiltert. `GET /minecraft/sessions`,
  `GET /minecraft/players/{uuid}/sessions`, `GET /minecraft/advancements/ranking`
  und `GET /minecraft/players/{uuid}/advancements` liefern Sessions und Erfolge
  (über alle Welten einer `serverId` aggregiert). Details:
  [minecraft/readme.md](../minecraft/readme.md).
- iOS/iPadOS-Clients: Anleitung für Kurzbefehle und Scriptable-Widgets in
  [integrations/shortcuts.md](../integrations/shortcuts.md).

### Architektur

```
src/Services/Games/Minecraft/
  MinecraftClient.php           // Guzzle-Client fuer Mojang + Avatar-URL
  MinecraftApiException.php     // Fehler inkl. Retry-After
  MinecraftProfileResolver.php  // UUID-/Username-Aufloesung und Normalisierung
  MinecraftIntegration.php      // implementiert GameStatsIntegrationInterface (Push)
```

Die Verarbeitung (`MinecraftIngestService`) und die Datenhaltung sind in
[minecraft/readme.md](../minecraft/readme.md) dokumentiert.

## Rainbow Six Siege X (`siege`)

Rainbow Six Siege X ist als dritte Integration (`game = 'siege'`, PC-only) über
die offizielle [stats.cc v2 API](https://developers.stats.cc/docs) registriert.

### Verknüpfung

| Methode | Pfad | Beschreibung |
|---------|------|--------------|
| `PUT` | `/user/me/games/siege` | PC-Account verknüpfen (Body: `{ "accountId": "<Ubisoft-Username|Profile-UUID>" }`) |

- Akzeptiert wird entweder ein **PC-Ubisoft-Benutzername** (`^[A-Za-z0-9._-]{2,32}$`,
  optional mit Präfix `pc:`) oder direkt die **Profile-UUID**.
- Vor dem API-Aufruf wird strikt lokal validiert, damit keine `400`/`404`-Antworten
  unnötig Quota verbrauchen.
- Gespeichert wird die kanonische Profile-UUID in `accountId`, der aktuelle
  Ubisoft-Name in `displayName` sowie `avatarUrl` (stats.cc Custom-Avatar oder
  Ubisoft-Avatar-CDN über `user_id`).
- Fehler: `400 invalid_account_id`, `400 account_not_found`, `403 profile_not_allowed`
  (Sandbox-Testprofil-Beschränkung), `409 account_already_linked`,
  `503 game_api_unavailable`.

### Budget- & Quota-Steuerung (Free Tier)

Das Free Tier erlaubt 250 Requests/Tag, aber nur **5.000 Requests/Monat**
(~161 Requests/Tag im Monatsdurchschnitt). `SiegeQuotaGuard` + `SiegeIntegration`
steuern den Verbrauch mehrstufig:

1. **Stammdaten kostenlos (`0 Quota`):** `GET /v2/config` (`x-locale: de`) wird
   24 h im Aux-Cache (`_config.json`) gehalten.
2. **Batch-Vollprofile (`1 Quota` für bis zu 10 Spieler):** `POST /v2/profiles/batch`
   liefert `FullProfileEntity` für alle verknüpften Accounts. Bei Sandbox-`403`
   fällt der Client gezielt auf Einzelabrufe zurück.
3. **Delta-Detail-Sync:** `/matches?after={lastMatchId}`, `/operators`, `/maps`
   und `/sessions` werden nur abgerufen, wenn sich der Profil-Fingerabdruck
   geändert hat oder noch keine Detaildaten vorliegen (Round-Robin nach ältestem
   `detailsSyncedAt`).
4. **Interaktive Reserve & Stale-Cache:** `SIEGE_QUOTA_RESERVE` (Default 25)
   bleibt für Verknüpfungen und On-Demand-Match-Details reserviert. Gecachte
   Spieler-Stats verfallen beim Lesen nicht, sodass bei Quota-Pause weiterhin
   der letzte Stand angezeigt wird.
5. **On-Demand-Match-Details:** `GET /games/siege/matches/{matchId}` lädt
   `GET /v2/matches/{match_id}` nur für bekannte Beyond-Matches und cached
   abgeschlossene Matches **30 Tage** (`matches/{matchId}.json`).

### Konfiguration (`.env`)

| Variable | Default | Bedeutung |
|----------|---------|-----------|
| `SIEGE_BASE_URL` | `https://api.stats.cc/siege` | Basis-URL der stats.cc Siege v2 API |
| `SIEGE_API_KEY` | *(leer = inaktiv)* | Secret API Key (`scc_sk_…`) |
| `SIEGE_REFRESH_INTERVAL` | `10800` | Cron-Intervall in Sekunden (3 h) |
| `SIEGE_DAILY_BUDGET` | `155` | Tägliches Zielbudget (Monatspacing für 5.000/Monat) |
| `SIEGE_QUOTA_RESERVE` | `25` | Reserve für Verknüpfungen & On-Demand-Match-Details |

### Architektur

```
src/Services/Games/Siege/
  SiegeApiException.php   // Fehler inkl. kind (`quota_exceeded`, `profile_not_allowed`, ...)
  SiegeQuotaGuard.php     // x-quota-* Auswertung, Monatspacing, Tageszaehler & Reserve
  SiegeClient.php         // Guzzle-8-Client mit Rate-Limit-Pacing & gezieltem Retry
  SiegeIntegration.php    // implementiert GameStatsIntegrationInterface
```

## Nicht-Ziele (v1)

- Keine fremden Steam-Nutzer oder Match-Teilnehmer.
- Kein spielübergreifender öffentlicher Ranglisten-Endpoint; Vergleiche nur
  zwischen Beyond-Nutzern. Die Minecraft-Quellen-Übersicht
  (`GET /minecraft/sources`) ist JWT-geschützt und rein lesend.
- Keine Notification-Typen und keine Admin-Bearbeitungs-UI.
- API-Key ist vorbereitet, aber standardmäßig nicht aktiv.
