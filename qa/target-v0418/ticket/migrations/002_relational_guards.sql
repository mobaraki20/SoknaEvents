-- Additional relational guards; application domain transactions still required.
ALTER TABLE payment_intents ADD UNIQUE (id,provider_account_id), ADD UNIQUE(id,reservation_id);
ALTER TABLE payment_attempts ADD CONSTRAINT attempt_account_scope FOREIGN KEY(intent_id,provider_account_id) REFERENCES payment_intents(id,provider_account_id);
ALTER TABLE payment_attempts ADD COLUMN reservation_id UUID NOT NULL;
ALTER TABLE payment_attempts ADD CONSTRAINT attempt_reservation_scope FOREIGN KEY(intent_id,reservation_id) REFERENCES payment_intents(id,reservation_id), ADD UNIQUE(id,reservation_id);
ALTER TABLE payment_entries ADD CONSTRAINT receipt_reservation_scope FOREIGN KEY(attempt_id,reservation_id) REFERENCES payment_attempts(id,reservation_id);
ALTER TABLE registration_questions ADD UNIQUE(id,event_id);
ALTER TABLE public_registration_requests ADD UNIQUE(id,event_id);
ALTER TABLE registration_answers ADD COLUMN event_id UUID NOT NULL REFERENCES events(id);
ALTER TABLE registration_answers ADD CONSTRAINT question_event_scope FOREIGN KEY(question_id,event_id) REFERENCES registration_questions(id,event_id), ADD CONSTRAINT answer_request_scope FOREIGN KEY(request_id,event_id) REFERENCES public_registration_requests(id,event_id), ADD CONSTRAINT answer_reservation_scope FOREIGN KEY(reservation_id,event_id) REFERENCES reservations(id,event_id);
CREATE UNIQUE INDEX one_answer_per_request ON registration_answers(request_id,question_id) WHERE request_id IS NOT NULL;
CREATE UNIQUE INDEX one_answer_per_reservation ON registration_answers(reservation_id,question_id) WHERE reservation_id IS NOT NULL;
ALTER TABLE admissions ADD UNIQUE(id,reservation_id,event_id);
ALTER TABLE admissions ADD CONSTRAINT reversal_scope FOREIGN KEY(reversal_of,reservation_id,event_id) REFERENCES admissions(id,reservation_id,event_id);
ALTER TABLE offline_admission_rows ADD UNIQUE(id,reservation_id);
ALTER TABLE admissions ADD CONSTRAINT offline_reservation_scope FOREIGN KEY(offline_row_id,reservation_id) REFERENCES offline_admission_rows(id,reservation_id);
ALTER TABLE organizations ADD COLUMN active_brand_profile_id UUID REFERENCES brand_profiles(id);
-- NULL in composite FKs can bypass checks; provider attempt must refer to an intent with matching non-null provider.
-- Guard immutable history against accidental updates/deletes in runtime. Owner can still manage migrations.
CREATE FUNCTION reject_history_mutation() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN RAISE EXCEPTION 'immutable history' USING ERRCODE='23514'; END; $$;
CREATE TRIGGER immutable_payment_entries BEFORE UPDATE OR DELETE ON payment_entries FOR EACH ROW EXECUTE FUNCTION reject_history_mutation();
CREATE TRIGGER immutable_admissions BEFORE UPDATE OR DELETE ON admissions FOR EACH ROW EXECUTE FUNCTION reject_history_mutation();
CREATE TRIGGER immutable_brand_profiles BEFORE UPDATE OR DELETE ON brand_profiles FOR EACH ROW EXECUTE FUNCTION reject_history_mutation();
CREATE TRIGGER immutable_report_templates BEFORE UPDATE OR DELETE ON report_templates FOR EACH ROW EXECUTE FUNCTION reject_history_mutation();
CREATE TRIGGER immutable_audit_events BEFORE UPDATE OR DELETE ON audit_events FOR EACH ROW EXECUTE FUNCTION reject_history_mutation();
-- Runtime role grants, refund ceilings, settlement allocation, ledger-to-confirmation checks and retention are separate gates.
