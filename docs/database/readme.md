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

## Nicht per FK abgedeckt

- Benutzerbezogene Löschungen: Kontolöschung ist derzeit nicht über die API
  möglich. Sobald sie eingeführt wird, müssen die Eigentumsverhältnisse der
  Inhalte (Posts, Rezepte, Orte, Events usw.) fachlich entschieden und als
  FKs abgebildet werden.
- Minecraft- und Matrix-Sonderbeziehungen: teilweise historisch gewachsen;
  bei Änderungen gelten die gleichen Regeln.
