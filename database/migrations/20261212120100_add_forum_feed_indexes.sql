-- Indizes fuer Feed-Sortierung und Interaktions-Zeitfenster.
-- FeedPosts.createdAt wird auch von der spaeteren Retention-Bereinigung genutzt.

CREATE INDEX idx_feed_posts_created ON FeedPosts (createdAt);
CREATE INDEX idx_feed_vote_post_created ON FeedPostVote (postId, createdAt);
CREATE INDEX idx_feed_comment_post_created ON FeedPostComment (postId, createdAt);
