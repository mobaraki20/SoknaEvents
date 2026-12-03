-- Synthetic QA only; no production grant or new issuance. Requires continuity candidate 024.
CREATE FUNCTION account_lab_ticket_material(p_token_hash text,p_browser text,p_event uuid,p_res uuid) RETURNS jsonb
LANGUAGE plpgsql SECURITY DEFINER SET search_path=pg_catalog,events_core,pg_temp AS $$
DECLARE owner_id uuid; ev events%ROWTYPE; r reservations%ROWTYPE; t tickets%ROWTYPE; b brand_profiles%ROWTYPE; moment timestamptz;
BEGIN
 IF current_setting('transaction_isolation') <> 'read committed' THEN RETURN NULL; END IF;
 owner_id:=account_lab_session(p_token_hash,p_browser);
 IF owner_id IS NULL OR NOT EXISTS(SELECT 1 FROM reservations WHERE id=p_res AND event_id=p_event AND public_account_lab_id=owner_id) THEN RETURN NULL; END IF;
 -- Same event-first lock as confirmation, cancellation and admission. Revalidate under locks.
 SELECT * INTO ev FROM events WHERE id=p_event FOR UPDATE;
 IF NOT FOUND THEN RETURN NULL; END IF;
 PERFORM 1 FROM public_account_lab WHERE id=owner_id AND enabled AND continuity_tag IS NOT NULL FOR UPDATE;
 IF NOT FOUND THEN RETURN NULL; END IF;
 PERFORM 1 FROM public_session_lab WHERE token_hash=p_token_hash AND browser_tag=p_browser AND account_id=owner_id AND revoked_at IS NULL AND expires_at>clock_timestamp() FOR UPDATE;
 IF NOT FOUND THEN RETURN NULL; END IF;
 SELECT * INTO r FROM reservations WHERE id=p_res AND event_id=p_event AND public_account_lab_id=owner_id FOR UPDATE;
 IF NOT FOUND OR r.status<>'confirmed' OR r.admitted_count>=r.quantity THEN RETURN NULL; END IF;
 SELECT * INTO t FROM tickets WHERE reservation_id=r.id AND status='active' FOR UPDATE;
 IF NOT FOUND THEN RETURN NULL; END IF;
 SELECT * INTO b FROM brand_profiles WHERE id=t.brand_profile_id AND org_id=ev.org_id;
 IF NOT FOUND THEN RETURN NULL; END IF;
 moment:=clock_timestamp();
 IF ev.status NOT IN('scheduled','active') OR ev.ends_at<=moment OR NOT EXISTS(SELECT 1 FROM public_session_lab WHERE token_hash=p_token_hash AND expires_at>moment) THEN RETURN NULL; END IF;
 INSERT INTO audit_events(id,org_id,actor_id,action,entity_type,entity_id,request_id,safe_after_json,created_at)
 VALUES(gen_random_uuid(),ev.org_id,NULL,'ticket.owner_material_requested','ticket',t.id::text,gen_random_uuid()::text,jsonb_build_object('account_id',owner_id),moment);
 RETURN jsonb_build_object('event',p_event,'reservation',r.id,'token_hash',t.token_hash,'ciphertext',t.token_ciphertext,'key_version',t.key_version,'brand',b.display_name,'event_title',t.display_snapshot_json->>'event_title','venue',t.display_snapshot_json->>'venue','starts_at',t.display_snapshot_json->>'starts_at','first',t.display_snapshot_json->>'first_name','last',t.display_snapshot_json->>'last_name','quantity',t.display_snapshot_json->'quantity');
END; $$;
REVOKE ALL ON FUNCTION account_lab_ticket_material(text,text,uuid,uuid) FROM PUBLIC,events_runtime;
