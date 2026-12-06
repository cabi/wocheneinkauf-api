-- Phase 2/3 test schema: a fresh MariaDB layout mirroring app/store.py MIGRATIONS.
-- Timestamps are BIGINT epoch seconds. Idempotent (CREATE TABLE IF NOT EXISTS), so
-- ApiTestCase::setUp() can apply it to a fresh wocheneinkauf_test database on every run.
-- Keep this file in sync with the Phase 3 migration 1 DDL.

CREATE TABLE IF NOT EXISTS lists (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    key_hash VARCHAR(64) NOT NULL,
    name VARCHAR(255) NOT NULL,
    revision BIGINT NOT NULL DEFAULT 0,
    created_at BIGINT NOT NULL,
    last_access_at BIGINT NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY lists_key_hash_unique (key_hash),
    KEY lists_access_idx (last_access_at)
) ENGINE = InnoDB;

CREATE TABLE IF NOT EXISTS photos (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    list_id BIGINT UNSIGNED NOT NULL,
    name VARCHAR(36) NOT NULL,
    has_thumb TINYINT(1) NOT NULL DEFAULT 0,
    label VARCHAR(255) NULL,
    persistent TINYINT(1) NOT NULL DEFAULT 0,
    created_at BIGINT NOT NULL,
    orphaned_at BIGINT NULL,
    PRIMARY KEY (id),
    CONSTRAINT fk_photos_list FOREIGN KEY (list_id) REFERENCES lists (id) ON DELETE CASCADE,
    KEY photos_list_idx (list_id),
    KEY photos_orphaned_idx (orphaned_at)
) ENGINE = InnoDB;

CREATE TABLE IF NOT EXISTS items (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    list_id BIGINT UNSIGNED NOT NULL,
    text TEXT NOT NULL,
    text_key TEXT NOT NULL,
    emoji TEXT NULL,
    created_at BIGINT NOT NULL,
    author TEXT NULL,
    done TINYINT(1) NOT NULL DEFAULT 0,
    photo_id BIGINT UNSIGNED NULL,
    position BIGINT NOT NULL,
    note TEXT NULL,
    rev BIGINT NOT NULL DEFAULT 0,
    dupe_key BIGINT AS (IF(photo_id IS NULL, 0, NULL)) STORED,
    PRIMARY KEY (id),
    CONSTRAINT fk_items_list FOREIGN KEY (list_id) REFERENCES lists (id) ON DELETE CASCADE,
    CONSTRAINT fk_items_photo FOREIGN KEY (photo_id) REFERENCES photos (id),
    KEY items_list_idx (list_id, position),
    KEY items_photo_idx (photo_id),
    UNIQUE KEY items_text_unique (list_id, text_key, dupe_key)
) ENGINE = InnoDB;

CREATE TABLE IF NOT EXISTS item_transfers (
    operation_id CHAR(36) NOT NULL,
    source_id BIGINT UNSIGNED NOT NULL,
    target_id BIGINT UNSIGNED NOT NULL,
    item_id BIGINT NOT NULL,
    request_json TEXT NOT NULL,
    original_json TEXT NOT NULL,
    result_json TEXT NOT NULL,
    photo_state_json TEXT NOT NULL,
    created_at BIGINT NOT NULL,
    original_photo_id BIGINT UNSIGNED NULL,
    undone TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (operation_id),
    CONSTRAINT fk_item_transfers_source FOREIGN KEY (source_id) REFERENCES lists (id) ON DELETE CASCADE,
    CONSTRAINT fk_item_transfers_target FOREIGN KEY (target_id) REFERENCES lists (id) ON DELETE CASCADE,
    KEY item_transfers_created_idx (created_at)
) ENGINE = InnoDB;

CREATE TABLE IF NOT EXISTS bundles (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    token_hash CHAR(64) NOT NULL,
    payload BLOB NOT NULL,
    created_at BIGINT NOT NULL,
    expires_at BIGINT NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY bundles_token_hash_unique (token_hash),
    KEY bundles_expires_idx (expires_at)
) ENGINE = InnoDB;

-- DB-backed rate-limit buckets (symfony/rate-limiter CacheStorage over PdoAdapter).
-- Column names are the PdoAdapter defaults (vendor/symfony/cache/Traits/PdoTrait.php).
CREATE TABLE IF NOT EXISTS rate_buckets (
    item_id VARBINARY(255) NOT NULL PRIMARY KEY,
    item_data MEDIUMBLOB NOT NULL,
    item_lifetime INTEGER UNSIGNED,
    item_time INTEGER UNSIGNED NOT NULL
) ENGINE = InnoDB;
