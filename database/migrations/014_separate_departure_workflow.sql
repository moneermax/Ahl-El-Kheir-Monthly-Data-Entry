-- Version 14: detach departures completely from sponsor registration.
-- Migration 008 populated the reviewed sponsor-name snapshot. Backfill any
-- remaining blank name/file snapshots before removing the legacy relationship.
UPDATE mde_sponsor_departures d
JOIN mde_sponsors s ON s.id = d.sponsor_id
SET d.sponsor_name_snapshot = COALESCE(NULLIF(d.sponsor_name_snapshot, ''), s.sponsor_name),
    d.file_number_snapshot = COALESCE(NULLIF(d.file_number_snapshot, ''), s.file_number)
WHERE d.sponsor_name_snapshot IS NULL OR d.sponsor_name_snapshot = ''
   OR d.file_number_snapshot IS NULL OR d.file_number_snapshot = '';

ALTER TABLE mde_sponsor_departures
    DROP FOREIGN KEY fk_mde_departures_sponsor,
    DROP INDEX idx_mde_departures_sponsor,
    DROP COLUMN sponsor_id;

ALTER TABLE mde_sponsor_departures
    MODIFY sponsor_name_snapshot VARCHAR(255) NOT NULL;

INSERT IGNORE INTO mde_schema_version (version) VALUES (14);
