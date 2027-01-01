# Datenbank: Löschregeln und Kaskaden

## Grundregel

Wenn ein Datensatz gelöscht wird, werden abhängige Datensätze, die ohne ihn
keinen eigenständigen Nutzen mehr haben, mitgelöscht. Die Datenbank darf keine
verwaisten Zeilen ansammeln, die weder sichtbar noch fachlich verwertbar sind.

- **Owning-Relation:** `ON DELETE CASCADE`
  - Beispiel: Post → Kommentare/Votes, Suggestion → Kommentare/Votes,
    Place → Reviews/Bookmarks.
- **Optionale Referenz:** `ON DELETE SET NULL`
  - Beispiel: `DiscoverPlaceSubmission.targetPlaceId`, wenn der Ziel-Ort
    gelöscht wird; die Einsendung bleibt als Historie erhalten.
- **Polymorphe Referenzen:** keine FK möglich (z. B. `ModerationRequest.objectId`,
  `AdminAuditLog.entityId`). Diese Fälle müssen im zuständigen Service
  behandelt werden.
- Vor dem Anlegen eines FK müssen bestehende Waisen in der Migration bereinigt
  werden.
- Neue Tabellen definieren ihre FKs direkt in der Migration.
- Repository-/Service-Löschungen entfernen Abhängigkeiten weiterhin explizit,
  wo es fachlich nötig ist. Der FK ist das Sicherheitsnetz.

## Umgesetzte Kaskaden

Die Migration `20261212130000_add_content_cascade_constraints.sql` ergänzt
folgende Beziehungen:

| Parent | Child | Verhalten |
|--------|-------|-----------|
| `Forum` | `ForumMember`, `FeedPosts` | CASCADE |
| `FeedPosts` | `FeedPostComment`, `FeedPostVote` | CASCADE |
| `FeedPostComment` | `FeedPostComment` (Antworten) | CASCADE |
| `FeedbackSuggestion` | `FeedbackComment`, `FeedbackVote` | CASCADE |
| `FeedbackComment` | `FeedbackComment` (Antworten) | CASCADE |
| `DiscoverPlace` | `DiscoverReview`, `DiscoverBookmark`, `DiscoverGastronomy` | CASCADE |
| `DiscoverPlace` | `DiscoverPlaceSubmission.targetPlaceId` | SET NULL |
| `Recipe` | `RecipeStep`, `RecipeIngredient`, `RecipeReview`, `RecipeBookmark` | CASCADE |
| `CalendarEvent` | `CalendarEventParticipant` | CASCADE |
| `Subscription` | `SubscriptionRelation` | CASCADE |
| `ArcadeGame` | `ArcadeScore`, `ArcadeSession` | CASCADE |
| `LocationSharingSession` | `LocationSharingLocation`, `LocationSharingRecipient` | CASCADE |
| `TravelAccommodation` | `TravelAccommodationTrip` | CASCADE |
| `MinecraftSession` | `MinecraftSessionStat` | CASCADE |
| `MinecraftAdvancement` | `MinecraftPlayerAdvancement` | CASCADE |

Die Migration `20261217120000_db_cleanup_cascades_and_indexes.sql` ergänzt
weitere fehlende Kaskaden, legt Cleanup-Indizes an und entfernt die
ehemaligen MySQL-Events zugunsten von `bin/cron.php`:

| Parent | Child | Verhalten |
|--------|-------|-----------|
| `RefreshTokenFamily` | `RefreshToken` | CASCADE |
| `TravelAccommodation` | `TravelRelation.accommodation` | SET NULL |
| `TravelTrip` | `TravelAccommodation.tripId` (Legacy-Spalte) | SET NULL |
| `TravelEvent` | `TravelPlanEvent.confirmedEventId` | SET NULL |

Die Migration `20261222184500_add_story_reply_to_direct_message.sql` ergänzt:

| Parent | Child | Verhalten |
|--------|-------|-----------|
| `Story` | `DirectMessage.replyToStoryId` | SET NULL |

Die Migration `20261223000000_add_trip_id_to_story.sql` ergänzt:

| Parent | Child | Verhalten |
|--------|-------|-----------|
| `TravelTrip` | `Story.tripId` | CASCADE |

Die Migration `20261227143000_create_story_overlays.sql` ergänzt:

| Parent | Child | Verhalten |
|--------|-------|-----------|
| `Story` | `StoryOverlay.storyId` | CASCADE |

Die Migration `20261228000000_add_arcade_daily_and_progress.sql` ergänzt:

| Parent | Child | Verhalten |
|--------|-------|-----------|
| `ArcadeGame` | `ArcadeLevelProgress.gameId` | CASCADE |
| `ArcadeGame` | `ArcadeDailyChallenge.gameId` | CASCADE |
| `ArcadeGame` | `ArcadeDailyAttempt.gameId` | CASCADE |
| `ArcadeDailyChallenge` | `ArcadeDailyAttempt.challengeId` | CASCADE |

Zusätzlich erhält `ArcadeGame` die Spalte `scoringMode`
(`all_time`/`daily`) und `ArcadeScore` die nullable Spalte `challengeDate`
(Daily-Zuordnung) samt Indizes.

Die Migration `20261228203000_create_on_fire_tables.sql` ergänzt:

| Parent | Child | Verhalten |
|--------|-------|-----------|
| `User` | `OnFireEvent.userId` | CASCADE |
| `OnFireRule` | `OnFireEvent.actionKey` | CASCADE |
| `User` | `OnFireDailySummary.userId` | CASCADE |
| `User` | `OnFireStatus.userId` | CASCADE |
| `User` | `OnFireConfig.updatedBy` | SET NULL |

Die Migration `20261229233600_create_license_plate_tables.sql` ergänzt:

| Parent | Child | Verhalten |
|--------|-------|-----------|
| `LicensePlateCountry` | `LicensePlateCatalog.countryCode` | CASCADE |
| `User` | `LicensePlateCatch.userId` | CASCADE |
| `LicensePlateCatalog` | `LicensePlateCatch.plateId` | CASCADE |
| `LicensePlateCatch` | `LicensePlateCatchPhoto.catchId` | CASCADE |
| `User` | `LicensePlateUserSetting.userId` | CASCADE |

Die Migration `20261231214500_create_bowling_tables.sql` ergänzt:

| Parent | Child | Verhalten |
|--------|-------|-----------|
| `User` | `BowlingMatch.createdByUserId` | SET NULL |
| `DiscoverPlace` | `BowlingMatch.placeId` | SET NULL |
| `BowlingMatch` | `BowlingRound.matchId` | CASCADE |
| `BowlingRound` | `BowlingPlayerEntry.roundId` | CASCADE |
| `User` | `BowlingPlayerEntry.userId` | SET NULL |
| `User` | `DoomlingsPackMeta.updatedByUserId` | SET NULL |
| `User` | `DoomlingsMatch.createdByUserId` | SET NULL |
| `User` | `DoomlingsMatch.winnerUserId` | SET NULL |
| `DoomlingsMatch` | `DoomlingsMatchPlayer.matchId` | CASCADE |
| `User` | `DoomlingsMatchPlayer.userId` | SET NULL |
| `DoomlingsMatch` | `DoomlingsMatchEvent.matchId` | CASCADE |
| `User` | `DoomlingsMatchEvent.actorUserId` | SET NULL |
| `User` | `DoomlingsTabletopMatch.createdByUserId` | SET NULL |
| `DiscoverPlace` | `DoomlingsTabletopMatch.placeId` | SET NULL |
| `DoomlingsTabletopMatch` | `DoomlingsTabletopPlayer.matchId` | CASCADE |
| `User` | `DoomlingsTabletopPlayer.userId` | SET NULL |

Zusätzliche anwendungsseitige Absicherungen:
- **`TravelTripRepository::delete()`** setzt vor dem Löschen einer Reise
  `DirectMessage.replyToStoryId` für alle verknüpften Stories auf `NULL` und
  löscht die zugeordneten `Story`-Zeilen explizit (die FK-Cascade
  `fk_story_trip` und `fk_dm_reply_to_story` sichern dies zusätzlich ab).
- **`StoryRepository::delete()`** und **`CleanupExpiredStoriesTask`** setzen
  `DirectMessage.replyToStoryId` vor dem Löschen einer Story explizit auf `NULL`;
  die Spalte `isStoryReply` bleibt erhalten, damit der Chat den Hinweis
  „Story nicht mehr verfügbar“ anzeigen kann.
- **`TravelService::deleteTripCascade()`** löscht vor dem Entfernen einer Reise
  nicht nur den Reise-Chat, sondern auch die `ChatConversation`-Einträge aller
  zugehörigen `TravelEvent`-Chats (da `TravelChat.conversationId -> ChatConversation.id`
  in die Gegenrichtung kaskadiert).
- **`Poll.finalizedOptionId`** erhält bewusst keinen FK auf `PollOption.id`, da
  `PollOption.pollId -> Poll.id ON DELETE CASCADE` sonst einen direkten
  2-Tabellen-Zyklus bildet, der `DELETE FROM Poll` in InnoDB blockieren kann.
  `PollAppointmentService::removeOption()` setzt `finalizedOptionId` stattdessen
  explizit auf `NULL`, wenn die finalisierte Option gelöscht wird.

## Nicht per FK abgedeckt

- Benutzerbezogene Löschungen: Kontolöschung ist derzeit nicht über die API
  möglich. Sobald sie eingeführt wird, müssen die Eigentumsverhältnisse der
  Inhalte (Posts, Rezepte, Orte, Events usw.) fachlich entschieden und als
  FKs abgebildet werden.
- Minecraft- und Matrix-Sonderbeziehungen: teilweise historisch gewachsen;
  bei Änderungen gelten die gleichen Regeln.
- Geplante Bereinigungen laufen zentral über `bin/cron.php` (siehe
  [CRON.md](../CRON.md)), nicht über MySQL-Events.
