-- Phase 1 portable transaction slice; NOT the complete application schema or installer.
-- Install only in a dedicated empty development database. No CREATE DATABASE/ROLE/ROUTINE.
CREATE TABLE organizations (
 id VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 name VARCHAR(160) NOT NULL, timezone VARCHAR(64) NOT NULL,
 CHECK(id='installation')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
CREATE TABLE users (
 id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 org_id VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 username VARCHAR(128) COLLATE utf8mb4_bin NOT NULL UNIQUE,
 password_hash VARCHAR(255) CHARACTER SET ascii NOT NULL,
 enabled TINYINT NOT NULL CHECK(enabled IN(0,1)),
 auth_epoch BIGINT NOT NULL DEFAULT 1 CHECK(auth_epoch>0),
 created_at DATETIME(6) NOT NULL,
 FOREIGN KEY(org_id) REFERENCES organizations(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
CREATE TABLE roles (
 id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY, name VARCHAR(128) NOT NULL UNIQUE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
CREATE TABLE role_permissions (
 role_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, permission VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 PRIMARY KEY(role_id,permission), FOREIGN KEY(role_id) REFERENCES roles(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
CREATE TABLE user_roles (
 user_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, role_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 PRIMARY KEY(user_id,role_id), FOREIGN KEY(user_id) REFERENCES users(id), FOREIGN KEY(role_id) REFERENCES roles(id)
) ENGINE=InnoDB;
CREATE TABLE events (
 id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 org_id VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 title VARCHAR(256) NOT NULL, venue VARCHAR(256) NOT NULL, timezone VARCHAR(64) NOT NULL,
 starts_at DATETIME(6) NOT NULL, ends_at DATETIME(6) NOT NULL,
 registration_from DATETIME(6) NULL, registration_to DATETIME(6) NULL,
 admission_from DATETIME(6) NULL, admission_to DATETIME(6) NULL,
 capacity INT NOT NULL CHECK(capacity BETWEEN 1 AND 100000),
 status VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL CHECK(status IN('draft','scheduled','active','completed','cancelled')),
 registration_status VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL CHECK(registration_status IN('closed','open','paused')),
 version INT NOT NULL CHECK(version>0),
 group_min INT NOT NULL DEFAULT 0, group_percent INT NOT NULL DEFAULT 0,
 gift_paid INT NOT NULL DEFAULT 0, gift_free INT NOT NULL DEFAULT 0,
 CHECK((group_min=0 AND group_percent=0) OR (group_min BETWEEN 2 AND 100000 AND group_percent BETWEEN 1 AND 99)),
 CHECK((gift_paid=0 AND gift_free=0) OR (gift_paid BETWEEN 1 AND 99999 AND gift_free BETWEEN 1 AND 99999 AND gift_paid+gift_free<=100000)),
 FOREIGN KEY(org_id) REFERENCES organizations(id),
 CHECK(ends_at>starts_at),
 CHECK(registration_from IS NULL OR registration_to IS NULL OR registration_to>registration_from),
 CHECK(admission_from IS NULL OR admission_to IS NULL OR admission_to>admission_from)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
CREATE TABLE event_access (
 user_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, event_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 PRIMARY KEY(user_id,event_id), FOREIGN KEY(user_id) REFERENCES users(id), FOREIGN KEY(event_id) REFERENCES events(id)
) ENGINE=InnoDB;
CREATE TABLE ticket_types (
 id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 event_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 name VARCHAR(256) NOT NULL, price_irr BIGINT NOT NULL CHECK(price_irr BETWEEN 0 AND 1000000000000),
 quota INT NULL CHECK(quota>0), enabled TINYINT NOT NULL CHECK(enabled IN(0,1)),
 UNIQUE(id,event_id), FOREIGN KEY(event_id) REFERENCES events(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
CREATE TABLE event_discount_codes (
 id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 event_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 code VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 kind VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL CHECK(kind IN('percent','fixed')),
 value BIGINT NOT NULL CHECK(value BETWEEN 1 AND 100000000000000000),
 max_uses INT NOT NULL CHECK(max_uses BETWEEN 1 AND 100000),
 expires_at DATETIME(6) NOT NULL, enabled TINYINT NOT NULL CHECK(enabled IN(0,1)), created_at DATETIME(6) NOT NULL,
 CHECK(kind<>'percent' OR value<=99),
 UNIQUE(event_id,code), UNIQUE(id,event_id), FOREIGN KEY(event_id) REFERENCES events(id)
) ENGINE=InnoDB;
CREATE TABLE reservations (
 id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 event_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 booking_code VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
 first_name_snapshot VARCHAR(256) NOT NULL, last_name_snapshot VARCHAR(256) NOT NULL, phone_snapshot VARCHAR(64) NULL,
 source VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL CHECK(source IN('whatsapp','instagram','phone','in_person','web','external','other')),
 category VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL CHECK(category IN('paid','free','invited')),
 status VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL CHECK(status IN('held','confirmed','expired','cancelled')),
 quantity INT NOT NULL CHECK(quantity BETWEEN 1 AND 100000), admitted_count INT NOT NULL DEFAULT 0,
 expires_at DATETIME(6) NULL, version INT NOT NULL CHECK(version>0),
 created_by CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL, created_at DATETIME(6) NOT NULL,
 automatic_offer JSON NULL,
 manual_discount_reason VARCHAR(250) NULL,
 inviter_name VARCHAR(120) NULL, complimentary_reason VARCHAR(250) NULL,
 discount_code_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
 FOREIGN KEY(discount_code_id,event_id) REFERENCES event_discount_codes(id,event_id),
 INDEX reservation_discount_code(discount_code_id),
 CHECK(admitted_count>=0 AND admitted_count<=quantity), CHECK(status<>'held' OR expires_at IS NOT NULL),
 FOREIGN KEY(event_id) REFERENCES events(id), FOREIGN KEY(created_by) REFERENCES users(id),
 UNIQUE(id,event_id), INDEX reservation_capacity(event_id,status,expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
CREATE TABLE reservation_items (
 id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 reservation_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 event_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 ticket_type_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 quantity INT NOT NULL CHECK(quantity BETWEEN 1 AND 100000),
 unit_price_irr BIGINT NOT NULL CHECK(unit_price_irr BETWEEN 0 AND 1000000000000),
 discount_irr BIGINT NOT NULL,
 line_total_irr BIGINT NOT NULL,
 CHECK(discount_irr>=0 AND discount_irr<=quantity*unit_price_irr),
 CHECK(line_total_irr=quantity*unit_price_irr-discount_irr),
 FOREIGN KEY(reservation_id,event_id) REFERENCES reservations(id,event_id),
 FOREIGN KEY(ticket_type_id,event_id) REFERENCES ticket_types(id,event_id)
) ENGINE=InnoDB;
CREATE TABLE idempotency_records (
 scope VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 actor_key CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 idem_key VARBINARY(128) NOT NULL, request_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 response_safe_json JSON NULL,
 status VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL CHECK(status IN('in_progress','completed','review')),
 created_at DATETIME(6) NOT NULL,
 PRIMARY KEY(scope,actor_key,idem_key)
) ENGINE=InnoDB;
CREATE TABLE audit_events (
 id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 org_id VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 actor_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 action VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 entity_type VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 entity_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 request_id VARBINARY(128) NOT NULL, created_at DATETIME(6) NOT NULL, safe_after_json JSON NULL,
 reason VARCHAR(250) NULL, safe_before_json JSON NULL,
 FOREIGN KEY(org_id) REFERENCES organizations(id), FOREIGN KEY(actor_id) REFERENCES users(id)
) ENGINE=InnoDB;

CREATE TABLE brand_profiles (
 id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 org_id VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 revision INT NOT NULL CHECK(revision>0), display_name VARCHAR(160) NOT NULL,
 product_name VARCHAR(160) NOT NULL, profile_json JSON NOT NULL,
 created_at DATETIME(6) NOT NULL,
 UNIQUE(org_id,revision), UNIQUE(id,org_id),
 FOREIGN KEY(org_id) REFERENCES organizations(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
CREATE TABLE active_brands (
 org_id VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 brand_profile_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 FOREIGN KEY(brand_profile_id,org_id) REFERENCES brand_profiles(id,org_id)
) ENGINE=InnoDB;
CREATE TABLE payment_entries (
 id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 reservation_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 kind VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL CHECK(kind IN('receipt','refund')),
 amount_irr BIGINT NOT NULL CHECK(amount_irr BETWEEN 1 AND 100000000000000000),
 method VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL CHECK(method IN('cash','card_to_card','pos')),
 external_ref VARCHAR(128) NULL, source_key VARBINARY(128) NOT NULL UNIQUE, reason VARCHAR(250) NULL,
 actor_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, occurred_at DATETIME(6) NOT NULL,
 FOREIGN KEY(reservation_id) REFERENCES reservations(id), FOREIGN KEY(actor_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
CREATE TABLE tickets (
 id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 reservation_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 event_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 version INT NOT NULL CHECK(version>0), token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
 token_ciphertext VARCHAR(4096) CHARACTER SET ascii NOT NULL,
 key_version VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 brand_profile_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 display_snapshot_json JSON NOT NULL,
 status VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL CHECK(status IN('active','revoked')),
 issued_at DATETIME(6) NOT NULL, revoked_at DATETIME(6) NULL,
 CHECK((status='active' AND revoked_at IS NULL) OR (status='revoked' AND revoked_at IS NOT NULL)),
 active_slot TINYINT GENERATED ALWAYS AS (CASE WHEN status='active' THEN 1 ELSE NULL END) STORED,
 UNIQUE(reservation_id,version), UNIQUE(reservation_id,active_slot), UNIQUE(id,reservation_id,event_id),
 FOREIGN KEY(reservation_id,event_id) REFERENCES reservations(id,event_id), FOREIGN KEY(brand_profile_id) REFERENCES brand_profiles(id)
) ENGINE=InnoDB;
CREATE TABLE admissions (
 id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 event_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 reservation_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 ticket_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 delta INT NOT NULL CHECK(delta BETWEEN 1 AND 100000),
 actor_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 method VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL CHECK(method='qr'),
 occurred_at DATETIME(6) NOT NULL, recorded_at DATETIME(6) NOT NULL,
 idempotency_key VARBINARY(128) NOT NULL,
 UNIQUE(actor_id,idempotency_key), FOREIGN KEY(actor_id) REFERENCES users(id),
 FOREIGN KEY(ticket_id,reservation_id,event_id) REFERENCES tickets(id,reservation_id,event_id)
) ENGINE=InnoDB;

CREATE TABLE refunds (
 id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 receipt_entry_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 amount_irr BIGINT NOT NULL CHECK(amount_irr BETWEEN 1 AND 100000000000000000),
 status VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL CHECK(status IN('verified')),
 idempotency_key VARBINARY(128) NOT NULL UNIQUE,
 refund_entry_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
 reason VARCHAR(250) NOT NULL,
 CHECK(receipt_entry_id<>refund_entry_id),
 FOREIGN KEY(receipt_entry_id) REFERENCES payment_entries(id),
 FOREIGN KEY(refund_entry_id) REFERENCES payment_entries(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE iam_reauth_window (
 actor CHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 opened_at DATETIME(6) NOT NULL, attempts INT NOT NULL CHECK(attempts BETWEEN 1 AND 5),
 FOREIGN KEY(actor) REFERENCES users(id)
) ENGINE=InnoDB;

CREATE TABLE iam_mutex (
 org_id VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 FOREIGN KEY(org_id) REFERENCES organizations(id)
) ENGINE=InnoDB;

CREATE TABLE event_public_content (
 event_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 slug VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
 visibility VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL CHECK(visibility IN('draft','public','archived')),
 summary VARCHAR(1000) NOT NULL, publish_at DATETIME(6) NULL,
 policy_revision INT NOT NULL DEFAULT 1 CHECK(policy_revision>0), version INT NOT NULL CHECK(version>0),
 CHECK((visibility='public' AND publish_at IS NOT NULL) OR (visibility<>'public' AND publish_at IS NULL)),
 FOREIGN KEY(event_id) REFERENCES events(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE media_assets (
 id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 org_id VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 storage_key VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
 mime VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL CHECK(mime='image/jpeg'),
 bytes INT NOT NULL CHECK(bytes BETWEEN 1 AND 1048576),
 sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 width INT NOT NULL CHECK(width BETWEEN 1 AND 1600), height INT NOT NULL CHECK(height BETWEEN 1 AND 1600),
 status VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL CHECK(status='ready'),
 access_class VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL CHECK(access_class='public_derivative'),
 created_at DATETIME(6) NOT NULL,
 UNIQUE(id,org_id), FOREIGN KEY(org_id) REFERENCES organizations(id)
) ENGINE=InnoDB;
ALTER TABLE brand_profiles ADD COLUMN organizer_logo_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
 ADD FOREIGN KEY(organizer_logo_id,org_id) REFERENCES media_assets(id,org_id);
CREATE TABLE event_media (
 event_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 asset_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 role VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL CHECK(role IN('cover','gallery')),
 sort_order INT NOT NULL CHECK(sort_order>=0),
 PRIMARY KEY(event_id,asset_id), UNIQUE(event_id,role,sort_order),
 FOREIGN KEY(event_id) REFERENCES events(id), FOREIGN KEY(asset_id) REFERENCES media_assets(id),
 CHECK(role<>'cover' OR sort_order=0)
) ENGINE=InnoDB;

CREATE TABLE login_windows (
 rate_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 opened_at DATETIME(6) NOT NULL,
 attempts INT NOT NULL CHECK(attempts BETWEEN 0 AND 30),
 INDEX login_expiry(opened_at)
) ENGINE=InnoDB;
