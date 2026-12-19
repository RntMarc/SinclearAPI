-- Minecraft-Chat-Bridge: Opt-out fuer Direktnachrichten aus dem Minecraft-Plugin.
-- Default aktiv (1); wirksam erst mit verknuepftem Minecraft-Account
-- (GameAccount game = 'minecraft'). Nutzer koennen die Einstellung in der App
-- deaktivieren; das Plugin erhaelt dann 403 chat_disabled.
ALTER TABLE UserPreferences
    ADD COLUMN minecraftChatEnabled tinyint(1) NOT NULL DEFAULT 1 AFTER twitchVisibility;
