# Cron-Jobs / Geplante Aufgaben

Übersicht aller Cron-Jobs und geplanten Aufgaben, die regelmäßig ausgeführt werden müssen.

## Architektur

Das Projekt verwendet eine zentrale `bin/cron.php`, die als Taktgeber dient:
- Wird über **System-Cron** regelmäßig aufgerufen (z.B. alle 10 Minuten)
- Prüft selbstständig, welche Tasks ausstehend sind
- Führt nur die notwendigen Tasks aus (basierend auf `CronSchedule`-Tabelle)
- Die Fälligkeit orientiert sich am **Startzeitpunkt des Zyklus**, nicht am Laufende (siehe [CronSchedule-Tabelle](#cronschedule-tabelle))
- Keine direkte HTTP-Erreichbarkeit (nicht im `public/`-Verzeichnis)

```cron
# System-Cron: Alle 10 Minuten aufrufen
*/10 * * * * php /path/to/project/bin/cron.php >> /path/to/project/var/log/cron.log 2>&1
```

## Task-Registrierung

Tasks werden in `bin/cron.php` registriert. Um einen neuen Task hinzuzufügen:

1. Erstelle eine neue Klasse in `src/Services/Cron/Tasks/` die `CronTaskInterface` implementiert
2. Registriere den Task in `bin/cron.php` mit `$scheduler->register(new DeinTask())`

## Übersicht aller Tasks

| # | Bezeichnung | Intervall | Beschreibung |
|---|-------------|-----------|--------------|
| 1 | `cleanup_otp_tokens` | 1 Stunde | Löscht abgelaufene und alte benutzte OTP-Codes |
| 2 | `cleanup_location_sharing` | 24 Stunden | Bereinigt alte Location-Sharing-Sessions |
| 3 | `cleanup_direct_messages` | 24 Stunden | Löscht Chat-Nachrichten älter als 90 Tage |
| 4 | `pt_refresh_stale_legs` | 5 Minuten | Aktualisiert veraltete aktive/bevorstehende PT-Legs mit Echtzeitdaten |
| 5 | `cleanup_external_data_cache` | 24 Stunden | Entfernt abgelaufene Cache-Einträge (ExternalDataCache) |
| 6 | `cleanup_stale_push_subscriptions` | 24 Stunden | Löscht tote Push-Subscriptions (10+ Fehlversuche oder 90 Tage ohne Lebenszeichen) |
| 7 | `polls_deadline` | 1 Stunde | Schließt abgelaufene Umfragen und erinnert Teilnehmer vor der Deadline |
| 8 | `refresh_game_stats` | `GAMES_CACHE_TTL` (Default 1 Stunde) | Aktualisiert den Cache der Spiele-Statistiken (Pull-Spiele: Deadlock stündlich, Siege alle 3 h; Minecraft wird übersprungen) |
| 9 | `cleanup_arcade_sessions` | 1 Stunde | Löscht abgelaufene und widerrufene Arcade-Sessions |
| 10 | `cleanup_refresh_tokens` | 24 Stunden | Löscht abgelaufene/widerrufene Refresh-Tokens und verwaiste Familien |
| 11 | `cleanup_jti_blacklist` | 1 Stunde | Löscht abgelaufene JTI-Blacklist-Einträge |
| 12 | `cleanup_media_thumbnails` | 24 Stunden | Entfernt ungenutzte Medien-Thumbnails/-Originale aus dem Disk-Cache |
| 13 | `announcement_notifications` | 10 Minuten | Stellt fällige, aktive Ankündigungen als Notification an alle Nutzer zu |
| 14 | `cleanup_forum_posts` | 24 Stunden | Löscht Forum-Posts älter als 3 Jahre inkl. Kommentaren und Votes |
| 15 | `notify_minecraft_release` | 6 Stunden | Prüft das Mojang-Java-Manifest auf eine neue Version und mailt den Admin |
| 16 | `cleanup_expired_tokens` | 24 Stunden | Löscht abgelaufene OAuth-Challenges (`WebauthnChallenge`), `DavToken`, `LaMetricToken` und `McpApiKey` |
| 17 | `cleanup_expired_stories` | 24 Stunden | Löscht abgelaufene Stories ohne Reise-Erinnerung nach 30 Tagen Kulanzfrist und bereinigt Views/Reaktionen aller abgelaufenen Stories |
| 18 | `cleanup_notifications` | 24 Stunden | Löscht alte gelesene (>90 Tage) und sehr alte ungelesene (>180 Tage) Benachrichtigungen |
| 19 | `cleanup_on_fire_events` | 24 Stunden | Löscht alte On-Fire-Events und Tageszähler (`OnFireConfig.eventRetentionDays`) sowie abgelaufene `OnFireStatus`-Zeilen |
| 20 | `license_plate_daily_digest` | 1 Stunde | Sendet ab 21:00 `Europe/Berlin` eine tägliche Zusammenfassung neuer Kennzeichenfunde an Opt-in-Nutzer |
| 21 | `finalize_color_hunt_rounds` | 5 Minuten | Beendet abgelaufene Color-Hunt-Runden, synchronisiert Arcade-Scores, triggert On Fire und sendet `color_hunt_ended` |
| 22 | `cleanup_color_hunt_photos` | 24 Stunden | Löscht Color-Hunt-Fotos 60 Tage nach Rundenende (Runden, Scores und Mini-Grids bleiben erhalten) |
| 23 | `doomlings_async_reminder` | 1 Stunde | Erinnert wartende Spieler in asynchronen Doomlings-Partien nach 24 h und entfernt 7 Tage alte inaktive Lobbys |

### Color Hunt: Runden finalisieren
- **Task-Name:** `finalize_color_hunt_rounds`
- **Intervall:** 300 Sekunden (5 Minuten)
- **Aktion:** Sucht aktive Color-Hunt-Runden mit `endsAt <= NOW(3)`, setzt `status = 'ended'`/`endedAt`, synchronisiert die Summe abgeschlossener Rundenpunkte in `ArcadeScore`, triggert die On-Fire-Regel `color_hunt_round_completed` (ab 3 Fotos) und versendet bei Gruppen-Runden `color_hunt_ended`-Notifications.
- **Datei:** `src/Services/Cron/Tasks/FinalizeColorHuntRoundsTask.php`

### Doomlings: Async-Erinnerungen & Lobby-Cleanup
- **Task-Name:** `doomlings_async_reminder`
- **Intervall:** 3600 Sekunden (1 Stunde)
- **Aktion:** Sucht aktive asynchrone Doomlings-Partien (`mode = 'async'`), in denen der wartende Spieler seit mehr als 24 Stunden keinen Zug gemacht hat, versendet eine deduplizierte `doomlings_your_turn`-Erinnerung und löscht inaktive Lobbys älter als 7 Tage.
- **Datei:** `src/Services/Cron/Tasks/DoomlingsAsyncReminderTask.php`

### Color Hunt: Foto-Retention (60 Tage)
- **Task-Name:** `cleanup_color_hunt_photos`
- **Intervall:** 86400 Sekunden (24 Stunden)
- **Aktion:** Löscht alle Zeilen aus `ColorHuntEntryPhoto` für beendete Runden, deren `endedAt` länger als 60 Tage zurückliegt, und setzt `ColorHuntRound.photosPurgedAt`. Runden, Teilnehmer, Scores und Slot-Belegungen (Mini-Grids) bleiben dauerhaft erhalten.
- **Datei:** `src/Services/Cron/Tasks/CleanupColorHuntPhotosTask.php`

### Kennzeichensammler Tageszusammenfassung
- **Task-Name:** `license_plate_daily_digest`
- **Intervall:** 3600 Sekunden (1 Stunde)
- **Aktion:** Prüft ab 21:00 `Europe/Berlin`, ob Nutzer `LicensePlateUserSetting.notificationMode = 'daily_digest'` gewählt haben und am selben Kalendertag Funde anderer Spieler erstellt wurden (`LicensePlateCatch.createdAt`). Sendet einmalig pro Tag und Nutzer eine Notification vom Typ `license_plate_daily_digest` (`dedupeKey = license_plate_digest:YYYY-MM-DD`, Duplikatprüfung über `NotificationRepository::hasAnyByDedupeKey()` auch für bereits gelesene Einträge).
- **Datei:** `src/Services/Cron/Tasks/LicensePlateDigestNotificationTask.php`

### On Fire Cleanup
- **Task-Name:** `cleanup_on_fire_events`
- **Intervall:** 86400 Sekunden (24 Stunden)
- **Aktion:** Liest `OnFireConfig.eventRetentionDays` (Standard 30 Tage), löscht ältere `OnFireEvent`- und `OnFireDailySummary`-Zeilen sowie abgelaufene `OnFireStatus`-Einträge (`expiresAt < NOW(3)`).
- **Datei:** `src/Services/Cron/Tasks/CleanupOnFireEventsTask.php`

## Details

### OTP Cleanup
- **Task-Name:** `cleanup_otp_tokens`
- **Intervall:** 3600 Sekunden (1 Stunde)
- **Aktion:** `DELETE FROM OtpToken WHERE expiresAt < NOW(3) OR (usedAt IS NOT NULL AND createdAt < DATE_SUB(NOW(3), INTERVAL 1 DAY))` (1 Tag Puffer für `countRecentByEmail()`-Rate-Limiting)

### Location Sharing Cleanup
- **Task-Name:** `cleanup_location_sharing`
- **Intervall:** 86400 Sekunden (24 Stunden)
- **Aktion:** Löscht Sessions ohne Location-Updates seit >7 Tagen (mit zugehörigen Locations und Recipients)

### PT Refresh Stale Legs
- **Task-Name:** `pt_refresh_stale_legs`
- **Intervall:** 300 Sekunden (5 Minuten)
- **Aktion:** Ruft für aktive/bevorstehende Legs mit `tripId` (`cancelled = 0`, `plannedArrival >= NOW() - 6h`, `plannedDeparture <= NOW() + 24h`), deren `lastCheckedAt` älter als 5 Minuten ist, aktuelle Echtzeitdaten von Transitious `/v6/trip` ab und aktualisiert `actualDeparture`, `actualArrival`, `departureDelay`, `arrivalDelay`, `departurePlatform`, `arrivalPlatform`, `cancelled`, `realTimeState` und `lastCheckedAt`.
- **Rate-Limit:** Max. 8 Legs pro Batch, 2 Sekunden Pause zwischen den Batches.
- **Datei:** `src/Services/Cron/Tasks/PtRefreshStaleLegsTask.php`

### Chat Cleanup
- **Task-Name:** `cleanup_direct_messages`
- **Intervall:** 86400 Sekunden (24 Stunden)
- **Aktion:** Löscht `DirectMessage`-Einträge älter als 90 Tage in Batches (LIMIT 1000, um lange Locks zu vermeiden). Räumt verwaiste `ChatConversation`-Einträge (keine Nachrichten, älter als 1 Tag) auf; über `TravelChat` verknüpfte Reise-/Event-Chats bleiben ausdrücklich erhalten. Zugehörige `DirectMessageAttachment`-Zeilen (Bild- und Sticker-Anhänge) entfernt die FK-Cascade automatisch.
- **Hinweis:** `ChatEvent`, `ChatPresence` und `ChatTyping` wurden entfernt (Migration `20260916120000_drop_chat_realtime_tables.sql`).
- **Datei:** `src/Services/Cron/Tasks/CleanupOldDirectMessagesTask.php`

### Forum Post Retention
- **Task-Name:** `cleanup_forum_posts`
- **Intervall:** 86400 Sekunden (24 Stunden)
- **Aktion:** Löscht `FeedPosts`, deren `keepForever = 0` ist und deren `createdAt` älter als 3 Jahre ist, in Batches von 500. Vor dem Löschen des Posts werden die zugehörigen `FeedPostComment` und `FeedPostVote` gelöscht. Entwürfe (`isDraft = 1`) werden mitgelöscht, sofern sie nicht mit `keepForever = 1` geschützt sind. Am Ende werden verwaiste Kommentare/Votes ohne zugehörigen Post entfernt.
- **Hinweis:** Der Stichtag ist `createdAt`; bei veröffentlichten Posts wird dieser beim Veröffentlichen auf den aktuellen Zeitpunkt gesetzt. Beiträge mit `keepForever = 1` (derzeit nur durch Administratoren setzbar) bleiben dauerhaft erhalten. Die Indizes `idx_feed_posts_created` und `idx_feed_posts_retention` unterstützen die Abfrage.
- **Datei:** `src/Services/Cron/Tasks/CleanupForumPostsTask.php`

### External Data Cache Cleanup
- **Task-Name:** `cleanup_external_data_cache`
- **Intervall:** 86400 Sekunden (24 Stunden)
- **Aktion:** `DELETE FROM ExternalDataCache WHERE expires_at < NOW()` — entfernt alle abgelaufenen Cache-Einträge für externe Datenquellen (Wetter, Warnungen, Pollen/UV, Luftqualität).
- **Datei:** `src/Services/Cron/Tasks/CleanupExternalDataCacheTask.php`

### Stale Push Subscriptions Cleanup
- **Task-Name:** `cleanup_stale_push_subscriptions`
- **Intervall:** 86400 Sekunden (24 Stunden)
- **Aktion:** Löscht tote `PushSubscription`-Einträge in Batches (LIMIT 1000):
  1. Dauerhaft fehlgeschlagene Endpoints: `consecutiveFailures >= 10` (z.B. 403, DNS-Fehler, Timeouts — 410/404 werden bereits reaktiv beim Versand gelöscht).
  2. Veraltete Endpoints: `lastSeenAt` älter als 90 Tage **und** kein erfolgreicher Versand (`lastSuccessAt`) in diesem Zeitraum. Die 90-Tage-Übergangsfrist schützt nur vorübergehend offline Geräte — Clients re-registrieren bei App-Start/Login/Resume (`POST /notifications/push-subscription` als Upsert) und setzen damit `lastSeenAt` und den Failure-Zähler zurück. Die Frist entspricht der Refresh-Token-Lebensdauer (90 Tage).
- **Datei:** `src/Services/Cron/Tasks/CleanupStalePushSubscriptionsTask.php`
- **Hintergrund:** Siehe [notifications/readme.md](./notifications/readme.md) → „Bereinigung toter Subscriptions".

### Polls Deadline
- **Task-Name:** `polls_deadline`
- **Intervall:** 3600 Sekunden (1 Stunde)
- **Aktion:**
  1. Offene Umfragen mit `closesAt < NOW(3)` auf `status = 'closed'` setzen und Teilnehmer via `poll_finalized` benachrichtigen.
  2. Offene Umfragen, deren `closesAt` innerhalb der nächsten 24 Stunden liegt und für die noch kein Reminder gesendet wurde (`reminderSentAt IS NULL`), benachrichtigen Teilnehmer ohne Antwort/Verfügbarkeit/Stimme via `poll_deadline_reminder` (dedupliziert pro Umfrage) und setzen `reminderSentAt`.
- **Datei:** `src/Services/Cron/Tasks/PollDeadlineTask.php`
- **Hintergrund:** Siehe [polls/readme.md](./polls/readme.md) und [notifications/types.md](./notifications/types.md).

### Game Stats Refresh
- **Task-Name:** `refresh_game_stats`
- **Intervall:** `GAMES_CACHE_TTL` (Default 3600 Sekunden / 1 Stunde) — Deadlock aktualisiert stündlich; Siege prüft intern sein eigenes Intervall (`SIEGE_REFRESH_INTERVAL`, Default 10800 Sekunden / 3 Stunden) und synchronisiert neu verknüpfte Accounts sofort.
- **Aktion:**
  1. Alle `GameAccount`-Einträge je Pull-Spiel laden.
  2. **Deadlock:** Helden-/Rang-Assets cache-first laden (Aux-Cache `_heroes.json`/`_ranks.json`, TTL 24 h), Batch-Rang, Batch-Helden-Statistiken, Match-History und MMR-Verlauf abrufen.
  3. **Siege (stats.cc v2, PC):** `GET /v2/config` (0 Quota, 24 h Aux-Cache), `POST /v2/profiles/batch` (max. 10 Profile/Request) und Delta-Detail-Sync (`/matches?after=…`, `/operators`, `/maps`, `/sessions`) nur bei geänderten Profilen unter Einhaltung von `SiegeQuotaGuard` (`SIEGE_DAILY_BUDGET`, `SIEGE_QUOTA_RESERVE`, `x-quota-*`-Header).
  4. Normalisieren und pro Account nach `var/cache/game-stats/{game}/{accountId}.json`
     schreiben; `_meta.json` mit `lastRefreshedAt`, `nextRefreshAt` und
     `intervalSeconds` aktualisieren. `GameAccount.lastSyncedAt` wird nur bei
     tatsächlichem Refresh fortgeschrieben.
  5. Bei `503` (Deadlock Load Shedding) oder erschöpfter Siege-Quota bleibt der
     bestehende Cache erhalten und der nächste Lauf versucht es erneut.
- **Push-Spiele:** Integrationen mit `isPushBased() === true` (Minecraft) werden komplett
  übersprungen; ihre Statistiken kommen per Ingest in die Datenbank und
  `GameAccount.lastSyncedAt` wird beim Ingest gesetzt.
- **Datei:** `src/Services/Cron/Tasks/GameStatsRefreshTask.php`
- **Hintergrund:** Siehe [games/readme.md](./games/readme.md).

### Arcade Session Cleanup
- **Task-Name:** `cleanup_arcade_sessions`
- **Intervall:** 3600 Sekunden (1 Stunde)
- **Aktion:** `DELETE FROM ArcadeSession WHERE expiresAt < NOW(3) OR revokedAt IS NOT NULL` — entfernt abgelaufene und widerrufene Spiel-Session-Token.
- **Datei:** `src/Services/Cron/Tasks/CleanupArcadeSessionsTask.php`
- **Hintergrund:** Siehe [arcade/readme.md](./arcade/readme.md).

### Refresh Token Cleanup
- **Task-Name:** `cleanup_refresh_tokens`
- **Intervall:** 86400 Sekunden (24 Stunden)
- **Aktion:** Löscht `RefreshToken`-Einträge, deren `expiresAt` oder `revokedAt` älter als 30 Tage ist, und anschließend verwaiste `RefreshTokenFamily`-Einträge (ohne verbleibende Tokens). Hält die Tabellen klein — der Client rotiert den Refresh-Token bei jedem Hintergrund-Poll.
- **Datei:** `src/Services/Cron/Tasks/CleanupExpiredRefreshTokensTask.php`
- **Hintergrund:** Siehe [auth/login.md](./auth/login.md).

### JTI Blacklist Cleanup
- **Task-Name:** `cleanup_jti_blacklist`
- **Intervall:** 3600 Sekunden (1 Stunde)
- **Aktion:** `DELETE FROM JtiBlacklist WHERE expiresAt < NOW()` — entfernt abgelaufene Access-Token-JTIs (Logout-Blacklist).
- **Datei:** `src/Services/Cron/Tasks/CleanupExpiredJtiBlacklistTask.php`
- **Hintergrund:** Siehe [auth/login.md](./auth/login.md).

### Media Thumbnail Cleanup
- **Task-Name:** `cleanup_media_thumbnails`
- **Intervall:** 86400 Sekunden (24 Stunden)
- **Aktion:** Entfernt Dateien aus `var/cache/media/`, die länger als 30 Tage nicht mehr benutzt wurden (anhand `mtime`, die bei jedem Zugriff via `touch` aktualisiert wird). Verhindert unbegrenztes Wachstum auf Shared Hosting, wenn Nutzer Bilder ändern oder löschen.
- **Datei:** `src/Services/Cron/Tasks/CleanupMediaThumbnailsTask.php`
- **Hintergrund:** Siehe [media/readme.md](./media/readme.md).

### Announcement Notifications
- **Task-Name:** `announcement_notifications`
- **Intervall:** 600 Sekunden (10 Minuten, passend zum System-Cron)
- **Aktion:**
  1. Aktive Ankündigungen mit `notifiedAt IS NULL` laden, deren `validFrom`
     erreicht und deren `validUntil` noch nicht überschritten ist.
  2. Für alle Nutzer inkl. Admins eine Notification vom Typ `announcement`
     erzeugen (`respectPreferences = false`, `dedupeKey = announcement:<id>`).
  3. Nach dem Lauf `notifiedAt` setzen.
- **Hinweis:** Inaktive Ankündigungen werden beim Anlegen direkt als
  zugestellt markiert. Bei Fehlern während der Schleife bleibt `notifiedAt`
  offen; der nächste Lauf versucht es erneut, der `dedupeKey` verhindert
  doppelte ungelesene Einträge.
- **Datei:** `src/Services/Cron/Tasks/AnnouncementNotificationTask.php`
- **Hintergrund:** Siehe [announcements/readme.md](./announcements/readme.md)
  und [notifications/types.md](./notifications/types.md).

### Minecraft Release Notification
- **Task-Name:** `notify_minecraft_release`
- **Intervall:** 21600 Sekunden (6 Stunden)
- **Aktion:**
  1. Offizielles Mojang-Java-Version-Manifest (`latest.release`) abrufen; es
     werden keine Dateien heruntergeladen und keine Assets verändert.
  2. Stand in `var/cache/minecraft-release.json` mit der zuletzt gemeldeten
     Version vergleichen. Der erste Lauf initialisiert den Stand still.
  3. Bei einer neuen Version einmalig eine E-Mail an `SMTP_ADMIN_EMAIL` senden
     mit Version, Releasedatum und Hinweis auf
     `python3 tool/minecraft_advancements.py --update` in SinclearApp.
  4. Erst nach erfolgreichem Versand die neue Version im Stand speichern
     (bei Fehlern Retry im nächsten Lauf).
- **Hinweis:** Kein automatischer Download; die Aktualisierung der gebündelten
  Assets und der App-Release bleiben manuell (das Deploy-Script kann das
  Update vor dem Build ausführen).
- **Datei:** `src/Services/Cron/Tasks/NotifyMinecraftReleaseTask.php`
- **Hintergrund:** Siehe [minecraft/readme.md](./minecraft/readme.md).

### Expired Tokens Cleanup
- **Task-Name:** `cleanup_expired_tokens`
- **Intervall:** 86400 Sekunden (24 Stunden)
- **Aktion:** Löscht abgelaufene Einträge aus `WebauthnChallenge` (Discord-OAuth-PKCE-States), `DavToken`, `LaMetricToken` und `McpApiKey`. Ersetzt die früheren MySQL-Events `clean_expired_lametric_tokens` und `clean_expired_mcp_keys` (alle 4 Legacy-MySQL-Events wurden per Migration `20261217120000_db_cleanup_cascades_and_indexes.sql` entfernt).
- **Datei:** `src/Services/Cron/Tasks/CleanupExpiredTokensTask.php`

### Expired Stories Cleanup
- **Task-Name:** `cleanup_expired_stories`
- **Intervall:** 86400 Sekunden (24 Stunden)
- **Aktion:** Läscht `Story`-Einträge ohne Reise-Verknüpfung (`tripId IS NULL`), deren `expiresAt` länger als 30 Tage zurückliegt, in Batches von 200 (transaktional inkl. expliziter Bereinigung von `StoryView`, `StoryReaction` sowie `UPDATE DirectMessage SET replyToStoryId = NULL`, abgesichert über FK-Cascade bzw. `ON DELETE SET NULL`). `DirectMessage.isStoryReply` bleibt erhalten, sodass Story-Antworten im Chat weiterhin als „Story nicht mehr verfügbar“ erscheinen. **Reise-Erinnerungen (`tripId IS NOT NULL`) bleiben dauerhaft gespeichert**; ihre `StoryView`- und `StoryReaction`-Einträge werden nach Ablauf der 30-Tage-Kulanzfrist dennoch bereinigt.
- **Datei:** `src/Services/Cron/Tasks/CleanupExpiredStoriesTask.php`
- **Hintergrund:** Siehe [stories/readme.md](./stories/readme.md).

### Notifications Cleanup
- **Task-Name:** `cleanup_notifications`
- **Intervall:** 86400 Sekunden (24 Stunden)
- **Aktion:** Löscht in Batches (LIMIT 1000) gelesene `Notification`-Einträge (`isRead = 1`) älter als 90 Tage sowie ungelesene Einträge (`isRead = 0`) älter als 180 Tage.
- **Datei:** `src/Services/Cron/Tasks/CleanupOldNotificationsTask.php`
- **Hintergrund:** Siehe [notifications/readme.md](./notifications/readme.md).

## CronSchedule-Tabelle

Die `CronSchedule`-Tabelle (in `events/cron_schedule_schema.sql`) speichert den Status jedes Tasks:

```sql
CREATE TABLE CronSchedule (
  taskName VARCHAR(191) PRIMARY KEY,
  lastRunAt DATETIME(3) NULL,
  lastDurationMs INT NULL,
  lastStatus ENUM('success','failed') NULL,
  lastError TEXT NULL,
  createdAt DATETIME(3) NOT NULL
);
```

### Fälligkeit: Start- statt Endzeitpunkt

`lastRunAt` enthält den **Startzeitpunkt des Cron-Zyklus** (UTC, Millisekunden),
nicht den Zeitpunkt des Abschlusses. Die Fälligkeit wird berechnet als
`jetzt - lastRunAt >= intervalSeconds - 2 s Toleranz` (`CronScheduler::getDueTasksAt()`).

Drei Details sind dabei wichtig:

1. **Alle Tasks eines Laufs teilen sich einen Zeitstempel.** Der Zykluszeitpunkt
   wird einmal am Beginn von `runDueTasks()` erfasst und für jeden in diesem Lauf
   ausgeführten Task gespeichert. Ein langsamer Vorgänger-Task (z. B.
   `pt_refresh_stale_legs` mit Batch-Pausen) verschiebt dadurch nicht den Takt
   der nachfolgenden Tasks — insbesondere bleibt `refresh_game_stats` auf der
   vollen Stunde, auch wenn davor Sekunden oder Minuten vergehen.
2. **Die Toleranz von 2 Sekunden** fängt den Millisekunden-Versatz zwischen
   Cron-Start und PHP-Ausführung ab. Ohne sie würde ein Start um `10:00:00.037`
   beim Tick `11:00:00.005` noch als „nicht fällig“ gelten und der Task würde
   dauerhaft um 10 Minuten versetzt laufen.
3. **Verzögert sich der System-Cron selbst** (Serverlast, Wartung), läuft der
   Task beim nächsten tatsächlichen Tick. Das Intervall ist dann um die
   Verzögerung größer, das Intervall selbst wird nicht verkürzt.

Damit verlängert ein langer Lauf das Intervall nicht künstlich: Startet
`refresh_game_stats` z. B. um 10:00 und läuft bis 10:12, ist der nächste Lauf
um 11:00 fällig — nicht erst um 11:12. `lastDurationMs` dokumentiert die
tatsächliche Laufzeit separat. Voraussetzung für den exakten Takt: das
Task-Intervall ist ein Vielfaches des System-Cron-Takts (1 h / 24 h bei einem
10-Minuten-Takt).

## CLI-Ausgabe

`bin/cron.php` gibt eine strukturierte Ausgabe aus:

```
[success] cleanup_otp_tokens — erfolgreich (12ms)
[success] pt_journeys_refresh — erfolgreich (342ms)
Keine Tasks ausstehend.
```

## Hinweise

- **CronSchedule-Tabelle:** Muss initialisiert werden (`events/cron_schedule_schema.sql` ausführen)
- **Logging:** Cron-Jobs loggen nach `var/log/app.log` und `var/log/cron.log`
- **Fehlerbehandlung:** Fehlgeschlagene Tasks werden in `CronSchedule.lastError` protokolliert
- **Neue Tasks:** Immer in `bin/cron.php` registrieren und in `docs/CRON.md` dokumentieren
