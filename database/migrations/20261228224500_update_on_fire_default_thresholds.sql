-- On Fire: Default-Schwellenwerte auf 1:1-Mapping (1..10 Punkte = Stufe 1..10) aktualisieren.
-- Ändert nur die unveränderte bisherige Standardkonfiguration, damit individuelle Admin-Werte erhalten bleiben.

UPDATE `OnFireConfig`
SET `levelThresholds` = '[1,2,3,4,5,6,7,8,9,10]',
    `updatedAt` = NOW(3)
WHERE `id` = 'default'
  AND JSON_CONTAINS(`levelThresholds`, '[10,14,18,23,29,36,44,53,64,76]')
  AND JSON_CONTAINS('[10,14,18,23,29,36,44,53,64,76]', `levelThresholds`);
