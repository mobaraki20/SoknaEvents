-- Candidate only. Explicit tickets.distribute permission; never grant it automatically to existing users.
-- An audit event records release of encrypted material to the trusted process, not delivery or decryption success.
CREATE FUNCTION runtime_ticket_material(p_actor uuid,p_event uuid,p_res uuid) RETURNS jsonb
LANGUAGE plpgsql SECURITY DEFINER SET search_path=pg_catalog,events_core,pg_temp AS $$
DECLARE ev events%ROWTYPE; r reservations%ROWTYPE; t tickets%ROWTYPE; b brand_profiles%ROWTYPE;
BEGIN
 PERFORM require_event_permission(p_actor,p_event,'tickets.distribute');
 SELECT * INTO ev FROM events WHERE id=p_event FOR UPDATE;
 IF NOT FOUND OR NOT EXISTS(SELECT 1 FROM users WHERE id=p_actor AND org_id=ev.org_id AND enabled=1) OR ev.status NOT IN ('scheduled','active') THEN RAISE EXCEPTION 'ticket unavailable' USING ERRCODE='23514'; END IF;
 SELECT * INTO r FROM reservations WHERE id=p_res AND event_id=p_event FOR UPDATE;
 IF NOT FOUND OR r.status<>'confirmed' OR r.admitted_count>=r.quantity THEN RAISE EXCEPTION 'ticket unavailable' USING ERRCODE='23514'; END IF;
 SELECT * INTO t FROM tickets WHERE reservation_id=r.id AND status='active' FOR UPDATE;
 IF NOT FOUND THEN RAISE EXCEPTION 'ticket unavailable' USING ERRCODE='23514'; END IF;
 SELECT * INTO b FROM brand_profiles WHERE id=t.brand_profile_id AND org_id=ev.org_id;
 IF NOT FOUND THEN RAISE EXCEPTION 'ticket unavailable' USING ERRCODE='23514'; END IF;
 INSERT INTO audit_events(id,org_id,actor_id,action,entity_type,entity_id,request_id,created_at)
 VALUES(gen_random_uuid(),ev.org_id,p_actor,'ticket.material_requested','ticket',t.id::text,gen_random_uuid()::text,clock_timestamp());
 RETURN jsonb_build_object('event',p_event,'reservation',r.id,'token_hash',t.token_hash,'ciphertext',t.token_ciphertext,'key_version',t.key_version,'brand',b.display_name,'event_title',t.display_snapshot_json->>'event_title','venue',t.display_snapshot_json->>'venue','starts_at',t.display_snapshot_json->>'starts_at','first',t.display_snapshot_json->>'first_name','last',t.display_snapshot_json->>'last_name','quantity',t.display_snapshot_json->'quantity');
END; $$;
REVOKE ALL ON FUNCTION runtime_ticket_material(uuid,uuid,uuid) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION runtime_ticket_material(uuid,uuid,uuid) TO events_runtime;
