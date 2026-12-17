-- Datenbank-Bereinigung: fehlende Kaskaden-Constraints, Cleanup-Indizes
-- und Konsolidierung der MySQL-Events in bin/cron.php.
--
-- Hinweis: Poll.finalizedOptionId erhaelt bewusst keinen FK auf PollOption(id),
-- da PollOption.pollId -> Poll(id) ON DELETE CASCADE sonst einen direkten
-- 2-Tabellen-Zyklus bildet, der DELETE FROM Poll in InnoDB blockieren kann.
-- Die Bereinigung erfolgt anwendungsseitig in PollAppointmentService::removeOption().

-- ---------------------------------------------------------------------------
-- 1. Bestehende Waisen bereinigen
-- ---------------------------------------------------------------------------

DELETE rt FROM RefreshToken rt
LEFT JOIN RefreshTokenFamily rtf ON rtf.id = rt.familyId
WHERE rtf.id IS NULL;

UPDATE TravelRelation tr
LEFT JOIN TravelAccommodation ta ON ta.ID = tr.accommodation
SET tr.accommodation = NULL
WHERE tr.accommodation IS NOT NULL AND ta.ID IS NULL;

UPDATE TravelAccommodation ta
LEFT JOIN TravelTrip tt ON tt.id = ta.tripId
SET ta.tripId = NULL
WHERE ta.tripId IS NOT NULL AND tt.id IS NULL;

UPDATE TravelPlanEvent tpe
LEFT JOIN TravelEvent te ON te.ID = tpe.confirmedEventId
SET tpe.confirmedEventId = NULL
WHERE tpe.confirmedEventId IS NOT NULL AND te.ID IS NULL;

UPDATE Poll p
LEFT JOIN PollOption po ON po.id = p.finalizedOptionId
SET p.finalizedOptionId = NULL
WHERE p.finalizedOptionId IS NOT NULL AND po.id IS NULL;

-- ---------------------------------------------------------------------------
-- 2. Indizes fuer neue Foreign Keys und Cleanup-Cronjobs
-- ---------------------------------------------------------------------------

CREATE INDEX idx_travelrelation_accommodation ON TravelRelation (accommodation);
CREATE INDEX idx_planevent_confirmed_event ON TravelPlanEvent (confirmedEventId);

CREATE INDEX idx_dm_created ON DirectMessage (createdAt);
CREATE INDEX idx_rt_expires ON RefreshToken (expiresAt);
CREATE INDEX idx_rt_revoked ON RefreshToken (revokedAt);
CREATE INDEX idx_otp_expires ON OtpToken (expiresAt);
CREATE INDEX idx_otp_used_created ON OtpToken (usedAt, createdAt);
CREATE INDEX idx_webauthn_challenge_expires ON WebauthnChallenge (expiresAt);
CREATE INDEX idx_dav_token_expires ON DavToken (expiresAt);
CREATE INDEX idx_notification_read_created ON Notification (isRead, createdAt);
CREATE INDEX idx_pt_leg_active_window ON PtLeg (cancelled, plannedArrival, plannedDeparture);

-- ---------------------------------------------------------------------------
-- 3. Fehlende Foreign-Key-Constraints ergaenzen
-- ---------------------------------------------------------------------------

ALTER TABLE RefreshToken
  ADD CONSTRAINT fk_refresh_token_family
  FOREIGN KEY (familyId) REFERENCES RefreshTokenFamily (id) ON DELETE CASCADE;

ALTER TABLE TravelRelation
  ADD CONSTRAINT fk_travel_relation_accommodation
  FOREIGN KEY (accommodation) REFERENCES TravelAccommodation (ID) ON DELETE SET NULL;

ALTER TABLE TravelAccommodation
  ADD CONSTRAINT fk_travel_accommodation_trip_ref
  FOREIGN KEY (tripId) REFERENCES TravelTrip (id) ON DELETE SET NULL;

ALTER TABLE TravelPlanEvent
  ADD CONSTRAINT fk_planevent_confirmed_event
  FOREIGN KEY (confirmedEventId) REFERENCES TravelEvent (ID) ON DELETE SET NULL;

-- ---------------------------------------------------------------------------
-- 4. Legacy-MySQL-Events entfernen (konsolidiert in bin/cron.php)
-- ---------------------------------------------------------------------------

DROP EVENT IF EXISTS clean_expired_otp_tokens;
DROP EVENT IF EXISTS clean_old_location_sharing;
DROP EVENT IF EXISTS clean_expired_lametric_tokens;
DROP EVENT IF EXISTS clean_expired_mcp_keys;
