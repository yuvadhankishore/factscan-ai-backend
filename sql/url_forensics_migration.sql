-- FactScan AI - URL Forensics & Domain Reputation Cache Migration
CREATE TABLE IF NOT EXISTS domain_reputation_cache (
    domain VARCHAR(255) NOT NULL PRIMARY KEY,
    registration_date DATETIME NULL,
    domain_age_days INT NULL,
    registrar VARCHAR(255) NULL,
    risk_flag VARCHAR(64) NOT NULL DEFAULT 'UNKNOWN',
    raw_status VARCHAR(64) NOT NULL DEFAULT 'OK',
    cached_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_drc_risk (risk_flag),
    INDEX idx_drc_cached (cached_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
