-- ModerationRequest: neuen objectType 'license_plate_entry' fuer Kennzeichen-Funde ergaenzen.
-- Idempotent: listet alle bisherigen ENUM-Werte plus 'license_plate_entry'.

ALTER TABLE `ModerationRequest`
  MODIFY COLUMN `objectType` enum(
    'user',
    'forum_post',
    'recipe',
    'explore_place',
    'recipe_review',
    'forum_comment',
    'explore_comment',
    'feedback_suggestion',
    'feedback_comment',
    'travel_trip',
    'travel_event',
    'travel_accommodation',
    'travel_ticket',
    'subscription',
    'calendar_event',
    'story',
    'chat_message',
    'license_plate_entry'
  ) COLLATE utf8mb4_unicode_ci NOT NULL;
