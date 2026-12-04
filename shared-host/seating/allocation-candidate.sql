-- INTERNAL QA ONLY: not part of any install/upgrade profile until recovery and payment lifecycle are qualified.
CREATE TABLE seat_allocations (
 reservation_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 event_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 place_key VARCHAR(44) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 ticket_type_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 quantity INT NOT NULL CHECK(quantity BETWEEN 1 AND 100000),
 label_snapshot VARCHAR(160) NOT NULL,
 PRIMARY KEY(reservation_id,place_key), INDEX place_history(event_id,place_key),
 CHECK((LEFT(place_key,5)='seat:' AND quantity=1) OR LEFT(place_key,8)='section:'),
 FOREIGN KEY(reservation_id,event_id) REFERENCES reservations(id,event_id),
 FOREIGN KEY(ticket_type_id,event_id) REFERENCES ticket_types(id,event_id),
 FOREIGN KEY(event_id) REFERENCES event_seating(event_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
