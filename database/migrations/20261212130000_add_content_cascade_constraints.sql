-- Projektweite Cascade-Regel:
-- Wird ein Parent geloescht, werden abhaengige Eintraege ohne eigenstaendigen
-- Mehrwert mitgeloescht. Optionale Referenzen, die weiterhin einen Wert haben
-- (z. B. eine Einsendung mit entfallenem Ziel-Ort), werden auf NULL gesetzt.
--
-- Diese Migration bereinigt bestehende Waisen und zieht anschliessend
-- Foreign-Key-Constraints fuer die betroffenen Content-Beziehungen nach.

-- ---------------------------------------------------------------------------
-- 1. Bestehende Waisen bereinigen
-- ---------------------------------------------------------------------------

-- Forum / Feed
DELETE fpc FROM FeedPostComment fpc
JOIN FeedPosts fp ON fp.id = fpc.postId
LEFT JOIN Forum f ON f.id = fp.forumId
WHERE f.id IS NULL;

DELETE fpv FROM FeedPostVote fpv
JOIN FeedPosts fp ON fp.id = fpv.postId
LEFT JOIN Forum f ON f.id = fp.forumId
WHERE f.id IS NULL;

DELETE fp FROM FeedPosts fp
LEFT JOIN Forum f ON f.id = fp.forumId
WHERE f.id IS NULL;

DELETE fpc FROM FeedPostComment fpc
LEFT JOIN FeedPosts fp ON fp.id = fpc.postId
WHERE fp.id IS NULL;

DELETE fpv FROM FeedPostVote fpv
LEFT JOIN FeedPosts fp ON fp.id = fpv.postId
WHERE fp.id IS NULL;

DELETE fpc FROM FeedPostComment fpc
LEFT JOIN FeedPostComment parent ON parent.id = fpc.parentId
WHERE fpc.parentId IS NOT NULL AND parent.id IS NULL;

DELETE fm FROM ForumMember fm
LEFT JOIN Forum f ON f.id = fm.forumId
WHERE f.id IS NULL;

-- Feedback
DELETE fv FROM FeedbackVote fv
LEFT JOIN FeedbackSuggestion fs ON fs.id = fv.suggestionId
WHERE fs.id IS NULL;

DELETE fc FROM FeedbackComment fc
LEFT JOIN FeedbackSuggestion fs ON fs.id = fc.suggestionId
WHERE fs.id IS NULL;

DELETE fc FROM FeedbackComment fc
LEFT JOIN FeedbackComment parent ON parent.id = fc.parentId
WHERE fc.parentId IS NOT NULL AND parent.id IS NULL;

-- Discover
DELETE dr FROM DiscoverReview dr
LEFT JOIN DiscoverPlace dp ON dp.id = dr.placeId
WHERE dp.id IS NULL;

DELETE db FROM DiscoverBookmark db
LEFT JOIN DiscoverPlace dp ON dp.id = db.placeId
WHERE dp.id IS NULL;

DELETE dg FROM DiscoverGastronomy dg
LEFT JOIN DiscoverPlace dp ON dp.id = dg.placeId
WHERE dp.id IS NULL;

UPDATE DiscoverPlaceSubmission dps
LEFT JOIN DiscoverPlace dp ON dp.id = dps.targetPlaceId
SET dps.targetPlaceId = NULL
WHERE dps.targetPlaceId IS NOT NULL AND dp.id IS NULL;

-- Recipes
DELETE rs FROM RecipeStep rs
LEFT JOIN Recipe r ON r.id = rs.recipeId
WHERE r.id IS NULL;

DELETE ri FROM RecipeIngredient ri
LEFT JOIN Recipe r ON r.id = ri.recipeId
WHERE r.id IS NULL;

DELETE rr FROM RecipeReview rr
LEFT JOIN Recipe r ON r.id = rr.recipeId
WHERE r.id IS NULL;

DELETE rb FROM RecipeBookmark rb
LEFT JOIN Recipe r ON r.id = rb.recipeId
WHERE r.id IS NULL;

-- Calendar
DELETE cep FROM CalendarEventParticipant cep
LEFT JOIN CalendarEvent ce ON ce.id = cep.eventId
WHERE ce.id IS NULL;

-- Subscriptions
DELETE sr FROM SubscriptionRelation sr
LEFT JOIN Subscription s ON s.id = sr.subscriptionId
WHERE s.id IS NULL;

-- Arcade
DELETE a FROM ArcadeScore a
LEFT JOIN ArcadeGame ag ON ag.id = a.gameId
WHERE ag.id IS NULL;

DELETE s FROM ArcadeSession s
LEFT JOIN ArcadeGame ag ON ag.id = s.gameId
WHERE ag.id IS NULL;

-- Location Sharing
DELETE lsl FROM LocationSharingLocation lsl
LEFT JOIN LocationSharingSession lss ON lss.id = lsl.sessionId
WHERE lss.id IS NULL;

DELETE lsr FROM LocationSharingRecipient lsr
LEFT JOIN LocationSharingSession lss ON lss.id = lsr.sessionId
WHERE lss.id IS NULL;

-- Travel Accommodation
DELETE tat FROM TravelAccommodationTrip tat
LEFT JOIN TravelAccommodation ta ON ta.ID = tat.accommodationId
WHERE ta.ID IS NULL;

-- ---------------------------------------------------------------------------
-- 2. Indizes fuer Foreign Keys
-- ---------------------------------------------------------------------------

CREATE INDEX idx_feedback_vote_suggestion ON FeedbackVote (suggestionId);
CREATE INDEX idx_discover_review_place ON DiscoverReview (placeId);
CREATE INDEX idx_discover_bookmark_place ON DiscoverBookmark (placeId);
CREATE INDEX idx_discover_gastronomy_place ON DiscoverGastronomy (placeId);
CREATE INDEX idx_discover_submission_target ON DiscoverPlaceSubmission (targetPlaceId);
CREATE INDEX idx_subscription_relation_subscription ON SubscriptionRelation (subscriptionId);
CREATE INDEX idx_arcade_session_game ON ArcadeSession (gameId);

-- ---------------------------------------------------------------------------
-- 3. Foreign-Key-Constraints
-- ---------------------------------------------------------------------------

ALTER TABLE ForumMember
  ADD CONSTRAINT fk_forum_member_forum
  FOREIGN KEY (forumId) REFERENCES Forum (id) ON DELETE CASCADE;

ALTER TABLE FeedPosts
  ADD CONSTRAINT fk_feed_post_forum
  FOREIGN KEY (forumId) REFERENCES Forum (id) ON DELETE CASCADE;

ALTER TABLE FeedPostComment
  ADD CONSTRAINT fk_feed_comment_post
  FOREIGN KEY (postId) REFERENCES FeedPosts (id) ON DELETE CASCADE,
  ADD CONSTRAINT fk_feed_comment_parent
  FOREIGN KEY (parentId) REFERENCES FeedPostComment (id) ON DELETE CASCADE;

ALTER TABLE FeedPostVote
  ADD CONSTRAINT fk_feed_vote_post
  FOREIGN KEY (postId) REFERENCES FeedPosts (id) ON DELETE CASCADE;

ALTER TABLE FeedbackVote
  ADD CONSTRAINT fk_feedback_vote_suggestion
  FOREIGN KEY (suggestionId) REFERENCES FeedbackSuggestion (id) ON DELETE CASCADE;

ALTER TABLE FeedbackComment
  ADD CONSTRAINT fk_feedback_comment_suggestion
  FOREIGN KEY (suggestionId) REFERENCES FeedbackSuggestion (id) ON DELETE CASCADE,
  ADD CONSTRAINT fk_feedback_comment_parent
  FOREIGN KEY (parentId) REFERENCES FeedbackComment (id) ON DELETE CASCADE;

ALTER TABLE DiscoverReview
  ADD CONSTRAINT fk_discover_review_place
  FOREIGN KEY (placeId) REFERENCES DiscoverPlace (id) ON DELETE CASCADE;

ALTER TABLE DiscoverBookmark
  ADD CONSTRAINT fk_discover_bookmark_place
  FOREIGN KEY (placeId) REFERENCES DiscoverPlace (id) ON DELETE CASCADE;

ALTER TABLE DiscoverGastronomy
  ADD CONSTRAINT fk_discover_gastronomy_place
  FOREIGN KEY (placeId) REFERENCES DiscoverPlace (id) ON DELETE CASCADE;

ALTER TABLE DiscoverPlaceSubmission
  ADD CONSTRAINT fk_discover_submission_target
  FOREIGN KEY (targetPlaceId) REFERENCES DiscoverPlace (id) ON DELETE SET NULL;

ALTER TABLE RecipeStep
  ADD CONSTRAINT fk_recipe_step_recipe
  FOREIGN KEY (recipeId) REFERENCES Recipe (id) ON DELETE CASCADE;

ALTER TABLE RecipeIngredient
  ADD CONSTRAINT fk_recipe_ingredient_recipe
  FOREIGN KEY (recipeId) REFERENCES Recipe (id) ON DELETE CASCADE;

ALTER TABLE RecipeReview
  ADD CONSTRAINT fk_recipe_review_recipe
  FOREIGN KEY (recipeId) REFERENCES Recipe (id) ON DELETE CASCADE;

ALTER TABLE RecipeBookmark
  ADD CONSTRAINT fk_recipe_bookmark_recipe
  FOREIGN KEY (recipeId) REFERENCES Recipe (id) ON DELETE CASCADE;

ALTER TABLE CalendarEventParticipant
  ADD CONSTRAINT fk_calendar_participant_event
  FOREIGN KEY (eventId) REFERENCES CalendarEvent (id) ON DELETE CASCADE;

ALTER TABLE SubscriptionRelation
  ADD CONSTRAINT fk_subscription_relation_subscription
  FOREIGN KEY (subscriptionId) REFERENCES Subscription (id) ON DELETE CASCADE;

ALTER TABLE ArcadeScore
  ADD CONSTRAINT fk_arcade_score_game
  FOREIGN KEY (gameId) REFERENCES ArcadeGame (id) ON DELETE CASCADE;

ALTER TABLE ArcadeSession
  ADD CONSTRAINT fk_arcade_session_game
  FOREIGN KEY (gameId) REFERENCES ArcadeGame (id) ON DELETE CASCADE;

ALTER TABLE LocationSharingLocation
  ADD CONSTRAINT fk_ls_location_session
  FOREIGN KEY (sessionId) REFERENCES LocationSharingSession (id) ON DELETE CASCADE;

ALTER TABLE LocationSharingRecipient
  ADD CONSTRAINT fk_ls_recipient_session
  FOREIGN KEY (sessionId) REFERENCES LocationSharingSession (id) ON DELETE CASCADE;

ALTER TABLE TravelAccommodationTrip
  ADD CONSTRAINT fk_travel_accommodation_trip_accommodation
  FOREIGN KEY (accommodationId) REFERENCES TravelAccommodation (ID) ON DELETE CASCADE;
