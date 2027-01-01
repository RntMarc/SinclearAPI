# Forum

Das Forum-Modul ermöglicht es Nutzern, in thematischen Foren Posts zu erstellen,
sich zu vernetzen und zu interagieren. Foren werden von Administratoren erstellt,
Nutzer können beitreten und eigene Beiträge verfassen.

> **Hinweis zu Zeitangaben:** Alle Datum- und Zeitangaben (DateTime) werden ausschließlich in UTC gespeichert und von der API in UTC ausgegeben.

## Datenbank-Tabellen

| Tabelle | Beschreibung |
|---------|-------------|
| `Forum` | Foren mit Name, Beschreibung und optionalem Bild |
| `ForumMember` | Mitgliedschaft von Nutzern in Foren inkl. Benachrichtigungseinstellung |
| `FeedPosts` | Beiträge in Foren mit typisiertem JSON-Inhalt |
| `FeedPostVote` | Upvotes von Nutzern für Beiträge (1x pro Nutzer pro Beitrag) |
| `FeedPostComment` | Kommentare zu Beiträgen (mit Verschachtelung via parentId) |

## Post-Typen

| Typ | Beschreibung |
|-----|-------------|
| `text` | Reiner Textinhalt |
| `music` | Textanmerkungen + Liste von Streaming-URLs |
| `video` | Textanmerkungen + Liste von Video-URLs |
| `web` | Textanmerkungen + Liste von beliebigen URLs |

## JSON-Content-Strukturen

### text
```json
{ "text": "string (required)" }
```

### music
```json
{
  "text": "string (optional)",
  "urls": [
    { "platform": "spotify|apple_music|youtube_music|youtube|other", "url": "string" }
  ]
}
```

### video
```json
{
  "text": "string (optional)",
  "urls": [
    { "platform": "youtube|peertube|odysee|tv_mediathek|other", "url": "string" }
  ]
}
```

### web
```json
{
  "text": "string (optional)",
  "urls": ["string (URL)", "string (URL)", ...]
}
```

## API-Endpunkte

| Methode | Pfad | Auth | Beschreibung |
|---------|------|------|-------------|
| `GET` | `/forums` | JWT | Alle Foren auflisten (`all=1` für inkl. Reise-Foren) |
| `GET` | `/forums/feed` | JWT | Post-Feed über alle sichtbaren Foren; filter- und sortierbar |
| `POST` | `/forums` | JWT + Admin | Neues Forum erstellen |
| `GET` | `/forums/{id}` | JWT | Forum-Details abrufen |
| `PUT` | `/forums/{id}` | JWT + Admin | Forum bearbeiten |
| `DELETE` | `/forums/{id}` | JWT + Admin | Forum löschen |
| `POST` | `/forums/{id}/members` | JWT | Forum beitreten |
| `DELETE` | `/forums/{id}/members` | JWT | Forum verlassen |
| `GET` | `/forums/{id}/members` | JWT | Mitglieder auflisten |
| `PUT` | `/forums/{id}/members/notifications` | JWT | Benachrichtigung umschalten |
| `GET` | `/forums/{id}/posts/drafts` | JWT | Eigene Entwürfe im Forum (nur eigener Nutzer) |
| `GET` | `/forums/{id}/posts` | JWT | Posts im Forum (paginiert) |
| `POST` | `/forums/{id}/posts` | JWT | Post erstellen (nur Mitglieder) |
| `GET` | `/forums/{id}/posts/{postId}` | JWT | Einzelnen Post abrufen |
| `PUT` | `/forums/{id}/posts/{postId}` | JWT | Post bearbeiten (nur Eigentümer) |
| `PUT` | `/forums/{id}/posts/{postId}/retention` | JWT + Admin | Löschschutz (`keepForever`) für einen Post setzen/aufheben |
| `DELETE` | `/forums/{id}/posts/{postId}` | JWT | Post löschen |
| `POST` | `/forums/{id}/posts/{postId}/publish` | JWT | Entwurf veröffentlichen |
| `POST` | `/forums/{id}/posts/{postId}/vote` | JWT | Post upvoten |
| `DELETE` | `/forums/{id}/posts/{postId}/vote` | JWT | Vote zurückziehen |
| `GET` | `/forums/{id}/posts/{postId}/comments` | JWT | Kommentare abrufen (Baumstruktur) |
| `POST` | `/forums/{id}/posts/{postId}/comments` | JWT | Kommentar erstellen |
| `PUT` | `/forums/{id}/posts/{postId}/comments/{commentId}` | JWT | Kommentar bearbeiten |
| `DELETE` | `/forums/{id}/posts/{postId}/comments/{commentId}` | JWT | Kommentar löschen |

## Reise-verknüpfte Foren

Foren können mit einer Reise verknüpft werden (über `TravelTrip.forumId`).

**Verhalten in der Foren-Liste (`GET /forums`):**
- Mitreisende der Reise (die automatisch Mitglieder sind) sehen das
  verknüpfte Forum in der Liste.
- Nicht-Mitglieder der Reise sehen das Forum **nicht** in der Liste.
- Mit `all=1` kann die Filterung übersprungen werden (alle Foren sichtbar).

**Mitgliedschaft:**
- Mitreisende der Reise werden automatisch in das Forum eingetragen.
- Einmal verknüpft, kann das Forum **nicht verlassen** werden
  (liefert `403 cannot_leave_trip_forum`).
- Die Reise-Detail-API (`GET /trips/{id}`) gibt `forumId` und `forum`-Objekt
  zurück, damit der Client den Forum-Tab anzeigen kann.

**Löschung:** Beim Löschen der Reise (`DELETE /trips/{id}`) wird das
verknüpfte Forum vollständig mitgelöscht (inkl. Posts, Votes, Kommentare und
Mitgliedschaften).

## Foren verwalten

### Foren auflisten
```
GET /forums?page=1&limit=20
→ 200 { "data": [...], "meta": { "page": 1, "limit": 20, "total": 5, "totalPages": 1 } }
```

Jeder Eintrag enthält `isMember` (boolean), das angibt, ob der eingeloggte Nutzer Mitglied ist, sowie `isTripLinked` (boolean), das markiert, ob das Forum mit einer Reise verknüpft ist (und daher nicht verlassen werden kann). Das Feld `isMember` wird u. a. verwendet, um die Notification-Denylist „Nur Mitglieds-Foren" zu bedienen.

### Post-Feed über alle Foren
```
GET /forums/feed?page=1&limit=20
GET /forums/feed?membersOnly=1
GET /forums/feed?sort=interactions&interactionDays=30
GET /forums/feed?sort=interactions&interactionDays=30&onlyWithInteractions=1
→ 200 { "data": [...], "meta": { "page": 1, "limit": 20, "total": 42, "totalPages": 3 } }
```

Zeigt Posts über alle Foren gemischt, die der Nutzer sehen kann
(öffentliche Foren + Reise-Foren, in denen er Mitglied ist).

| Parameter | Typ | Default | Beschreibung |
|-----------|-----|---------|--------------|
| `page` | int | `1` | Seitennummer |
| `limit` | int | `20` | Einträge pro Seite (max. 100) |
| `membersOnly` | bool | `false` | Nur Foren, in denen der Nutzer Mitglied ist |
| `sort` | enum | `newest` | `newest` oder `interactions` |
| `interactionDays` | int | – | Zeitfenster (1–3650 Tage) für den Interaktionsscore; nur bei `sort=interactions` |
| `onlyWithInteractions` | bool | `false` | Blendet Posts mit `interactionScore = 0` aus |

**Sortierung:**
- `sort=newest`: neueste zuerst (`createdAt DESC`).
- `sort=interactions`: höchster Interaktionsscore zuerst, bei Gleichstand neueste zuerst.

**Interaktionsscore:**

```
interactionScore = Upvotes + 2 × Kommentare
```

- Ohne `interactionDays` werden alle Interaktionen seit Erstellung gezählt.
- Mit `interactionDays` zählen nur Interaktionen innerhalb der letzten X Tage.
- Kommentare zählen nur, wenn `text IS NOT NULL` (nicht soft-deleted).
- `upvoteCount` und `commentCount` bleiben immer All-Time-Werte.
- Posts ohne Interaktionen im Zeitfenster werden standardmäßig **nicht** ausgeblendet; sie haben `interactionScore = 0` und stehen ganz unten. Mit `onlyWithInteractions=1` können sie ausgeblendet werden.
- Ungültige Werte liefern `400 invalid_sort` bzw. `400 invalid_interaction_days`.

Jeder Eintrag enthält zusätzlich:
- `forumName`: Name des Forums (zur Anzeige)
- `forumId`: Forum-ID (für Navigation)
- `interactionScore`: gewichteter Score (ggf. auf das Zeitfenster begrenzt)

### Forum löschen (Admin)
```
DELETE /forums/{id} → 204
```

Löscht das Forum inklusive aller Posts, Kommentare, Votes und Mitgliedschaften.
Der Endpunkt ist nur für Administratoren erreichbar.

### Forum erstellen (Admin)
```
POST /forums
Body: { "name": "Musik-Tausch", "description": "Tauscht eure Lieblingssongs", "image": null }
→ 201 { "data": { "id": "...", "name": "Musik-Tausch", ... } }
```

**Forum-Bild:**
Das optionale `image`-Feld akzeptiert ein Base64-kodiertes Bild.

| Eigenschaft | Limit |
|-------------|-------|
| Dateigröße (Base64-decodiert) | Max. 200 KB |
| Erlaubte Formate | JPEG, PNG, WebP |
| Max. Breite | 1000 Pixel |
| Max. Höhe | 1000 Pixel |

**Beispiel-Request:**
```json
{
  "name": "Fotografie",
  "description": "Fotografie-Tipps und -Tricks",
  "image": "/9j/4AAQSkZJRgABAQEASABIAAD..."
}
```

**Bild entfernen:**
```json
{
  "image": null
}
```

**Fehlercodes:**

| Code | Beschreibung |
|------|-------------|
| `invalid_image` | Ungültiges Bild oder leerer String |
| `invalid_image_encoding` | Base64-Dekodierung fehlgeschlagen |
| `image_too_large` | Dateigröße überschreitet 200 KB |
| `invalid_image_format` | Datei ist kein gültiges Bild |
| `unsupported_image_format` | Format nicht erlaubt (nur JPEG, PNG, WebP) |
| `image_dimensions_too_large` | Abmessungen überschreiten 1000x1000 Pixel |

### Forum-Details abrufen
```
GET /forums/{id}
→ 200 { "data": { "id": "...", "name": "...", "memberCount": 12, "isMember": true, "isTripLinked": false, "notificationsEnabled": true, ... } }
```

Die Antwort enthält zusätzlich `isMember`, `isTripLinked` und `notificationsEnabled` für den eingeloggten Nutzer.

## Mitgliedschaft

### Forum beitreten
```
POST /forums/{id}/members → 204
```

### Forum verlassen
```
DELETE /forums/{id}/members → 204
```

### Mitglieder auflisten
```
GET /forums/{id}/members
→ 200 { "data": [{ "userId": "...", "displayName": "...", "notificationsEnabled": true, ... }] }
```

> **Admin-Verwaltung:** Administratoren können Foren-Metadaten, Bilder und
> Mitgliederlisten (Hinzufügen und Entfernen beliebiger Nutzer, auch bei
> Reise-Foren) über das Web-Dashboard (`/admin/forums/{id}`) sowie die
> Admin-JSON-API (`GET /admin-api/forums/{id}`, `POST /admin-api/forums/{id}/members`,
> `DELETE /admin-api/forums/{id}/members/{userId}`) verwalten. Siehe
> `docs/admin/api.md` und `docs/admin/readme.md`.

### Benachrichtigung umschalten
```
PUT /forums/{id}/members/notifications
Body: { "notificationsEnabled": false }
→ 204
```

## Posts

### Posts auflisten
```
GET /forums/{id}/posts?page=1&limit=20
→ 200 { "data": [...], "meta": { "page": 1, "limit": 20, "total": 42, "totalPages": 3 } }
```

Jeder Eintrag enthält:
- `upvoteCount`: Anzahl der Upvotes
- `commentCount`: Anzahl der Kommentare
- `hasVoted`: Ob der aktuelle Nutzer bereits gevotet hat

### Post erstellen
```
POST /forums/{id}/posts
Body: { "type": "music", "content": { "text": "Schaut euch das an!", "urls": [{ "platform": "spotify", "url": "https://open.spotify.com/..." }] } }
→ 201 { "data": { "id": "...", "type": "music", "content": { ... }, "isDraft": true, ... } }
```

**Bedingungen:**
- Nur Mitglieder des Forums dürfen posten
- `type` ist optional, Default ist `text`
- `content` muss der Struktur des jeweiligen Typs entsprechen
- `isDraft` ist optional, Default ist `true` (Entwurf)
- Entwürfe lösen keine Benachrichtigungen aus

### Entwürfe

Forum-Beiträge werden standardmäßig als Entwurf erstellt (`isDraft: true`).
Entwürfe sind nur für den Ersteller sichtbar und lösen keine Benachrichtigungen aus.

**Entwurf veröffentlichen:**
```
POST /forums/{id}/posts/{postId}/publish
→ 200 { "data": { "id": "...", "isDraft": false, ... } }
```

**Veröffentlichungsrechte:**
- Eigentümer: Ja
- Administrator: Ja

**Entwürfe auflisten:**
```
GET /forums/{id}/posts/drafts?page=1&limit=20
→ 200 { "data": [...], "meta": { "page": 1, "limit": 20, "total": 5, "totalPages": 1 } }
```

Zeigt nur die eigenen Entwürfe des eingeloggten Nutzers im Forum.

### Post bearbeiten
```
PUT /forums/{id}/posts/{postId}
Body: { "content": { "text": "Bearbeiteter Text" } }
→ 200 { "data": { ... } }
```

Nur der Eigentümer darf seinen Post bearbeiten.

### Post löschen
```
DELETE /forums/{id}/posts/{postId} → 204
```

**Löschberechtigung:**

| Bedingung | Erlaubt? |
|-----------|----------|
| Admin | Ja (immer) |
| Eigentümer + ≤30 Min. | Ja |
| Eigentümer + >30 Min. | Nein |
| Fremder Nutzer | Nein |

Nach Ablauf des 30-Minuten-Fensters kann eine Lösch-Anfrage über
`POST /moderation-requests` gestellt werden
(siehe `docs/moderation-requests/readme.md`).

### Aufbewahrung

Forum-Posts werden nach **3 Jahren automatisch gelöscht**. Der Stichtag ist
`FeedPosts.createdAt`; bei veröffentlichten Posts wird dieser beim
Veröffentlichen auf den aktuellen Zeitpunkt gesetzt. Entwürfe werden
ebenfalls nach 3 Jahren gelöscht.

**Ausnahme (`keepForever`):** Administratoren können einzelne Beiträge über
`PUT /forums/{id}/posts/{postId}/retention` (Body: `{ "keepForever": true|false }`)
oder im Admin-Dashboard (`/admin/forums/{id}`) bzw. über
`PUT /admin-api/forums/{forumId}/posts/{postId}/retention` dauerhaft von der
automatischen Löschung ausnehmen. Das Flag `keepForever` wird in allen
Post-Antworten (`FeedPost`) zurückgegeben.

Beim Löschen eines Posts werden seine Kommentare und Votes mitgelöscht. Die
Bereinigung läuft täglich als Cron-Task `cleanup_forum_posts` in Batches von
500 (siehe `docs/CRON.md`). Verwaiste Kommentare/Votes ohne zugehörigen Post
werden dabei zusätzlich entfernt.

## Upvotes

Jeder Nutzer kann pro Post genau einmal upvoten. Das Setzen eines
bereits vorhandenen Upvotes gibt `409 Conflict` zurück.

```
POST /forums/{id}/posts/{postId}/vote → 204
DELETE /forums/{id}/posts/{postId}/vote → 204
```

## Kommentare

Nutzer können zu jedem Post Kommentare verfassen und aufeinander antworten.
Kommentare werden als verschachtelte Baumstruktur zurückgegeben.

### Kommentare abrufen
```
GET /forums/{id}/posts/{postId}/comments
→ 200 { "data": [...], "meta": { "total": 5 } }
```

### Kommentar erstellen
```
POST /forums/{id}/posts/{postId}/comments
Body: { "text": "Toller Song!", "parentId": null }
→ 201 { "data": { "id": "...", "text": "Toller Song!", ... } }
```

### Kommentar bearbeiten
```
PUT /forums/{id}/posts/{postId}/comments/{commentId}
Body: { "text": "Bearbeiteter Kommentar" }
→ 200 { "data": { ... } }
```

**Bedingungen:**
- Nur der Eigentümer darf bearbeiten
- Max. 10 Minuten nach Erstellung

### Kommentar löschen
```
DELETE /forums/{id}/posts/{postId}/comments/{commentId} → 204
```

**Verhalten:**
- **Hat Antworten:** Soft-Delete — `text` wird auf `NULL` gesetzt, Struktur bleibt erhalten
- **Keine Antworten:** Hard-Delete — Eintrag wird komplett entfernt
- Leere Eltern-Kommentare werden rekursiv mitgelöscht

**Löschberechtigung:**
- Admin: Ja (immer)
- Eigentümer: nur innerhalb von 30 Minuten nach Erstellung
- Nach Ablauf des Fensters: Nein (stattdessen Lösch-Anfrage über `POST /moderation-requests`)
