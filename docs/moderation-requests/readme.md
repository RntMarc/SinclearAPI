# Moderations-Anfragen (Moderation Requests)

Das Melde- und Anfragensystem erlaubt es Nutzern, fremde Inhalte zu melden
(`report`) oder für eigene Inhalte Aktionen beim Administrator zu beantragen
(`deletion`, `other`). Es ersetzt die direkte Löschung von Rezepten,
Entdecken-Orten und Forumsbeiträgen nach Ablauf des 30-Minuten-Fensters.

> **Hinweis zu Zeitangaben:** Alle Datum- und Zeitangaben (DateTime) werden ausschließlich in UTC gespeichert und von der API in UTC ausgegeben. Das Format ist `YYYY-MM-DD HH:MM:SS` (24h, ohne Millisekunden, ohne Zeitzonenindikatoren). Clients sind eigenständig für die Konvertierung lokaler Zeitangaben nach UTC vor dem Senden und von UTC in die lokale Zeitzone bei der Anzeige verantwortlich. Die API führt keine Zeitzonenkonvertierung durch.

## Datenbank-Tabelle

| Tabelle | Beschreibung |
|---------|-------------|
| `ModerationRequest` | Anfragen/Meldungen mit Typ, Objekt-Referenz, Status und Admin-Kommentar |

Schema-Erweiterung für Chat-Nachrichten: `database/migrations/20261023000000_moderation_chat_message.sql`

| Spalte | Typ | Beschreibung |
|--------|-----|-------------|
| `id` | varchar(191) | Eindeutige ID (UUIDv7) |
| `userId` | varchar(191) | ID des Nutzers, der die Anfrage abgeschickt hat |
| `requestType` | enum | `report`, `deletion`, `other` |
| `objectType` | enum | `user`, `forum_post`, `recipe`, `explore_place`, `recipe_review`, `forum_comment`, `explore_comment`, `feedback_suggestion`, `feedback_comment`, `travel_trip`, `travel_event`, `travel_accommodation`, `travel_ticket`, `subscription`, `calendar_event`, `story`, `chat_message`, `license_plate_entry` |
| `objectId` | varchar(191) | ID des Objekts, auf das sich die Anfrage bezieht |
| `message` | text | Ausführliche Beschreibung des Anliegens |
| `status` | enum | Bearbeitungsstatus (siehe unten) |
| `adminComment` | text | Kommentar/Anmerkung des Admins (Rückmeldung an den Nutzer) |
| `createdAt` / `updatedAt` | datetime(3) | Zeitstempel (UTC) |

### Enums

**`requestType` (Art der Anfrage):**

| Wert | Bedeutung |
|------|-----------|
| `report` | Meldung eines fremden Inhalts |
| `deletion` | Bitte um Löschung des eigenen Inhalts |
| `other` | Sonstige Anfrage |

**`objectType` (Art des Objekts):**

| Wert | Bedeutung | Eigentümer |
|------|-----------|------------|
| `user` | Nutzerprofil | Referenz-User selbst |
| `forum_post` | Forumsbeitrag | `userId` des Beitrags |
| `recipe` | Rezept | `creatorId` des Rezepts |
| `explore_place` | Entdecken-Ort | `creatorId` des Orts |
| `recipe_review` | Rezept-Bewertung | `userId` der Bewertung |
| `forum_comment` | Forums-Kommentar | `userId` des Kommentars |
| `explore_comment` | Orts-Kommentar | `userId` des Kommentars |
| `feedback_suggestion` | Funktionsvorschlag | `userId` des Vorschlags |
| `feedback_comment` | Kommentar zum Vorschlag | `userId` des Kommentars |
| `travel_trip` | Reise | Erster Teilnehmer (Join-Tabelle `TravelRelation`) |
| `travel_event` | Reise-Event | Erster Teilnehmer (Join-Tabelle `EventRelation`) |
| `travel_accommodation` | Unterkunft | Erster Teilnehmer (Join-Tabelle `TravelRelation`) |
| `travel_ticket` | Reise-Ticket | `user`-Feld des Tickets |
| `subscription` | Abo/Zahlung | Erster Teilnehmer (Join-Tabelle `SubscriptionRelation`) |
| `calendar_event` | Kalender-Event | `creatorId` des Events |
| `story` | Story (7-Tage-Story) | `userId` der Story |
| `chat_message` | Chat-Nachricht (`DirectMessage`) | `senderId` der Nachricht |
| `license_plate_entry` | Kennzeichen-Fund (`LicensePlateCatch`) | `userId` des Fundes |

**`status` (Bearbeitungsstatus):**

| Wert | Bedeutung |
|------|-----------|
| `unread` | Ungelesen |
| `read` | Gelesen |
| `in_work` | In Bearbeitung |
| `external_contact` | Externer Kontakt nötig |
| `public_decision` | Öffentliche Entscheidung |
| `accepted` | Akzeptiert |
| `denied` | Abgelehnt |
| `postponed` | Verschoben |

## Regeln

- **Eigene Inhalte dürfen nicht gemeldet werden:** `report` auf ein Objekt,
  dessen Ersteller der Absender selbst ist, wird mit `cannot_report_own` (403)
  abgelehnt.
- **Fremde Inhalte dürfen nicht zur Löschung beantragt werden:**
  `deletion` auf ein Objekt, dessen Ersteller nicht der Absender ist, wird mit
  `cannot_request_deletion_foreign` (403) abgelehnt.
- **Stories können nicht zur Löschung beantragt werden:** Für Stories ist
  `deletion` generell nicht erlaubt (`deletion_not_supported`, 400). Stories
  können vom Ersteller jederzeit selbst über `DELETE /stories/{id}` gelöscht
  werden. Fremde Stories dürfen gemeldet (`report`) oder angemerkt (`other`)
  werden, eigene Stories nur angemerkt (`other`).
- `other` unterliegt keiner Besitzprüfung.
- Das referenzierte Objekt muss existieren, sonst `object_not_found` (404).

### Eigentümer-Ermittlung

Für Einzelobjekte (Rezepte, Beiträge, Bewertungen, Kommentare, Vorschläge,
Kalender-Events, Tickets, Chat-Nachrichten) wird der Eigentümer direkt aus der
Tabelle gelesen (`userId`, `creatorId` oder `senderId`). Für kollaborative
Objekte (Reisen, Events, Unterkünfte, Abos) wird der erste Teilnehmer aus der
jeweiligen Join-Tabelle als Eigentümer verwendet. Dies betrifft die
Besitzprüfung bei `report` und `deletion`.

Bei `chat_message` wird `DirectMessage.senderId` verwendet. Soft-gelöschte
Nachrichten (`deletedAt` gesetzt) gelten wie nicht existierende Nachrichten und
werden mit `object_not_found` (404) abgelehnt. Nach 90 Tagen werden
Chat-Nachrichten durch den `CleanupOldDirectMessagesTask` hart gelöscht; offene
Moderations-Anfragen auf solche IDs bleiben bestehen und werden im
Admin-Detail tolerant als „Nachricht gelöscht oder nicht mehr verfügbar“
dargestellt.

## Endpunkte

### Anfrage erstellen

```
POST /moderation-requests
Authorization: Bearer <JWT>
```

```json
{
  "requestType": "report",
  "objectType": "recipe",
  "objectId": "550e8400-e29b-41d4-a716-446655440000",
  "message": "Das Rezept enthält falsche Angaben zu Allergenen."
}
```

**Antwort (201):**

```json
{
  "data": {
    "id": "8f14e45f-ceea-4668-9c5a-2f2a1a2b3c4d",
    "userId": "3f0f5c2e-...",
    "userDisplayName": "max",
    "userImage": null,
    "requestType": "report",
    "objectType": "recipe",
    "objectId": "550e8400-e29b-41d4-a716-446655440000",
    "message": "Das Rezept enthält falsche Angaben zu Allergenen.",
    "status": "unread",
    "adminComment": null,
    "createdAt": "2026-08-01 12:00:00",
    "updatedAt": "2026-08-01 12:00:00"
  }
}
```

**Fehlercodes:**

| Code | HTTP | Beschreibung |
|------|------|-------------|
| `message_required` | 400 | `message` fehlt oder ist leer |
| `invalid_request_type` | 400 | Ungültiger `requestType` |
| `invalid_object_type` | 400 | Ungültiger `objectType` |
| `object_not_found` | 404 | Referenziertes Objekt existiert nicht |
| `cannot_report_own` | 403 | Eigene Inhalte dürfen nicht gemeldet werden |
| `cannot_request_deletion_foreign` | 403 | Fremde Inhalte dürfen nicht zur Löschung beantragt werden |
| `deletion_not_supported` | 400 | Für Stories sind keine Löschanfragen vorgesehen |

### Eigene Anfragen abrufen

```
GET /moderation-requests/mine?page=1&limit=20
Authorization: Bearer <JWT>
```

Gibt alle Anfragen des Nutzers zurück – inklusive `status` und
`adminComment` des Admins.

**Antwort (200):** Paginierte Liste (`data`, `meta`), Elemente wie oben.

## Admin-Bereich

Die Bearbeitung erfolgt über das Admin-Dashboard (`/api/v2/admin/moderation-requests`).
Dort gibt es Filter nach Bearbeitungsstatus, Art des Objekts und Art der Anfrage.
Im Detail einer Anfrage können Status und Admin-Kommentar gesetzt werden.

| Methode | Endpunkt | Beschreibung |
|---------|----------|-------------|
| `GET` | `/admin/moderation-requests` | HTML-Übersicht mit Filtern (`status`, `objectType`, `requestType`) |
| `GET` | `/admin/moderation-requests/{id}` | HTML-Detailseite |
| `POST` | `/admin/moderation-requests/{id}/update` | Status + Admin-Kommentar setzen |
| `POST` | `/admin/moderation-requests/{id}/delete-object` | Objekt löschen und Anfrage auf `accepted` setzen |

`POST /admin/moderation-requests/{id}/update` Body:

```json
{
  "status": "accepted",
  "adminComment": "Vielen Dank für die Meldung, der Beitrag wurde entfernt."
}
```

`adminComment` ist optional (leerer String wird als `null` gespeichert).

### Objekt-Löschung über die Admin-JSON-API

Für die JSON-API existieren ressourcen-nahe, idempotente `DELETE`-Endpunkte.
Fehlt das Objekt bereits, wird `204 No Content` geliefert. Falsche
Parent-Zuordnungen liefern `404 object_not_found`.

| `objectType` | Endpunkt |
|---|---|
| `recipe` | `DELETE /admin-api/recipes/{id}` |
| `explore_place` | `DELETE /admin-api/explore/{id}` |
| `forum_post` | `DELETE /admin-api/forums/{forumId}/posts/{postId}` |
| `recipe_review` | `DELETE /admin-api/recipes/{recipeId}/reviews/{reviewId}` |
| `forum_comment` | `DELETE /admin-api/forums/{forumId}/posts/{postId}/comments/{commentId}` |
| `explore_comment` | `DELETE /admin-api/explore/{placeId}/reviews/{reviewId}` |
| `feedback_suggestion` | `DELETE /admin-api/feedback/suggestions/{id}` |
| `feedback_comment` | `DELETE /admin-api/feedback/suggestions/{suggestionId}/comments/{commentId}` |
| `travel_trip` | `DELETE /admin-api/travel/trips/{id}` |
| `travel_event` | `DELETE /admin-api/travel/events/{id}` |
| `travel_accommodation` | `DELETE /admin-api/travel/accommodations/{id}` |
| `travel_ticket` | `DELETE /admin-api/travel/tickets/{id}` |
| `subscription` | `DELETE /admin-api/subscriptions/{id}` |
| `calendar_event` | `DELETE /admin-api/calendar/events/{id}` |
| `story` | `DELETE /admin-api/stories/{id}` |
| `chat_message` | `DELETE /admin-api/chat/messages/{id}` (Hard-Delete) |
| `user` | nicht unterstützt (`user_account_deletion_not_supported`) |

Der Detail-Endpunkt `GET /admin-api/moderation-requests/{id}` liefert
zusätzlich `deleteTarget` mit aufgelösten Parent-IDs und dem passenden
Löschpfad. Das HTML-Dashboard nutzt den session-basierten Endpunkt
`POST /admin/moderation-requests/{id}/delete-object`: Er löscht das Objekt
(idempotent) und setzt die Anfrage anschließend automatisch auf `accepted`.
Ein optionaler `adminComment` wird dabei gespeichert.

## Löschfenster der Bereiche

Die direkten Lösch-Endpunkte der betroffenen Bereiche sind auf
**30 Minuten nach dem Erstellen** eingeschränkt (danach `edit_window_expired`,
HTTP 403). Administratoren können immer löschen.

| Bereich | Endpunkt | Dokumentation |
|---------|----------|---------------|
| Rezepte | `DELETE /recipes/{id}` | `docs/recipes/readme.md` |
| Entdecken | `DELETE /explore/{id}` | `docs/explore/readme.md` |
| Forumsbeiträge | `DELETE /forums/{id}/posts/{postId}` | `docs/forum/readme.md` |
| Forums-Kommentare | `DELETE /forums/{id}/posts/{postId}/comments/{commentId}` | `docs/forum/readme.md` |

Bewertungen bleiben davon unberührt und können weiterhin jederzeit vom
Eigentümer gelöscht werden.
