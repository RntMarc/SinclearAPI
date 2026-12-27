# Stories

Die Story-Funktion ermöglicht es Nutzern, kurzlebige Bild-Stories zu veröffentlichen.
Stories sind nach der Veröffentlichung genau **7 Tage** für alle authentifizierten
Nutzer sichtbar und laufen danach automatisch ab (`expiresAt = createdAt + 7 Tage`).

> **Hinweis zu Zeitangaben:** Alle Datum- und Zeitangaben (DateTime) werden ausschließlich in UTC gespeichert und von der API in UTC ausgegeben. Das Format ist `YYYY-MM-DD HH:MM:SS` (24h, ohne Zeitzonenindikatoren). Clients sind eigenständig für die Konvertierung lokaler Zeitangaben nach UTC vor dem Senden und von UTC in die lokale Zeitzone bei der Anzeige verantwortlich. Die API führt keine Zeitzonenkonvertierung durch.

## Datenbank-Tabellen

| Tabelle | Beschreibung |
|---------|-------------|
| `Story` | Eine Story (Bild + optionale Caption, optionales `tripId` für Reise-Erinnerungen) mit `createdAt` und `expiresAt` (7 Tage) |
| `StoryOverlay` | Optionale interaktive Hitbox-Overlays einer Story (`mention`, `forum_post`, `explore_place`, `recipe`; normalisierte Koordinaten `0..1` + Drehwinkel, FK `ON DELETE CASCADE` auf `Story`) |
| `StoryView` | Gesehen-Status: welcher Nutzer hat welche Story wann gesehen (Unique `storyId` + `userId`) |
| `StoryReaction` | Emoji-Reaktion: genau eine pro Nutzer und Story (Unique `storyId` + `userId`) |

Migrationen: `database/migrations/create_stories_table.sql`,
`database/migrations/create_story_views_table.sql`,
`database/migrations/20261122000000_create_story_reactions.sql` und
`database/migrations/20261227143000_create_story_overlays.sql`.

## Endpunkte (alle authentifiziert, Basis `/api/v2`)

| Methode | Pfad | Beschreibung |
|---------|------|--------------|
| `GET` | `/stories` | Story-Feed: aktive Stories (< 7 Tage), gruppiert nach Nutzer (Name, Avatar, Stories, Gesehen-Status); Gruppen nach neuester Story, zuletzt aktive Nutzer zuerst |
| `POST` | `/stories` | Neue Story erstellen (Body: `image` als Base64, optional `caption`, optional `tripId` für laufende Reise, optional `overlays` für interaktive Hitboxen) |
| `GET` | `/stories/{id}` | Einzelne Story inkl. Autor, `tripId`/`tripName`, Gesehen-Status und `viewCount` (abgelaufene Reise-Erinnerungen nur für Teilnehmer/Admins) |
| `DELETE` | `/stories/{id}` | Eigene Story löschen (nur Ersteller oder Admin) |
| `PUT` | `/stories/{id}/memory` | Eigene Story nachträglich einer Reise als Erinnerung zuordnen (`createdAt` im Zeitraum `± 1 Tag`) |
| `DELETE` | `/stories/{id}/memory` | Verknüpfung zu Reise-Erinnerungen lösen (Story bleibt erhalten; Ersteller, Reiseleiter oder Admin) |
| `POST` | `/stories/{id}/view` | Story für den aktuellen Nutzer als gesehen markieren (idempotent) |
| `GET` | `/stories/{id}/viewers` | Liste der Nutzer, die die Story gesehen haben (nur Ersteller oder Admin) |
| `GET` | `/stories/{id}/reactions` | Alle Emoji-Reaktionen der Story (neueste zuerst) |
| `PUT` | `/stories/{id}/reaction` | Eigene Reaktion setzen oder ersetzen (Ersteller ausgeschlossen) |
| `DELETE` | `/stories/{id}/reaction` | Eigene Reaktion entfernen (idempotent) |

### Story erstellen (`POST /stories`)

Request-Body:

```json
{
  "image": "<base64: JPEG/PNG/WebP, max. 1 MB, max. 2000x2000 px>",
  "caption": "Optionale Bildunterschrift (max. 1000 Zeichen)",
  "tripId": "550e8400-e29b-41d4-a716-446655440099",
  "overlays": [
    {
      "type": "mention",
      "targetId": "550e8400-e29b-41d4-a716-446655440002",
      "x": 0.48,
      "y": 0.62,
      "width": 0.32,
      "height": 0.08,
      "rotation": -0.05
    }
  ]
}
```

Die Bildvalidierung nutzt den zentralen `ImageService` (gleiche Regeln wie bei
Rezepten). Fehlerantworten: `invalid_image`, `invalid_image_encoding`,
`image_too_large`, `invalid_image_format`, `unsupported_image_format`,
`image_dimensions_too_large`, `invalid_caption`, `invalid_trip_id`,
`invalid_overlays` (400), `overlay_target_not_public` (403),
`overlay_target_not_found` (404).

#### Interaktive Overlays (`overlays`)

Rein visuelle Bearbeitungen (Filter, Zeichnungen, Unkenntlichmachung, Textboxen,
Chat-/Emoji-Sticker sowie Snapshot-Sticker für Uhrzeit, Standort und Wetter)
werden vom Client direkt in das hochgeladene Bild gerendert. Interaktive
Elemente werden **zusätzlich** über das optionale Array `overlays` (max. 10
Einträge) übermittelt, damit der Story-Viewer exakte antippbare Hitboxen über
dem Bild anbieten kann:

| `type` | Ziel (`targetId`) | Serverseitige Sichtbarkeitsprüfung | Aufgelöste Felder |
|--------|-------------------|-----------------------------------|-------------------|
| `mention` | `User.id` | Nutzer existiert; löst für erwähnte Nutzer (außer Autor) `story_mention` statt `story_post` aus | `label = displayName`, `parentId = null` |
| `forum_post` | `FeedPosts.id` | Beitrag existiert, `isDraft = 0` und gehört zu einem **öffentlichen** Forum (`!isTripLinked`) | `label` aus Beitragstitel/-text, `parentId = forumId` |
| `explore_place` | `DiscoverPlace.id` | Ort existiert | `label = name`, `parentId = null` |
| `recipe` | `Recipe.id` | Rezept existiert und ist veröffentlicht (`isDraft = 0`) | `label = title`, `parentId = null` |

Koordinaten (`x`, `y` als Mittelpunkt in `[0, 1]`, `width`, `height` in
`[0.005, 1]`, `rotation` in Radiant) beziehen sich normalisiert auf das
hochgeladene Bild. Beim Abruf (`GET /stories`, `GET /stories/{id}` und
`GET /trips/{id}/memories`) liefert jedes Story-Objekt `overlays: [...]` inkl.
`available: bool` (Batch-geprüft ohne N+1), sodass Clients gelöschte oder
nachträglich depublizierte Ziele sauber als „nicht mehr verfügbar“ kennzeichnen
können.

Antworten:

- `201` – neue Story erstellt.
- `200` – das hochgeladene Bild ist byte-identisch mit der **letzten eigenen
  Story** (Dedupe über `SHA-256` der dekodierten Bildbytes). Es wird keine
  neue Story angelegt und keine `story_post`-Notification versendet; die
  bestehende Story wird zurückgegeben.

#### Retry-Dedupe

Bei schlechter Verbindung wiederholt der Client den Upload nach einem Timeout,
obwohl der Server die Story bereits gespeichert hat. Damit daraus keine
doppelte Story wird, vergleicht die API das Bild mit der letzten eigenen Story:

- Verglichen werden die **dekodierten Bildbytes** (nicht der Base64-String),
  damit unterschiedliche Base64-Formatierung keine Rolle spielt.
- Es gibt **kein Zeitfenster**: Ist die letzte eigene Story bildgleich, wird
  sie zurückgegeben — auf welchem Alter sie auch immer ist.
- Prüfung und Insert laufen transaktional; die `User`-Zeile wird per
  `SELECT … FOR UPDATE` gesperrt, sodass auch parallele Retries keine zwei
  Einträge erzeugen.
- Ein bewusster Re-Post desselben Bildes direkt nach der letzten eigenen Story
  wird dadurch ebenfalls als Duplikat behandelt (die bestehende Story wird
  zurückgegeben).

### Story-Feed (`GET /stories`)

Die Gruppen sind nach der jeweils **neuesten Story** des Autors sortiert: der
zuletzt aktive Autor steht am weitesten links, danach absteigend die älteren.
Nur die neueste Story eines Autors bestimmt dessen Position. Innerhalb einer
Gruppe sind die Stories chronologisch sortiert (älteste zuerst).

Antwort (gruppiert nach Autor, Gruppen nach neuester Story, Stories je Gruppe älteste zuerst):

```json
{
  "data": [
    {
      "userId": "550e8400-e29b-41d4-a716-446655440000",
      "displayName": "Marc",
      "avatar": "<base64 Profilbild>",
      "stories": [
        {
          "id": "550e8400-e29b-41d4-a716-446655440001",
          "image": "<base64 Story-Bild>",
          "caption": "Urlaub!",
          "overlays": [],
          "createdAt": "2026-08-15 12:00:00",
          "expiresAt": "2026-08-22 12:00:00",
          "viewed": false
        }
      ]
    }
  ]
}
```

Abgelaufene Stories (`expiresAt <= now`) werden weder im Feed noch einzeln
eingeschränkt angezeigt – `GET /stories/{id}` liefert sie weiterhin, solange
sie nicht gelöscht wurden.

### Story-Viewer abrufen (`GET /stories/{id}/viewers`)

Gibt die Liste aller Nutzer zurück, die die angegebene Story gesehen haben.
Nur der **Ersteller** der Story (oder ein Admin) darf diese Liste abrufen.
Die Sortierung erfolgt nach Sichtzeitpunkt (neueste zuerst).
Der Autor selbst wird **nicht** in der Liste angezeigt.

Antwort:

```json
{
  "data": [
    {
      "userId": "550e8400-e29b-41d4-a716-446655440002",
      "displayName": "Bob",
      "avatar": "<base64 Profilbild>",
      "viewedAt": "2026-08-16 10:30:00"
    },
    {
      "userId": "550e8400-e29b-41d4-a716-446655440003",
      "displayName": "Charlie",
      "avatar": null,
      "viewedAt": "2026-08-16 09:15:00"
    }
  ]
}
```

Fehlerantworten:
- `403` (`forbidden`): Der anfragende Nutzer ist weder Ersteller noch Admin.
- `404` (`story_not_found`): Die Story existiert nicht.

### Reaktionen (`/stories/{id}/reaction(s)`)

Nutzer können auf fremde Stories mit genau einem Emoji reagieren. Die
Allowlist ist eigenständig (unabhängig von Chat-Reaktionen) und wird
normalisiert gespeichert (Unicode-Variation-Selectoren entfernt):
`👍 ❤ 😂 😮 😢 🎉 🔥 👏`.

Semantik:
- Genau **eine** Reaktion pro Nutzer und Story. Ein anderes Emoji ersetzt die
  bisherige Reaktion.
- Der **Ersteller** der Story darf nicht auf die eigene Story reagieren
  (`403 forbidden`).
- `PUT` und `DELETE` sind idempotent (kein Toggle-Retry-Problem).
- `GET` ist für alle authentifizierten Nutzer erlaubt.

Reaktion setzen/ersetzen (`PUT /stories/{id}/reaction`):

```json
{ "emoji": "🔥" }
```

Antwort von `GET`, `PUT` und `DELETE` (neueste zuerst):

```json
{
  "data": [
    {
      "userId": "550e8400-e29b-41d4-a716-446655440002",
      "displayName": "Bob",
      "avatar": "<base64 Profilbild>",
      "emoji": "🔥",
      "createdAt": "2026-08-16 10:30:00"
    }
  ]
}
```

Fehlerantworten:
- `400` (`invalid_emoji`): Emoji fehlt oder ist nicht in der Allowlist.
- `403` (`forbidden`): Der Ersteller versucht, auf die eigene Story zu reagieren.
- `404` (`story_not_found`): Die Story existiert nicht.

## Berechtigungen

- Alle authentifizierten Nutzer dürfen Stories **erstellen, lesen und als gesehen markieren**.
- Nur der **Ersteller** (oder ein Admin) darf eine Story **löschen**.
- Nur der **Ersteller** (oder ein Admin) darf die **Viewer-Liste** einer Story abrufen (`GET /stories/{id}/viewers`).
- Alle authentifizierten Nutzer dürfen auf fremde Stories **reagieren** (der Ersteller nicht auf die eigene).
- `StoryView`- und `StoryReaction`-Einträge werden beim Löschen der Story automatisch entfernt (FK `ON DELETE CASCADE`).
- Verweise aus `DirectMessage.replyToStoryId` werden beim Löschen der Story explizit sowie per FK (`ON DELETE SET NULL`) auf `NULL` gesetzt; `DirectMessage.isStoryReply` bleibt erhalten, damit Chat-Antworten *„Story nicht mehr verfügbar“* anzeigen können.

## Antworten auf Stories

Nutzer können auf fremde, aktive Stories (`expiresAt > now`) direkt im 1:1-Chat
mit dem Story-Autor antworten. Der Chat sendet dafür eine reine Textnachricht
mit `replyToStoryId` über den bestehenden Centrifugo-Publish-Proxy (bzw.
REST-Fallback `POST /chat/conversations/{id}/messages`). Details zu Validierung,
DTO (`replyToStory`), Fehlercodes und Notification-Body:
[Chat-Dokumentation](../chat/readme.md#antworten-auf-stories).

## Melden & Anmerken von Stories

Stories können über das Moderations-Anfragensystem (`POST /moderation-requests`,
siehe `docs/moderation-requests/readme.md`) gemeldet oder angemerkt werden:

| Aktion | `requestType` | Fremde Story | Eigene Story |
|--------|---------------|--------------|--------------|
| Melden | `report` | erlaubt | verboten (`cannot_report_own`, 403) |
| Anmerken | `other` | erlaubt | erlaubt |
| Löschwunsch | `deletion` | verboten | verboten (`deletion_not_supported`, 400) |

- `objectType` ist `story`, `objectId` die ID der Story.
- **Keine Löschanfragen:** Stories werden vom Ersteller jederzeit selbst über
  `DELETE /stories/{id}` gelöscht – ohne Beteiligung eines Admins. Ein
  `deletion`-Antrag für eine Story wird daher immer mit
  `deletion_not_supported` (400) abgelehnt.

## Sichtbarkeits- und Aufbewahrungsregel

Die Sichtbarkeit wird über `expiresAt` gesteuert:
- Die API setzt beim Erstellen `expiresAt = createdAt + 7 Tage` (SQL: `DATE_ADD(NOW(3), INTERVAL 7 DAY)`).
- Der Feed filtert mit `expiresAt > NOW(3)`.
- Abgelaufene Stories bleiben noch **30 Tage** über `GET /stories/{id}` (z. B. für Moderation) erreichbar und können jederzeit per `DELETE /stories/{id}` vom Ersteller gelöscht werden.
- Nach Ablauf der 30-tägigen Kulanzfrist (`expiresAt < NOW(3) - 30 Tage`) entfernt der tägliche Cron-Task `cleanup_expired_stories` reguläre Stories (`tripId IS NULL`) inklusive `StoryView` und `StoryReaction` automatisch (siehe [CRON.md](../CRON.md)).

## Reise-Erinnerungen

Eine Story kann über `tripId` einer aktiven Reise zugeordnet werden, an der der
Ersteller teilnimmt (`state = 'active'` und Zeitpunkt innerhalb von
`start..end ± 1 Tag` in der Reise-Zeitzone):

- **Beim Erstellen (`POST /stories`):** optionales `tripId` (geprüft gegen
  aktuellen Zeitpunkt).
- **Nachträglich (`PUT /stories/{id}/memory`):** Body `{ "tripId": "..." }`
  (nur Ersteller oder Admin; geprüft gegen `story.createdAt`).
- **Lösen (`DELETE /stories/{id}/memory`):** setzt `tripId = NULL`, die Story
  selbst bleibt erhalten (Ersteller, Reiseleiter `leader` oder Admin).
- **Zugriff nach Ablauf:** Abgelaufene Erinnerungen sind ausschließlich für
  aktuelle Teilnehmer der Reise und Admins abrufbar (`403 forbidden` für Nicht-
  und Ex-Teilnehmer) — das gilt für `GET /stories/{id}`, `POST /stories/{id}/view`
  sowie die Reaktions-Endpunkte.
- **Aufbewahrung:** Erinnerungen bleiben dauerhaft gespeichert; `StoryView`-
  und `StoryReaction`-Einträge werden nach der 30-Tage-Kulanzfrist dennoch
  bereinigt. Beim Löschen der gesamten Reise werden zugeordnete Stories per
  `ON DELETE CASCADE` (und expliziter Bereinigung von
  `DirectMessage.replyToStoryId`) sofort mitgelöscht.
- Galerie-Abruf und ZIP-Export liegen unter `/trips/{id}/memories` und
  `/trips/{id}/memories/download` (siehe [travel/readme.md](../travel/readme.md)).
