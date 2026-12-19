-- Return metadata is stored on the newly created sponsor record. Departure records remain independent snapshots.
ALTER TABLE mde_sponsors
    ADD COLUMN original_joining_date DATE NULL AFTER notes,
    ADD COLUMN return_date DATE NULL AFTER original_joining_date,
    ADD COLUMN mothers_count SMALLINT UNSIGNED NULL AFTER return_date;

CREATE TABLE IF NOT EXISTS mde_sponsor_return_archives (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    sponsor_name_snapshot VARCHAR(255) NOT NULL,
    file_number_snapshot VARCHAR(100) NULL,
    original_joining_date DATE NULL,
    return_date DATE NOT NULL,
    mothers_count SMALLINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_mde_return_archives_name_date (sponsor_name_snapshot, return_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO mde_schema_version (version) VALUES (15);
