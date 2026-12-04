-- Additive hall-planning candidate, not an enabled seat-selling schema.
CREATE TABLE venue_layouts (
 venue_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 revision INT NOT NULL CHECK(revision>0),
 org_id VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 name VARCHAR(160) NOT NULL, location VARCHAR(160) NOT NULL,
 layout_json JSON NOT NULL, created_by CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 created_at DATETIME(6) NOT NULL,
 PRIMARY KEY(venue_id,revision), UNIQUE(venue_id,revision,org_id),
 FOREIGN KEY(org_id) REFERENCES organizations(id), FOREIGN KEY(created_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
CREATE TABLE event_seating (
 event_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 venue_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 layout_revision INT NOT NULL,
 org_id VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 base_type_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 rules_json JSON NOT NULL,
 FOREIGN KEY(event_id) REFERENCES events(id),
 FOREIGN KEY(venue_id,layout_revision,org_id) REFERENCES venue_layouts(venue_id,revision,org_id),
 FOREIGN KEY(base_type_id,event_id) REFERENCES ticket_types(id,event_id),
 FOREIGN KEY(org_id) REFERENCES organizations(id)
) ENGINE=InnoDB;
