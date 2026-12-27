# Notifications API

> **Wichtige Datenschutzregel zu Google FCM:** Nutzer von Google Firebase Cloud Messaging (FCM) erhalten über Google-Server **niemals** personalisierte Inhalte (keine Namen, keine Titel/Texte, keine Chatnachrichten, keine Relationsdaten). FCM überträgt ausschließlich ein anonymes Data-Only Wake-up-Signal (`wakeup = "1"`, `notificationId`), das die Android-App weckt, damit sie den eigentlichen Inhalt direkt und verschlüsselt von der Sinclear-API abruft. Vollständige Push-Payloads mit Inhalt werden ausschließlich über die datenschutzfreundlichen Kanäle **Web Push (VAPID, Ende-zu-Ende-verschlüsselt)** und **UnifiedPush** (sowie beim direkten API-Polling) übertragen.

Benachrichtigungs-System für Sinclear Beyond. Ermöglicht In-App-Benachrichtigungen via Polling sowie Push-Benachrichtigungen via Web Push (VAPID), UnifiedPush und anonymem FCM-Wakeup.

> **Nicht konfigurierbarer Typ:** `announcement` (Admin-Ankündigungen) wird immer zugestellt und ist deshalb nicht in `KNOWN_TYPES` enthalten. Nutzer können diesen Typ nicht deaktivieren. Details siehe [types.md](./types.md).

## Endpunkte

### Ungelesene Benachrichtigungen abrufen

```
GET /notifications
```

Gibt alle ungelesenen Benachrichtigungen des eingeloggten Nutzers zurück (max. 50).

**Authentifizierung:** Erforderlich (Bearer Token)

**Query-Parameter:**
| Parameter | Typ | Beschreibung |
|-----------|-----|-------------|
| `since` | string | Optional. Zeitstempel `YYYY-MM-DD HH:MM:SS`. Nur Benachrichtigungen nach diesem Zeitpunkt. |

**Response 200:**
```json
{
  "notifications": [
    {
      "id": "01923456-7890-7abc-def0-123456789012",
      "userId": "user-id",
      "type": "forum_reply",
      "title": "Neue Antwort auf deinen Kommentar",
      "text": "Jemand hat auf deinen Kommentar geantwortet.",
      "data": [
        { "relation": "reply_author", "object": "User", "identifier": "user-reply" },
        { "relation": "comment_author", "object": "User", "identifier": "user-comment" },
        { "relation": "post_author", "object": "User", "identifier": "user-post" },
        { "relation": "parent_comment", "object": "ForumPostComment", "identifier": "comment-id" },
        { "relation": "parent_post", "object": "ForumPost", "identifier": "post-id" },
        { "relation": "parent_forum", "object": "Forum", "identifier": "forum-id" }
      ],
      "isRead": false,
      "createdAt": "2026-08-10 14:30:00"
    }
  ]
}
```

Die API liefert auf Benachrichtigungs-Endpunkten und in Push-Payloads keine Client-Routen aus. `title` und `text` werden von der API aus dem Benachrichtigungstyp und den beteiligten Entitäten (z. B. Anzeigename des Auslösers, Titel von Reise/Event/Umfrage) generiert; Clients interpretieren `type` und `data`, laden bei Bedarf die referenzierten Ressourcen nach und erzeugen das Routing lokal.

### Einzelne Benachrichtigung abrufen

```
GET /notifications/{id}
```

Gibt eine einzelne Benachrichtigung des eingeloggten Nutzers anhand ihrer ID zurück (z. B. nach einem anonymen FCM-Wake-up-Signal).

**Authentifizierung:** Erforderlich (Bearer Token)

**Response 200:**
```json
{
  "data": {
    "id": "01923456-7890-7abc-def0-123456789012",
    "userId": "user-id",
    "type": "story_post",
    "title": "Neue Story",
    "text": "James hat eine neue Story veröffentlicht.",
    "data": [
      { "relation": "story_author", "object": "User", "identifier": "user-story" },
      { "relation": "story", "object": "Story", "identifier": "story-id" }
    ],
    "isRead": false,
    "createdAt": "2026-08-10 14:30:00.123"
  }
}
```

**Response 404:** `notification_not_found` (existiert nicht oder gehört einem anderen Nutzer).

### Benachrichtigungen als gelesen markieren

```
POST /notifications/read
```

Markiert eine Liste von Benachrichtigungs-IDs als gelesen.

**Authentifizierung:** Erforderlich

**Request Body:**
```json
{
  "ids": ["notification-id-1", "notification-id-2"]
}
```

**Response 200:**
```json
{ "ok": true }
```

**Response 400:** `ids` fehlt, ist kein Array oder ist leer.

### Push-Subscription speichern

```
POST /notifications/push-subscription
```

Speichert oder aktualisiert eine Web Push- oder UnifiedPush-Subscription für den Nutzer.

**Authentifizierung:** Erforderlich

**Request Body (Web Push):**
```json
{
  "endpoint": "https://push.example.com/endpoint",
  "type": "webpush",
  "keys": {
    "p256dh": "BNcRdreALRFXTkOOUJC1eKdf...=",
    "auth": "tBH8hGMqGPV5xYtFzIgRwA=="
  }
}
```

**Request Body (UnifiedPush):**
```json
{
  "endpoint": "https://ntfy.sh/my-topic",
  "type": "unifiedpush"
}
```

**Request Body (FCM – nur Android):**
```json
{
  "endpoint": "<fcm-registration-token>",
  "type": "fcm"
}
```

**Response 201:**
```json
{ "ok": true }
```

**Response 400:**
- `endpoint_required`: Endpoint fehlt oder ist ungültig
- `type_invalid`: Type ist nicht `webpush`, `unifiedpush` oder `fcm`
- `webpush_keys_required`: Bei Web Push fehlen `p256dh` oder `auth`

### Push-Subscription löschen

```
DELETE /notifications/push-subscription
```

Löscht eine Push-Subscription des Nutzers.

**Authentifizierung:** Erforderlich

**Request Body:**
```json
{
  "endpoint": "https://push.example.com/endpoint"
}
```

**Response 200:**
```json
{ "ok": true }
```

### VAPID Public Key abrufen

```
GET /notifications/vapid-public-key
```

Gibt den öffentlichen VAPID-Schlüssel für Web Push zurück. Keine Authentifizierung erforderlich.

**Response 200:**
```json
{
  "key": "BEl621UYB2..."
}
```

### Benachrichtigungs-Präferenzen abrufen

```
GET /notifications/preferences
```

Gibt die Präferenzen des eingeloggten Nutzers für alle vom Endpoint angebotenen
Benachrichtigungstypen zurück. Für Typen ohne gespeicherten Eintrag gilt der
Standard `enabled`.

**Hinweis:** Interne Notification-Typen (z.B. `standalone_event_user_added`, `trip_event_user_added`) werden bei den Präferenzen auf vereinheitlichte Typen gemappt (`event_user_added`, `event_ticket_added`, `event_info_changed`, `trip_leader_changed`, `event_leader_changed`, `event_converted`). Der Nutzer sieht nur die vereinheitlichten Typen, die sowohl für Reise-Events als auch für eigenständige Events gelten.

Der Endpoint liefert genau einen Preference-Schlüssel je fachlicher Einstellung:

| Preference-Schlüssel | Gilt für interne Notification-Typen |
|----------------------|-------------------------------------|
| `event_user_added` | `standalone_event_user_added`, `trip_event_user_added` |
| `event_user_added_others` | `standalone_event_user_added_others`, `trip_event_user_added_others` |
| `event_ticket_added` | `standalone_event_ticket_added`, `trip_event_ticket_added` |
| `event_info_changed` | `standalone_event_info_changed`, `trip_event_info_changed` |
| `trip_leader_changed` | `trip_leader_appointed`, `trip_leader_removed` |
| `trip_leader_changed_others` | `trip_leader_appointed_others`, `trip_leader_removed_others` |
| `event_leader_changed` | `standalone_event_leader_appointed`, `standalone_event_leader_removed` |
| `event_leader_changed_others` | `standalone_event_leader_appointed_others`, `standalone_event_leader_removed_others` |
| `event_converted` | `standalone_event_converted_to_trip`, `trip_event_converted_to_standalone` |

Die Reiseplanungs-Typen `trip_planning_invite`, `trip_planning_response`,
`trip_planning_finalized` und `trip_planning_activated` werden direkt (ohne
Mapping) angeboten und unterstützen kein `custom`.

Die internen Typen sind beim `PUT` nicht gültig. Clients müssen die
vereinheitlichten Preference-Schlüssel verwenden.

**Authentifizierung:** Erforderlich

**Response 200:**
```json
{
  "data": {
    "forum_comment": { "state": "custom", "customAllowed": true,  "customData": { "forumIds": ["forum-id-9"] } },
    "story_post":    { "state": "enabled", "customAllowed": true,  "customData": null },
    "trip_user_added": { "state": "enabled", "customAllowed": false, "customData": null },
    "event_user_added": { "state": "enabled", "customAllowed": false, "customData": null }
  }
}
```

| Feld | Bedeutung |
|------|-----------|
| `state` | `enabled` (aktiv), `disabled` (deaktiviert) oder `custom` (aktiv mit Denylist) |
| `customAllowed` | Ob dieser Typ `custom` überhaupt unterstützt (serverseitig festgelegt) |
| `customData` | JSON mit der Denylist; nur gesetzt wenn `state=custom` |

### Benachrichtigungs-Präferenzen aktualisieren

```
PUT /notifications/preferences
```

Aktualisiert die Präferenzen des eingeloggten Nutzers (Bulk-Update). Es müssen nur die Typen übermittelt werden, die geändert werden sollen.

**Authentifizierung:** Erforderlich

**Request Body:**
```json
{
  "preferences": [
    { "type": "story_post", "state": "disabled" },
    { "type": "forum_comment", "state": "custom", "customData": { "forumIds": ["forum-id-1", "forum-id-2"] } }
  ]
}
```

**Response 200:** Vollständige Präferenz-Map wie bei `GET /notifications/preferences`.

**Response 400:**
- `preferences_required`: `preferences` fehlt oder ist leer
- `invalid_type`: unbekannter Benachrichtigungstyp
- `invalid_state`: ungültiger State (nicht `enabled`/`disabled`/`custom`)
- `custom_not_allowed`: Typ unterstützt kein `custom`
- `custom_data_required`: `state=custom` ohne `customData`
- `custom_data_invalid`: `customData` hat falsches Format

### Custom-Präferenzen (Denylist)

`custom` bedeutet **aktiv mit Denylist**: Benachrichtigungen werden gesendet,
**außer** die ID der Filter-Relation ist in der Denylist enthalten. Eine
leere Denylist ist erlaubt und entspricht dann `enabled` (alles wird
zugestellt). Die Denylist kann später beliebig erweitert oder wieder
geleert werden, ohne den State zu ändern.

**Format-Regeln (verbindlich für alle Clients):**
- `customData` ist ein JSON-Objekt mit **genau einem** Schlüssel, der sich
  aus dem Benachrichtigungstyp ergibt (siehe Tabelle unten).
- Der Wert ist ein Array aus **nicht-leeren Strings** (IDs). Er darf leer
  sein (`[]`).
- Doppelte IDs werden serverseitig dedupliziert; zusätzliche unbekannte
  Schlüssel werden verworfen.
- Nur die folgenden Typen unterstützen `custom`. Für alle anderen Typen
  sind nur `enabled` und `disabled` gültig.

| Typ | `customData`-Schlüssel | Bedeutung der IDs | Filter-Relation im Notification-`data` |
|-----|------------------------|-------------------|----------------------------------------|
| `forum_comment` | `forumIds` | Forum-IDs, deren Benachrichtigungen unterdrückt werden | `parent_forum` |
| `forum_reply` | `forumIds` | Forum-IDs, deren Benachrichtigungen unterdrückt werden | `parent_forum` |
| `forum_post` | `forumIds` | Forum-IDs, deren Benachrichtigungen unterdrückt werden | `parent_forum` |
| `story_post` | `userIds` | Nutzer-IDs (Story-Autoren), deren Stories unterdrückt werden | `story_author` |
| `story_mention` | `userIds` | Nutzer-IDs (Story-Autoren), deren Story-Erwähnungen unterdrückt werden | `story_author` |
| `direct_message` | `userIds` | Nutzer-IDs (Absender), deren Nachrichten unterdrückt werden | `sender` |
| `poll_invite` | `pollIds` | Umfrage-IDs, deren Benachrichtigungen unterdrückt werden | `poll` |
| `poll_counter_proposal` | `pollIds` | Umfrage-IDs, deren Benachrichtigungen unterdrückt werden | `poll` |
| `poll_finalized` | `pollIds` | Umfrage-IDs, deren Benachrichtigungen unterdrückt werden | `poll` |
| `poll_deadline_reminder` | `pollIds` | Umfrage-IDs, deren Benachrichtigungen unterdrückt werden | `poll` |

**Beispiel Foren (Denylist):**
```json
{ "type": "forum_comment", "state": "custom", "customData": { "forumIds": ["0193c1f1-...", "0193c1f2-..."] } }
```
→ Der Nutzer bekommt `forum_comment`-Benachrichtigungen aus **allen** Foren,
außer aus den beiden genannten.

**Beispiel Stories (Denylist leer):**
```json
{ "type": "story_post", "state": "custom", "customData": { "userIds": [] } }
```
→ Der Nutzer bekommt `story_post`-Benachrichtigungen zu **allen** Stories
aller Autoren (entspricht `enabled`, erleichtert aber dem Client die UI-Logik).

**Hinweis zur Foren-Migration:** Das bisherige per-Forum-Feld `ForumMember.notificationsEnabled` samt Endpunkt `PUT /forums/{id}/members/notifications` ist seit Einführung der Präferenzen **deprecated**. Clients sollen stattdessen `forum_comment`/`forum_reply`/`forum_post` mit `state=custom` und `customData.forumIds` verwenden. Das alte Feld bleibt vorerst bestehen, wird aber nicht mehr weiterentwickelt.

## Datenbank-Schema

### Tabelle `Notification`

| Feld | Typ | Beschreibung |
|------|-----|-------------|
| `id` | varchar(191) | Primärschlüssel (UUIDv7) |
| `userId` | varchar(191) | Empfänger (FK zu User) |
| `type` | varchar(64) | Typ der Benachrichtigung (z.B. `forum_reply`, `forum_comment`) |
| `dedupeKey` | varchar(191) | Optional. Deduplizierungsschlüssel (z.B. `chat:<conversationId>` für gebündelte Chat-Notifications). Bei Setzung wird eine bestehende ungelesene Notification mit gleichem Key aktualisiert statt neu anzulegen. |
| `title` | varchar(255) | Kurztitel, von der API aus dem Typ generiert; wird an Clients ausgeliefert |
| `body` | text | Anzeigetext, von der API aus dem Typ generiert; wird an Clients als `text` ausgeliefert |
| `data` | json | Strukturierte Relation-Liste für den jeweiligen Benachrichtigungstyp |
| `isRead` | tinyint(1) | 0 = ungelesen, 1 = gelesen |
| `createdAt` | datetime(3) | Erstellungszeitpunkt (UTC) |

**Index:** `(userId, isRead, createdAt)` für schnelles Polling.

### Tabelle `PushSubscription`

| Feld | Typ | Beschreibung |
|------|-----|-------------|
| `id` | varchar(191) | Primärschlüssel (UUIDv7) |
| `userId` | varchar(191) | Eigentümer (FK zu User) |
| `type` | varchar(20) | `webpush`, `unifiedpush` oder `fcm` |
| `endpoint` | text | Push-Endpoint-URL oder FCM-Registration-Token (beliebige Länge) |
| `endpointHash` | char(64) | Generierte SHA-256-Prüfsumme über `endpoint` (nur DB-intern) |
| `p256dh` | text | Web Push Public Key (nullable) |
| `auth` | text | Web Push Auth Secret (nullable) |
| `userAgent` | varchar(255) | User-Agent des Clients (nullable) |
| `createdAt` | datetime(3) | Erstellungszeitpunkt (UTC) |
| `lastSeenAt` | datetime(3) | Letzte Client-Registrierung (Upsert via `POST /notifications/push-subscription`) oder Erstellung (UTC) |
| `lastSuccessAt` | datetime(3) | Letzter erfolgreicher Push-Versand (UTC, nullable) |
| `lastErrorAt` | datetime(3) | Letzter fehlgeschlagener Push-Versand (UTC, nullable) |
| `lastError` | varchar(255) | Fehlerursache des letzten Fehlschlags (nullable) |
| `consecutiveFailures` | int | Anzahl aufeinanderfolgender fehlgeschlagener Push-Versuche (Default 0) |

**Unique:** `endpointHash` (SHA-256 über den vollständigen `endpoint`; verhindert Duplikate auch bei Tokens, die sich erst nach 255 Zeichen unterscheiden)
**Index:** `lastSeenAt` (Stale-Sweep), `consecutiveFailures` (Failure-Sweep)

Ein erfolgreicher Push setzt `consecutiveFailures` auf 0 und `lastSuccessAt` auf jetzt. Ein fehlgeschlagener Versuch (alles außer 410/404) erhöht `consecutiveFailures` und setzt `lastErrorAt`/`lastError`. Eine erneute Registrierung desselben Endpoints (Upsert) setzt `lastSeenAt` auf jetzt, setzt das Failure-Tracking zurück und übernimmt `userId` des aktuellen Kontos — so heilt ein Client, der lange offline war, automatisch durch Re-Registrierung, und ein Gerätewechsel zwischen Accounts hinterlässt keine fremde Subscription.

### Tabelle `NotificationPreference`

| Feld | Typ | Beschreibung |
|------|-----|-------------|
| `id` | varchar(191) | Primärschlüssel (UUIDv7) |
| `userId` | varchar(191) | Eigentümer (FK zu User, ON DELETE CASCADE) |
| `type` | varchar(64) | Preference-Schlüssel; Event-Typen werden vereinheitlicht gespeichert |
| `state` | varchar(16) | `enabled`, `disabled` oder `custom` (Default `enabled`) |
| `data` | json | Denylist bei `custom`; sonst null |
| `createdAt` | datetime(3) | Erstellungszeitpunkt (UTC) |
| `updatedAt` | datetime(3) | Änderungszeitpunkt (UTC) |

**Unique:** `(userId, type)` — höchstens ein Eintrag pro Nutzer und Typ. **Kein Eintrag = aktiv.**

## Notification-Typen

> **Übersichtstabelle:** [types.md](./types.md) listet tabellarisch alle Notification-Typen mit Trigger, Empfänger und übermittelten Eigenschaften. Diese Tabelle ist die maßgebliche Übersicht und muss bei jeder Typ-Änderung aktualisiert werden.

Die strukturierten Benachrichtigungstypen und ihre internen Trigger sind in
[types.md](./types.md) vollständig aufgeführt. Der Preferences-Endpoint bietet
für Event-Typen nur die gemeinsamen Schlüssel `event_user_added`,
`event_user_added_others`, `event_ticket_added` und `event_info_changed` an;
die internen Reise-/Standalone-Varianten bleiben davon getrennt.
Nicht unterstützte Typen oder unvollständige/abweichende Relationsdaten werden
beim Erstellen serverseitig mit `InvalidArgumentException` abgelehnt.

Die Forum-Typen werden automatisch in `ForumService` getriggert: ein Top-Level-Kommentar erzeugt `forum_comment` für den Post-Autor, eine Antwort erzeugt `forum_reply` für den Autor des beantworteten Kommentars. Ein neuer Post erzeugt `forum_post` für alle anderen Mitglieder des Forums (dedupliziert pro Post und Empfänger). Ein Upvote erzeugt `forum_upvote` für den Post-Autor. Eigene Kommentare/Antworten/Upvotes lösen keine Benachrichtigung aus (kein Self-Trigger).

Die Story-Typen werden automatisch in `StoryController::create()` getriggert: in der Story per `@Mention` erwähnte Nutzer erhalten `story_mention` (max. einmal pro Story, kein Self-Trigger), alle übrigen Nutzer (außer dem Autor) erhalten `story_post`.

Der Chat-Typ wird automatisch in `DirectMessageService::sendMessage()` getriggert: eine neue Nachricht erzeugt `direct_message` für alle anderen Teilnehmer der Konversation – sowohl bei 1:1- als auch bei Gruppenchats (kein Self-Trigger). Push wird nur gesendet wenn der Empfänger den Chat **nicht geöffnet** hat (Centrifugo Presence: `presence(chat:<convId>)`). Bündelung via `dedupeKey = "chat:<conversationId>"`.

### `forum_reply`

Benachrichtigt darüber, dass auf einen bestehenden Forum-Kommentar geantwortet wurde. Der Client kann daraus den Forum-Deep-Link lokal als `/forum/{parent_forum.identifier}/{parent_post.identifier}` bzw. nach seiner eigenen Routing-Konvention erzeugen.

| Relation | Objekt | Pflicht | Bedeutung |
|----------|--------|---------|-----------|
| `reply_author` | `User` | Ja | Nutzer, der die neue Antwort erstellt hat |
| `comment_author` | `User` | Ja | Nutzer, dessen Kommentar beantwortet wurde |
| `post_author` | `User` | Ja | Autor des übergeordneten Forum-Posts |
| `parent_comment` | `ForumPostComment` | Ja | Kommentar, auf den geantwortet wurde |
| `parent_post` | `ForumPost` | Ja | Forum-Post, unter dem die Kommentar-Kette liegt |
| `parent_forum` | `Forum` | Ja | Forum, in dem der Post liegt |

**Data-Format:**
```json
[
  { "relation": "reply_author", "object": "User", "identifier": "123456" },
  { "relation": "comment_author", "object": "User", "identifier": "234567" },
  { "relation": "post_author", "object": "User", "identifier": "345678" },
  { "relation": "parent_comment", "object": "ForumPostComment", "identifier": "987654" },
  { "relation": "parent_post", "object": "ForumPost", "identifier": "456789" },
  { "relation": "parent_forum", "object": "Forum", "identifier": "567890" }
]
```

### `forum_comment`

Benachrichtigt darüber, dass ein neuer Top-Level-Kommentar direkt auf einen Forum-Post erstellt wurde. Dieser Typ enthält bewusst keine `parent_comment`-Relation. Der Client kann den Forum-Deep-Link lokal aus `parent_forum` und `parent_post` erzeugen.

| Relation | Objekt | Pflicht | Bedeutung |
|----------|--------|---------|-----------|
| `comment_author` | `User` | Ja | Nutzer, der den neuen Kommentar erstellt hat |
| `post_author` | `User` | Ja | Autor des übergeordneten Forum-Posts |
| `parent_post` | `ForumPost` | Ja | Forum-Post, auf den direkt geantwortet wurde |
| `parent_forum` | `Forum` | Ja | Forum, in dem der Post liegt |

**Data-Format:**
```json
[
  { "relation": "comment_author", "object": "User", "identifier": "123456" },
  { "relation": "post_author", "object": "User", "identifier": "345678" },
  { "relation": "parent_post", "object": "ForumPost", "identifier": "456789" },
  { "relation": "parent_forum", "object": "Forum", "identifier": "567890" }
]
```

### `forum_post`

Benachrichtigt darüber, dass ein neuer Post in einem Forum erstellt wurde, in dem der Empfänger Mitglied ist. Empfänger sind alle Mitglieder außer dem Autor selbst (kein Self-Trigger). Wird pro Post und Empfänger dedupliziert (`dedupeKey = "post:<postId>:user:<userId>"`), sodass pro Post nur eine Notification pro Nutzer existiert.

| Relation | Objekt | Pflicht | Bedeutung |
|----------|--------|---------|-----------|
| `post_author` | `User` | Ja | Nutzer, der den neuen Post erstellt hat |
| `parent_post` | `ForumPost` | Ja | Der neue Forum-Post |
| `parent_forum` | `Forum` | Ja | Forum, in dem der Post liegt |

**Data-Format:**
```json
[
  { "relation": "post_author", "object": "User", "identifier": "123456" },
  { "relation": "parent_post", "object": "ForumPost", "identifier": "456789" },
  { "relation": "parent_forum", "object": "Forum", "identifier": "567890" }
]
```

### `forum_upvote`

Benachrichtigt den Ersteller eines Forum-Posts darüber, dass ein anderer Nutzer seinen Post upgevotet hat. Kein Self-Trigger ( eigene Upvotes lösen keine Benachrichtigung aus). Der Body ist dynamisch: `{voter.displayName} hat deinen Beitrag „{Vorschau}“ positiv bewertet.` — Falls der Voter-Name oder die Post-Vorschau nicht ermittelbar sind, wird der Fallback-Text `Jemand hat deinen Beitrag positiv bewertet.` verwendet.

| Relation | Objekt | Pflicht | Bedeutung |
|----------|--------|---------|-----------|
| `voter` | `User` | Ja | Nutzer, der den Upvote gegeben hat |
| `post_author` | `User` | Ja | Ersteller des Posts |
| `parent_post` | `ForumPost` | Ja | Der Post, der upgevotet wurde |
| `parent_forum` | `Forum` | Ja | Forum, in dem der Post liegt |

**Data-Format:**
```json
[
  { "relation": "voter", "object": "User", "identifier": "123456" },
  { "relation": "post_author", "object": "User", "identifier": "345678" },
  { "relation": "parent_post", "object": "ForumPost", "identifier": "456789" },
  { "relation": "parent_forum", "object": "Forum", "identifier": "567890" }
]
```

### `story_post`

Benachrichtigt darüber, dass eine neue Story veröffentlicht wurde. Empfänger sind alle Nutzer außer dem Autor selbst sowie den bereits über `story_mention` benachrichtigten Nutzern (kein Self-Trigger, kein Doppel-Push). Der Client kann den Story-Deeplink lokal aus `story` erzeugen.

| Relation | Objekt | Pflicht | Bedeutung |
|----------|--------|---------|-----------|
| `story_author` | `User` | Ja | Nutzer, der die neue Story veröffentlicht hat |
| `story` | `Story` | Ja | Die neue Story |

**Data-Format:**
```json
[
  { "relation": "story_author", "object": "User", "identifier": "123456" },
  { "relation": "story", "object": "Story", "identifier": "987654" }
]
```

### `story_mention`

Benachrichtigt einen Nutzer darüber, dass er in einer neuen Story per `@Mention`-Overlay erwähnt wurde (kein Self-Trigger; pro erwähntem Nutzer maximal eine Benachrichtigung je Story). Der Client löst daraus denselben Story-Deeplink `/stories/{story}` auf.

| Relation | Objekt | Pflicht | Bedeutung |
|----------|--------|---------|-----------|
| `story_author` | `User` | Ja | Nutzer, der die Story veröffentlicht hat |
| `story` | `Story` | Ja | Die Story, in der der Nutzer erwähnt wurde |
| `mentioned_user` | `User` | Ja | Der erwähnte Nutzer |

**Data-Format:**
```json
[
  { "relation": "story_author", "object": "User", "identifier": "123456" },
  { "relation": "story", "object": "Story", "identifier": "987654" },
  { "relation": "mentioned_user", "object": "User", "identifier": "234567" }
]
```

### `direct_message`

Benachrichtigt darüber, dass eine neue Direktnachricht eingegangen ist – sowohl in 1:1-Konversationen als auch in Gruppenchats. **Bündelung:** Es wird maximal eine Notification pro Konversation erstellt (`dedupeKey = "chat:<conversationId>"`). Bei weiteren Nachrichten in derselben Konversation wird die bestehende, ungelesene Notification aktualisiert (Titel/Text/Data), statt eine neue anzulegen. **Body:** `"{Absender}: {Vorschau}"` (Vorschau auf 160 Zeichen gekürzt) — dadurch zeigt der Push den Nachrichteninhalt.

**Push-Unterdrückung:** Der In-App-Listeneintrag wird immer erstellt. Eine **Push-Benachrichtigung** (Web/Unified) wird nur gesendet, wenn der Empfänger den Chat **nicht geöffnet** hat (Centrifugo Presence: `presence(chat:<convId>)`). Fallback bei Centrifugo-Fehler: Push wird gesendet (sicherer als nicht senden).

| Relation | Objekt | Pflicht | Bedeutung |
|----------|--------|---------|-----------|
| `sender` | `User` | Ja | Nutzer, der die Nachricht gesendet hat |
| `conversation` | `ChatConversation` | Ja | Die Konversation |
| `message` | `DirectMessage` | Ja | Die neue Nachricht |

**Data-Format:**
```json
[
  { "relation": "sender", "object": "User", "identifier": "123456" },
  { "relation": "conversation", "object": "ChatConversation", "identifier": "987654" },
  { "relation": "message", "object": "DirectMessage", "identifier": "456789" }
]
```

**Coalesced Upsert:** Der `NotificationService` prüft bei `dedupeKey` auf eine vorhandene ungelesene Notification mit demselben Key. Existiert eine, wird `title`/`body`/`data` aktualisiert und `createdAt` auf `NOW(3)` gesetzt. Die `data`-Relationen werden dabei überschrieben (nicht gemerged) – der Client sollte die `message`-ID aus der zuletzt eingegangenen Notification verwenden.

### Umfragen (Polls)

Die vier Umfrage-Typen werden in `PollNotificationService` ausgelöst (siehe auch [types.md](./types.md) und die Modul-Doku [../polls/readme.md](../polls/readme.md)):

| Type | Empfänger | Pflicht-Relations (`data`) | Optionale Relations |
|------|-----------|----------------------------|---------------------|
| `poll_invite` | Eingeladene:r | `poll` (Poll), `inviter` (User) | – |
| `poll_counter_proposal` | Ersteller + übrige Teilnehmer (außer Vorschlagendem) | `poll` (Poll), `proposer` (User), `option` (PollOption) | – |
| `poll_finalized` | Alle Teilnehmer (außer Auslöser) | `poll` (Poll) | `finalized_option` (PollOption) |
| `poll_deadline_reminder` | Teilnehmer ohne Antwort/Stimme | `poll` (Poll) | – |

**Data-Format (Beispiel `poll_counter_proposal`):**
```json
[
  { "relation": "poll", "object": "Poll", "identifier": "poll-uuid" },
  { "relation": "proposer", "object": "User", "identifier": "user-uuid" },
  { "relation": "option", "object": "PollOption", "identifier": "option-uuid" }
]
```

`poll_finalized` wird sowohl beim Festlegen eines Termins (`POST /polls/{id}/finalize`)
als auch beim manuellen Schließen (`POST /polls/{id}/close`) und beim
automatischen Auto-Close via Cron verwendet. `poll_deadline_reminder` bündelt
pro Umfrage und Empfänger (`dedupeKey = "poll:<pollId>:deadline"`). Bei
`vote`-Umfragen wird die bereits erfolgte Teilnahme über den HMAC-basierten
`participantHash` geprüft, ohne den Nutzer in der Stimmtabelle zu speichern.

## Push-Versand

### Web Push (VAPID)

Der API-Server sendet automatisch Web Push-Benachrichtigungen an alle registrierten Web Push-Subscriptions des Empfängers, wenn eine neue Benachrichtigung erstellt wird.

**Payload:**
```json
{
  "id": "01923456-7890-7abc-def0-123456789012",
  "type": "forum_reply",
  "title": "Neue Antwort auf deinen Kommentar",
  "text": "Jemand hat auf deinen Kommentar geantwortet.",
  "data": [
    { "relation": "reply_author", "object": "User", "identifier": "user-reply" },
    { "relation": "comment_author", "object": "User", "identifier": "user-comment" },
    { "relation": "post_author", "object": "User", "identifier": "user-post" },
    { "relation": "parent_comment", "object": "ForumPostComment", "identifier": "comment-id" },
    { "relation": "parent_post", "object": "ForumPost", "identifier": "post-id" },
    { "relation": "parent_forum", "object": "Forum", "identifier": "forum-id" }
  ],
  "createdAt": "2026-08-10 14:30:00"
}
```

Abgelaufene Endpoints (HTTP 410) werden automatisch aus der Datenbank entfernt.

### UnifiedPush

UnifiedPush-Endpoints werden per HTTP POST mit JSON-Body bedient. Der Distributor (ntfy, Gotify UP, etc.) leitet die Nachricht an das Gerät weiter.

**Payload:**
```json
{
  "id": "01923456-7890-7abc-def0-123456789012",
  "type": "forum_reply",
  "title": "Neue Antwort auf deinen Kommentar",
  "text": "Jemand hat auf deinen Kommentar geantwortet.",
  "data": [
    { "relation": "reply_author", "object": "User", "identifier": "user-reply" },
    { "relation": "comment_author", "object": "User", "identifier": "user-comment" },
    { "relation": "post_author", "object": "User", "identifier": "user-post" },
    { "relation": "parent_comment", "object": "ForumPostComment", "identifier": "comment-id" },
    { "relation": "parent_post", "object": "ForumPost", "identifier": "post-id" },
    { "relation": "parent_forum", "object": "Forum", "identifier": "forum-id" }
  ],
  "createdAt": "2026-08-10 14:30:00"
}
```

HTTP 410 vom Distributor → Subscription wird automatisch gelöscht.

> Der Push-Payload für Web Push und UnifiedPush entspricht dem reduzierten Benachrichtigungsobjekt aus `GET /notifications` ohne `userId` und `isRead`: `id`, `type`, `title`, `text`, `data`, `createdAt`. Er enthält keine Routen; Titel und Texte sind API-generiert.

### Google FCM (Firebase Cloud Messaging – strikt anonymes Wake-up)

Für Android-Clients, die FCM als Zustellmethode gewählt haben, sendet die API über die FCM HTTP v1 API **ausschließlich ein inhaltsloses Data-Only Wake-up-Signal**:

**Payload an Google FCM:**
```json
{
  "message": {
    "token": "<fcm-registration-token>",
    "data": {
      "wakeup": "1",
      "notificationId": "01923456-7890-7abc-def0-123456789012"
    },
    "android": {
      "priority": "high"
    }
  }
}
```

**Datenschutz-Garantie:**
- Es wird **niemals** ein `notification`-Objekt (`title`/`body`) an FCM übergeben.
- Es werden **keine** Namen, **keine** Nachrichtentexte, **kein** `type` und **keine** `data`-Relationen an Google übermittelt.
- Die Android-App empfängt das `wakeup`-Signal im Hintergrund und ruft den eigentlichen Inhalt direkt und authentifiziert über `GET /notifications` vom Sinclear-Server ab. Kann ein Tap nur die anonyme Fallback-ID auflösen, lädt der Client die echte Benachrichtigung über `GET /notifications/{id}` nach.
- Antwortet FCM mit HTTP 404/410 bzw. `UNREGISTERED` / `NOT_FOUND`, wird das Token sofort aus `PushSubscription` gelöscht.
- `POST /notifications/push-subscription` mit `type: fcm` antwortet mit `503 fcm_not_configured`, solange `FCM_PROJECT_ID`, `FCM_CLIENT_EMAIL` oder `FCM_PRIVATE_KEY` fehlen **oder** der Private Key nicht als gültiger RSA-Schlüssel gelesen werden kann. So erfährt der Client sofort, dass die Registrierung serverseitig nicht greifen kann.
- Das Google-OAuth-Access-Token (1 Stunde gültig) wird in `var/cache/fcm-token.json` zwischengespeichert, damit nicht jeder Request einen neuen JWT signiert und einen blockierenden Token-Request auslöst. Der Cache ist an einen SHA-256-Fingerprint aus Projekt-ID, `clientEmail` **und Private Key** gebunden: Nach einer Key-Rotation wird das alte Token automatisch verworfen, auch wenn der Service-Account unverändert bleibt.
- Bei jedem Deploy löscht `update.sh` `var/cache/CompiledContainer.php` und `var/cache/fcm-token.json`: Der kompilierte DI-Container darf nach Code-/Konfigurationsänderungen nicht veralten, und ein OAuth-Token aus der Zeit vor einer Key-Rotation soll nicht weiterverwendet werden.

### Bereinigung toter Subscriptions

Die Bereinigung erfolgt auf zwei Wegen:

1. **Reaktiv beim Push-Versand:** Endpoints, die mit HTTP 410 oder 404 antworten, werden unmittelbar nach der Fehlerantwort aus `PushSubscription` gelöscht (`sendWebPush` via `MessageSentReport::isSubscriptionExpired()`, `sendUnifiedPush` bei HTTP 410/404). Ein gelöschtes Endpoint-Objekt (PWA entfernt, Browser-Daten gelöscht, App deinstalliert) ist endgültig tot — ein Neu-Login des Clients legt eine neue Subscription an.

2. **Proaktiv per Cron-Task** `cleanup_stale_push_subscriptions` (täglich, siehe [CRON.md](../CRON.md)): löscht Subscriptions, die
   - **10 oder mehr aufeinanderfolgende Fehlversuche** aufweisen (`consecutiveFailures >= 10` — z.B. 403, DNS-Fehler, Timeouts), **oder**
   - **90 Tage kein Lebenszeichen** haben: `lastSeenAt` älter als 90 Tage **und** kein erfolgreicher Versand in diesem Zeitraum.

   Die 90-Tage-Frist schützt Geräte, die nur vorübergehend offline sind: Ein paar Tage Offlinezeit erzeugt keine Failures (der Push-Service quittiert mit 201 und queued die Nachricht) und keine Stale-Löschung, solange der Client sich innerhalb der Frist mindestens einmal re-registriert hat (Clients re-registrieren bei App-Start/Login/Resume via `POST /notifications/push-subscription`, was als Upsert `lastSeenAt` auffrischt). Die Frist entspricht der Refresh-Token-Lebensdauer — wer länger weg war, muss sich ohnehin neu einloggen und registriert sich dabei automatisch neu. Verpasste Benachrichtigungen gehen nicht verloren: sie bleiben in `Notification` persistiert und sind via `GET /notifications` bzw. Polling abholbar.

### Aufbewahrung von Benachrichtigungen

Der tägliche Cron-Task `cleanup_notifications` (siehe [CRON.md](../CRON.md)) begrenzt das Wachstum der `Notification`-Tabelle:
- Gelesene Benachrichtigungen (`isRead = 1`) werden nach **90 Tagen** gelöscht.
- Ungelesene Benachrichtigungen (`isRead = 0`) werden nach **180 Tagen** gelöscht.

## Integration in bestehende Controller

Benachrichtigungen werden serverseitig erstellt, indem der `NotificationService` aufgerufen wird:

```php
$this->notificationService->create(
    userId: $recipientUserId,
    type: 'forum_comment',
    title: '', // leer = von der API generiert
    body: '',  // leer = von der API generiert
    data: [
        ['relation' => 'comment_author', 'object' => 'User', 'identifier' => $commentAuthorId],
        ['relation' => 'post_author', 'object' => 'User', 'identifier' => $postAuthorId],
        ['relation' => 'parent_post', 'object' => 'ForumPost', 'identifier' => $postId],
        ['relation' => 'parent_forum', 'object' => 'Forum', 'identifier' => $forumId],
    ],
);
```

Für `forum_reply` verwendet der Aufruf stattdessen die sechs in diesem Typ beschriebenen Relationen einschließlich `reply_author` und `parent_comment`.

Sind `title`/`body` leer, generiert die API sie automatisch aus dem Typ (siehe [types.md](./types.md)). Explizit übergebene Werte (z.B. aus dem Admin-Dashboard) haben Vorrang.

## Konfiguration

### .env Variablen

```
VAPID_PUBLIC_KEY=<base64url-encoded-public-key>
VAPID_PRIVATE_KEY=<base64url-encoded-private-key>
VAPID_SUBJECT=mailto:contact@sinclear.de

FCM_PROJECT_ID=<firebase-project-id>
FCM_CLIENT_EMAIL=<service-account-email>
FCM_PRIVATE_KEY="-----BEGIN PRIVATE KEY-----\n...\n-----END PRIVATE KEY-----\n"
```

`FCM_PROJECT_ID` muss dem Firebase-Projekt der Android-App entsprechen
(`sinclearbeyond`, siehe `SinclearApp/android/app/google-services.json` und
`SinclearApp/lib/firebase_options.dart`). Weicht es ab, lehnt FCM die
Zustellung mit `SENDER_ID_MISMATCH` ab. Der Service-Account muss zum selben
Projekt gehören und die Rolle „Firebase Cloud Messaging API“ besitzen.

`FCM_PRIVATE_KEY` darf mehrzeilig oder als einzeiliger Wert mit literalen
`\n`-Escapes eingetragen werden (z. B. direkt aus dem Service-Account-JSON
kopiert). Der Server entfernt umschließende Anführungszeichen und normalisiert
beide Varianten; `FCM_PROJECT_ID` und `FCM_CLIENT_EMAIL` werden getrimmt. Ist
der Key trotzdem nicht lesbar, antwortet die Registrierung mit `503
fcm_not_configured`.

Die Client-Seite bezieht ihre Firebase-Werte ausschließlich aus
`SinclearApp/.env` (`FIREBASE_*`): `deploy.py` erzeugt daraus vor dem APK-Build
sowohl die `--dart-define`-Werte als auch die gitignorierte
`android/app/google-services.json`. Beide müssen identisch bleiben, sonst
verweigert Firebase Installations den Token-Abruf oder
`Firebase.initializeApp` wirft `[core/duplicate-app]`.

Schlüsselpaar generieren mit:
```bash
php bin/generate_vapid_keys.php
```

### Erforderliche PHP-Erweiterungen

- `ext-curl` (für Web Push via minishlink/web-push)
- `ext-json` (für JSON-Payload)
