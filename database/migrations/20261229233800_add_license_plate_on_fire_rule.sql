-- On Fire: neue Regel fuer das Finden eines Kennzeichens im Kennzeichensammler.
-- Idempotent via INSERT IGNORE.

INSERT IGNORE INTO `OnFireRule`
  (`actionKey`, `label`, `category`, `description`, `enabled`, `points`, `dailyMaxCount`, `scope`, `cooldownSeconds`, `sortOrder`, `updatedAt`)
VALUES
  (
    'license_plate_found',
    'Kennzeichen gefunden',
    'Arcade',
    'Ein neues Kennzeichen im Kennzeichensammler fotografieren und speichern.',
    1,
    1,
    5,
    'per_target',
    0,
    115,
    NOW(3)
  );
