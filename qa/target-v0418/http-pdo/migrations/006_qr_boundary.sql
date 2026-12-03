-- Candidate only: execute as trusted events_core owner after 005.
CREATE FUNCTION runtime_qr_preview(p_actor uuid,p_event uuid,p_hash text) RETURNS jsonb
LANGUAGE plpgsql SECURITY DEFINER SET search_path=pg_catalog,events_core,pg_temp AS $$
DECLARE r reservations%ROWTYPE; t tickets%ROWTYPE; ev events%ROWTYPE; state text;
BEGIN
 IF p_hash IS NULL OR p_hash !~ '^[0-9a-f]{64}$' THEN RAISE EXCEPTION 'invalid request' USING ERRCODE='22023'; END IF;
 PERFORM require_event_permission(p_actor,p_event,'admission.confirm:event');
 SELECT * INTO ev FROM events WHERE id=p_event;
 SELECT tk.* INTO t FROM tickets tk JOIN reservations rr ON rr.id=tk.reservation_id WHERE tk.token_hash=p_hash AND rr.event_id=p_event;
 IF NOT FOUND THEN RETURN jsonb_build_object('status','invalid'); END IF;
 SELECT * INTO r FROM reservations WHERE id=t.reservation_id AND event_id=p_event;
 state:=CASE WHEN t.status<>'active' OR r.status<>'confirmed' THEN 'invalid' WHEN ev.status NOT IN('scheduled','active') OR ev.admission_from IS NULL OR ev.admission_to IS NULL OR clock_timestamp()<ev.admission_from OR clock_timestamp()>=ev.admission_to THEN 'closed' WHEN r.admitted_count>=r.quantity THEN 'used' WHEN r.admitted_count>0 THEN 'partial' ELSE 'valid' END;
 IF state='invalid' THEN RETURN jsonb_build_object('status','invalid'); END IF;
 RETURN jsonb_build_object('status',state,'first',r.first_name_snapshot,'last',r.last_name_snapshot,'quantity',r.quantity,'admitted',r.admitted_count,'remaining',r.quantity-r.admitted_count);
END; $$;
CREATE FUNCTION runtime_qr_admit(p_actor uuid,p_event uuid,p_hash text,p_qty integer,p_key text) RETURNS jsonb
LANGUAGE plpgsql SECURITY DEFINER SET search_path=pg_catalog,events_core,pg_temp AS $$
DECLARE rid uuid; tid uuid; fingerprint text;
BEGIN
 IF p_hash IS NULL OR p_hash !~ '^[0-9a-f]{64}$' THEN RAISE EXCEPTION 'invalid request' USING ERRCODE='22023'; END IF;
 PERFORM 1 FROM events WHERE id=p_event FOR UPDATE;
 IF NOT FOUND THEN RAISE EXCEPTION 'invalid event' USING ERRCODE='P0002'; END IF;
 PERFORM require_event_permission(p_actor,p_event,'admission.confirm:event');
 SELECT rr.id,tk.id INTO rid,tid FROM tickets tk JOIN reservations rr ON rr.id=tk.reservation_id WHERE tk.token_hash=p_hash AND rr.event_id=p_event AND tk.status='active' AND rr.status='confirmed';
 IF NOT FOUND THEN RAISE EXCEPTION 'invalid ticket' USING ERRCODE='23514'; END IF;
 fingerprint:=encode(sha256(convert_to(jsonb_build_array('qr-v1',p_event,rid,tid,p_qty)::text,'UTF8')),'hex');
 RETURN admit_group(p_actor,p_event,rid,tid,p_qty,p_key,fingerprint);
END; $$;
REVOKE ALL ON FUNCTION runtime_qr_preview(uuid,uuid,text),runtime_qr_admit(uuid,uuid,text,integer,text) FROM PUBLIC;
REVOKE EXECUTE ON FUNCTION admit_group(uuid,uuid,uuid,uuid,integer,text,text) FROM events_runtime;
GRANT EXECUTE ON FUNCTION runtime_qr_preview(uuid,uuid,text),runtime_qr_admit(uuid,uuid,text,integer,text) TO events_runtime;
