-- Additive media display metadata; append to the exact allocation-v5 schema in a signed migration.
ALTER TABLE event_media ADD COLUMN display_text VARCHAR(999) NULL;
ALTER TABLE event_media ADD COLUMN display_frame VARCHAR(40) NULL;
