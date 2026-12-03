-- Candidate additive migration. Existing 001-003 remain byte-identical.
-- Trusted server supplies actor and encrypted ticket token material. No provider callbacks here.
-- All writers must take event lock first. READ COMMITTED; runtime role fencing remains open.
CREATE FUNCTION confirm_manual_reservation(p_actor UUID,p_event UUID,p_res UUID,p_amount BIGINT,p_method TEXT,p_ref TEXT,p_token_hash TEXT,p_token_ciphertext TEXT,p_key_version TEXT,p_key TEXT) RETURNS JSONB LANGUAGE plpgsql AS $$
DECLARE ev events%ROWTYPE; r reservations%ROWTYPE; b brand_profiles%ROWTYPE; old idempotency_records%ROWTYPE; total NUMERIC; qty BIGINT; moment TIMESTAMPTZ; fingerprint TEXT; tid UUID; response JSONB;
BEGIN
 IF p_key IS NULL OR length(p_key) NOT BETWEEN 1 AND 128 OR p_amount IS NULL OR p_amount NOT BETWEEN 0 AND 100000000000000000 OR p_method IS NULL OR p_method NOT IN ('cash','card_to_card','pos','none') OR (p_ref IS NOT NULL AND length(p_ref)>128) OR p_token_hash IS NULL OR p_token_hash !~ '^[0-9a-f]{64}$' OR p_token_ciphertext IS NULL OR length(p_token_ciphertext) NOT BETWEEN 1 AND 4096 OR p_key_version IS NULL OR length(p_key_version) NOT BETWEEN 1 AND 64 THEN RAISE EXCEPTION 'invalid request' USING ERRCODE='22023'; END IF;
 SELECT * INTO ev FROM events WHERE id=p_event FOR UPDATE;
 IF NOT FOUND THEN RAISE EXCEPTION 'event not found' USING ERRCODE='P0002'; END IF;
 PERFORM require_event_permission(p_actor,p_event,'reservations.confirm');
 IF p_amount>0 THEN PERFORM require_event_permission(p_actor,p_event,'payments.manual'); END IF;
 -- Excludes regenerated server token material: retry returns original ticket id, never token.
 fingerprint:=encode(sha256(convert_to(jsonb_build_array(p_event,p_res,p_amount,p_method,p_ref)::text,'UTF8')),'hex');
 INSERT INTO idempotency_records(scope,actor_key,idem_key,request_hash,status,created_at) VALUES('manual-confirm',p_actor::text,p_key,fingerprint,'in_progress',clock_timestamp()) ON CONFLICT DO NOTHING;
 SELECT * INTO old FROM idempotency_records WHERE scope='manual-confirm' AND actor_key=p_actor::text AND idem_key=p_key FOR UPDATE;
 IF old.request_hash<>fingerprint THEN RAISE EXCEPTION 'idempotency mismatch' USING ERRCODE='23514'; END IF;
 IF old.status='completed' THEN RETURN old.response_safe_json; END IF;
 SELECT * INTO r FROM reservations WHERE id=p_res AND event_id=p_event FOR UPDATE;
 moment:=clock_timestamp();
 IF NOT FOUND OR r.status<>'held' OR r.expires_at IS NULL OR r.expires_at<=moment THEN RAISE EXCEPTION 'reservation not confirmable' USING ERRCODE='23514'; END IF;
 IF ev.status NOT IN ('scheduled','active') THEN RAISE EXCEPTION 'event not confirmable' USING ERRCODE='23514'; END IF;
 -- Held seats were already counted; expiry cannot be revived. Recheck capacity if admin changes it.
 IF (SELECT coalesce(sum(quantity),0) FROM reservations WHERE event_id=p_event AND (status='confirmed' OR (status='held' AND expires_at>moment)))>ev.capacity THEN RAISE EXCEPTION 'capacity inconsistent' USING ERRCODE='23514'; END IF;
 IF EXISTS(SELECT 1 FROM ticket_types t JOIN reservation_items i ON i.ticket_type_id=t.id WHERE i.reservation_id=p_res AND t.quota IS NOT NULL AND (SELECT coalesce(sum(j.quantity),0) FROM reservation_items j JOIN reservations rr ON rr.id=j.reservation_id WHERE j.ticket_type_id=t.id AND (rr.status='confirmed' OR (rr.status='held' AND rr.expires_at>moment)))>t.quota) THEN RAISE EXCEPTION 'ticket quota inconsistent' USING ERRCODE='23514'; END IF;
 SELECT coalesce(sum(line_total_irr::numeric),0),coalesce(sum(quantity),0) INTO total,qty FROM reservation_items WHERE reservation_id=p_res;
 IF qty<>r.quantity OR total<>p_amount OR (r.category='paid' AND (total<=0 OR p_method='none')) OR (r.category IN ('free','invited') AND (total<>0 OR p_method<>'none')) THEN RAISE EXCEPTION 'amount or category mismatch' USING ERRCODE='23514'; END IF;
 IF EXISTS(SELECT 1 FROM payment_entries WHERE reservation_id=p_res) OR EXISTS(SELECT 1 FROM payment_intents WHERE reservation_id=p_res) OR EXISTS(SELECT 1 FROM tickets WHERE reservation_id=p_res) THEN RAISE EXCEPTION 'existing financial or ticket history requires review' USING ERRCODE='23514'; END IF;
 SELECT bp.* INTO b FROM organizations o JOIN brand_profiles bp ON bp.id=o.active_brand_profile_id AND bp.org_id=o.id WHERE o.id=ev.org_id;
 IF NOT FOUND THEN RAISE EXCEPTION 'active brand missing' USING ERRCODE='23514'; END IF;
 IF total>0 THEN
  INSERT INTO payment_entries(id,reservation_id,kind,amount_irr,method,external_ref,source_key,actor_id,occurred_at) VALUES(gen_random_uuid(),p_res,'receipt',p_amount,p_method,p_ref,'manual-confirm:'||p_res::text,p_actor,moment);
 END IF;
 tid:=gen_random_uuid();
 INSERT INTO tickets(id,reservation_id,version,token_hash,token_ciphertext,key_version,brand_profile_id,display_snapshot_json,status,issued_at) VALUES(tid,p_res,1,p_token_hash,p_token_ciphertext,p_key_version,b.id,jsonb_build_object('event_title',ev.title,'venue',ev.venue,'starts_at',ev.starts_at,'first_name',r.first_name_snapshot,'last_name',r.last_name_snapshot,'quantity',r.quantity,'booking_code',r.booking_code),'active',moment);
 UPDATE reservations SET status='confirmed',expires_at=NULL,version=version+1 WHERE id=p_res;
 response:=jsonb_build_object('reservation_id',p_res,'ticket_id',tid,'status','confirmed','amount_irr',p_amount::text,'quantity',r.quantity);
 INSERT INTO audit_events(id,org_id,actor_id,action,entity_type,entity_id,request_id,created_at) VALUES(gen_random_uuid(),ev.org_id,p_actor,'reservation.confirmed','reservation',p_res::text,p_key,moment);
 UPDATE idempotency_records SET status='completed',response_safe_json=response WHERE scope='manual-confirm' AND actor_key=p_actor::text AND idem_key=p_key;
 RETURN response;
END; $$;
CREATE FUNCTION expire_event_holds(p_actor UUID,p_event UUID,p_limit INTEGER) RETURNS INTEGER LANGUAGE plpgsql AS $$
DECLARE ev events%ROWTYPE; moment TIMESTAMPTZ; rid UUID; changed INTEGER:=0;
BEGIN
 IF p_limit IS NULL OR p_limit NOT BETWEEN 1 AND 1000 THEN RAISE EXCEPTION 'invalid limit' USING ERRCODE='22023'; END IF;
 SELECT * INTO ev FROM events WHERE id=p_event FOR UPDATE;
 IF NOT FOUND THEN RAISE EXCEPTION 'event not found' USING ERRCODE='P0002'; END IF;
 PERFORM require_event_permission(p_actor,p_event,'reservations.write');
 moment:=clock_timestamp();
 FOR rid IN SELECT id FROM reservations WHERE event_id=p_event AND status='held' AND expires_at<=moment ORDER BY expires_at,id LIMIT p_limit FOR UPDATE LOOP
  UPDATE reservations SET status='expired',version=version+1 WHERE id=rid;
  INSERT INTO audit_events(id,org_id,actor_id,action,entity_type,entity_id,request_id,created_at) VALUES(gen_random_uuid(),ev.org_id,p_actor,'reservation.expired','reservation',rid::text,'expiry:'||rid::text,moment);
  changed:=changed+1;
 END LOOP;
 RETURN changed;
END; $$;
REVOKE ALL ON FUNCTION confirm_manual_reservation(UUID,UUID,UUID,BIGINT,TEXT,TEXT,TEXT,TEXT,TEXT,TEXT) FROM PUBLIC;
REVOKE ALL ON FUNCTION expire_event_holds(UUID,UUID,INTEGER) FROM PUBLIC;
