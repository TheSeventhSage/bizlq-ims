-- Revamp Wave A: per-business settings and one-time form keys.
CREATE TABLE IF NOT EXISTS tenant_settings (
    tenant_id   INT UNSIGNED NOT NULL,
    `key`       VARCHAR(64)  NOT NULL,
    `value`     TEXT         NOT NULL,
    updated_by  INT UNSIGNED NULL,
    updated_at  DATETIME     NOT NULL,
    PRIMARY KEY (tenant_id, `key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS idempotency_keys (
    `key`       CHAR(64)     NOT NULL PRIMARY KEY,
    tenant_id   INT UNSIGNED NULL,
    status      SMALLINT     NULL,
    location    VARCHAR(500) NULL,
    created_at  DATETIME     NOT NULL,
    KEY idx_idem_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
