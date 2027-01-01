# Admin-JSON-API (`/admin-api/*`)

Die Admin-JSON-API stellt alle Funktionen des Admin-Dashboards als maschinenlesbare
REST-API für den Flutter-Client bereit. Sie ist vollständig getrennt vom
session-basierten HTML-Dashboard (`/admin/*`) und verwendet JWT-Authentifizierung.

## Authentifizierung & Sicherheit

Es gibt zwei Autorisierungsstufen:

| Stufe | Token | Zweck |
|-------|-------|-------|
| **Lesen** | Normaler Access-Token (JWT) mit `isAdmin = true` | Listen und Detailansichten |
| **Schreiben** | Kurzlebiger Step-up-Admin-Token (`scope = 'admin'`) | Alle mutierenden Aktionen |

### Step-up-Flow

Mutierende Aktionen erfordern eine **erneute OTP-Bestätigung** („Step-up"),
damit ein gestohlener Alltags-Token keine Admin-Rechte erbt:

1. `POST /admin-api/auth/otp/request` – sendet einen 6-stelligen Code an die
   E-Mail des angemeldeten Admins (aus dem JWT ermittelt, kein freies
   E-Mail-Feld → keine Enumeration). Rate-Limit: 3 Anfragen/Minute.
2. `POST /admin-api/auth/otp/verify` mit `{ "code": "482731" }` – verifiziert
   den Code und liefert `{ access_token, expires_in: 1200, token_type }`.

Der Step-up-Admin-Token:

- ist **20 Minuten** gültig,
- ist **nicht refreshbar** (kein Refresh-Token, kein Verlängern),
- trägt den Claim `scope: 'admin'` und ist damit klar vom normalen
  Access-Token unterscheidbar,
- wird erst nach erneuter DB-Prüfung (`isAdmin = true`) ausgestellt.

HTTPS ist für den gesamten Namespace erzwungen (`RequireHttpsMiddleware`).

## Endpoints

### Auth (Step-up)

| Methode | Pfad | Token |
|---------|------|-------|
| POST | `/admin-api/auth/otp/request` | BearerAuth (isAdmin) |
| POST | `/admin-api/auth/otp/verify` | BearerAuth (isAdmin) |

### Lesen (BearerAuth mit isAdmin)

| Methode | Pfad | Beschreibung |
|---------|------|--------------|
| GET | `/admin-api/dashboard` | Kennzahlen (Nutzer, Reisen, offene Anfragen, Cache) |
| GET | `/admin-api/users?q=&isAdmin=&page=&limit=` | Paginierte Nutzerliste/-suche |
| GET | `/admin-api/users/{id}` | Vollständige Nutzerdetails (ungefiltert, ohne Secrets) |
| GET | `/admin-api/forums` | Forenliste inkl. Mitgliederzahl und Reise-Verknüpfung |
| GET | `/admin-api/forums/{id}` | Forum-Details inkl. verknüpfter Reise und Mitgliederliste (inkl. E-Mail) |
| GET | `/admin-api/arcade` | Arcade-Spiele (auch inaktive) |
| GET | `/admin-api/announcements` | Ankündigungen (auch inaktive/abgelaufene) |
| GET | `/admin-api/recipes` | Rezepte (inkl. Entwürfe) |
| GET | `/admin-api/polls` | Umfragen-Übersicht |
| GET | `/admin-api/polls/{id}` | Umfrage-Details (Fragen, Optionen, Stimmen, Antworten) |
| GET | `/admin-api/travel` | Reisen & Events |
| GET | `/admin-api/travel/trips/{id}` | Reise-Details (Teilnehmer, Unterkünfte, Events, Forum, Abos, Chat) |
| GET | `/admin-api/travel/events/{id}` | Event-Details (Teilnehmer, Chat) |
| GET | `/admin-api/explore/submissions` | Orte-Einreichungen (Statusfilter, Pagination, Zähler) |
| GET | `/admin-api/explore/submissions/{id}` | Einreichungs-Details |
| GET | `/admin-api/subscriptions` | Abo-Liste |
| GET | `/admin-api/subscriptions/{id}` | Abo-Details (Teilnehmer) |
| GET | `/admin-api/moderation-requests` | Moderations-Anfragen (Filter, Pagination, Zähler) |
| GET | `/admin-api/moderation-requests/{id}` | Anfrage-Details |
| GET | `/admin-api/notifications` | Entitäten für Benachrichtigungs-Vorlagen |
| GET | `/admin-api/external-data-cache?data_type=` | Cache-Einträge |

### Schreiben (AdminStepUpToken)

| Methode | Pfad | Beschreibung |
|---------|------|--------------|
| POST | `/admin-api/users` | Neuen Nutzer anlegen (Pflicht: `email`, optional: `discordId`) |
| POST | `/admin-api/travel/trips` | Reise anlegen |
| PUT | `/admin-api/travel/trips/{id}` | Reise bearbeiten |
| DELETE | `/admin-api/travel/trips/{id}` | Reise löschen |
| POST | `/admin-api/travel/trips/{id}/chat` | Gruppenchat erstellen |
| DELETE | `/admin-api/travel/trips/{id}/chat` | Gruppenchat löschen |
| PATCH | `/admin-api/travel/trips/{id}/chat` | Chat-Icon setzen/entfernen |
| POST | `/admin-api/travel/trips/{id}/participants` | Teilnehmer hinzufügen |
| DELETE | `/admin-api/travel/trips/{id}/participants/{userId}` | Teilnehmer entfernen |
| PUT | `/admin-api/travel/trips/{id}/participants/{userId}/role` | Reiseleiter-Rolle setzen |
| PUT | `/admin-api/travel/trips/{id}/participants/{userId}/accommodation` | Unterkunftszuweisung ändern |
| PUT | `/admin-api/travel/trips/{id}/forum` | Forum verknüpfen/trennen |
| POST | `/admin-api/travel/trips/{id}/subscriptions` | Abo verknüpfen |
| DELETE | `/admin-api/travel/trips/{id}/subscriptions/{subscriptionId}` | Abo trennen |
| POST | `/admin-api/travel/trips/{id}/accommodations` | Unterkunft erstellen |
| PUT | `/admin-api/travel/trips/{id}/accommodations/{accId}` | Unterkunft bearbeiten |
| DELETE | `/admin-api/travel/trips/{id}/accommodations/{accId}` | Unterkunft löschen |
| DELETE | `/admin-api/travel/accommodations/{id}` | Katalog-Unterkunft löschen |
| POST | `/admin-api/travel/events` | Event anlegen |
| PUT | `/admin-api/travel/events/{id}` | Event bearbeiten |
| DELETE | `/admin-api/travel/events/{id}` | Event löschen |
| POST | `/admin-api/travel/events/{id}/chat` | Gruppenchat erstellen |
| DELETE | `/admin-api/travel/events/{id}/chat` | Gruppenchat löschen |
| PATCH | `/admin-api/travel/events/{id}/chat` | Chat-Icon setzen/entfernen |
| POST | `/admin-api/travel/events/{id}/participants` | Teilnehmer hinzufügen |
| DELETE | `/admin-api/travel/events/{id}/participants/{userId}` | Teilnehmer entfernen |
| PUT | `/admin-api/travel/events/{id}/participants/{userId}/role` | Veranstalter-Rolle setzen |
| PATCH | `/admin-api/travel/events/{id}/trip` | Event zwischen Reise und Standalone konvertieren |
| POST | `/admin-api/travel/tickets` | Ticket anlegen |
| PUT | `/admin-api/travel/tickets/{id}` | Ticket bearbeiten |
| DELETE | `/admin-api/travel/tickets/{id}` | Ticket löschen |
| POST | `/admin-api/forums` | Forum anlegen (Name, Beschreibung, optionales Bild) |
| PUT | `/admin-api/forums/{id}` | Forum bearbeiten (Name, Beschreibung, Bild setzen/entfernen) |
| DELETE | `/admin-api/forums/{id}` | Forum inkl. Posts, Kommentaren, Votes und Mitgliedschaften löschen |
| POST | `/admin-api/forums/{id}/members` | Nutzer als Mitglied zu einem Forum hinzufügen |
| DELETE | `/admin-api/forums/{id}/members/{userId}` | Nutzer als Mitglied aus einem Forum entfernen (auch bei Reise-Foren) |
| POST | `/admin-api/subscriptions` | Abo anlegen |
| PUT | `/admin-api/subscriptions/{id}` | Abo bearbeiten |
| DELETE | `/admin-api/subscriptions/{id}` | Abo löschen |
| POST | `/admin-api/subscriptions/{id}/participants` | Abo-Teilnehmer hinzufügen |
| PUT | `/admin-api/subscriptions/{id}/participants/{participantId}` | Bezahlstatus ändern |
| DELETE | `/admin-api/subscriptions/{id}/participants/{participantId}` | Abo-Teilnehmer entfernen |
| POST | `/admin-api/polls/{id}/close` | Umfrage schließen |
| DELETE | `/admin-api/polls/{id}` | Umfrage löschen |
| POST | `/admin-api/explore/submissions/{id}/approve` | Einreichung freigeben |
| POST | `/admin-api/explore/submissions/{id}/reject` | Einreichung ablehnen |
| POST | `/admin-api/moderation-requests/{id}/update` | Status + Admin-Kommentar setzen |
| POST | `/admin-api/notifications/send` | Test-/Rundschreiben-Benachrichtigung senden |
| POST | `/admin-api/arcade` | Arcade-Spiel anlegen |
| PUT | `/admin-api/arcade/{id}` | Arcade-Spiel bearbeiten |
| DELETE | `/admin-api/arcade/{id}` | Arcade-Spiel löschen |
| POST | `/admin-api/announcements` | Ankündigung anlegen |
| PUT | `/admin-api/announcements/{id}` | Ankündigung bearbeiten |
| DELETE | `/admin-api/announcements/{id}` | Ankündigung löschen |
| DELETE | `/admin-api/recipes/{id}` | Rezept löschen |
| DELETE | `/admin-api/recipes/{recipeId}/reviews/{reviewId}` | Rezept-Bewertung löschen |
| DELETE | `/admin-api/explore/{id}` | Entdecken-Ort löschen |
| DELETE | `/admin-api/explore/{placeId}/reviews/{reviewId}` | Orts-Bewertung löschen |
| PUT | `/admin-api/forums/{forumId}/posts/{postId}/retention` | Löschschutz (`keepForever`) für einen Forumsbeitrag setzen/aufheben |
| DELETE | `/admin-api/forums/{forumId}/posts/{postId}` | Forumsbeitrag löschen |
| DELETE | `/admin-api/forums/{forumId}/posts/{postId}/comments/{commentId}` | Forums-Kommentar löschen |
| DELETE | `/admin-api/feedback/suggestions/{id}` | Funktionsvorschlag löschen |
| DELETE | `/admin-api/feedback/suggestions/{suggestionId}/comments/{commentId}` | Feedback-Kommentar löschen |
| DELETE | `/admin-api/calendar/events/{id}` | Kalender-Event löschen |
| DELETE | `/admin-api/stories/{id}` | Story löschen |
| DELETE | `/admin-api/chat/messages/{id}` | Chat-Nachricht endgültig löschen |
| DELETE | `/admin-api/external-data-cache/{id}` | Einzelnen Cache-Eintrag löschen |
| DELETE | `/admin-api/external-data-cache?data_type=` | Cache leeren |

## Admin-Nutzerverwaltung

`GET /admin-api/users` liefert eine paginierte Summary-Liste mit
`id`, `email`, `displayName`, `image`, `discordId`, `isAdmin`, `createdAt` und
`lastActiveAt`. `page`/`limit` (max. 100), `q` und `isAdmin` sind optional.

`POST /admin-api/users` (Step-up-Token erforderlich) legt einen neuen Nutzer an:

- `email` (Pflicht, max. 191 Zeichen, wird getrimmt und kleingeschrieben)
- `discordId` (optional, 17–20 Ziffern; leer/null wird als `null` gespeichert)
- Der initiale `displayName` wird aus dem Lokalteil der E-Mail abgeleitet; beim
  ersten Login durchläuft der Nutzer automatisch das Onboarding.
- Fehlercodes: `email_required` (400), `invalid_email` (400),
  `invalid_discord_id` (400), `email_already_exists` (409),
  `discord_id_already_exists` (409).
- Antwort: `201 Created` mit `{ "data": AdminUser }`; Audit-Log-Eintrag
  (`create` / `user`).

`GET /admin-api/users/{id}` liefert alle gespeicherten Details unabhängig von
Sichtbarkeits- oder Privatsphäre-Einstellungen:

- User-Stammdaten (`email`, `displayName`, `birthday`, `discordId`, …)
- alle `UserPreferences` inkl. aller `*Visibility`-Werte und `minecraftChatEnabled` (Minecraft-Chat-Opt-out)
- `SocialInfo` und `ContactInfo` vollständig
- `UserActivity` (`lastActiveAt`, `lastActiveEndpoint`)
- verknüpfte `GameAccount`-Einträge
- Metadaten zu Refresh-, DAV-, LaMetric- und MCP-Tokens sowie
  Push-Subscriptions (max. 50 pro Typ plus Gesamtzahl)

**Nie ausgeliefert:** Passwort-Hashes, Token-Hashes/-Werte, Push-Endpunkte und
Push-Schlüssel.

## Moderations-Löschung

Die ressourcen-nahen `DELETE`-Endpunkte sind idempotent: Fehlt das Objekt
bereits, antworten sie mit `204 No Content`. Falsche Parent-Zuordnungen
(z. B. Beitrag gehört nicht zum angegebenen Forum) liefern
`404 object_not_found`.

`GET /admin-api/moderation-requests/{id}` enthält zusätzlich `deleteTarget`:

```json
{
  "objectType": "forum_post",
  "objectId": "…",
  "label": "Forumsbeitrag",
  "exists": true,
  "deletable": true,
  "method": "DELETE",
  "path": "/admin-api/forums/<forumId>/posts/<postId>",
  "reason": null
}
```

- `user` ist nicht löschbar (`deletable: false`,
  `reason: user_account_deletion_not_supported`).
- Bei bereits gelöschten Objekten ist `exists: false`; der Pfad bleibt für
  idempotente Aufrufe erhalten.
- Das HTML-Dashboard nutzt zusätzlich den session-basierten Endpunkt
  `POST /admin/moderation-requests/{id}/delete-object`, der nach erfolgreicher
  Löschung die Anfrage automatisch auf `accepted` setzt.

## Audit-Log

Jede **mutierende** Aktion erzeugt einen Eintrag in der Tabelle `AdminAuditLog`:

| Feld | Beschreibung |
|------|--------------|
| `adminId` | ID des handelnden Admins |
| `action` | Aktion (z. B. `create`, `delete`, `approve`, `reject`, `add_member`, `remove_member`) |
| `entityType` | Entitätstyp (z. B. `trip`, `forum`, `submission`) |
| `entityId` | Betroffene Entitäts-ID |
| `ipAddress` | Client-IP (unterstützt `X-Forwarded-For`) |
| `userAgent` | User-Agent des Clients |
| `createdAt` | Zeitstempel (UTC) |

Lesende Zugriffe werden bewusst nicht protokolliert.

## Fehlerantworten

Alle Fehler folgen dem einheitlichen Schema:

```json
{ "error": "error_code" }
```

Häufige Fehlercodes: `unauthorized` (401), `token_invalid` (401),
`forbidden` (403), `admin_step_up_required` (403), `invalid_or_expired_code`
(400), `too_many_requests` (429).

## DTO-Referenz

Die vollständige, maschinenlesbare Definition aller Antwort-Schemas
(`AdminUser`, `AdminUserDetail`, `AdminUserPreferences`, `AdminUserSocial`,
`AdminUserContact`, `AdminGameAccount`, `AdminUserTokens`,
`AdminTrip`, `AdminTripDetail`, `AdminEvent`, `AdminEventDetail`,
`AdminForum`, `AdminForumDetail`, `AdminForumMember`, `AdminForumLinkedTrip`,
`AdminPoll`, `AdminPollDetail`, `AdminSubscription`,
`AdminSubmission`, `AdminModerationRequest`, `AdminModerationDeleteTarget`,
`Announcement`, `AdminAuditLogEntry`, …) liegt in
`openapi.yaml` unter dem Tag `Admin API`.
