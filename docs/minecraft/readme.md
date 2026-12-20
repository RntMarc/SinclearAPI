# Minecraft-Statistiken (Ingest)

Ein Minecraft-Server (Plugin) sendet in regelmäßigen Abständen die Vanilla-Spielerstatistiken an die API. Die API
validiert die Daten, speichert den **vollständigen Verlauf** in der Datenbank und hält den jeweils aktuellen Stand
bereit. Auf Basis dieses Verlaufs können später Diagramme und Auswertungen erstellt werden.

> **Status:** Umfang ist der **Empfang und die Speicherung** der Daten (`POST /minecraft/stats`, `/sessions`,
> `/advancements`) sowie die **Verknüpfung von Minecraft-UUIDs mit Beyond-Nutzern** und der Abruf des aktuellen
> Stands über die gemeinsamen Spiele-Endpoints (siehe [games/readme.md](../games/readme.md)). Zusätzlich liefern
> `GET /minecraft/sources`, `/minecraft/sessions`, `/minecraft/advancements/ranking` und die Spieler-Endpoints
> Übersichten, Sessions und Erfolge. Zeitreihen und Diagramme bleiben Nicht-Ziele.

> **Abgrenzung:** Extern verknüpfte Spiele-Accounts mit Pull-Statistiken (z. B. Deadlock) sind in
> [games/readme.md](../games/readme.md) dokumentiert. Dort liegen Statistiken nur im Cache. Minecraft arbeitet
> dagegen im **Push-Modell** (der Server sendet) und speichert **dauerhaft in der Datenbank**.

## Überblick

| Aspekt | Verhalten |
|--------|-----------|
| Richtung | Push: Plugin → API (der Minecraft-Server ist von außen nicht erreichbar) |
| Authentifizierung | Shared Secret (API-Key) im `Authorization: Bearer`-Header, kein JWT |
| Transport | HTTPS erzwungen (`RequireHttpsMiddleware`), JSON |
| Idempotenz | `snapshotId` (UUID); erneutes Senden desselben Snapshots ist gefahrlos |
| Speicherung | Aktueller Stand + vollständiger Verlauf (jede Änderung eines Zählers), abgeschlossene Sessions und Advancements |
| Zuordnung | Über die Minecraft-UUID; Verknüpfung mit Beyond-Nutzern über `GameAccount` (`game = 'minecraft'`) |
| Aufbewahrung | Unbegrenzt (kein automatisches Löschen) |

## Authentifizierung

`POST /minecraft/stats` erfordert den Header

```
Authorization: Bearer <MINECRAFT_INGEST_KEY>
```

Warum **kein JWT**: Das Plugin ist ein einzelner, vertrauenswürdiger Server-Client ohne Login-Ablauf. User-JWTs
werden mit demselben RSA-Schlüssel signiert wie alle Access-Tokens; ein Plugin-Token daneben würde Verwechslungsrisiko
ohne Gegenwert schaffen. Das Muster entspricht dem `CentrifugoProxyMiddleware` (Shared Secret per `hash_equals`).

| Aspekt | Verhalten |
|--------|-----------|
| Key-Format | 64 Hex-Zeichen, erzeugt mit `php -r 'echo bin2hex(random_bytes(32));'` |
| Ablage | Nur in der `.env` (`MINECRAFT_INGEST_KEY`), **nicht** in der Datenbank |
| Vergleich | Konstantzeit (`hash_equals`) |
| Key leer/nicht gesetzt | Endpoint antwortet `503 ingest_disabled`; ein leerer Key darf **nie** als gültig matchen |
| Übertragung | Ausschließlich im Header, **nie** als Query-Parameter (würde in Logs landen) |
| Rotation | Neuen Key in `.env` und in der Plugin-Konfiguration eintragen |
| Fehlversuche | Pro IP begrenzt (`MINECRAFT_INVALID_KEY_RATE_LIMIT_PER_MINUTE`, Default 10/min → `429 rate_limited`); ein fehlender Key zählt als Fehlversuch |

Der Key wird geprüft, **bevor** der Body gelesen und geparst wird. Die Prüfung übernimmt der globale
`MinecraftIngestMiddleware`-Guard (pfadgebunden auf `POST /minecraft/stats`, `/minecraft/sessions` und
`/minecraft/advancements`, in `public/index.php` vor dem `BodyParsingMiddleware` registriert). Der Key wird nie geloggt.

## Endpoint

| Methode | Pfad | Beschreibung |
|---------|------|--------------|
| `POST` | `/minecraft/stats` | Snapshot mit Statistiken eines oder mehrerer Spieler übermitteln |
| `POST` | `/minecraft/sessions` | Batch abgeschlossener Spielsessions mit Delta-Zählern übermitteln |
| `POST` | `/minecraft/advancements` | Advancement-Katalog und/oder erledigte Advancements synchronisieren |
| `GET` | `/minecraft/sources` | Aggregierte Quellen-Übersicht (JWT), optional per `serverId`/`world` gefiltert |
| `GET` | `/minecraft/sessions` | Letzte abgeschlossene Sessions aller Spieler (JWT), optional `serverId`/`world`/`limit` |
| `GET` | `/minecraft/activity` | Tagesgenaue Aktivitäts-Aggregation für Heatmaps & Verläufe (JWT), optional `serverId`/`world`/`playerUuid`/`days`/`timezone` |
| `GET` | `/minecraft/players/{uuid}/sessions` | Letzte abgeschlossene Sessions eines Spielers (JWT), optional `serverId`/`world`, Default `limit=3` |
| `GET` | `/minecraft/advancements/ranking` | Erfolge-Rangliste (JWT), optional `serverId`/`world`/`limit` |
| `GET` | `/minecraft/players/{uuid}/advancements` | Katalog + Fortschritt eines Spielers (JWT), optional `serverId`/`world` |

> **Clients:** Eine Schritt-für-Schritt-Anleitung für iOS/iPadOS-Kurzbefehle und
> Scriptable-Widgets (Login, Server-Auswahl, eigene Statistiken, Spieler online)
> steht in [integrations/shortcuts.md](../integrations/shortcuts.md).

### Request

`Content-Type: application/json`

```json
{
  "schemaVersion": 1,
  "serverId": "MedionSMP",
  "world": "world",
  "snapshotId": "866a12cc-4ea1-4e2b-96d1-c87094707c67",
  "collectedAt": "2026-11-25T22:56:12Z",
  "playerCount": 1,
  "players": [
    {
      "uuid": "f6d584ff-9577-472b-9aa2-88b7878eac37",
      "name": "Notch",
      "dataVersion": 5023,
      "stats": {
        "minecraft:custom": {
          "minecraft:play_time": 14288,
          "minecraft:walk_one_cm": 7845,
          "minecraft:deaths": 2
        }
      }
    }
  ]
}
```

| Feld | Typ | Pflicht | Regel |
|------|-----|---------|-------|
| `schemaVersion` | integer | ja | Muss `1` sein, sonst `400 unsupported_schema_version` |
| `serverId` | string | ja | `^[A-Za-z0-9_.-]{1,64}$` |
| `world` | string | ja | `^[A-Za-z0-9_.-]{1,64}$` (Vanilla-Statistiken sind pro Welt) |
| `snapshotId` | string | ja | UUID; wird auf Kleinbuchstaben normalisiert; Idempotenz-Schlüssel |
| `collectedAt` | string | ja | RFC 3339 mit Offset oder `Z`; max. 5 Minuten in der Zukunft; Vergangenheit erlaubt |
| `playerCount` | integer | nein | Wird ignoriert, maßgeblich ist die Länge von `players` |
| `players` | array | ja | 1 bis `MINECRAFT_MAX_PLAYERS` (Default 200) Einträge, UUIDs eindeutig |
| `players[].uuid` | string | ja | UUID; normalisiert auf Kleinbuchstaben mit Bindestrichen |
| `players[].name` | string | nein | `^[A-Za-z0-9_.\- ]{1,32}$`; aktualisiert den zuletzt bekannten Namen (nur aus dem neuesten Snapshot) |
| `players[].dataVersion` | integer | nein | Minecraft-`DataVersion` des Statistik-Files |
| `players[].stats` | object | ja | `{ "kategorie:name": { "statistik:name": integer } }` |

Regeln für `stats`:

- Kategorie- und Statistik-Schlüssel entsprechen `^[a-z0-9_.-]+:[a-z0-9_./-]+$` (max. 100 Zeichen).
- Werte sind ganze Zahlen `>= 0` (Vanilla-Zähler). Strings, Floats, `null` und Verschachtelungen werden abgelehnt.
- Es gibt **keine feste Whitelist** an Kategorien/Statistiken: Neue Vanilla- oder Mod-Statistiken werden ohne
  API-Änderung gespeichert. Die API prüft nur die Struktur.
- Maximal `MINECRAFT_MAX_STATS_PER_PLAYER` (Default 10000) Zähler pro Spieler.
- `stats` darf leer sein (`{}`); der Spieler gilt dann als im Snapshot anwesend.

Einheiten der Rohwerte (werden unverändert gespeichert, nicht umgerechnet):

| Statistik | Einheit |
|-----------|---------|
| `minecraft:play_time`, `minecraft:total_world_time`, `minecraft:time_since_*`, `minecraft:sneak_time` | Ticks (20 Ticks = 1 s) |
| `minecraft:*_one_cm` | Zentimeter |
| `minecraft:damage_*` | Schaden in Halbherzen ×10 (Vanilla-Rohwert) |
| übrige Zähler | Anzahl |

### Responses

| Status | Body | Bedeutung |
|--------|------|-----------|
| `200` | `{ "snapshotId": "…", "duplicate": false, "accepted": 1, "changedStats": 14 }` | Snapshot verarbeitet |
| `200` | `{ "snapshotId": "…", "duplicate": true, "accepted": 0, "changedStats": 0 }` | Snapshot war bereits bekannt, nichts geändert |
| `400` | `{ "error": "invalid_json" }` | Body ist kein gültiges JSON-Objekt |
| `400` | `{ "error": "unsupported_schema_version" }` | `schemaVersion` nicht unterstützt |
| `400` | `{ "error": "validation_failed", "details": [{ "field": "players.0.uuid", "error": "invalid_uuid" }] }` | Validierungsfehler (max. 20 Details) |
| `401` | `{ "error": "unauthorized" }` / `{ "error": "invalid_key" }` | Key fehlt bzw. ist falsch |
| `403` | `{ "error": "ssl_required" }` | Request nicht über HTTPS |
| `413` | `{ "error": "payload_too_large" }` | Body größer als `MINECRAFT_MAX_BODY_BYTES` |
| `429` | `{ "error": "rate_limited" }` + `Retry-After: 60` | Rate-Limit überschritten |
| `503` | `{ "error": "ingest_disabled" }` | Kein `MINECRAFT_INGEST_KEY` konfiguriert |

Ein Snapshot wird **ganz oder gar nicht** gespeichert (eine Transaktion). Bei `400` wird nichts geschrieben.

Hinweise zur Strukturprüfung:

- `Content-Type` wird nicht hart erzwungen; entscheidend ist, dass der Body ein JSON-Objekt ist.
- Unbekannte Felder werden ignoriert; `playerCount` wird komplett ignoriert (maßgeblich ist die Länge von `players`).

### Verhalten des Plugins (Anforderungen an den Client)

- Alle `players` des Snapshots enthalten die **vollständigen kumulativen** Statistiken (keine Deltas).
- Bei Netzwerkfehlern, `429` und `5xx` mit **derselben `snapshotId`** wiederholen (bei `429` `Retry-After` beachten).
  Bei `4xx` außer `429` nicht wiederholen, der Fehler liegt im Payload bzw. Key.
- Nicht in der Aufzählung enthaltene Spieler werden nicht verändert, ein Snapshot ist also eine **Teilmenge**.
- Empfohlene Frequenz: alle 5 Minuten, nur wenn Spieler online sind oder sich Daten geändert haben.

## Lese-Endpoint: Quellen-Übersicht

`GET /minecraft/sources` (JWT erforderlich) liefert die getrackten Quellen mit ihrem letzten Stand, den über alle
Spieler summierten Vanilla-Statistiken, der Spieleranzahl und einer Rangliste der beteiligten Spieler. Der Endpoint
ist rein lesend; er ändert keine Daten und nutzt nicht den Ingest-Key.

| Aspekt | Verhalten |
|--------|-----------|
| Authentifizierung | JWT (`Authorization: Bearer <Access-Token>`), alle eingeloggten Nutzer (`MinecraftStatsPolicy`) |
| Scope | ohne `serverId` → alle Server (`global`); mit `serverId` → nur dieser Server (`server`) |
| Datenquelle | `MinecraftSource` + `MinecraftStatCurrent` (die Summen sind der aktuelle Stand je Zähler) |
| Spieler | alle Spieler mit mindestens einem erfassten Zähler – **unabhängig** von einer Beyond-Verknüpfung |
| Rangliste | absteigend nach dem gewählten Zähler (`sortCategory`/`sortStat`), Tie-Break Name, dann UUID |
| Live-Status | `address` ist optionale Betreiber-Konfiguration (`MINECRAFT_SERVER_ADDRESSES`); den Status selbst ruft der Client direkt ab |

### Query-Parameter

| Parameter | Default | Regel |
|-----------|---------|-------|
| `serverId` | – | `^[A-Za-z0-9_.-]{1,64}$`; leer/fehlend = global |
| `world` | – | `^[A-Za-z0-9_.-]{1,64}$`; leer/fehlend = alle Welten |
| `sortCategory` | `minecraft:custom` | Kategorie des Zählers, nach dem geranked wird |
| `sortStat` | `minecraft:play_time` | Statistik des Zählers, nach dem geranked wird |
| `limit` | alle | 1–500; trimmt nur die Rangliste, `playerCount` und `totals` bleiben vollständig |
| `includeStats` | `false` | `true` ergänzt je Ranglisteneintrag alle Einzelzähler des Spielers |

Ungültige Parameter liefern `400` mit `invalid_server_id`, `invalid_sort_category`, `invalid_sort_stat`,
`invalid_limit` oder `invalid_include_stats`.

### Antwort

```json
{
  "data": {
    "scope": "global",
    "serverId": null,
    "rankedBy": { "category": "minecraft:custom", "stat": "minecraft:play_time" },
    "sources": [
      {
        "sourceId": 1,
        "serverId": "MedionSMP",
        "world": "world",
        "address": "play.medionsmp.de:25565",
        "lastCollectedAt": "2026-11-28T11:55:00Z",
        "playerCount": 2,
        "totals": { "minecraft:custom": { "minecraft:play_time": 150, "minecraft:deaths": 3 } },
        "ranking": [
          {
            "rank": 1,
            "uuid": "f6d584ff-9577-472b-9aa2-88b7878eac37",
            "name": "Notch",
            "linkedUserId": "usr_123",
            "avatarUrl": "https://mc-heads.net/avatar/f6d584ff-9577-472b-9aa2-88b7878eac37/64",
            "value": 100
          },
          {
            "rank": 2,
            "uuid": "ca48cfb5-bfcb-4f25-bbbf-966cb5892c80",
            "name": "Alex",
            "linkedUserId": null,
            "avatarUrl": null,
            "value": 50
          }
        ]
      }
    ],
    "servers": [
      {
        "serverId": "MedionSMP",
        "worlds": ["world", "nether"],
        "address": "play.medionsmp.de:25565",
        "lastCollectedAt": "2026-11-28T11:55:00Z",
        "playerCount": 3,
        "totals": { "minecraft:custom": { "minecraft:play_time": 180 } },
        "ranking": [
          {
            "rank": 1,
            "uuid": "f6d584ff-9577-472b-9aa2-88b7878eac37",
            "name": "Notch",
            "linkedUserId": "usr_123",
            "avatarUrl": "https://mc-heads.net/avatar/f6d584ff-9577-472b-9aa2-88b7878eac37/64",
            "value": 130,
            "lastOnlineAt": "2026-11-25T23:30:00Z"
          }
        ]
      }
    ],
    "generatedAt": "2026-11-28T12:00:00Z"
  },
  "meta": { "sourceCount": 1, "serverCount": 1 }
}
```

Semantik:

- **`sources`** – je `(serverId, world)`: `lastCollectedAt` ist das jüngste `collectedAt` der Snapshots dieser Quelle,
  `totals` die Summe **aller** aktuellen Zähler über alle Spieler der Quelle.
- **`servers`** – je `serverId` über alle Welten: `totals` sind die Summen der Quellen, `playerCount` zählt jeden
  Spieler nur einmal (`COUNT(DISTINCT)`), `worlds` listet die vorhandenen Welten.
- **`playerCount`** – Spieler mit mindestens einem Zähler in `MinecraftStatCurrent`; Spieler ohne Zähler (z. B. nur
  im Snapshot anwesend) zählen nicht. `limit` verändert den Wert nicht.
- **`ranking[].value`** – Einzelwert des gewählten Zählers (Server-Rangliste: Summe über die Welten). Fehlt der
  Zähler bei einem Spieler, taucht er nicht in dieser Rangliste auf; `totals` bleibt davon unberührt.
- **`ranking[].lastOnlineAt`** – `endedAt` der letzten abgeschlossenen Session des Spielers im Ranglisten-Scope
  (serverbezogen), `null` wenn keine Session vorliegt. Wird auch in `GET /minecraft/advancements/ranking` geliefert.
- **`linkedUserId`/`avatarUrl`** – aus `GameAccount` (`game = 'minecraft'`, `accountId = UUID`); `null`, wenn keine
  Verknüpfung besteht. Die Statistik ist unabhängig von der Verknüpfung.
- **`address`** – optionale öffentliche Adresse (`host[:port]`) je Server aus `MINECRAFT_SERVER_ADDRESSES`; `null`,
  wenn keine hinterlegt ist. Die API fragt sie **nie** selbst ab: Clients nutzen sie, um den Live-Status (online,
  Spielerzahl) direkt bei einem Status-Anbieter wie `mcstatus.io` zu holen. Dadurch entstehen keine zusätzlichen
  Status-Requests an die API. Die Adresse ist öffentlich und darf kein Secret enthalten.
- **`includeStats`** – ergänzt `stats` (alle Einzelzähler; Server-Rangliste: über Welten summiert). Ohne Flag fehlt
  das Feld, damit die Antwort bei vielen Zählern klein bleibt.
- `generatedAt` und alle Zeitstempel sind UTC (RFC 3339 mit `Z`).

## Sessions-Ingest: `POST /minecraft/sessions`

Das Plugin meldet abgeschlossene Spielsessions (Join bis Leave bzw.
Server-Stopp) als Batch. Authentifizierung wie beim Stats-Ingest per
Shared Secret; die Middleware schützt `/minecraft/stats`, `/minecraft/sessions`
und `/minecraft/advancements`.

```json
{
  "schemaVersion": 1,
  "serverId": "MedionSMP",
  "world": "world",
  "sessions": [
    {
      "sessionId": "11111111-1111-1111-1111-111111111111",
      "playerUuid": "f6d584ff-9577-472b-9aa2-88b7878eac37",
      "playerName": "Notch",
      "startedAt": "2026-12-14T18:00:00Z",
      "endedAt": "2026-12-14T20:00:00Z",
      "durationTicks": 144000,
      "stats": {
        "minecraft:mined": { "minecraft:netherrack": 4210 },
        "minecraft:custom": { "minecraft:play_time": 144000 }
      }
    }
  ]
}
```

- `sessions`: 1 bis `MINECRAFT_MAX_PLAYERS` (Default 200), `sessionId`s eindeutig.
- `playerName` optional (`^[A-Za-z0-9_.\- ]{1,32}$`), `durationTicks` >= 0,
  `startedAt`/`endedAt` RFC 3339 mit Offset/Z (max. 5 Minuten in der Zukunft),
  `endedAt` nicht vor `startedAt`.
- `stats` folgt den Regeln des Stats-Ingests (gleiche Key-Regex, ganze Zahlen >= 0,
  Limit `MINECRAFT_MAX_STATS_PER_PLAYER`), enthält aber **Deltas der Session**.
- Antwort `200`: `{ "accepted": 1, "duplicates": 0, "storedStats": 2 }`.
  Die `sessionId` ist idempotent; Duplikate werden übersprungen. Der Batch wird
  in einer Transaktion gespeichert. Sessions aktualisieren den Spielernamen
  (best effort) und `MinecraftPlayer`, aber nicht `MinecraftStatCurrent`/History.

## Advancement-Ingest: `POST /minecraft/advancements`

Synchronisiert den Katalog sichtbarer Advancements und/oder die erledigten
Advancements je Spieler. Der Aufruf ist idempotent; `players` werden pro Spieler
vollständig synchronisiert (nicht mehr enthaltene erledigte Einträge werden
entfernt).

```json
{
  "schemaVersion": 1,
  "serverId": "MedionSMP",
  "world": "world",
  "collectedAt": "2026-12-14T20:00:00Z",
  "catalogHash": "…64 hex…",
  "catalog": [
    {
      "key": "minecraft:story/mine_stone",
      "parent": "minecraft:story/root",
      "root": "minecraft:story/root",
      "frame": "task",
      "titleKey": "advancements.story.mine_stone.title",
      "title": "Stone Age",
      "descriptionKey": "advancements.story.mine_stone.description",
      "description": "Mine Stone with your new Pickaxe",
      "icon": "minecraft:wooden_pickaxe",
      "hidden": false
    }
  ],
  "players": [
    {
      "uuid": "f6d584ff-9577-472b-9aa2-88b7878eac37",
      "name": "Notch",
      "completed": [
        {
          "key": "minecraft:story/mine_stone",
          "completedAt": "2026-12-14T18:10:00Z"
        }
      ]
    }
  ]
}
```

- Mindestens `catalog` (nicht leer) oder `players` (nicht leer) muss enthalten sein.
- Ein mitgelieferter Katalog **ersetzt** den Katalog der Quelle: nicht mehr
  enthaltene Einträge werden entfernt (kaskadierend inklusive Spielerfortschritten),
  bestehende Einträge werden aktualisiert. `catalogHash` ist optional (64 Hex-Zeichen).
- `frame`: `task`, `goal` oder `challenge`; `title` Pflicht (max. 255),
  `description` optional (max. 2000), Keys max. 150 Zeichen nach Stat-Key-Regex.
- Keys in `completed`, die noch nicht im Katalog stehen, werden als Platzhalter
  (`title = key`) angelegt.
- Antwort `200`: `{ "accepted": 1, "completedAdvancements": 1, "catalogUpdated": true, "catalogSize": 1 }`.

## Lese-Endpoints: Sessions und Advancements

Alle Lese-Endpoints erfordern JWT und `MinecraftStatsPolicy`; eine Beyond-Verknüpfung
ist nicht erforderlich (die UUID wird direkt verwendet). Bei gesetztem `serverId`
werden alle Welten dieses Servers aggregiert; ohne `serverId` über alle Server/Welten.

| Endpoint | Query | Antwort (Kern) |
|----------|-------|----------------|
| `GET /minecraft/sessions` | `serverId`, `world`, `limit` (1–100, Default 20) | `data.scope`, `data.serverId`, `data.world`, `data.sessions[]` mit `player{uuid,name,linkedUserId,avatarUrl}`, `startedAt`, `endedAt`, `durationTicks`, `durationSeconds`, `stats` |
| `GET /minecraft/activity` | `serverId`, `world`, `playerUuid`, `days` (7–365, Default 180), `timezone` (IANA, Default `UTC`) | `data.scope`, `data.serverId`, `data.world`, `data.playerUuid`, `data.timezone`, `data.startDate`, `data.endDate`, `data.summary{totalDurationTicks,totalDurationSeconds,totalSessions,activeDays,longestStreakDays,currentStreakDays}`, `data.daily[]{date,durationTicks,durationSeconds,sessionCount,playerCount}` |
| `GET /minecraft/players/{uuid}/sessions` | `serverId`, `world`, `limit` (1–50, Default 3) | `data.player{uuid,name}`, `data.sessions[]` (ohne `player`), absteigend nach `endedAt` |
| `GET /minecraft/advancements/ranking` | `serverId`, `world`, `limit` (1–500) | `data.scope`, `data.serverId`, `data.world`, `data.catalogSize`, `data.ranking[]` mit `rank`, `uuid`, `name`, `linkedUserId`, `avatarUrl`, `completedCount`, `total`, `lastOnlineAt` |
| `GET /minecraft/players/{uuid}/advancements` | `serverId`, `world` | `data.player`, `data.advancements[]` (Katalog inkl. `done`, `completedAt`), `data.summary{completed,total,byRoot}` |

Fehler: `400 invalid_uuid`, `invalid_server_id`, `invalid_world`, `invalid_limit`, `invalid_days`, `invalid_timezone`; `401` ohne JWT.
Sessions werden über `endedAt DESC` sortiert und mit `limit` begrenzt.
Advancement-Katalog wird über Welten nach Key dedupliziert (neuester `updatedAt`
gewinnt); erledigte Einträge über Welten nach frühestem `completedAt`.
Hidden-Advancements werden ganz normal ausgeliefert. Fehlende Einträge ergeben
sich clientseitig aus Katalog minus erledigt.

## Verknüpfung mit Beyond-Nutzern

Nutzer verknüpfen ihren Minecraft-Account über die gemeinsamen Spiele-Endpoints
(`PUT /user/me/games/minecraft` mit `{ "accountId": "<UUID|Username>" }`). Die
UUID bzw. der Username wird über die Mojang-API aufgelöst und als kanonische
UUID in `GameAccount` gespeichert. Details, Fehlercodes und das Statistik-Format
sind in [games/readme.md](../games/readme.md) → Abschnitt „Minecraft“ dokumentiert.

Wesentliche Punkte:

- `accountId` = kanonische UUID (lowercase, mit Bindestrichen).
- `displayName` = Mojang-Name, `avatarUrl` = `{MINECRAFT_AVATAR_BASE_URL}/{uuid}/64`.
- Exklusiv: `UNIQUE (game, accountId)`; Konflikt → `409 account_already_linked`.
- Der Name aus Mojang wird beim Verknüpfen gespeichert; der zuletzt vom Plugin
  gemeldete Name (`MinecraftPlayer.name`) bleibt davon unabhängig und wird in der
  Statistik-Antwort (`stats.player.name`) verwendet.
- `GameAccount.lastSyncedAt` wird nach jedem erfolgreichen Snapshot gesetzt
  (`GREATEST`, Nachzügler setzen ihn nicht zurück).

## Idempotenz und Reihenfolge

- `snapshotId` ist Primärschlüssel von `MinecraftSnapshot`. Ein bereits bekannter Snapshot liefert
  `200 duplicate: true`, auch wenn zwei identische Requests gleichzeitig eintreffen (Primärschlüssel-Konflikt wird als
  Duplikat behandelt).
- **Nachzügler** (`collectedAt` älter als der aktuelle Stand des Spielers) werden akzeptiert und im Verlauf
  eingeordnet, **verändern aber den aktuellen Stand nicht**. Ihre Änderungen werden gegen den letzten bekannten Wert
  vor `collectedAt` verglichen.
- Zeitstempel werden als UTC (`DATETIME(3)`) gespeichert und als RFC 3339 mit `Z` ausgegeben (siehe
  Date/Time-Convention in `AGENTS.md`).

## Datenmodell

Alle Tabellen werden per Migration in `database/migrations/` angelegt. UUID-Spalten verwenden
`CHARACTER SET ascii` (36 Bytes statt 144 bei utf8mb4).

### Speicherstrategie: Änderungen statt vollständiger Snapshots

Ein vollständiger Vanilla-Statistiksatz eines aktiven Spielers umfasst Hunderte bis Tausende Zähler. Würde jeder
Snapshot vollständig abgelegt, wüchse die Datenbank bei 5-Minuten-Intervallen unnötig stark, obwohl sich zwischen zwei
Snapshots nur wenige Zähler ändern. Deshalb gilt:

- `MinecraftStatCurrent` hält den **aktuellen Wert jedes Zählers**.
- `MinecraftStatHistory` erhält **nur dann eine Zeile, wenn sich der Wert eines Zählers gegenüber dem vorherigen Wert
  geändert hat** (die erste Messung eines Zählers ist immer eine Änderung).
- Es geht **keine Information verloren**: Der Wert eines Zählers zum Zeitpunkt *T* ist der letzte
  History-Eintrag mit `collectedAt <= T`. Ein unveränderter Zähler ist die Fortsetzung des letzten Werts.
- Zähler können auch sinken (z. B. nach Statistik-Reset); jede Abweichung gilt als Änderung.
- Ein in einem neueren Snapshot **fehlender** Zähler bleibt unverändert (Current bleibt bestehen). Ein vollständiger
  Statistik-Reset muss das Plugin deshalb explizit als Wert `0` senden.
- Die Anwesenheit eines Spielers in einem Snapshot (auch ohne geänderte Zähler) wird separat in
  `MinecraftSnapshotPlayer` festgehalten, z. B. für Online-Zeit-Diagramme.

Der rohe Request-Body wird **nicht** gespeichert.

### Tabellen

**`MinecraftSnapshot`** – Eingangsprotokoll, erzwingt Idempotenz

| Spalte | Typ | Bedeutung |
|--------|-----|-----------|
| `id` | char(36) ascii | Primärschlüssel (= `snapshotId`) |
| `sourceId` | int | FK → `MinecraftSource` |
| `schemaVersion` | smallint | Schema-Version des Payloads |
| `collectedAt` | datetime(3) | Zeitpunkt der Erhebung (UTC) |
| `receivedAt` | datetime(3) | Zeitpunkt des Empfangs (UTC) |
| `playerCount` | smallint | Anzahl der gespeicherten Spieler |

Index: `(sourceId, collectedAt)`.

**`MinecraftSource`** – Server + Welt als Wörterbuch

| Spalte | Typ | Bedeutung |
|--------|-----|-----------|
| `id` | int auto_increment | Primärschlüssel |
| `serverId` | varchar(64) | Server-Kennung |
| `world` | varchar(64) | Weltname |

`UNIQUE (serverId, world)`.

**`MinecraftPlayer`** – bekannte Spieler

| Spalte | Typ | Bedeutung |
|--------|-----|-----------|
| `uuid` | char(36) ascii | Primärschlüssel (Minecraft-UUID) |
| `name` | varchar(32) NULL | Zuletzt gemeldeter Name (nur aus dem neuesten Snapshot; ältere Nachzügler überschreiben ihn nicht) |
| `firstSeenAt` | datetime(3) | Frühester Snapshot mit diesem Spieler (`MIN`) |
| `lastSeenAt` | datetime(3) | Spätester Snapshot mit diesem Spieler (`MAX`) |

**`MinecraftSnapshotPlayer`** – Anwesenheit je Snapshot

| Spalte | Typ | Bedeutung |
|--------|-----|-----------|
| `snapshotId` | char(36) ascii | FK → `MinecraftSnapshot` (`ON DELETE CASCADE`) |
| `playerUuid` | char(36) ascii | FK → `MinecraftPlayer` |
| `dataVersion` | int NULL | Minecraft-`DataVersion` |

`PRIMARY KEY (snapshotId, playerUuid)`, Index auf `playerUuid`.

**`MinecraftStatKey`** – Statistik-Wörterbuch (verhindert die Wiederholung langer Namen je Zeile)

| Spalte | Typ | Bedeutung |
|--------|-----|-----------|
| `id` | int auto_increment | Primärschlüssel |
| `category` | varchar(100) | z. B. `minecraft:custom` |
| `stat` | varchar(100) | z. B. `minecraft:play_time` |

`UNIQUE (category, stat)`.

**`MinecraftStatCurrent`** – aktueller Stand

| Spalte | Typ | Bedeutung |
|--------|-----|-----------|
| `sourceId` | int | FK → `MinecraftSource` |
| `playerUuid` | char(36) ascii | FK → `MinecraftPlayer` |
| `statKeyId` | int | FK → `MinecraftStatKey` |
| `value` | bigint | Aktueller Zählerstand |
| `collectedAt` | datetime(3) | Zeitpunkt des aktuellen Werts (UTC) |
| `snapshotId` | char(36) ascii | Snapshot, aus dem der Wert stammt |

`PRIMARY KEY (sourceId, playerUuid, statKeyId)`.

**`MinecraftStatHistory`** – Verlauf (nur Änderungen)

| Spalte | Typ | Bedeutung |
|--------|-----|-----------|
| `sourceId` | int | FK → `MinecraftSource` |
| `playerUuid` | char(36) ascii | FK → `MinecraftPlayer` |
| `statKeyId` | int | FK → `MinecraftStatKey` |
| `collectedAt` | datetime(3) | Zeitpunkt der Änderung (UTC) |
| `value` | bigint | Neuer Zählerstand |
| `snapshotId` | char(36) ascii | Snapshot, aus dem die Änderung stammt (kein FK; Index `idx_minecraft_stat_history_snapshot`) |

`PRIMARY KEY (sourceId, playerUuid, statKeyId, collectedAt)`. Der Primärschlüssel ist so gewählt, dass der Verlauf
eines Zählers (z. B. Spielzeit eines Spielers) als zusammenhängender Index-Bereich in Zeitreihenfolge gelesen wird.
Bei einer Millisekunden-Kollision desselben Zählers zur selben `collectedAt` gewinnt der zuletzt geschriebene Wert
(`ON DUPLICATE KEY UPDATE`).

**`MinecraftSession`** – abgeschlossene Spielsessions

| Spalte | Typ | Bedeutung |
|--------|-----|-----------|
| `id` | char(36) ascii | Primärschlüssel (= `sessionId`) |
| `sourceId` | int | FK → `MinecraftSource` |
| `playerUuid` | char(36) ascii | FK → `MinecraftPlayer` |
| `startedAt`, `endedAt` | datetime(3) | Beginn/Ende der Session (UTC) |
| `durationTicks` | bigint | Dauer in Ticks (aus `play_time`-Delta) |
| `receivedAt` | datetime(3) | Empfangszeitpunkt (UTC) |

Indizes: `(sourceId, playerUuid, endedAt)`, `(sourceId, endedAt)`.

**`MinecraftSessionStat`** – Delta-Zähler je Session

| Spalte | Typ | Bedeutung |
|--------|-----|-----------|
| `sessionId` | char(36) ascii | FK → `MinecraftSession` (`ON DELETE CASCADE`) |
| `statKeyId` | int | FK → `MinecraftStatKey` |
| `value` | bigint | Delta-Wert in der Session |

`PRIMARY KEY (sessionId, statKeyId)`.

**`MinecraftAdvancement`** – Advancement-Katalog je Quelle

| Spalte | Typ | Bedeutung |
|--------|-----|-----------|
| `sourceId` | int | FK → `MinecraftSource` |
| `advancementKey` | varchar(150) ascii | Advancement-ID (z. B. `minecraft:story/mine_stone`) |
| `parentKey`, `rootKey` | varchar(150) ascii NULL | Parent bzw. Wurzel/Tab |
| `frame` | varchar(16) | `task`, `goal`, `challenge` |
| `titleKey`, `title` | varchar | Translation-Key (optional) + Fallback-Titel |
| `descriptionKey`, `description` | varchar/text | Translation-Key (optional) + Fallback-Beschreibung |
| `icon` | varchar(150) NULL | Item-ID des Icons |
| `hidden` | tinyint(1) | Hidden-Flag |
| `updatedAt` | datetime(3) | Letzte Aktualisierung |

`PRIMARY KEY (sourceId, advancementKey)`.

**`MinecraftPlayerAdvancement`** – erledigte Advancements je Spieler

| Spalte | Typ | Bedeutung |
|--------|-----|-----------|
| `sourceId` | int | FK → `MinecraftSource` |
| `playerUuid` | char(36) ascii | FK → `MinecraftPlayer` |
| `advancementKey` | varchar(150) ascii | FK → `MinecraftAdvancement` (`ON DELETE CASCADE`) |
| `completedAt` | datetime(3) | Abschlusszeitpunkt (UTC) |
| `receivedAt` | datetime(3) | Empfangszeitpunkt (UTC) |

`PRIMARY KEY (sourceId, playerUuid, advancementKey)`, Index `(playerUuid, sourceId)`.

Migration: `database/migrations/20261214120000_add_minecraft_sessions_and_advancements.sql`.

### Größenabschätzung

Eine History-Zeile belegt grob 60–100 Bytes inkl. Index. Bei 10 Spielern mit durchschnittlich 50 geänderten Zählern je
5-Minuten-Snapshot im Dauerbetrieb (Worst Case) entstehen etwa 140.000 Zeilen pro Tag bzw. rund 400 MB pro Monat. Der
reale Wert liegt deutlich darunter, da Spieler nur zeitweise online sind und nur geänderte Zähler gespeichert werden.
Ein Aufräum-Job ist daher in v1 nicht vorgesehen. Falls später gewünscht, wäre dies ein Cron-Task
(siehe [CRON.md](../CRON.md)).

### Verarbeitung eines Snapshots (Transaktion)

1. Auth, Größe, Rate-Limit und Validierung (nichts wird vor erfolgreicher Validierung geschrieben).
2. Snapshot-Duplikat prüfen (`SELECT`); wenn bereits bekannt → `200 duplicate: true`, Abbruch.
3. `MinecraftSource` bei Bedarf anlegen (get-or-create), dann `MinecraftSnapshot` einfügen (die Quelle muss wegen des
   FK `sourceId` vorher existieren). Ein Primärschlüssel-Konflikt bei parallelen identischen Requests wird als
   Duplikat behandelt.
4. `MinecraftStatKey` bei Bedarf anlegen (get-or-create).
5. Je Spieler: `MinecraftPlayer` anlegen/aktualisieren (`firstSeenAt` = `MIN`, `lastSeenAt` = `MAX`, Name nur aus dem
   neuesten Snapshot), `MinecraftSnapshotPlayer` einfügen.
6. Je Spieler: Für jeden eingehenden Zähler wird der letzte bekannte Wert zum Zeitpunkt `collectedAt` ermittelt
   (bei `collectedAt` älter als der gespeicherte Stand des Zählers aus dem Verlauf, sonst aus `MinecraftStatCurrent`).
   Für jeden geänderten oder neuen Zähler wird eine Zeile in `MinecraftStatHistory` geschrieben;
   `MinecraftStatCurrent` wird pro Zähler nur aktualisiert, wenn `collectedAt` nicht älter als der gespeicherte Stand
   dieses Zählers ist.
7. Commit; Antwort `200`.

## Minecraft-Chat-Bridge (DM-Bridge über Centrifugo)

Das BeyondMC-Plugin kann 1:1-Text-Direktnachrichten zwischen einem verknüpften Spieler und
bestehenden Beyond-Konversationen im Spiel anzeigen und senden. Das Plugin ist dafür für
Centrifugo ein **ganz normaler Client** des jeweiligen Nutzers: Es verbindet sich mit einem
kurzlebigen User-JWT direkt zu Centrifugo; der gesamte Nachrichtenfluss (Subscribe-Proxy,
Publish-Proxy, Rate-Limit 20/min, Idempotenz via `clientId`, Persistenz, Notifications,
History/Recovery) bleibt unverändert. Die API stellt nur den Bootstrap und den Lesestand bereit –
es gibt **keinen** Centrifugo-HTTP-API-Key im Plugin.

### Voraussetzungen und Umfang (v1)

- Der Minecraft-Server muss **`online-mode=true`** betreiben (sonst könnte eine fremde UUID
  vorgetäuscht werden).
- Nur Spieler mit verknüpftem Account `GameAccount (game = 'minecraft', accountId = UUID)`.
- Nur **bestehende** 1:1-Konversationen (`ChatConversation.type = 'direct'`); neue DMs werden
  weiterhin nur in der App angelegt. Gruppenchats, Bilder, Reaktionen, Reply-Zitate und
  Edit/Delete-Anzeige sind nicht Teil der Bridge.
- Nutzer-Opt-out: `UserPreferences.minecraftChatEnabled` (Default **an** für verknüpfte Nutzer;
  in der App deaktivierbar). Bei `false` antworten die Endpoints mit `403 chat_disabled`.
- Bei Offline-/AFK-Spielern hält das Plugin keine Verbindung; App-Push funktioniert normal.
  Beim Join und nach AFK-Reconnect liefert `session` eine Zusammenfassung ungelesener DMs.
- Sobald das Plugin auf `chat:<conversationId>` subscribed ist, steht der Nutzer in
  `presence("chat:<conv>")` – die bestehende Push-Unterdrückung greift und die App sendet keinen
  Push (In-App-Notification bleibt). Trennt das Plugin die Verbindung (Leave, AFK, `/dm toggle`),
  endet die Presence und Push wird wieder zugestellt.
- Als gelesen gilt eine Nachricht, sobald sie im Spiel angezeigt wird (Join-Zusammenfassung bzw.
  eingehende Live-Nachricht) – das Plugin meldet dann `POST /minecraft/chat/read`.

### Authentifizierung

Eigenes Shared Secret, getrennt von `MINECRAFT_INGEST_KEY`:

```
Authorization: Bearer <MINECRAFT_CHAT_KEY>
```

| Aspekt | Verhalten |
|--------|-----------|
| Key-Format | 64 Hex-Zeichen, erzeugt mit `php -r 'echo bin2hex(random_bytes(32));'` |
| Ablage | Nur in der `.env` (`MINECRAFT_CHAT_KEY`), **nicht** in der Datenbank, nie im Log |
| Warum eigener Key | Wer ihn kennt, kann Centrifugo-Verbindungen für *jeden* verknüpften Nutzer ausstellen (Impersonation). Daher nicht mit dem Stats-Ingest-Key teilen und bei Bedarf rotieren (neuen Key in `.env` und `dm.chat-key` im Plugin eintragen). |
| Key leer | Endpoints antworten `503 ingest_disabled` |
| Übertragung | Ausschließlich im `Authorization`-Header (kein Query-Parameter), HTTPS erzwungen |
| Middleware | `MinecraftChatMiddleware` (global in `public/index.php` vor `BodyParsingMiddleware` registriert, pfadgebunden auf `/api/v2/minecraft/chat/*`) |
| Policy | `MinecraftChatPolicy` (Defense-in-Depth im Controller) |
| Fehlversuche | Pro IP begrenzt (`MINECRAFT_INVALID_KEY_RATE_LIMIT_PER_MINUTE`, Default 10/min) |
| Rate-Limits | Global pro Key (`MINECRAFT_CHAT_RATE_LIMIT_PER_MINUTE`, Default 240/min); zusätzlich pro Spieler-UUID auf `session` (`MINECRAFT_CHAT_SESSION_RATE_LIMIT_PER_MINUTE`, Default 30/min) |
| Body-Limit | `MINECRAFT_MAX_BODY_BYTES` (Default 2 MB) |

### Endpoints

| Methode | Pfad | Zweck |
|---------|------|-------|
| `POST` | `/minecraft/chat/session` | Verknüpfung + Opt-in prüfen; liefert `token`, `url`, `expiresAt`, `userId`, `displayName`, `conversations[]` |
| `POST` | `/minecraft/chat/read` | Lesestand setzen: `{ "playerUuid", "conversationId", "seq" }` → `204` |
| `GET` | `/minecraft/chat/players/{uuid}/conversations` | Konversationsliste neu laden (neue DMs aus der App, `/dm inbox`, unbekannter Name) |

Fehlercodes:

| Status | Code | Bedeutung |
|--------|------|-----------|
| `400` | `invalid_json` / `invalid_request` / `invalid_uuid` | Ungültiger Body, fehlendes Feld oder keine UUID |
| `401` | `unauthorized` / `invalid_key` | Chat-Key fehlt oder ist ungültig |
| `403` | `chat_disabled` | Nutzer hat den Minecraft-Chat in der App deaktiviert |
| `403` | `forbidden` | Kein Teilnehmer der Konversation oder keine 1:1-Konversation (`read`) |
| `403` | `ssl_required` | Request nicht über HTTPS (globale Middleware) |
| `404` | `not_linked` | Spieler-UUID ist mit keinem Beyond-Nutzer verknüpft |
| `429` | `rate_limit_exceeded` / `rate_limited` | Limit überschritten (`Retry-After: 60`) |
| `503` | `ingest_disabled` | `MINECRAFT_CHAT_KEY` ist nicht konfiguriert |
| `503` | `centrifugo_unavailable` | Centrifugo ist deaktiviert oder unvollständig konfiguriert (`session`) |

#### `POST /minecraft/chat/session`

Request:

```json
{ "playerUuid": "ca48cfb5-bfcb-4f25-bbbf-966cb5892c80" }
```

Response `200`:

```json
{
  "token": "<centrifugo-connection-jwt>",
  "url": "wss://chat.sinclear.de/connection/websocket",
  "expiresAt": "2026-12-19T12:39:56Z",
  "userId": "0197c4a0-2f8d-7f5c-9b3e-4a1d2c3b4e5f",
  "displayName": "Anna",
  "conversations": [
    {
      "id": "0197c4a0-2f8d-7f5c-9b3e-4a1d2c3b4e6a",
      "otherUser": { "id": "0197c4a0-2f8d-7f5c-9b3e-4a1d2c3b4e6b", "displayName": "Ben" },
      "unreadCount": 2,
      "lastReadSeq": 12,
      "lastSeq": 14,
      "unreadMessages": [
        {
          "id": "0197c4a0-2f8d-7f5c-9b3e-4a1d2c3b4e6c",
          "seq": 13,
          "senderId": "0197c4a0-2f8d-7f5c-9b3e-4a1d2c3b4e6b",
          "senderName": "Ben",
          "type": "text",
          "content": "Hallo!",
          "createdAt": "2026-12-19 12:34:56"
        }
      ]
    }
  ]
}
```

- `conversations[]` enthält nur `type = 'direct'`-Konversationen mit `otherUser`, `unreadCount`
  (ungelesene Nachrichten anderer Teilnehmer, ohne gelöschte), `lastReadSeq`, `lastSeq` (höchste
  Sequenznummer der Konversation) und `unreadMessages` (max. 5 letzte ungelesene Nachrichten,
  aufsteigend nach `seq`; leer wenn `unreadCount = 0`).
- Der Connection-JWT ist HS256-signiert (`CENTRIFUGO_HMAC_SECRET`), `sub` = Beyond-`userId`,
  `aud` = `centrifugo`, `iss` = `sinclear-api` und enthält `info: { "source": "minecraft" }`
  sowie `meta: { "source": "minecraft" }`. `info` landet in der Presence (die App kennzeichnet
  den Nutzer dort als „online in Minecraft“); `meta` gelangt bei
  `channel.proxy.publish.include_connection_meta: true` an den Publish-Proxy, sodass die API
  Nachrichten aus Minecraft als `payload: {"source": "minecraft"}` persistiert (Badge in der App).
  Gültigkeit `MINECRAFT_CHAT_TOKEN_TTL` Sekunden (Default 300). Das Plugin erneuert den Token
  rechtzeitig über einen erneuten `session`-Aufruf und sendet den Centrifugo-`refresh`-Befehl.

#### `POST /minecraft/chat/read`

Request:

```json
{ "playerUuid": "ca48cfb5-bfcb-4f25-bbbf-966cb5892c80", "conversationId": "…", "seq": 14 }
```

Ruft intern `DirectMessageService::markRead()` auf (gleicher Pfad wie
`POST /chat/conversations/{id}/read`): `seq` wird auf das Maximum der Konversation begrenzt,
`ChatParticipant.lastReadSeq` aktualisiert und das `read`-Event über Centrifugo gebroadcastet.
Response `204 No Content`. Nur eigene 1:1-Konversationen sind erlaubt (`403 forbidden` sonst).

#### `GET /minecraft/chat/players/{uuid}/conversations`

Response `200`:

```json
{ "conversations": [ /* gleiche Struktur wie in session */ ] }
```

### Ablauf im Plugin (BeyondMC)

1. **Join:** `POST /minecraft/chat/session` → WebSocket zu Centrifugo öffnen
   (`connect` mit `token`), pro 1:1-Konversation `subscribe` auf `chat:<id>`, danach
   Zusammenfassung der ungelesenen DMs im Chat anzeigen und für jede Konversation mit
   Ungelesenen `POST /minecraft/chat/read` (auf `lastSeq`) senden.
2. **Senden (`/dm <Name> <Text>`, `/r <Text>`):** `publish` an `chat:<id>` mit
   `{ "message": { "clientId": "<uuid>", "type": "text", "content": "<text>" } }`. Die Antwort
   des Publish-Proxys (inkl. `message_created`) kommt wie bei der App als Broadcast zurück.
3. **Empfangen:** `message_created`-Push der abonnierten Konversation → sanitisierter,
   klickbarer Chat-Text; danach `POST /minecraft/chat/read` mit der Nachricht-`seq`.
   `message_edited`, `message_deleted` und `reaction_updated` werden in v1 ignoriert.
4. **Token-Refresh:** Vor Ablauf des `expiresAt` erneut `session` aufrufen und den neuen Token
   per Centrifugo-`refresh`-Befehl auf der bestehenden Verbindung setzen (neue Konversationen
   aus der Antwort werden übernommen). Schlägt `session` mit `chat_disabled`/`not_linked` fehl,
   schließt das Plugin die Verbindung.
5. **Reconnect:** Bei Verbindungsverlust erneutes `session` und `subscribe` je Konversation mit
   `recover: true`, gespeichertem `epoch` und `offset` (Centrifugo-History 10 Minuten). Nach
   Recovery werden verpasste Nachrichten wie Live-Nachrichten behandelt.
6. **AFK:** Das Plugin trennt die Centrifugo-Verbindung, wenn der Spieler `dm.afk-timeout-seconds`
   lang inaktiv war (Bewegung/Rotation/Aktionen/Befehle) → Presence endet → App-Push greift.
   Bei erneuter Aktivität wird die Session neu aufgebaut und die Ungelesen-Zusammenfassung
   erneut angezeigt (während AFK nicht angezeigte Nachrichten bleiben ungelesen).
7. **Leave/Stop, `/dm toggle`:** Verbindung schließen → Presence endet → Push funktioniert wieder.

Eingehende Texte werden im Plugin als reiner Text gerendert: `§`-Format-/Steuercodes,
Zeilenumbrüche und überlange Texte werden bereinigt; aus dem Nachrichteninhalt werden keine
Click-/Hover-Events übernommen (nur das Präfix ist klickbar und schlägt `/dm <Name> ` vor).

## Sicherheit

| Maßnahme | Umsetzung |
|----------|-----------|
| Transport | `RequireHttpsMiddleware` (403 `ssl_required`) |
| Authentifizierung | `MinecraftIngestMiddleware` (globaler Guard), `hash_equals`, vor dem Parsen des Bodys |
| Autorisierung | Minimale `MinecraftIngestPolicy` als Defense-in-Depth im Controller (Key gültig = Server-Principal; keine Nutzerrechte) |
| Lese-Endpoint | JWT über `AuthenticationMiddleware`, `MinecraftStatsPolicy` als Defense-in-Depth |
| Missbrauchsschutz | Rate-Limit pro Key (`MINECRAFT_RATE_LIMIT_PER_MINUTE`, Default 30) und pro IP bei ungültigem Key |
| Größenlimit | `Content-Length`-Vorabprüfung und Prüfung der tatsächlich gelesenen Bytes (`MINECRAFT_MAX_BODY_BYTES`, Default 2 MB) |
| SQL | Ausschließlich Prepared Statements; Schlüssel/Werte nur nach Regex-/Typprüfung |
| Logging | Kein Key, keine Payloads im Log; nur `snapshotId`, `serverId`, Spieleranzahl, Fehlercode |
| Dateizugriff | Keine neuen Dateien im Webroot; `.env` ist per `.htaccess` gesperrt |

## Konfiguration

`config/settings.php`:

```php
$settings['minecraft'] = [
    'ingest_key'                       => $_ENV['MINECRAFT_INGEST_KEY'] ?? '',
    'max_body_bytes'                   => (int)($_ENV['MINECRAFT_MAX_BODY_BYTES'] ?? 2097152),
    'max_players'                      => (int)($_ENV['MINECRAFT_MAX_PLAYERS'] ?? 200),
    'max_stats_per_player'             => (int)($_ENV['MINECRAFT_MAX_STATS_PER_PLAYER'] ?? 10000),
    'rate_limit_per_minute'            => (int)($_ENV['MINECRAFT_RATE_LIMIT_PER_MINUTE'] ?? 30),
    'invalid_key_rate_limit_per_minute' => (int)($_ENV['MINECRAFT_INVALID_KEY_RATE_LIMIT_PER_MINUTE'] ?? 10),
    'chat_key'                         => $_ENV['MINECRAFT_CHAT_KEY'] ?? '',
    'chat_token_ttl'                   => (int)($_ENV['MINECRAFT_CHAT_TOKEN_TTL'] ?? 300),
    'chat_session_rate_limit_per_minute' => (int)($_ENV['MINECRAFT_CHAT_SESSION_RATE_LIMIT_PER_MINUTE'] ?? 30),
    'chat_rate_limit_per_minute'       => (int)($_ENV['MINECRAFT_CHAT_RATE_LIMIT_PER_MINUTE'] ?? 240),
    'profile_api_base_url'             => $_ENV['MINECRAFT_PROFILE_API_BASE_URL'] ?? 'https://api.mojang.com',
    'session_api_base_url'             => $_ENV['MINECRAFT_SESSION_API_BASE_URL'] ?? 'https://sessionserver.mojang.com',
    'avatar_base_url'                  => $_ENV['MINECRAFT_AVATAR_BASE_URL'] ?? 'https://mc-heads.net/avatar',
    // Oeffentliche Adresse je Server-ID (Format: `ServerId=host[:port],...`).
    'server_addresses'                 => $_ENV['MINECRAFT_SERVER_ADDRESSES'] ?? '',
];
```

Die Settings müssen zusätzlich als `public array $minecraft = []` in `src/Application/Settings.php` ergänzt werden,
da die Klasse per `new Settings(...$settingsArray)` konstruiert wird.

`.env.example`:

```dotenv
# Minecraft-Statistiken (Plugin → API). Key erzeugen: php -r 'echo bin2hex(random_bytes(32));'
# Leer = Endpoint deaktiviert (503 ingest_disabled).
MINECRAFT_INGEST_KEY=
MINECRAFT_MAX_BODY_BYTES=2097152
MINECRAFT_MAX_PLAYERS=200
MINECRAFT_MAX_STATS_PER_PLAYER=10000
MINECRAFT_RATE_LIMIT_PER_MINUTE=30
MINECRAFT_INVALID_KEY_RATE_LIMIT_PER_MINUTE=10
# Minecraft-Chat-Bridge (eigener Shared Secret, nicht MINECRAFT_INGEST_KEY teilen)
MINECRAFT_CHAT_KEY=
MINECRAFT_CHAT_TOKEN_TTL=300
MINECRAFT_CHAT_SESSION_RATE_LIMIT_PER_MINUTE=30
MINECRAFT_CHAT_RATE_LIMIT_PER_MINUTE=240
# Minecraft-Account-Verknüpfung (UUID/Username-Auflösung über Mojang).
MINECRAFT_PROFILE_API_BASE_URL=https://api.mojang.com
MINECRAFT_SESSION_API_BASE_URL=https://sessionserver.mojang.com
MINECRAFT_AVATAR_BASE_URL=https://mc-heads.net/avatar
# Optionale öffentliche Adresse je Server-ID für den Live-Status im Client
# (Format: ServerId=host[:port], kommagetrennt). Nur Metadaten – der Client
# fragt den Status selbst bei mcstatus.io ab, nie über diese API.
# MINECRAFT_SERVER_ADDRESSES=MedionSMP=play.example.de:25565
```

Hinweis: Webserver-/PHP-Limits (`post_max_size`, `upload_max_filesize`) müssen mindestens
`MINECRAFT_MAX_BODY_BYTES` erreichen, damit überlange Bodies zuverlässig mit `413` beantwortet werden können.

## Architektur

```
public/index.php                            // globaler, pfadgebundener Ingest-Guard (vor BodyParsingMiddleware)
config/routes.php                           // POST /minecraft/stats|sessions|advancements (kein Route-Middleware nötig),
                                            // GET /minecraft/sources|sessions|advancements/ranking|players/... (JWT)
src/Middleware/MinecraftIngestMiddleware.php  // Shared Secret, Rate-Limit, Body-Limit (stats/sessions/advancements)
src/Controllers/MinecraftIngestController.php         // POST stats/sessions/advancements
src/Controllers/MinecraftChatController.php           // POST /minecraft/chat/session|read, GET /minecraft/chat/players/{uuid}/conversations
src/Middleware/MinecraftChatMiddleware.php            // Shared Secret MINECRAFT_CHAT_KEY, Rate-Limit, Body-Limit
src/Services/Minecraft/MinecraftChatService.php       // Bootstrap (Token + Konversationen), Lesestand-Sync
src/Security/Policy/MinecraftChatPolicy.php           // Defense-in-Depth fuer die Bridge-Endpoints
src/Controllers/MinecraftStatsController.php          // GET /minecraft/sources (JWT)
src/Controllers/MinecraftSessionController.php        // GET /minecraft/sessions, /minecraft/players/{uuid}/sessions
src/Controllers/MinecraftAdvancementController.php    // GET /minecraft/advancements/ranking, /minecraft/players/{uuid}/advancements
src/Services/Minecraft/MinecraftSnapshotValidator.php   // Struktur- und Wertprüfung, normalisiert UUIDs/Zeiten
src/Services/Minecraft/MinecraftSessionValidator.php    // Validierung des Session-Batches
src/Services/Minecraft/MinecraftAdvancementValidator.php // Validierung Katalog + Fortschritt
src/Services/Minecraft/MinecraftValidationException.php  // Fehlercode + Details (max. 20)
src/Services/Minecraft/MinecraftIngestService.php       // Transaktion, Diff gegen Current, Idempotenz
src/Services/Minecraft/MinecraftSessionIngestService.php // Session-Batch-Transaktion
src/Services/Minecraft/MinecraftAdvancementIngestService.php // Katalog-Ersatz + Spieler-Sync
src/Services/Minecraft/MinecraftSessionService.php      // Session-Leseaggregation
src/Services/Minecraft/MinecraftAdvancementService.php  // Advancement-Detail/Rangliste
src/Services/Minecraft/MinecraftStatsQuery.php          // Query-Validierung (ohne DB testbar)
src/Services/Minecraft/MinecraftSessionsQuery.php       // Query-Validierung Sessions
src/Services/Minecraft/MinecraftAdvancementQuery.php    // Query-Validierung Advancements
src/Services/Minecraft/MinecraftServerAddresses.php     // optionale Serveradressen (Live-Status, ohne DB)
src/Services/Minecraft/MinecraftOverviewService.php     // Aggregation, Ranking, Formatierung
src/Repository/MinecraftSnapshotRepository.php
src/Repository/MinecraftPlayerRepository.php
src/Repository/MinecraftStatRepository.php              // Source/StatKey/Current/History/SnapshotPlayer
src/Repository/MinecraftSessionRepository.php           // Sessions + Delta-Zähler
src/Repository/MinecraftAdvancementRepository.php       // Katalog + Spielerfortschritt + Rangliste
src/Repository/MinecraftOverviewRepository.php          // Lese-Queries (Summen, Zählung, Ranking)
src/Security/Policy/MinecraftIngestPolicy.php           // minimale Defense-in-Depth-Policy
src/Security/Policy/MinecraftStatsPolicy.php            // Defense-in-Depth für die Lese-Endpoints
src/Services/Games/Minecraft/                           // Verknüpfung + Statistik-Abruf (siehe games/readme.md)
database/migrations/20261127120000_game_account_unique_account.sql
database/migrations/20261214120000_add_minecraft_sessions_and_advancements.sql
database/migrations/20261219120000_add_minecraft_chat_enabled_to_user_preferences.sql
```

DI-Wiring per `autowire()` in `config/dependencies.php`. Der Guard wird (wie `CentrifugoProxyMiddleware`) mit den
Settings aus `config/settings.php` konstruiert; der Validator erhält `max_players` und `max_stats_per_player`.

## Admin-Dashboard, Notifications, Cron

- **Admin-Dashboard:** Der Minecraft-Chat ist eine reine Nutzer-Opt-out-Einstellung (`UserPreferences.minecraftChatEnabled`), die im Nutzer-Detail des Admin-Dashboards angezeigt wird. Es gibt keine admin-bearbeitbaren Ingest-Daten (Key liegt in `.env`). Die Quellen-Übersicht ist ein
  Lese-Endpoint für Clients; eine Admin-Ansicht der Daten wäre eine spätere Erweiterung.
- **Notifications:** Keine neuen Notification-Typen.
- **Cron:** `refresh_game_stats` überspringt Minecraft (Push-Modell, `isPushBased() === true`);
  `GameAccount.lastSyncedAt` wird stattdessen beim Ingest gesetzt. Der Task `notify_minecraft_release`
  (alle 6 Stunden) prüft das offizielle Mojang-Java-Manifest (konfigurierbar über
  `MINECRAFT_VERSION_MANIFEST_URL`) auf eine neue Version und mailt einmalig
  an `SMTP_ADMIN_EMAIL` (kein automatischer Download). Die gebündelten DE/EN-Sprachdateien sowie
  die statischen Icon-Sprite-Atlanten (Blöcke, Items & Mob-Köpfe) werden in SinclearApp mit
  `python3 tool/minecraft_advancements.py --update` und `python3 tool/minecraft_assets.py --build --upload`
  (oder kombiniert über `deploy.py`) aus offiziellen Mojang-Daten aktualisiert.
- **Statische Icon-Atlanten (`/api/minecraft-assets/`):** Die generierten Dateien (`manifest.json`,
  `blocks.<hash>.png`, `items.<hash>.png`, `mobs.<hash>.png`) liegen unter `public/minecraft-assets/`
  (nicht im Git, analog zu `public/arcade/*/*.wasm`) und werden direkt über Apache (`.htaccess`-Whitelist,
  CORS `*`, `no-cache` für `manifest.json`, `immutable` 1 Jahr für gehashte PNGs) ohne PHP-Last ausgeliefert.

## Nicht-Ziele (v1)

- Zeitreihen-/History-Endpunkte (Verlauf je Zähler) und Diagramme; ausgeliefert werden aktueller Stand, Sessions
  und Advancements – als Spieler-Sicht (`/games/minecraft/stats`) und aggregiert (`GET /minecraft/sources`).
- Mehrere Server mit eigenen Keys (Keys in der DB inkl. Admin-Verwaltung), HMAC-Signatur der Requests.
- Aufbewahrungsfristen / Löschjobs.
