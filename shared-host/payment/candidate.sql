-- QA-only extension for a fresh database. Do not execute on installed data.
CREATE TABLE payment_intents (
 id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 reservation_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
 provider VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 amount_irr BIGINT NOT NULL CHECK(amount_irr BETWEEN 1 AND 100000000000000000),
 state VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL CHECK(state IN('prepared','dispatching','pending','unknown','credited','review','failed')),
 authority VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NULL,
 receipt VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NULL,
 review_required TINYINT NOT NULL DEFAULT 0 CHECK(review_required IN(0,1)),
 created_at DATETIME(6) NOT NULL, updated_at DATETIME(6) NOT NULL,
 CHECK((state='credited' AND receipt IS NOT NULL AND authority IS NOT NULL) OR (state<>'credited' AND receipt IS NULL)),
 UNIQUE(provider,authority), UNIQUE(provider,receipt),
 FOREIGN KEY(reservation_id) REFERENCES reservations(id)
) ENGINE=InnoDB;
CREATE TABLE payment_observations (
 intent_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 proof_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 proof_intent CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 provider VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 authority VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 outcome VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 amount_irr BIGINT NULL, receipt VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NULL,
 decision VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 observed_at DATETIME(6) NOT NULL,
 PRIMARY KEY(intent_id,proof_sha256), KEY(provider,receipt), FOREIGN KEY(intent_id) REFERENCES payment_intents(id)
) ENGINE=InnoDB;
