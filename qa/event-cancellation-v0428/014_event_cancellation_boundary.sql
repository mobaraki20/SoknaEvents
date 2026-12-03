-- Irreversible local cancellation; manual refunds stay separate (013).
-- Same event-first lock as hold, confirm, admit and adjustment. No new tables.
CREATE FUNCTION runtime_cancel_event(p_actor uuid,p_event uuid,p_version integer,p_reason text,p_key text) RETURNS jsonb
LANGUAGE plpgsql SECURITY DEFINER SET search_path=pg_catalog,events_core,pg_temp AS $$
DECLARE ev events%ROWTYPE; old idempotency_records%ROWTYPE; fingerprint text; moment timestamptz; response jsonb; next_version integer; cancelled_count bigint; expired_count bigint; revoked_count bigint; rejected_count bigint;
BEGIN
 IF p_event IS NULL OR p_version IS NULL OR p_version<1 OR p_version>=2147483647 OR p_reason IS NULL OR length(btrim(p_reason)) NOT BETWEEN 1 AND 250 OR p_reason ~ '[[:cntrl:]]' OR p_key IS NULL OR p_key !~ '^[a-f0-9]{32}$' THEN RAISE EXCEPTION 'invalid cancellation' USING ERRCODE='22023'; END IF;
 PERFORM require_event_permission(p_actor,p_event,'events.manage');
 PERFORM require_event_permission(p_actor,p_event,'reservations.write');
 PERFORM require_event_permission(p_actor,p_event,'reservations.cancel');
 SELECT * INTO ev FROM events WHERE id=p_event FOR UPDATE;
 IF NOT FOUND OR NOT EXISTS(SELECT 1 FROM users WHERE id=p_actor AND org_id=ev.org_id AND enabled=1) THEN RAISE EXCEPTION 'forbidden' USING ERRCODE='42501'; END IF;
 fingerprint:=encode(sha256(convert_to(jsonb_build_array(p_event,p_version,p_reason)::text,'UTF8')),'hex');
 INSERT INTO idempotency_records(scope,actor_key,idem_key,request_hash,status,created_at) VALUES('event-cancellation',p_actor::text,p_key,fingerprint,'in_progress',clock_timestamp()) ON CONFLICT DO NOTHING;
 SELECT * INTO old FROM idempotency_records WHERE scope='event-cancellation' AND actor_key=p_actor::text AND idem_key=p_key FOR UPDATE;
 IF old.request_hash<>fingerprint THEN RAISE EXCEPTION 'idempotency mismatch' USING ERRCODE='23514'; END IF;
 IF old.status='completed' THEN RETURN old.response_safe_json; END IF;
 moment:=clock_timestamp();
 IF old.status<>'in_progress' OR ev.version<>p_version OR ev.status NOT IN('draft','scheduled') OR ev.ends_at<=moment THEN RAISE EXCEPTION 'event cannot be cancelled' USING ERRCODE='23514'; END IF;
 -- Do not silently erase participation or take responsibility for external payments.
 IF EXISTS(SELECT 1 FROM reservations WHERE event_id=p_event AND admitted_count<>0) OR EXISTS(SELECT 1 FROM admissions WHERE event_id=p_event) OR EXISTS(SELECT 1 FROM offline_admission_rows o JOIN reservations r ON r.id=o.reservation_id WHERE r.event_id=p_event) OR EXISTS(SELECT 1 FROM payment_intents i JOIN reservations r ON r.id=i.reservation_id WHERE r.event_id=p_event) OR EXISTS(SELECT 1 FROM refunds f JOIN payment_entries p ON p.id=f.receipt_entry_id JOIN reservations r ON r.id=p.reservation_id WHERE r.event_id=p_event AND f.status IN('requested','pending','unknown')) THEN RAISE EXCEPTION 'participation or external payment requires review' USING ERRCODE='23514'; END IF;
 UPDATE reservations SET status='expired',expires_at=NULL,version=version+1 WHERE event_id=p_event AND status='held' AND expires_at<=moment;
 GET DIAGNOSTICS expired_count=ROW_COUNT;
 UPDATE tickets t SET status='revoked',revoked_at=moment FROM reservations r WHERE t.reservation_id=r.id AND r.event_id=p_event AND t.status='active';
 GET DIAGNOSTICS revoked_count=ROW_COUNT;
 UPDATE reservations SET status='cancelled',expires_at=NULL,version=version+1 WHERE event_id=p_event AND status IN('held','confirmed');
 GET DIAGNOSTICS cancelled_count=ROW_COUNT;
 UPDATE public_registration_requests SET status='rejected' WHERE event_id=p_event AND status='pending';
 GET DIAGNOSTICS rejected_count=ROW_COUNT;
 UPDATE event_public_content SET visibility='archived',publish_at=NULL,version=version+1 WHERE event_id=p_event;
 UPDATE events SET status='cancelled',registration_status='closed',version=version+1 WHERE id=p_event RETURNING version INTO next_version;
 response:=jsonb_build_object('id',p_event,'version',next_version,'status','cancelled','cancelled_bookings',cancelled_count,'expired_bookings',expired_count,'revoked_tickets',revoked_count,'rejected_requests',rejected_count);
 INSERT INTO audit_events(id,org_id,actor_id,action,entity_type,entity_id,request_id,reason,safe_before_json,safe_after_json,created_at) VALUES(gen_random_uuid(),ev.org_id,p_actor,'event.cancelled','event',p_event::text,p_key,btrim(p_reason),jsonb_build_object('version',ev.version,'status',ev.status),response,moment);
 UPDATE idempotency_records SET status='completed',response_safe_json=response WHERE scope='event-cancellation' AND actor_key=p_actor::text AND idem_key=p_key;
 RETURN response;
END; $$;
REVOKE ALL ON FUNCTION runtime_cancel_event(uuid,uuid,integer,text,text) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION runtime_cancel_event(uuid,uuid,integer,text,text) TO events_runtime;
