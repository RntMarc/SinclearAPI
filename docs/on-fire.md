# On Fire (Interaktions- & Flammen-Stufensystem)

Das **On Fire**-System belohnt regelmäßige Aktivität in Beyond mit einer mehrstufigen, theme-angepassten Flamme (**Stufe 1 bis 10**) rund um das Profilbild.

## Grundprinzip

- **Tagespunkte:** Jede aktivierte Interaktion erzeugt einen `OnFireEvent`-Eintrag und erhöht den Tageszähler in `OnFireDailySummary` (berechnet in `UserPreferences.timezone`, Fallback `OnFireConfig.defaultTimezone` = `Europe/Berlin`).
- **Stufen 1–10:** Die Schwellenwerte liegen in `OnFireConfig.levelThresholds` (Standard: `[1, 2, 3, 4, 5, 6, 7, 8, 9, 10]` — 1:1 zu den Rängen 1–10).
- **Aktivitätsfenster (`minActiveMode`):**
  - `end_of_next_day` *(Standard)*: Eine erreichte Stufe bleibt mindestens bis `23:59:59.999` des Folgetags (in der Nutzer-Zeitzone) aktiv.
  - `rolling_24h`: Die Stufe bleibt exakt 24 Stunden ab Erreichen aktiv.
- **Kein vorzeitiges Abstufen:** Erreicht ein Nutzer am Folgetag weniger Punkte als seine noch aktive Stufe, bleibt die höhere Stufe bis `expiresAt` erhalten. Bei gleicher Stufe wird `expiresAt` verlängert; bei höherer Stufe wird sofort hochgestuft und ein `on_fire_updated`-Event auf den Centrifugo-Channel `user:<userId>` veröffentlicht.
- **Best-Effort:** `OnFireService::record()` schluckt interne Fehler und loggt sie — Kernfunktionen (Chat, Stories, Forum, …) schlagen niemals wegen On Fire fehl.

## Scopes & Limits

Jede Regel in `OnFireRule` hat:
- `enabled`: Regel aktiv/inaktiv
- `points`: Punkte pro gültigem Event
- `dailyMaxCount`: Tageslimit (`0` = unbegrenzt)
- `scope`:
  - `global`: Limit gilt pro Nutzer und Tag
  - `per_contact`: Limit gilt pro Kontakt (bei 1:1-Chats `otherUserId`, bei Gruppen-Chats `group:<conversationId>`)
  - `per_target`: Limit gilt pro Zielobjekt (z. B. Post, Umfrage, Reise, Rezept, Ort, Vorschlag)
- `cooldownSeconds`: Mindestabstand zwischen zwei Events derselben Regel

## Konfigurierbarer Regelkatalog (Defaults)

| `actionKey` | Kategorie | Punkte | Scope | Limit/Tag | Cooldown |
| --- | --- | :---: | --- | :---: | :---: |
| `chat_message` | Chat | 1 | `per_contact` | 1 | 0 s |
| `chat_reaction` | Chat | 1 | `per_contact` | 1 | 0 s |
| `story_post` | Stories | 1 | `global` | 5 | 0 s |
| `story_reaction` | Stories | 1 | `per_contact` | 1 | 0 s |
| `story_view` | Stories | 1 | `per_contact` | 1 | 0 s |
| `forum_post` | Forum | 1 | `global` | 3 | 0 s |
| `forum_comment` | Forum | 1 | `per_target` | 1 | 0 s |
| `forum_vote` | Forum | 1 | `per_target` | 3 | 0 s |
| `game_stats_view` | Games | 1 | `global` | 1 | 0 s |
| `arcade_score` | Arcade | 1 | `global` | 3 | 0 s |
| `arcade_daily_complete` | Arcade | 2 | `global` | 1 | 0 s |
| `license_plate_found` | Arcade | 1 | `per_target` | 5 | 0 s |
| `poll_interact` | Community | 1 | `per_target` | 3 | 0 s |
| `travel_planning_respond` | Community | 1 | `per_target` | 3 | 0 s |
| `recipe_create` | Explore | 2 | `global` | 2 | 0 s |
| `recipe_review` | Explore | 1 | `per_target` | 3 | 0 s |
| `place_submit` | Explore | 2 | `global` | 2 | 0 s |
| `place_review` | Explore | 1 | `per_target` | 3 | 0 s |
| `feedback_suggestion` | Feedback | 1 | `global` | 2 | 0 s |
| `feedback_comment` | Feedback | 1 | `per_target` | 3 | 0 s |
| `feedback_vote` | Feedback | 1 | `per_target` | 3 | 0 s |
| `minecraft_session` | Minecraft | 1 | `global` | 2 | 7200 s |
| `minecraft_advancement` | Minecraft | 1 | `global` | 3 | 0 s |
| `app_visit` | App | 1 | `global` | 4 | 7200 s |

## Endpunkte

### Client (JWT)
- `GET /on-fire/status?ids[]=...`: Bulk-Abfrage (max. 100 IDs), liefert nur aktive Nutzer `{ level, expiresAt }`.
- `GET /on-fire/me`: Eigener Status, heutige Punkte, nächste Stufe/Schwelle, `expiresAt`, Regel-Aufschlüsselung.
- `POST /on-fire/visit`: Expliziter Foreground-Besuch (`app_visit`), liefert den kompakten eigenen Status inkl. `recorded`.

### Admin (PHP-Dashboard & Admin-JSON-API)
- PHP-Dashboard: `GET /admin/on-fire`, `PUT /admin/on-fire/config`, `PUT /admin/on-fire/rules/{actionKey}`
- Admin-JSON-API:
  - `GET /admin-api/on-fire` (`admin.api.read`)
  - `PUT /admin-api/on-fire/config` (`admin.api.write`, Step-up-OTP)
  - `PUT /admin-api/on-fire/rules/{actionKey}` (`admin.api.write`, Step-up-OTP)

Alle Admin-Änderungen werden über `AdminAuditService` protokolliert.
