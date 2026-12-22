# Chat / Direktnachrichten – Centrifugo v6

1:1-Direktnachrichten und Gruppenchats zwischen Nutzern. Text läuft über den Centrifugo-Publish-Proxy, Bilder als Base64 über einen REST-Endpoint (bis zu 5 Anhänge pro Nachricht); Standort ist vorbereitet, aber nicht implementiert.

## Architektur-Überblick

```
Client ──WS publish (message)──► Centrifugo ──Publish-Proxy──► PHP (persist, validate, notify)
                                                               │ ──presence──► Centrifugo (Push-Suppression)
Centrifugo ──broadcast message_created──► alle Subscriber (inkl. Sender)
Centrifugo ──Subscribe-Proxy──► POST /api/v2/centrifugo/subscribe (PHP prüft ChatParticipant)
Client ──WS publish (typing/reaction)──► Centrifugo ──Publish-Proxy──► PHP (validiert) ──► Broadcast
```

Die API ist die Source of Truth. Centrifugo ist Transport, Recovery und Presence – kein Persistenz-Backend.

### Kern-Entscheidungen

| Thema | Entscheidung | Begründung |
|---|---|---|
| **Persistenz** | API-DB bleibt Source of Truth | 90-Tage-Retention, Unread-Counts, Moderation, Notifications funktionieren weiter; Centrifugo ist nur Transport/Recovery |
| **Sende-Flow** | Text: WS publish über den Publish-Proxy; Bilder: `POST /chat/conversations/{id}/messages` | Client nutzt für Text den bereits offenen Kanal; Bilder würden den WS-Payload und die Centrifugo-History sprengen und laufen daher als REST-Upload mit anschließendem Server-Broadcast |
| **Push-Suppression** | Conversation-Presence | `presence(chat:<convId>)` prüft, ob Empfänger den Chat *gerade offen* hat (vs. bisher: App-weit aktiv) |
| **PHP-Client** | Eigene schlanke Implementierung | Guzzle ^7.9 bereits im Projekt; keine neue Dependency; Shared Hosting bleibt ausreichend |
| **Hosting Clients** | Direkt an `chat.sinclear.de` (WS/SSE) | PHP-Server hält **nie** lange Verbindungen |

Siehe auch: [Centrifugo Server Deploy-Handbuch](./centrifugo.md)

## Channel-Modell

| Channel | Namespace | Zweck | Optionen (Centrifugo `config.json`) |
|---|---|---|---|
| `chat:<conversationId>` | `chat` | Chat-Echtzeit + Presence pro Konversation | `subscribe_proxy_enabled: true`, `publish_proxy_enabled: true`, `presence: true`, `join_leave: true`, `force_push_join_leave: true`, `force_recovery: true`, `force_positioning: true`, `history_size: 100`, `history_ttl: "600s"`, `channel_regex: "^[A-Za-z0-9_-]+$"`, `publication_data_format: "json"` |
| `user:<userId>` | `user` | Nutzer-Präsenz (nur Chat-Clients) | `subscribe_proxy_enabled: true`, `presence: true`, `join_leave: true`, `force_push_join_leave: true`, `channel_regex: "^[A-Za-z0-9_-]+$"`, `publication_data_format: "json"` |

## Authentifizierung

### Connection-JWT (HS256)

- **Secret**: `CENTRIFUGO_HMAC_SECRET` (eigenes Secret, nicht RSA)
- **Claims**: `sub` (userId als String), `exp` (TTL aus `CENTRIFUGO_TOKEN_TTL`, Standard 900s), `iat`, `iss: "sinclear-api"`, `aud: "centrifugo"`
- **Optional `info` / `meta`**: Die Minecraft-Bridge stellt zusätzlich `info: { "source": "minecraft" }` (Presence/Join/Leave) und `meta: { "source": "minecraft" }` (Proxy-Requests bei `include_connection_meta: true`) mit kurzer TTL (`MINECRAFT_CHAT_TOKEN_TTL`, Default 300s) aus.
- **Client refresht Token** via SDK `getToken` Callback → `GET /chat/centrifugo/token`
- **Server-seitig**: `client.token.audience: "centrifugo"`, `client.token.issuer: "sinclear-api"` konfiguriert

### Token-Endpoint

```
GET /api/v2/chat/centrifugo/token
Authorization: Bearer <JWT>

Response 200:
{
  "data": {
    "token": "<centrifugo-connection-jwt>",
    "url": "wss://chat.sinclear.de/connection/websocket",
    "expiresAt": "2026-01-15 10:15:00"
  }
}
```

`expiresAt` im Format `YYYY-MM-DD HH:MM:SS` (UTC). Clients nutzen dieses Endpoint als SDK `getToken` Callback für Token-Refresh.

## Datenmodell

| Tabelle | Zweck |
|---|---|
| `ChatConversation` | Konversation (type: direct/group), `name` (optional), `image` (optional, base64) |
| `ChatParticipant` | Teilnehmer + `lastReadSeq` (DEFAULT 0) + `lastSeenAt` (NULL) |
| `DirectMessage` | Nachrichten mit `seq` (globaler Sync-Cursor), `clientId` (Idempotenz), `senderId`, `type`, `content`, `payload`, `replyToMessageId` (optionaler Zitat-Verweis, Self-FK ON DELETE SET NULL), `replyToStoryId` (optionaler Story-Verweis, FK ON DELETE SET NULL), `isStoryReply` (Marker für abgelaufene/gelöschte Story-Zitate), `editedAt`, `deletedAt` |
| `DirectMessageAttachment` | Anhang einer Nachricht (`kind`: `image` oder `sticker`, `content` als Base64, `contentHash` (SHA-256 der dekodierten Bytes, Retry-Dedupe), `mimeType`, `width`, `height`, `sizeBytes`, `position`); FK auf `DirectMessage` (ON DELETE CASCADE) |
| `MessageReaction` | Reaktion (`emoji`) eines Nutzers auf eine Nachricht; UNIQUE `(messageId, userId, emoji)`, FK auf `DirectMessage`/`User` (ON DELETE CASCADE) |
| `TravelChat` | Verknüpfung von Gruppenchat mit Reise oder Event |

**PK von `ChatParticipant`:** `(conversationId, userId)`

*Entfernt (nicht mehr benötigt): `ChatEvent`, `ChatPresence`, `ChatTyping` – plus Legacy-Tabellen `ChatMessages`, `ChatRooms`, `ChatRoomMembers`, `ChatReadReceipt`, `DirectChat`, `UserPresence`, `SseEvent` (per Migration `20260916120000_drop_chat_realtime_tables.sql` gelöscht)*

### Gruppenchat (type: group)

Gruppenchats werden aktuell nur admin-seitig für Reisen und Events erstellt. Manuelle User-Gruppenchats sind geplant, aber nicht implementiert.

- `ChatConversation.type = 'group'` + `ChatConversation.name = Reise-/Event-Name`
- `ChatParticipant`-Einträge werden aus `TravelRelation`/`EventRelation` gespiegelt
- `TravelChat`-Tabelle speichert die Zuordnung (Reise oder Event)
- Bei Hinzufügen/Entfernen von Teilnehmern wird `ChatParticipant` automatisch synchronisiert
- Teilnehmer werden bei Entfernung automatisch vom Centrifugo-Channel abgemeldet (`unsubscribe`)
- `otherUser` ist `null` bei Gruppen; `otherLastReadSeq` ist `null` bei Gruppen
- `memberCount` enthält die Anzahl der aktiven Teilnehmer
- Beim Löschen der Reise bzw. des Events (`DELETE /trips/{id}`, `DELETE /trips/{id}/events/{eventId}`, `DELETE /trips/standaloneevents/{eventId}`) wird der zugehörige Gruppenchat vollständig entfernt (Konversation inkl. Teilnehmer, Nachrichten und Reaktionen).

## DTO-Schemas

Die vollständigen Schemas leben in `openapi.yaml`. Hier die Feldreferenz als Kurzübersicht.

### ChatConversation

Wird von `GET /chat/conversations` (Liste) und `GET/POST /chat/conversations/{id}` (Detail) zurückgegeben. Beide Endpoints liefern **dasselbe Feldset**.

**1:1-Konversation (direct):**

```json
{
  "id": "uuid",
  "type": "direct",
  "name": null,
  "image": null,
  "otherUser": {
    "id": "uuid",
    "displayName": "Alice",
    "avatar": "https://..."
  },
  "lastMessage": {
    "content": "Hallo!",
    "type": "text",
    "attachmentCount": 0,
    "senderId": "uuid",
    "createdAt": "2026-01-15 10:30:00",
    "deleted": false
  },
  "unreadCount": 3,
  "lastSeenAt": "2026-01-15 10:25:00",
  "lastReadSeq": 42,
  "otherLastReadSeq": 38,
  "memberCount": null,
  "createdAt": "2026-01-15 10:00:00",
  "updatedAt": "2026-01-15 10:30:00"
}
```

**Gruppenchat (group):**

```json
{
  "id": "uuid",
  "type": "group",
  "name": "Sommerurlaub 2026",
  "image": "data:image/jpeg;base64,...",
  "otherUser": null,
  "lastMessage": { "..." },
  "unreadCount": 5,
  "lastSeenAt": null,
  "lastReadSeq": 42,
  "otherLastReadSeq": null,
  "memberCount": 4,
  "createdAt": "2026-06-01 09:00:00",
  "updatedAt": "2026-06-15 14:00:00"
}
```

| Feld | Typ | Beschreibung |
|---|---|---|
| `id` | string (uuid) | Konversations-ID |
| `type` | string | `direct` oder `group` |
| `name` | string\|null | Name (für Gruppen, null bei 1:1) |
| `image` | string\|null | Icon/Avatar der Gruppenkonversation (base64-encoded Bild); null bei 1:1 und wenn nicht gesetzt |
| `otherUser` | object\|null | Der andere Teilnehmer (`id`, `displayName`, `avatar`); null bei Gruppen |
| `lastMessage` | object\|null | Vorschau der letzten Nachricht (`content`, `type`, `attachmentCount`, `senderId`, `createdAt`, `deleted`); null wenn keine |
| `unreadCount` | int | Anzahl ungelesener Nachrichten (`seq > lastReadSeq`) |
| `lastSeenAt` | string\|null | Letzter Seitenaufruf des anderen Teilnehmers; null bei Gruppen |
| `lastReadSeq` | int | Eigener Lesestand (höchster gelesener seq) |
| `otherLastReadSeq` | int\|null | Lesestand des Gegenübers; null bei Gruppen |
| `memberCount` | int\|null | Anzahl der Teilnehmer (nur bei Gruppen; null bei 1:1) |
| `createdAt` | string | Erstellungszeitpunkt (UTC) |
| `updatedAt` | string | Zeitpunkt der letzten Aktivität (UTC) |

### DirectMessage

```json
{
  "id": "uuid",
  "seq": 42,
  "conversationId": "uuid",
  "senderId": "uuid",
  "sender": {
    "id": "uuid",
    "displayName": "Alice",
    "avatar": "https://..."
  },
  "type": "text",
  "content": "Hallo!",
  "attachments": [],
  "payload": null,
  "clientId": "client-123",
  "replyToMessageId": null,
  "replyTo": null,
  "editedAt": null,
  "deleted": false,
  "reactions": [
    {
      "emoji": "👍",
      "count": 2,
      "users": [
        {"id": "uuid-1", "displayName": "Alice", "avatar": "https://..."},
        {"id": "uuid-2", "displayName": "Bob", "avatar": null}
      ]
    }
  ],
  "createdAt": "2026-01-15 10:30:00"
}
```

- `content`: Leerstring wenn `deleted == true`; bei Bildnachrichten ohne Bildunterschrift ebenfalls leer
- `attachments`: Anhänge (nach `position` sortiert), leer bei Nachrichten ohne Anhänge und bei gelöschten Nachrichten. Jeder Anhang hat `id`, `kind` (`image`), `image`, `mimeType`, `width`, `height`, `sizeBytes`, `position`. `image` ist standardmäßig das Original-Base64; im Low-Data-Modus bzw. in Echtzeit-Events ein Vorschau-Data-URI (`...;preview=1;hash=...;base64,...`), das Original lädt der Client über `GET /chat/attachments/{id}/full` nach.
- `payload`: null wenn `deleted == true` oder keine strukturierten Daten vorliegen (bei Textnachrichten ohne Bridge: `null`). Bei Nachrichten über die Minecraft-DM-Bridge setzt die API `{"source": "minecraft"}` (aus dem Connection-Meta-Claim; Clients können `payload` nicht selbst setzen).
- `sender`: Engeschachteltes Objekt mit Absender-Details (aus User-Tabelle)
- `replyToMessageId`: ID der beantworteten Nachricht (null, wenn keine Antwort)
- `replyTo`: eingebettetes Zitat (`id`, `seq`, `senderId`, `sender`, `type`, `content`, `attachmentCount`, `deleted`) – Text auf 150 Zeichen gekürzt (`…`); `deleted: true` mit leerem `content`, wenn die Elternnachricht gelöscht wurde; null ohne Antwort oder nach hartem Löschen der Elternnachricht (Cron)
- `replyToStoryId`: ID der beantworteten Story (null bei normalen Nachrichten oder nach hartem Löschen der Story per FK `ON DELETE SET NULL`)
- `replyToStory`: eingebettetes Story-Zitat (`id`, `authorId`, `author`, `caption`, `thumbnail`, `available`) – `thumbnail` als Vorschau-Data-URI via `MediaService::thumbnail()`; `available: false` ohne Bild/Caption, wenn die Story abgelaufen oder gelöscht wurde; null bei normalen Nachrichten oder gelöschter Nachricht
- `reactions`: aggregierte Reaktionen (siehe [Reaktionen](#reaktionen)); leer bei gelöschten Nachrichten. Das eigene Reagieren leitet der Client durch Abgleich der eigenen User-ID mit `users` ab (kein eigenes `me`-Feld).

## REST-API

### Authentifizierte Endpoints (`AuthenticationMiddleware`)

| Methode | Pfad | Zweck |
|---|---|---|
| **GET** | **`/chat/centrifugo/token`** | Centrifugo Connection-Token (SDK `getToken` Callback) |
| **GET** | **`/chat/presence`** | Nutzer-Präsenz abfragen (Bulk: `?userIds[]=...`) |
| **GET** | **`/chat/presence/{userId}`** | Einzelnen Nutzer-Status abfragen |
| GET | `/chat/conversations` | Konversationsliste (letzte Nachricht, Unread, lastSeenAt) |
| POST | `/chat/conversations` | 1:1-Konversation öffnen (idempotent: get-or-create) → 200 (bestehend) oder 201 (neu) |
| GET | `/chat/conversations/{id}` | Konversation + Teilnehmer (lastReadSeq, otherLastReadSeq) |
| GET | `/chat/conversations/{id}/messages?before=<seq>&limit=50` | History (Cursor `before`, max 100) |
| POST | `/chat/conversations/{id}/messages` | Nachricht senden – primär für Bild-Anhänge (max. 5); 201 neu, 200 bei idempotentem Retry |
| GET | `/chat/attachments/{id}/full` | Original eines Anhangs in voller Qualität (Teilnehmer-Check) |
| PATCH | `/chat/messages/{id}` | Bearbeiten (nur eigener, 10 Min-Fenster) |
| DELETE | `/chat/messages/{id}` | Löschen für alle (Platzhalter "Nachricht gelöscht") |
| POST | `/chat/conversations/{id}/read` | Lesestand setzen (`{seq}`) |

> **Text vs. Bilder:** Reine Textnachrichten sendet der Client weiterhin über den bereits offenen Centrifugo-Kanal (siehe [Nachrichten via Publish-Proxy](#nachrichten-via-publish-proxy)). `POST /chat/conversations/{id}/messages` existiert für Nachrichten mit Bild-Anhängen; der Server persistiert, broadcastet und benachrichtigt dort selbst. Text-only ist über diesen Endpoint ebenfalls möglich (REST-Fallback).

### Interne Proxy-Endpoints (von Centrifugo aufgerufen, kein JWT)

| Methode | Pfad | Security | Zweck |
|---|---|---|---|
| POST | `/centrifugo/subscribe` | `X-Centrifugo-Proxy-Key` + HTTPS | Subscribe-Validierung (ChatParticipant) |
| POST | `/centrifugo/publish` | `X-Centrifugo-Proxy-Key` + HTTPS | Nachrichten-, Typing- und Reaktions-Validierung (Participant + Rate-Limit) |

**Security:** Kein JWT – gesichert via Shared Secret (`CENTRIFUGO_PROXY_KEY`) in `X-Centrifugo-Proxy-Key` Header (Centrifugo sendet via `http.static_headers`). HTTPS erzwungen durch vorgeschaltetes `RequireHttpsMiddleware`; die Shared-Secret-Prüfung liegt in `CentrifugoProxyMiddleware`.

### Minecraft-Bridge (`MINECRAFT_CHAT_KEY`)

Das BeyondMC-Server-Plugin ist ein normaler Centrifugo-Client des Spielers und nutzt denselben
Subscribe-/Publish-Proxy wie die App. Nur Bootstrap und Lesestand laufen über eigene Endpoints
(Auth: `Authorization: Bearer <MINECRAFT_CHAT_KEY>`, eigenes Shared Secret, kein JWT):

| Methode | Pfad | Zweck |
|---|---|---|
| POST | `/minecraft/chat/session` | Connection-JWT (`info.source = "minecraft"`) + bestehende 1:1-Konversationen mit Ungelesen-Stand (max. 5 letzte ungelesene Nachrichten je DM) |
| POST | `/minecraft/chat/read` | Lesestand setzen (nutzt intern `DirectMessageService::markRead`, inkl. `read`-Event) |
| GET | `/minecraft/chat/players/{uuid}/conversations` | Konversationsliste neu laden |

- Voraussetzung: verknüpfter `GameAccount (game = 'minecraft', accountId = UUID)` und
  `UserPreferences.minecraftChatEnabled` (Default aktiv; Opt-out in der App).
- Es werden nur bestehende 1:1-Konversationen geliefert; Gruppenchats und neue DMs sind nicht Teil der Bridge.
- Das Plugin sendet Texte ausschließlich per WS-`publish` über den Publish-Proxy (Rate-Limit, Idempotenz via `clientId` und Persistenz bleiben unverändert).
- Der Token trägt `info` (für Presence: App zeigt „online in Minecraft“) und `meta` (`source: "minecraft"`). Bei `include_connection_meta: true` im Publish-Proxy erhält die API den Meta-Claim und persistiert `payload: {"source": "minecraft"}`, damit die App Nachrichten aus Minecraft kennzeichnen kann.
- Details, Fehlercodes und Plugin-Ablauf: [Minecraft-Readme](../minecraft/readme.md).

### Admin: Travel-Gruppenchats

| Methode | Pfad | Zweck |
|---|---|---|
| POST | `/admin/travel/trips/{id}/chat` | Gruppenchat für Reise erstellen (idempotent) |
| DELETE | `/admin/travel/trips/{id}/chat` | Gruppenchat für Reise löschen |
| PATCH | `/admin/travel/trips/{id}/chat` | Gruppenchat-Icon für Reise setzen/entfernen |
| POST | `/admin/travel/events/{id}/chat` | Gruppenchat für Event erstellen (idempotent) |
| DELETE | `/admin/travel/events/{id}/chat` | Gruppenchat für Event löschen |
| PATCH | `/admin/travel/events/{id}/chat` | Gruppenchat-Icon für Event setzen/entfernen |

**Verhalten:**
- Bei Erstellung wird `ChatConversation` mit `type=group` + Name = Reise-/Event-Name angelegt
- `TravelChat`-Eintrag verknüpft den Chat mit Reise oder Event
- `ChatParticipant` wird aus den aktuellen Reise-/Event-Teilnehmern gespiegelt (via `TravelRelation`/`EventRelation`)
- Idempotent: GET oder POST gibt den bestehenden Chat zurück
- Bei Löschung werden `TravelChat`, `ChatConversation` und assoziierte `ChatParticipant`/`DirectMessage` (inkl. `MessageReaction`) gelöscht (FK-Cascade). Dasselbe gilt beim Löschen der Reise bzw. des Events selbst.
- Automatischer Sync: `AdminController` ruft `syncTripMembers`/`syncEventMembers` bei Hinzufügen/Entfernen von Teilnehmern auf
- **Entfernte Teilnehmer werden automatisch vom Centrifugo-Channel abgemeldet** (`CentrifugoClient->unsubscribe`)

## Message-Flow

### Senden einer Nachricht

Der Text-Versand läuft vollständig über den Publish-Proxy (kein REST):

```
1. Client: sub.publish({ message: { clientId, type: "text", content, replyToMessageId? } })
2. Centrifugo ruft POST /centrifugo/publish
3. PHP-API: Participant-Check + Validierung (Content, Rate-Limit 20/min, Idempotenz via clientId, Reply-Ziel)
4. PHP-API: Persistenz in DirectMessage (seq wird automatisch zugewiesen)
5. PHP-API: Presence-Check → Empfänger im Channel? → suppressPush
6. PHP-API: Notification erstellen (in-App immer, Push nur wenn nicht online)
7. PHP-API: antwortet
   { "result": { "data": { "type": "message_created", "message": { ... } } } }
8. Centrifugo broadcastet das message_created-Event an alle Subscriber (inkl. Sender)
```

- Der Proxy-Broadcast ist die **einzige** Publikation: Der Server ruft `sendMessage(..., publishToCentrifugo: false)` auf, damit kein Doppel-Event entsteht.
- Nicht-ephemer (kein `skip_history`): Die Nachricht landet in der Centrifugo-History und wird bei Recovery nachgeliefert.
- Die REST-Response entfällt; der Sender erhält seine eigene Nachricht über das Broadcast-Event (Client upsertet per `id`).

### Senden mit Bild-Anhängen (REST)

Bilder laufen **nicht** über den Centrifugo-Publish-Proxy, weil der Publish-Payload sonst mehrere MB Base64 durch den WS-Kanal und die Centrifugo-History wandern würde. Stattdessen:

```
1. Client: POST /chat/conversations/{id}/messages
   { clientId?, content?, replyToMessageId?, attachments: [{ kind: "image", image: "<base64>" }] }
2. PHP-API: Participant-Check, Content-/Bild-Validierung, Rate-Limit
3. PHP-API: Idempotenz (clientId) + Hash-Dedupe (gleiches Anhang-Set im selben Chat/Sender/10 Min)
4. PHP-API: Transaktion: DirectMessage + DirectMessageAttachment(s) anlegen
5. PHP-API: conversation.updatedAt, message_created broadcasten (Anhänge nur als Vorschau)
6. PHP-API: Notifications an die übrigen Teilnehmer
7. Response: 201 mit vollem DirectMessage (Anhänge in voller Qualität) bzw. 200 bei Retry
```

- Die Antwort ist das formatierte `DirectMessage`-Objekt; der Client upsertet per `id`, das Broadcast-Event liefert dieselbe Nachricht mit Vorschau-Anhängen.
- `content` darf bei vorhandenen Anhängen leer sein (Bild ohne Bildunterschrift).
- Für `replyToMessageId` gelten dieselben Regeln wie im Proxy-Pfad (`reply_not_found`).
- Ein reiner Text-Versand über diesen Endpoint ist erlaubt (REST-Fallback), aber nicht der Normalfall.
- **Server-Limits:** Bis zu 5 × 1 MB Base64 ergeben Request-Bodies bis ~7 MB. `post_max_size` (PHP) und `client_max_body_size` (Webserver) müssen das zulassen (Richtwert ≥ 8 MB).

### Empfangen von Nachrichten

```
1. Client verbindet via WebSocket zu chat.sinclear.de
2. Client erhält Connection-JWT via GET /chat/centrifugo/token
3. Client abonniert Channel chat:{conversationId}
4. Centrifugo ruft POST /centrifugo/subscribe (PHP prüft ChatParticipant)
5. Client empfängt Echtzeit-Events (message_created, message_edited, message_deleted, read, reaction_updated)
```

## Nachrichten via Publish-Proxy

```
1. Client sendet via Centrifugo WS publish
   Channel: chat:{conversationId}
   Data: { "message": { "clientId": "...", "type": "text", "content": "...", "replyToMessageId": "<uuid|null>" } }
   Bei aktivem `include_connection_meta` hängt Centrifugo den `meta`-Claim der Verbindung an den Proxy-Request (`{"meta": {"source": "minecraft"}}`).
2. Centrifugo ruft POST /centrifugo/publish
3. PHP-API: Participant-Check + Rate-Limit (20/min) + Persistenz + Notifications
   Bei `meta.source == "minecraft"` persistiert die API `payload: {"source": "minecraft"}` (nur Whitelistwert; Client-Payload bleibt abgelehnt)
4. PHP-API: antwortet { "result": { "data": { "type": "message_created", "message": { ... } } } }
5. Centrifugo broadcastet an alle Subscriber (inkl. Sender)
```

**Rate-Limit:** 20 Nachrichten pro Minute pro Nutzer (Key: `chat_send:{userId}`).

**Idempotenz:** `clientId` (UNIQUE `(senderId, clientId)`); ein Retry liefert die bestehende Nachricht erneut als `message_created` (Client upsertet per `id`).

**Antwort-Ziel:** Ist `replyToMessageId` gesetzt, muss die Nachricht existieren und zur Konversation gehören, sonst `400 reply_not_found`.

**Fehler:** `content_required`, `content_too_long`, `invalid_type`, `invalid_payload`, `reply_not_found` → HTTP 400; Nicht-Teilnehmer → 403; Rate-Limit → 429.

**Bild-Anhänge:** Der Proxy akzeptiert **keine** `attachments` (→ `400 invalid_payload`). Nachrichten mit Bildern müssen über `POST /chat/conversations/{id}/messages` gesendet werden; dieser Endpoint persistiert und broadcastet selbst.

**Unbekanntes Payload:** Ein `data`-Objekt ohne `message`, `reaction` und ohne `typing` wird mit `400 invalid_publish` abgelehnt (nicht als Typing fehlinterpretiert).

**Proxy-Timeout:** Der Publish-Proxy-Timeout ist auf **10s** gesetzt (Centrifugo `channel.proxy.publish.timeout`), da der Sendepfad DB-Write + Presence + synchrone Push-Sends umfasst (Default 1s reicht nicht).

## Typing via Publish-Proxy

```
1. Client sendet Typing-Event via Centrifugo WS publish
   Channel: chat:{conversationId}
   Data: { "typing": true }
2. Centrifugo ruft POST /centrifugo/publish
3. PHP-API: Validiert Participant + Rate-Limit (30/min)
4. PHP-API: Sanitized Response → Centrifugo broadcastet an andere Clients
```

**Rate-Limit:** 30 Typing-Events pro Minute pro Nutzer (Key: `chat_typing:{userId}`).

**Validierung:** Nur `typing: bool` wird akzeptiert (sanitized). Anderes `data` wird ignoriert.

**History:** Die Proxy-Antwort setzt `skip_history: true` – Typing-Events sind ephemer und werden nicht in der Channel-History gespeichert (kein Replay als „verpasste“ Nachricht bei Recovery).

**Channel-Validierung:** `parseConversationId` prüft Kanal gegen Regex `^chat:([A-Za-z0-9_-]+)$` → `400 invalid_channel` bei Nichteinhaltung.

## Reaktionen

Reaktionen laufen – wie Typing – vollständig über den **Publish-Proxy**, nicht über REST. Es gibt bewusst keinen REST-Endpoint: Der Client entscheidet lokal, ob er eine Reaktion hinzufügt oder entfernt, und persistiert+routet sie über die bestehende WS-Verbindung.

```
1. Client sendet via Centrifugo WS publish
   Channel: chat:{conversationId}
   Data: { "reaction": { "messageId": "<uuid>", "emoji": "👍", "add": true } }
2. Centrifugo ruft POST /centrifugo/publish
3. PHP-API: Participant-Check + Rate-Limit (60/min) + Persistenz (MessageReaction)
4. PHP-API: berechnet die aktualisierte Summary und antwortet
   { "result": { "data": { "type": "reaction_updated", "messageId": "...", "reactions": [ ... ] },
                 "skip_history": true } }
5. Centrifugo broadcastet die Summary an alle Subscriber (inkl. Sender)
```

- **Explizites `add`** statt „toggle": Wiederholte Zustellung (Proxy-Retry) ist damit idempotent (Add = `INSERT … ON DUPLICATE KEY UPDATE`, Remove = `DELETE`).
- **Rate-Limit:** 60 Reaktionen pro Minute pro Nutzer (Key: `chat_reaction:{userId}`).
- **Fehler:** `invalid_emoji` (nicht in Allowlist), `message_not_found` (unbekannt oder falsche Konversation), `message_deleted` → HTTP 400; Nicht-Teilnehmer → 403.
- **Ephemer:** `skip_history: true`. Bei Reconnect lädt der Client den Verlauf per REST neu; die Reaktionen sind dort in der Nachricht eingebettet.
- **Gelöschte Nachrichten** liefern `reactions: []`; beim Löschen werden die Reaktionszeilen entfernt.
- **Allowlist (normalisiert, ohne Variation Selectors):** 👍 ❤ 😂 😮 😢 🎉 🔥 👏.
  Clients senden dasselbe Set; `❤️` und `❤` werden serverseitig auf `❤` normalisiert.
- **Aggregation:** `reactions` ist nach Emoji gruppiert (`{emoji, count, users:[{id,displayName,avatar}]}`),
  sortiert nach `count` absteigend. Gruppenchats zeigen so mehrere Reagierende.
- **Persistenz:** Tabelle `MessageReaction`; die Summary wird in `DirectMessageService::formatMessage()`
  in jede Nachricht eingebettet (Batch-Load in `getMessages`, kein N+1).

## Antworten

Eine Antwort ist eine normale Nachricht mit `replyToMessageId`. Das Zitat wird
serverseitig in `DirectMessageService::formatMessage()` als `replyTo` eingebettet
(analog `reactions`) und reitet dadurch im `message_created`-Event mit – kein
zusätzlicher Endpoint, kein eigener Event-Typ.

```
1. Client: sub.publish({ message: { clientId, content, replyToMessageId: "<parent-uuid>" } })
2. Centrifugo → POST /centrifugo/publish → PHP: Persistenz + Embed
3. PHP antwortet { result: { data: { type: "message_created",
      message: { ..., replyToMessageId, replyTo: { id, seq, senderId, sender, type, content, deleted } } } } }
4. Centrifugo broadcastet an alle Subscriber
```

- **Zitat-Kürzung:** `replyTo.content` wird auf `REPLY_PREVIEW_LENGTH = 150` Zeichen gekürzt (`…`). Der Client begrenzt zusätzlich auf zwei Zeilen.
- **Gelöschte Elternnachricht (soft):** `replyTo.deleted = true`, `content = ''`; der Client zeigt einen Platzhalter. Beim Löschen werden die Reaktionen der Elternnachricht entfernt, der Verweis der Antworten bleibt.
- **Hart gelöschte Elternnachricht (90-Tage-Cron):** Self-FK `ON DELETE SET NULL` → `replyToMessageId`/`replyTo` werden `null`; die Antwort bleibt bestehen.
- **Live-Aktualisierung:** Wird die Elternnachricht bearbeitet oder gelöscht, ziehen Clients bereits angezeigte Zitate beim `message_edited`/`message_deleted`-Event inline mit (Client-seitig, kein API-Change).
- **Sprung zur Nachricht:** Der Client lädt bei Bedarf älteren Verlauf per `before`-Cursor nach und scrollt zur Elternnachricht (`replyTo.seq`).
- **Validierung:** `replyToMessageId` muss existieren und zur selben Konversation gehören (`reply_not_found`), sonst HTTP 400.

## Antworten auf Stories

Eine Antwort referenziert entweder eine bestehende Chat-Nachricht über
`replyToMessageId` oder eine fremde, aktive Story (`expiresAt > now`) als
Textnachricht **oder einzelner Sticker** mit `replyToStoryId` im **1:1-Chat mit
dem Story-Autor** (Text über Centrifugo-Publish-Proxy oder REST-Fallback,
Sticker über `POST /chat/conversations/{id}/messages`).

- **Datenmodell:** `DirectMessage.replyToStoryId` (`FK → Story.id ON DELETE SET NULL`)
  plus Marker `DirectMessage.isStoryReply`. So kann der Chat auch nach Ablauf
  (> 7 Tage) oder Löschen der Story weiterhin *„Story nicht mehr verfügbar“*
  anzeigen (`replyToStory.available = false`).
- **Ausschlüsse & Fehlercodes (HTTP 400):**
  - `replyToMessageId` und `replyToStoryId` gleichzeitig → `invalid_reply_target`
  - `replyToStoryId` zusammen mit Bild-Anhängen (`kind: image`, REST) → `invalid_payload` (mit `kind: sticker` erlaubt)
  - Gruppenchat, eigene Story oder anderer 1:1-Partner → `reply_story_invalid`
  - Unbekannte oder gelöschte Story → `reply_story_not_found`
  - Abgelaufene Story (`expiresAt <= now`) → `reply_story_expired`
- **Vorschau:** `replyToStory.thumbnail` nutzt `MediaService::thumbnail(..., persistFull: false)`
  (wenige KB, sicher für Centrifugo-Broadcasts); `caption` wird auf
  `REPLY_PREVIEW_LENGTH = 150` Zeichen gekürzt.
- **Konversationsliste:** `lastMessage` zeigt normal den Antworttext.
- **Notification:** Weiterhin Typ `direct_message` mit angepasstem Body
  `"{Absender} hat auf deine Story geantwortet: {Vorschau}"`.
- **Löschen:** Wird die Story gelöscht, setzen `StoryRepository::delete()` und
  `CleanupExpiredStoriesTask` `replyToStoryId` explizit auf `NULL` (FK als
  Sicherheitsnetz); `isStoryReply` bleibt erhalten. Wird die Chat-Nachricht
  selbst soft-gelöscht, werden beide Felder geleert.

## Bild-Anhänge

Eine Nachricht kann optional bis zu **5 Bilder** enthalten. Die Anhänge liegen in
`DirectMessageAttachment` (eigene Zeile pro Bild, nach `position` sortiert) und
werden mit `type = image` gespeichert. Der Text in `DirectMessage.content` ist
dann die optionale Bildunterschrift.

### Upload und Limits

| Regel | Wert |
|---|---|
| Max. Anhänge pro Nachricht | 5 (`MAX_ATTACHMENTS`) |
| Max. dekodierte Bildgröße | 1 MB (`ATTACHMENT_MAX_SIZE`) |
| Max. Dimension | 2000 × 2000 px (`ATTACHMENT_MAX_DIMENSION`) |
| Formate | JPEG, PNG, WebP |
| Eingabe | rohes Base64 (ohne `data:`-Präfix) |

Die Validierung nutzt `ImageService::validateWithMetadata()` (gleiche Grenzen wie
bei Stories) und liefert direkt MIME-Typ, Breite, Höhe, dekodierte Größe und
`contentHash` (SHA-256 der dekodierten Bytes). Eine serverseitige Re-Encodierung
findet nicht statt; das Original bleibt erhalten.

Fehlercodes (HTTP 400): `too_many_attachments`, `invalid_attachment`,
`invalid_attachment_type`, `invalid_sticker`, `sticker_not_editable`,
`invalid_image`, `invalid_image_encoding`, `invalid_image_format`,
`unsupported_image_format`, `image_too_large`, `image_dimensions_too_large`,
`image_missing_alpha`, `animated_image_not_supported` (HTTP 503:
`image_validation_unavailable`). `content_required` gilt nur, wenn weder Text
noch Anhang vorhanden ist.

## Sticker

Sticker werden über denselben Endpunkt `POST /chat/conversations/{id}/messages`
mit `attachments: [{ "kind": "sticker", "image": "<base64>" }]` versendet und
mit `DirectMessage.type = sticker` sowie `DirectMessageAttachment.kind = sticker`
gespeichert. Es existiert **keine** serverseitige Sticker-Bibliothekstabelle.

| Regel | Wert |
|---|---|
| Max. Anhänge pro Sticker-Nachricht | genau 1 (nicht mit `image` mischbar) |
| Zusätzlicher Text (`content`) | verboten (`invalid_sticker`) |
| Bearbeiten (`PATCH /chat/messages/{id}`) | verboten (`sticker_not_editable`) |
| Max. dekodierte Größe | 200 KB (`STICKER_MAX_SIZE`) |
| Max. Dimension | 1000 × 1000 px (`STICKER_MAX_DIMENSION`) |
| Erlaubte Formate | statisches PNG oder WebP (kein JPEG, kein GIF, kein APNG/animiertes WebP) |
| Transparenz-Prüfung | mind. 1 Pixel mit Alpha < 255 (`ImageService::validateStickerWithMetadata()`) |
| Story-Replies | erlaubt (1:1-Chat mit dem Autor einer aktiven Story) |
| Vorschau / Low-Data | `MediaService::thumbnail(..., preserveAlpha: true)` (WebP, Fallback PNG) |
| Löschen / Retention | wie alle Chat-Nachrichten (90 Tage via `CleanupOldDirectMessagesTask`, FK-Cascade) |

Notification-Text: `"{Absender} hat dir einen Sticker geschickt."` bzw. bei
Story-Antwort `"{Absender} hat mit einem Sticker auf deine Story geantwortet."`.

### Bildqualität (Low-Data und volle Qualität)

- **Standard (REST-Verlauf, Sende-Response):** Original-Base64 pro Anhang.
- **Low-Data opt-in:** `X-Media-Quality: low`, `Save-Data: on` oder `?media=low`
  liefert stattdessen ein Vorschau-Data-URI
  (`data:image/webp;preview=1;hash=<hash>;base64,...`) – dieselbe Mechanik wie
  bei allen anderen Bildfeldern (`MediaQualityMiddleware`).
- **Echtzeit-Events:** `message_created`/`message_edited` enthalten Anhänge
  **immer nur als Vorschau** (oder `image: null`, wenn kein Thumbnail erzeugt
  werden konnte). So bleiben die Centrifugo-Events und die History klein.
- **Volle Qualität nachladen:** `GET /chat/attachments/{id}/full` liefert das
  Original (`image`, `mimeType`, `width`, `height`) nach Teilnehmer-Check.
  Antwort ist dauerhaft privat cachebar (`Cache-Control: private,
  max-age=31536000, immutable`).
- Chat-Anhänge werden **nicht** im globalen Media-Cache als `.full` abgelegt und
  sind damit nicht über `/media/{hash}` abrufbar; das Original liegt in der DB
  und wird ausschließlich über den Chat-Endpoint ausgeliefert.

### Retry-Dedupe (Bilder)

Zwei Schutzschichten verhindern doppelte Bildnachrichten bei schlechtem Netz:

1. **`clientId`-Idempotenz** (wie bei Text): Retry mit derselben `clientId`
   liefert die bestehende Nachricht (200).
2. **Hash-Dedupe:** Ein identisches Anhang-Set – gleiche `contentHash`-Liste in
   gleicher `position`-Reihenfolge – desselben Senders im **selben Chat**
   innerhalb von **10 Minuten** gilt als Retry und liefert die bestehende
   Nachricht (200). Es entstehen **kein** zweiter Broadcast und **keine** zweite
   Notification.

Abgrenzung:

| Fall | Ergebnis |
|---|---|
| Gleiches Bild in einem **anderen Chat** | neue Nachricht (erlaubt) |
| Gleiches Bild von einem **anderen Sender** im selben Chat | neue Nachricht |
| Gleiche Bilder in **anderer Reihenfolge** | neue Nachricht |
| Nur teilweise überlappende Bild-Sets | neue Nachricht |
| Gleiches Bild nach Ablauf der 10 Minuten | neue Nachricht (bewusster Re-Send) |
| Vorgängernachricht soft-gelöscht | neue Nachricht |

Die Prüfung läuft in einer Transaktion und serialisiert über
`ChatParticipant … FOR UPDATE` nur die Sends **dieses Senders in diesem Chat**
(nicht den ganzen Gruppenchat). Bildunterschrift und `replyToMessageId` sind
bewusst **nicht** Teil des Match-Kriteriums: Ein Retry mit abweichendem Text
zählt ebenfalls als Duplikat.

### Löschen und Bearbeiten

- **Soft-Delete** entfernt die Anhangzeilen in derselben Transaktion und leert
  `content`/`payload`; `message_created`-Empfänger sehen den Platzhalter.
- **Admin-Hard-Delete** und der 90-Tage-Cron entfernen die Anhänge per
  FK-Cascade.
- **Bearbeiten** ändert nur die Bildunterschrift; Anhänge sind unveränderlich.
  Ein leerer Text ist bei vorhandenen Anhängen erlaubt.

## Echtzeit-Events

Clients empfangen folgende Events über den Centrifugo-Channel `chat:<conversationId>`:

### `message_created`

Neue Nachricht (auch Antworten). Enthält das vollständige `DirectMessage`-Objekt
(inkl. `replyToMessageId`/`replyTo` und `attachments`). Dieser Event wird über den Publish-Proxy
ausgeliefert (siehe [Nachrichten via Publish-Proxy](#nachrichten-via-publish-proxy)).

> **Bild-Anhänge im Event:** `attachments[].image` enthält unabhängig vom Request
> nur ein Vorschau-Data-URI (`...;preview=1;...`); das Original lädt der Client
> über `GET /chat/attachments/{id}/full`. Das hält Broadcast und History klein.

```json
{
  "type": "message_created",
  "message": {
    "id": "uuid", "seq": 42, "conversationId": "uuid",
    "senderId": "uuid", "sender": {"id": "...", "displayName": "...", "avatar": "..."},
    "type": "text", "content": "Hallo!", "payload": null,
    "clientId": "...", "replyToMessageId": null, "replyTo": null,
    "editedAt": null, "deleted": false, "createdAt": "2026-..."
  }
}
```

### `message_edited`

Nachricht wurde bearbeitet. Enthält das aktualisierte `DirectMessage`-Objekt.

```json
{
  "type": "message_edited",
  "message": { "... DirectMessage ..." }
}
```

### `message_deleted`

Nachricht wurde gelöscht.

```json
{
  "type": "message_deleted",
  "messageId": "uuid",
  "seq": 42
}
```

### `read`

Lesestand-Update eines Teilnehmers. Wird mit `skip_history: true` publiziert (ephemer, kein Replay bei Recovery).

```json
{
  "type": "read",
  "seq": 42,
  "lastReadSeq": 42,
  "userId": "uuid"
}
```

### `reaction_updated`

Eine Reaktion wurde hinzugefügt oder entfernt. Enthält die vollständige, neu
aggregierte Reaktions-Summary der betroffenen Nachricht. Wird mit
`skip_history: true` publiziert (ephemer; REST-Verlauf ist maßgeblich).

```json
{
  "type": "reaction_updated",
  "messageId": "uuid",
  "reactions": [
    {
      "emoji": "👍",
      "count": 2,
      "users": [
        {"id": "uuid-1", "displayName": "Alice", "avatar": "https://..."},
        {"id": "uuid-2", "displayName": "Bob", "avatar": null}
      ]
    }
  ]
}
```

## Presence / Recovery / History

### Presence (Push-Suppression)

- Centrifugo liefert Presence **nach Client-ID** verschlüsselt: `{"<clientId>": {"client": "<clientId>", "user": "<userId>"}}`.
- `CentrifugoClient::presence("chat:<convId>")` **normalisiert** das auf User-IDs (dedupliziert, mehrere Verbindungen eines Nutzers → ein Eintrag): `{"<userId>": {"client": "...", "user": "<userId>"}}`.
- `array_keys($presence)` ergibt damit die online User-IDs → Vergleich gegen `ChatParticipant.userId` funktioniert.
- Empfänger im Channel → `suppressPush=true` (kein Push, aber In-App-Notification)
- Bei Centrifugo-Fehler → `presence()` gibt `[]` zurück → `suppressPush=false` (Fallback: Push senden)
- **Keine Personal-Channels** nötig

### Recovery

- Centrifugo `force_recovery: true` → Clients erhalten verpasste Nachrichten bei Reconnect
- `history_size: 100`, `history_ttl: "600s"` → letzte 100 Nachrichten für 10 Minuten gespeichert
- Das Minecraft-Plugin nutzt dieselbe Recovery (`epoch`/`offset` je Konversation) und trennt die Verbindung bei AFK, Leave oder `/dm toggle`, damit App-Push wieder greifen kann (siehe [Minecraft-Bridge](#minecraft-bridge-minecraft_chat_key))

### History

- REST-Endpoint `GET /chat/conversations/{id}/messages?before=<seq>&limit=50` für historische Nachrichten
- Cursor-basierte Pagination (nach `seq`)
- `lastSeenAt` wird bei jedem Abruf von Nachrichten aktualisiert

## Push-Unterdrückung (neue Semantik)

| Altes Verhalten | Neues Verhalten |
|---|---|
| `ChatPresence.activeUntil` prüft App-weit aktiv | `CentrifugoClient->presence()` prüft Chat geöffnet |
| Polling-basiert (5s Intervall) | WebSocket-basiert (sofortige Erkennung) |
| `ChatPresence`-Tabelle | Centrifugo Presence API |

**Begründung:** Conversation-Presence ist präziser – ein Nutzer kann die App im Hintergrund haben, aber den Chat nicht offen. In diesem Fall soll ein Push gesendet werden.

**Vollständiger Flow:**
1. `presence("chat:<convId>")` gibt assoziatives Array `{userId => {...}}` zurück
2. `array_keys($presence)` ergibt die Online-User-IDs
3. Für jeden Nicht-Sender-Teilnehmer: `suppressPush = in_array(userId, onlineUserIds)`
4. `NotificationService->create(..., suppressPush)` erstellt In-App-Record immer, sendet Push nur wenn `suppressPush=false`

## Graceful Degradation

- **CENTRIFUGO_ENABLED=false** → Alle Centrifugo-Calls sind No-ops (keine Fehler, kein Publish, `presence()` gibt `[]` zurück)
- **Fehler:** Niemals fatal – nur loggen, Chat funktioniert via REST weiter
- **Timeout:** `CENTRIFUGO_TIMEOUT` (~2s) für alle Server-API-Calls
- **Fallback bei Presence-Fehler:** Push senden (sicherer als nicht senden)
- **CentrifugoClient** fängt `GuzzleException` ab, loggt Warning, gibt `[]` zurück
- **ChatEventPublisher** fängt `\Throwable` ab, loggt Warning, wirft nie

## Lesestatus (Read Receipts)

- Pro Teilnehmer wird `lastReadSeq` geführt. Der Sender sieht „gelesen", sobald `otherLastReadSeq >= msg.seq`.
- `POST /chat/conversations/{id}/read` setzt den eigenen Lesestand; das `seq` wird serverseitig auf das Maximum der Konversation begrenzt (`GREATEST(lastReadSeq, newSeq)`).
- Read-Event wird via Centrifugo an andere Clients gepublished (`read`-Event mit `seq`, `lastReadSeq`, `userId`).

## Idempotenz

- `POST …/messages` mit `clientId`: **UNIQUE-Constraint** `(senderId, clientId)` + serverseitiger Lookup innerhalb derselben Konversation verhindern Duplikate bei Retry (auch unter parallelen Requests). Ein wiederverwendetes `clientId` in einer anderen Konversation wird als neuer Sendeversuch behandelt.
- **Bild-Dedupe:** Zusätzlich gilt ein identisches Anhang-Set (gleiche `contentHash`-Liste in gleicher Reihenfolge) desselben Senders im selben Chat innerhalb von 10 Minuten als Retry (siehe [Retry-Dedupe](#retry-dedupe-bilder)).
- **Concurrent-Duplikate:** Bei PDO-Exception `23000` (Unique-Verletzung) wird das existierende Objekt zurückgegeben.

## Nachrichten-Aktionen

- **Bearbeiten**: Nur eigener Sender, innerhalb 10 Minuten (`EDIT_WINDOW_SECONDS = 600`). Setzt `editedAt` und published `message_edited`-Event via Centrifugo.
- **Löschen für alle**: Nur Sender. `deletedAt` gesetzt, `content`/`payload` geleert. Empfänger sieht Platzhalter. Published `message_deleted`-Event via Centrifugo. Idempotent (bereits gelöschte Nachricht → kein Fehler).
- **Gelesen**: `lastReadSeq` pro Teilnehmer. Sender sieht "gelesen" wenn `empfänger.lastReadSeq >= msg.seq`. Published `read`-Event via Centrifugo.

## Validierung und Limits

| Regel | Detail |
|---|---|
| Content | Nicht-leer, max. 2000 Zeichen (`MAX_CONTENT_LENGTH`); bei Bildnachrichten darf er leer sein |
| Type | Nur `text` erlaubt (`VALID_TYPES = ['text']`); Bildnachrichten erhalten serverseitig `type = image` |
| Payload | Client-seitig bei `type: text` abgelehnt (`invalid_payload`); die API setzt `{"source": "minecraft"}` nur aus dem Connection-Meta-Claim der Minecraft-Bridge |
| Anhänge | max. 5 pro Nachricht, `kind` aktuell nur `image` (`MAX_ATTACHMENTS`) |
| Anhang-Bild | max. 1 MB dekodiert, max. 2000 × 2000 px, JPEG/PNG/WebP |
| Bild-Dedupe | Gleiches Anhang-Set (Hash-Liste) + Sender + Chat innerhalb 10 Min → bestehende Nachricht (200) |
| Rate-Limit Senden | 20 Nachrichten/Minute pro Nutzer (Key: `chat_send:{userId}`) |
| Rate-Limit Typing | 30 Events/Minute pro Nutzer (Key: `chat_typing:{userId}`) |
| Rate-Limit Reaktion | 60 Events/Minute pro Nutzer (Key: `chat_reaction:{userId}`) |
| Emoji | Nur Allowlist (normalisiert), sonst `invalid_emoji` |
| Reaktion auf gelöschte Nachricht | Abgelehnt (`message_deleted`) |
| Antwort-Ziel | `replyToMessageId` muss in derselben Konversation existieren, sonst `reply_not_found` |
| Zitat-Kürzung | `REPLY_PREVIEW_LENGTH = 150` Zeichen (`…`) |
| Edit-Fenster | 10 Minuten nach `createdAt` (UTC) |
| Delete | Kein Zeitfenster, idempotent |
| Idempotenz | `clientId` → UNIQUE `(senderId, clientId)` |
| read `seq` | Clamped auf `min(max(seq, 0), maxSeq)` |

**Antwort bei Überschreitung:** `429 rate_limit_exceeded`

## Notifications

- Typ `direct_message` in `NotificationService::CONTENT_TEMPLATES`
- **Titel**: `Neue Nachricht` (API-generiert)
- **Body**: `"{Absender}: {Vorschau}"` (Vorschau auf 160 Zeichen gekürzt; bei leerem Content: `"{Absender} hat dir eine Nachricht geschickt."`)
- **Story-Antworten**: `"{Absender} hat auf deine Story geantwortet: {Vorschau}"`
- **Bildnachrichten ohne Text**: `"{Absender} hat dir ein Bild geschickt."` bzw. `"{Absender} hat dir {n} Bilder geschickt."`
- **Bündelung**: Eine Notification pro Konversation (`dedupeKey = "chat:<conversationId>"`)
- Coalesced Upsert: Existierende ungelesene Notification wird aktualisiert statt neu anzulegen
- Denylist-Präferenz: `direct_message` mit `customData.userIds` (wie `story_post`)
- **Push-Unterdrückung**: Empfänger im Centrifugo-Channel → kein Push (aber In-App-Listeneintrag)
- **Gruppenchats**: Alle Nicht-Sender-Teilnehmer erhalten eine Notification (kein Unterschied zu 1:1)

## Moderation

Chat-Nachrichten können über das allgemeine Moderations-System gemeldet bzw.
zur Löschung beantragt werden:

- `objectType`: `chat_message`
- `objectId`: `DirectMessage.id`
- Eigentümer: `DirectMessage.senderId`

Damit gelten die allgemeinen Regeln: eigene Nachrichten können nicht gemeldet
werden (`cannot_report_own`), fremde Nachrichten können nicht zur Löschung
beantragt werden (`cannot_request_deletion_foreign`). `other` ist für eigene
und fremde Nachrichten erlaubt.

Gelöschte Nachrichten (`deletedAt` gesetzt) sowie unbekannte IDs werden wie
nicht existierende Nachrichten behandelt (`object_not_found`, 404). Nach 90
Tagen löscht der `CleanupOldDirectMessagesTask` Nachrichten hart; offene
Moderations-Anfragen auf solche IDs bleiben bestehen und werden im
Admin-Detail tolerant als „Nachricht gelöscht oder nicht mehr verfügbar“
angezeigt. Beim Soft- und Hard-Delete werden die zugehörigen
`DirectMessageAttachment`-Zeilen mitentfernt.

Details siehe `docs/moderation-requests/readme.md`.

## Cron

- `CleanupOldDirectMessagesTask`: Löscht Nachrichten älter als 90 Tage (gebatcht, LIMIT 1000); Anhänge entfernt die FK-Cascade
- Räumt verwaiste Konversationen auf (keine Nachrichten, älter als 1 Tag)
- Intervall: 24 Stunden
- *Entfernt: ChatEvent, ChatPresence, ChatTyping Cleanup (Tabellen per Migration `20260916120000_drop_chat_realtime_tables.sql` gelöscht)*

## Gruppenchat-Synchronisation

Bei Reisen und Events wird `ChatParticipant` automatisch mit den aktuellen Mitgliedern synchronisiert:

1. **Reise:** `syncTripMembers` liest `TravelRelation`, spiegelt nach `ChatParticipant`
2. **Event:** `syncEventMembers` liest `EventRelation`, spiegelt nach `ChatParticipant`
3. **Entfernte Teilnehmer** werden aus `ChatParticipant` gelöscht **und** vom Centrifugo-Channel abgemeldet (`CentrifugoClient->unsubscribe("chat:<convId>", userId)`)

*Hinweis: Centrifugo hat keinen Unsubscribe-Hook – die API muss aktiv abmelden.*

## Migration (Datenbank)

Neu für Bild-Anhänge: `database/migrations/20261208090000_create_direct_message_attachment.sql`
legt `DirectMessageAttachment` an (FK auf `DirectMessage`, CASCADE) und ergänzt
den Index `DirectMessage (conversationId, senderId, createdAt)` für die
Hash-Dedupe-Suche.

Die Migration `20260916120000_drop_chat_realtime_tables.sql` löscht:

**Realtime-Tabellen (durch Centrifugo ersetzt):**
- `ChatEvent`, `ChatTyping`, `ChatPresence`

**Legacy-Tabellen (nicht mehr im Code referenziert):**
- `ChatRoomMembers`, `ChatRooms`, `ChatMessages`, `ChatReadReceipt`, `DirectChat`, `UserPresence`, `SseEvent`

**Legacy DB-Event:**
- `cleanup_messages`

*Unread-Counts laufen über `DirectMessage.seq` + `ChatParticipant.lastReadSeq`.*

## Env-Vars

| Variable | Beschreibung | Standard |
|---|---|---|
| `CENTRIFUGO_API_URL` | Centrifugo Server API URL | – |
| `CENTRIFUGO_API_KEY` | API-Key für Server-API | – |
| `CENTRIFUGO_HMAC_SECRET` | Secret für Connection-JWTs (HS256) | – |
| `CENTRIFUGO_TOKEN_TTL` | JWT-Gültigkeitsdauer (Sekunden) | 900 |
| `CENTRIFUGO_WS_URL` | WebSocket-URL für Clients | – |
| `CENTRIFUGO_TIMEOUT` | Timeout für Server-API-Calls (Sekunden) | 2 |
| `CENTRIFUGO_ENABLED` | Aktivieren/Deaktivieren | false |
| `CENTRIFUGO_ISSUER` | JWT-Issuer | sinclear-api |
| `CENTRIFUGO_AUDIENCE` | JWT-Audience | centrifugo |
| `CENTRIFUGO_PROXY_KEY` | Shared Secret für Proxy-Endpoints | – |

## Deep-Links zu Centrifugo-Docs

- [Channels/Namespaces](https://centrifugal.dev/docs/server/channels)
- [Channel Token Auth](https://centrifugal.dev/docs/server/channel_token_auth)
- [Proxy](https://centrifugal.dev/docs/server/proxy)
- [Server API](https://centrifugal.dev/docs/server/server_api)
- [Authentication](https://centrifugal.dev/docs/server/authentication)
- [Design/Idiomatic Usage](https://centrifugal.dev/docs/getting-started/design)
- [Client API/SDK](https://centrifugal.dev/docs/transports/client_api)

## Flutter-SDK Referenz

- **Paket:** `centrifuge` 0.20.1 (pub.dev)
- **Token-Refresh:** via `getToken` Callback → `GET /chat/centrifugo/token`
- **Subscription:** `Subscription` auf `chat:<conversationId>`
- **Nachrichten/Antworten:** Client-seitiges Publish mit `{ message: { clientId, type, content, replyToMessageId? } }`
- **Bild-Anhänge:** `POST /chat/conversations/{id}/messages` mit `{ clientId?, content?, replyToMessageId?, attachments: [{ kind: "image", image: "<base64>" }] }`; die Antwort (201/200) enthält das volle `DirectMessage`-Objekt.
- **Bildqualität:** Vorschau-Data-URIs aus Events sind direkt anzeigbar; für volle Qualität `GET /chat/attachments/{id}/full` aufrufen (nicht bei `preview=1` erneut Low-Data anfordern).
- **Typing:** Client-seitiges Publish mit `{ typing: bool }`
- **Reaktionen:** Client-seitiges Publish mit `{ reaction: { messageId, emoji, add } }`
