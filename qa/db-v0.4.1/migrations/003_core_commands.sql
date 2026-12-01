-- Review-only vertical slice. Caller must supply authenticated actor from server session, never from browser body.
-- Event lock first, reservation second. All writes in same transaction. READ COMMITTED required for this slice.
CREATE FUNCTION require_event_permission(p_actor UUID,p_event UUID,p_permission TEXT) RETURNS void LANGUAGE plpgsql AS $$
BEGIN
 IF NOT EXISTS (SELECT 1 FROM users u JOIN event_access ea ON ea.user_id=u.id JOIN user_roles ur ON ur.user_id=u.id JOIN role_permissions rp ON rp.role_id=ur.role_id WHERE u.id=p_actor AND u.enabled=1 AND ea.event_id=p_event AND rp.permission=p_permission) THEN RAISE EXCEPTION 'forbidden' USING ERRCODE='42501'; END IF;
END; $$;
CREATE FUNCTION hold_reservation(p_actor UUID,p_event UUID,p_type UUID,p_name TEXT,p_family TEXT,p_phone TEXT,p_source TEXT,p_qty INTEGER,p_key TEXT,p_hash TEXT) RETURNS JSONB LANGUAGE plpgsql AS $$
DECLARE ev events%ROWTYPE; tt ticket_types%ROWTYPE; old idempotency_records%ROWTYPE; occupied BIGINT; type_occupied BIGINT; rid UUID; response JSONB; moment TIMESTAMPTZ;
BEGIN
 IF p_key IS NULL OR length(p_key) NOT BETWEEN 1 AND 128 OR p_hash IS NULL OR p_hash !~ '^[0-9a-f]{64}$' OR p_qty IS NULL OR p_qty NOT BETWEEN 1 AND 100000 OR p_name IS NULL OR btrim(p_name)='' OR p_family IS NULL OR btrim(p_family)='' THEN RAISE EXCEPTION 'invalid request' USING ERRCODE='22023'; END IF;
 SELECT * INTO ev FROM events WHERE id=p_event FOR UPDATE;
 IF NOT FOUND THEN RAISE EXCEPTION 'event not found' USING ERRCODE='P0002'; END IF;
 PERFORM require_event_permission(p_actor,p_event,'reservations.write');
 INSERT INTO idempotency_records(scope,actor_key,idem_key,request_hash,status,created_at) VALUES('hold',p_actor::text,p_key,p_hash,'in_progress',clock_timestamp()) ON CONFLICT DO NOTHING;
 SELECT * INTO old FROM idempotency_records WHERE scope='hold' AND actor_key=p_actor::text AND idem_key=p_key FOR UPDATE;
 IF old.request_hash<>p_hash THEN RAISE EXCEPTION 'idempotency mismatch' USING ERRCODE='23514'; END IF;
 IF old.status='completed' THEN RETURN old.response_safe_json; END IF;
 moment:=clock_timestamp();
 IF ev.status NOT IN('scheduled','active') OR ev.registration_status<>'open' OR (ev.registration_from IS NOT NULL AND moment<ev.registration_from) OR (ev.registration_to IS NOT NULL AND moment>=ev.registration_to) THEN RAISE EXCEPTION 'registration closed' USING ERRCODE='23514'; END IF;
 SELECT * INTO tt FROM ticket_types WHERE id=p_type AND event_id=p_event AND enabled=1;
 IF NOT FOUND THEN RAISE EXCEPTION 'invalid ticket type' USING ERRCODE='23514'; END IF;
 SELECT COALESCE(sum(quantity),0) INTO occupied FROM reservations WHERE event_id=p_event AND (status='confirmed' OR (status='held' AND expires_at>moment));
 SELECT COALESCE(sum(i.quantity),0) INTO type_occupied FROM reservation_items i JOIN reservations r ON r.id=i.reservation_id WHERE i.ticket_type_id=p_type AND (r.status='confirmed' OR (r.status='held' AND r.expires_at>moment));
 IF occupied+p_qty>ev.capacity OR (tt.quota IS NOT NULL AND type_occupied+p_qty>tt.quota) THEN RAISE EXCEPTION 'capacity insufficient' USING ERRCODE='23514'; END IF;
 rid:=gen_random_uuid();
 INSERT INTO reservations(id,event_id,booking_code,first_name_snapshot,last_name_snapshot,phone_snapshot,source,category,status,quantity,expires_at,version,created_by,created_at) VALUES(rid,p_event,'EV-'||replace(rid::text,'-',''),p_name,p_family,p_phone,p_source,CASE WHEN tt.price_irr=0 THEN 'free' ELSE 'paid' END,'held',p_qty,moment+interval '24 hours',1,p_actor,moment);
 INSERT INTO reservation_items(id,reservation_id,event_id,ticket_type_id,quantity,unit_price_irr,discount_irr,line_total_irr) VALUES(gen_random_uuid(),rid,p_event,p_type,p_qty,tt.price_irr,0,tt.price_irr*p_qty);
 response:=jsonb_build_object('reservation_id',rid,'status','held','amount_irr',(tt.price_irr*p_qty)::text,'quantity',p_qty);
 INSERT INTO audit_events(id,org_id,actor_id,action,entity_type,entity_id,request_id,created_at) VALUES(gen_random_uuid(),'installation',p_actor,'reservation.held','reservation',rid::text,p_key,moment);
 UPDATE idempotency_records SET status='completed',response_safe_json=response WHERE scope='hold' AND actor_key=p_actor::text AND idem_key=p_key;
 RETURN response;
END; $$;
CREATE FUNCTION admit_group(p_actor UUID,p_event UUID,p_res UUID,p_ticket UUID,p_qty INTEGER,p_key TEXT,p_hash TEXT) RETURNS JSONB LANGUAGE plpgsql AS $$
DECLARE ev events%ROWTYPE; r reservations%ROWTYPE; t tickets%ROWTYPE; old idempotency_records%ROWTYPE; response JSONB; moment TIMESTAMPTZ;
BEGIN
 IF p_key IS NULL OR length(p_key) NOT BETWEEN 1 AND 128 OR p_hash IS NULL OR p_hash !~ '^[0-9a-f]{64}$' OR p_qty IS NULL OR p_qty NOT BETWEEN 1 AND 100000 THEN RAISE EXCEPTION 'invalid request' USING ERRCODE='22023'; END IF;
 SELECT * INTO ev FROM events WHERE id=p_event FOR UPDATE;
 IF NOT FOUND THEN RAISE EXCEPTION 'event not found' USING ERRCODE='P0002'; END IF;
 PERFORM require_event_permission(p_actor,p_event,'admission.confirm:event');
 INSERT INTO idempotency_records(scope,actor_key,idem_key,request_hash,status,created_at) VALUES('admit',p_actor::text,p_key,p_hash,'in_progress',clock_timestamp()) ON CONFLICT DO NOTHING;
 SELECT * INTO old FROM idempotency_records WHERE scope='admit' AND actor_key=p_actor::text AND idem_key=p_key FOR UPDATE;
 IF old.request_hash<>p_hash THEN RAISE EXCEPTION 'idempotency mismatch' USING ERRCODE='23514'; END IF;
 IF old.status='completed' THEN RETURN old.response_safe_json; END IF;
 SELECT * INTO r FROM reservations WHERE id=p_res AND event_id=p_event FOR UPDATE;
 IF NOT FOUND OR r.status<>'confirmed' THEN RAISE EXCEPTION 'invalid reservation' USING ERRCODE='23514'; END IF;
 SELECT * INTO t FROM tickets WHERE id=p_ticket AND reservation_id=p_res AND status='active' FOR UPDATE;
 IF NOT FOUND THEN RAISE EXCEPTION 'invalid ticket' USING ERRCODE='23514'; END IF;
 moment:=clock_timestamp();
 IF ev.status NOT IN('scheduled','active') OR ev.admission_from IS NULL OR ev.admission_to IS NULL OR moment<ev.admission_from OR moment>=ev.admission_to THEN RAISE EXCEPTION 'admission closed' USING ERRCODE='23514'; END IF;
 IF r.admitted_count+p_qty>r.quantity THEN RAISE EXCEPTION 'admission exceeds remaining' USING ERRCODE='23514'; END IF;
 INSERT INTO admissions(id,event_id,reservation_id,ticket_id,delta,actor_id,method,occurred_at,recorded_at,idempotency_key) VALUES(gen_random_uuid(),p_event,p_res,p_ticket,p_qty,p_actor,'qr',moment,moment,p_actor::text||':'||p_key);
 UPDATE reservations SET admitted_count=admitted_count+p_qty,version=version+1 WHERE id=p_res;
 response:=jsonb_build_object('reservation_id',p_res,'admitted',r.admitted_count+p_qty,'remaining',r.quantity-r.admitted_count-p_qty);
 INSERT INTO audit_events(id,org_id,actor_id,action,entity_type,entity_id,request_id,created_at) VALUES(gen_random_uuid(),'installation',p_actor,'admission.confirmed','reservation',p_res::text,p_key,moment);
 UPDATE idempotency_records SET status='completed',response_safe_json=response WHERE scope='admit' AND actor_key=p_actor::text AND idem_key=p_key;
 RETURN response;
END; $$;
-- Do not expose functions to PUBLIC; future runtime grants only after security acceptance.
REVOKE ALL ON FUNCTION require_event_permission(UUID,UUID,TEXT) FROM PUBLIC;
REVOKE ALL ON FUNCTION hold_reservation(UUID,UUID,UUID,TEXT,TEXT,TEXT,TEXT,INTEGER,TEXT,TEXT) FROM PUBLIC;
REVOKE ALL ON FUNCTION admit_group(UUID,UUID,UUID,UUID,INTEGER,TEXT,TEXT) FROM PUBLIC;
