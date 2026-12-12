-- New optional CRM profile; historical tables and reservation/ticket snapshots unchanged.
CREATE TABLE contact_profiles (
 id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 org_id VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 origin_event_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 first_name VARCHAR(80) NOT NULL, last_name VARCHAR(80) NOT NULL,
 phone VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 version INT NOT NULL CHECK(version>0),
 created_at DATETIME(6) NOT NULL, updated_at DATETIME(6) NOT NULL,
 UNIQUE(id,org_id), INDEX contact_phone(org_id,phone,id),
 FOREIGN KEY(org_id) REFERENCES organizations(id), FOREIGN KEY(origin_event_id) REFERENCES events(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
CREATE TABLE contact_reservations (
 reservation_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
 event_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 contact_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 org_id VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 linked_by CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 linked_at DATETIME(6) NOT NULL,
 INDEX contact_history(contact_id,event_id,reservation_id),
 FOREIGN KEY(reservation_id,event_id) REFERENCES reservations(id,event_id),
 FOREIGN KEY(contact_id,org_id) REFERENCES contact_profiles(id,org_id),
 FOREIGN KEY(linked_by) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
