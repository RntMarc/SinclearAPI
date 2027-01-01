-- Forum-Aufbewahrung: Flag zum dauerhaften Schutz einzelner Beiträge vor der
-- automatischen Löschung nach 3 Jahren (CleanupForumPostsTask).

ALTER TABLE `FeedPosts`
  ADD COLUMN `keepForever` tinyint(1) NOT NULL DEFAULT '0' AFTER `isDraft`,
  ADD KEY `idx_feed_posts_retention` (`keepForever`, `createdAt`);
