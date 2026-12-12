-- Einmalige Bereinigung von verwaisten Forum-Daten.
-- Hintergrund: Admin-Loeschungen umgingen bisher ForumService::deleteForum().

-- Kommentare und Votes von Posts ohne Forum entfernen.
DELETE c FROM FeedPostComment c
JOIN FeedPosts p ON p.id = c.postId
LEFT JOIN Forum f ON f.id = p.forumId
WHERE f.id IS NULL;

DELETE v FROM FeedPostVote v
JOIN FeedPosts p ON p.id = v.postId
LEFT JOIN Forum f ON f.id = p.forumId
WHERE f.id IS NULL;

-- Posts ohne Forum entfernen.
DELETE p FROM FeedPosts p
LEFT JOIN Forum f ON f.id = p.forumId
WHERE f.id IS NULL;

-- Kommentare und Votes ohne Post entfernen.
DELETE c FROM FeedPostComment c
LEFT JOIN FeedPosts p ON p.id = c.postId
WHERE p.id IS NULL;

DELETE v FROM FeedPostVote v
LEFT JOIN FeedPosts p ON p.id = v.postId
WHERE p.id IS NULL;

-- Mitgliedschaften ohne Forum entfernen.
DELETE fm FROM ForumMember fm
LEFT JOIN Forum f ON f.id = fm.forumId
WHERE f.id IS NULL;

-- Verwaiste Reise-Verknuepfungen loesen.
UPDATE TravelTrip tt
LEFT JOIN Forum f ON f.id = tt.forumId
SET tt.forumId = NULL
WHERE tt.forumId IS NOT NULL AND f.id IS NULL;
