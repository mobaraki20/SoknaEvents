-- LAB ONLY. No staff impersonation, payment or ticket issuance. Never install on live data.
-- Same event-first lock, capacity predicates and promotion helpers as 003/017/018.
-- Before promotion to product, extract shared private capacity primitive and qualify staff regressions.
CREATE FUNCTION account_lab_hold(p_token_hash text,p_browser text,p_event uuid,p_type uuid,p_first text,p_last text,p_qty integer,p_key text,p_expected bigint,p_code text) RETURNS jsonb
LANGUAGE plpgsql SECURITY DEFINER SET search_path=pg_catalog,events_core,pg_temp AS $$
DECLARE owner_id uuid; ev events%ROWTYPE; tt ticket_types%ROWTYPE; old idempotency_records%ROWTYPE; c event_discount_codes%ROWTYPE; occupied bigint; type_occupied bigint; rid uuid; response jsonb; moment timestamptz; fingerprint text; gross bigint; delta bigint; code_delta bigint; offer jsonb; winning_code uuid;
BEGIN
 IF p_key IS NULL OR p_key !~ '^[a-f0-9]{32}$' OR p_qty IS NULL OR p_qty NOT BETWEEN 1 AND 10 OR p_expected IS NULL OR p_expected<0 OR p_first IS NULL OR char_length(btrim(p_first)) NOT BETWEEN 1 AND 80 OR p_last IS NULL OR char_length(btrim(p_last)) NOT BETWEEN 1 AND 80 OR p_first ~ '[[:cntrl:]]' OR p_last ~ '[[:cntrl:]]' OR (p_code IS NOT NULL AND p_code !~ '^[A-Z0-9][A-Z0-9_-]{2,31}$') THEN RAISE EXCEPTION 'invalid request' USING ERRCODE='22023'; END IF;
 owner_id:=account_lab_session(p_token_hash,p_browser);
 IF owner_id IS NULL THEN RAISE EXCEPTION 'unavailable' USING ERRCODE='42501'; END IF;
 SELECT * INTO ev FROM events WHERE id=p_event FOR UPDATE;
 IF NOT FOUND THEN RAISE EXCEPTION 'unavailable' USING ERRCODE='42501'; END IF;
 -- Event then account then session; serialized against login/logout and disable.
 PERFORM 1 FROM public_account_lab WHERE id=owner_id AND enabled FOR UPDATE;
 IF NOT FOUND THEN RAISE EXCEPTION 'unavailable' USING ERRCODE='42501'; END IF;
 PERFORM 1 FROM public_session_lab WHERE token_hash=p_token_hash AND browser_tag=p_browser AND account_id=owner_id AND revoked_at IS NULL AND expires_at>clock_timestamp() FOR UPDATE;
 IF NOT FOUND THEN RAISE EXCEPTION 'unavailable' USING ERRCODE='42501'; END IF;
 fingerprint:=encode(sha256(convert_to(jsonb_build_array('public-hold-lab-v1',p_event,p_type,btrim(p_first),btrim(p_last),p_qty,p_expected,p_code)::text,'UTF8')),'hex');
 SELECT * INTO old FROM idempotency_records WHERE scope='public-hold-lab' AND actor_key=owner_id::text AND idem_key=p_key FOR UPDATE;
 IF FOUND THEN
  IF old.request_hash<>fingerprint OR old.status<>'completed' THEN RAISE EXCEPTION 'idempotency mismatch' USING ERRCODE='23514'; END IF;
  RETURN old.response_safe_json;
 END IF;
 moment:=clock_timestamp();
 IF ev.status NOT IN('scheduled','active') OR ev.ends_at<=moment OR ev.registration_status<>'open' OR (ev.registration_from IS NOT NULL AND moment<ev.registration_from) OR (ev.registration_to IS NOT NULL AND moment>=ev.registration_to) OR NOT EXISTS(SELECT 1 FROM event_public_content WHERE event_id=p_event AND visibility='public' AND publish_at<=moment) THEN RAISE EXCEPTION 'unavailable' USING ERRCODE='42501'; END IF;
 IF EXISTS(SELECT 1 FROM reservations WHERE public_account_lab_id=owner_id AND status='held' AND expires_at>moment) THEN RAISE EXCEPTION 'existing hold' USING ERRCODE='23514'; END IF;
 SELECT * INTO tt FROM ticket_types WHERE id=p_type AND event_id=p_event AND enabled=1;
 IF NOT FOUND THEN RAISE EXCEPTION 'unavailable' USING ERRCODE='42501'; END IF;
 SELECT COALESCE(sum(quantity),0) INTO occupied FROM reservations WHERE event_id=p_event AND (status='confirmed' OR (status='held' AND expires_at>moment));
 SELECT COALESCE(sum(i.quantity),0) INTO type_occupied FROM reservation_items i JOIN reservations r ON r.id=i.reservation_id WHERE i.ticket_type_id=p_type AND (r.status='confirmed' OR (r.status='held' AND r.expires_at>moment));
 IF occupied+p_qty>ev.capacity OR (tt.quota IS NOT NULL AND type_occupied+p_qty>tt.quota) THEN RAISE EXCEPTION 'capacity insufficient' USING ERRCODE='23514'; END IF;
 gross:=tt.price_irr*p_qty;
 offer:=automatic_offer_amount(p_qty,tt.price_irr,ev.group_min,ev.group_percent,ev.gift_paid,ev.gift_free);
 delta:=coalesce((offer->>'discount_irr')::bigint,0);
 IF p_code IS NOT NULL THEN
  SELECT * INTO c FROM event_discount_codes WHERE event_id=p_event AND code=p_code AND enabled AND expires_at>moment;
  IF NOT FOUND OR discount_code_usage(c.id,moment)>=c.max_uses THEN RAISE EXCEPTION 'code unavailable' USING ERRCODE='23514'; END IF;
  code_delta:=CASE WHEN c.kind='percent' THEN floor(gross::numeric*c.value/100)::bigint ELSE c.value END;
  IF code_delta<=0 OR code_delta>=gross THEN RAISE EXCEPTION 'invalid code amount' USING ERRCODE='23514'; END IF;
  IF code_delta>delta THEN delta:=code_delta;winning_code:=c.id;offer:=jsonb_build_object('kind','code','code',c.code,'code_id',c.id,'discount_irr',delta::text,'value',c.value::text,'value_kind',c.kind); END IF;
 END IF;
 IF delta<0 OR (gross>0 AND delta>=gross) OR gross-delta<>p_expected THEN RAISE EXCEPTION 'quote changed' USING ERRCODE='23514'; END IF;
 IF offer IS NOT NULL THEN offer:=offer||jsonb_build_object('event_version',ev.version); END IF;
 rid:=gen_random_uuid();
 INSERT INTO reservations(id,event_id,booking_code,first_name_snapshot,last_name_snapshot,phone_snapshot,source,category,status,quantity,expires_at,version,created_by,created_at,public_account_lab_id,automatic_offer,discount_code_id)
 VALUES(rid,p_event,'EV-'||replace(rid::text,'-',''),btrim(p_first),btrim(p_last),NULL,'web',CASE WHEN gross=0 THEN 'free' ELSE 'paid' END,'held',p_qty,least(moment+interval '10 minutes',ev.ends_at,coalesce(ev.registration_to,ev.ends_at)),1,NULL,moment,owner_id,offer,winning_code);
 INSERT INTO reservation_items(id,reservation_id,event_id,ticket_type_id,quantity,unit_price_irr,discount_irr,line_total_irr) VALUES(gen_random_uuid(),rid,p_event,p_type,p_qty,tt.price_irr,delta,gross-delta);
 response:=jsonb_build_object('reservation_id',rid,'status','held','quantity',p_qty,'gross_irr',gross::text,'discount_irr',delta::text,'amount_irr',(gross-delta)::text,'code_applied',winning_code IS NOT NULL,'expires_at',least(moment+interval '10 minutes',ev.ends_at,coalesce(ev.registration_to,ev.ends_at)));
 INSERT INTO audit_events(id,org_id,actor_id,action,entity_type,entity_id,request_id,safe_after_json,created_at) VALUES(gen_random_uuid(),ev.org_id,NULL,'reservation.public_lab_held','reservation',rid::text,p_key,jsonb_build_object('account_id',owner_id,'gross_irr',gross::text,'discount_irr',delta::text,'amount_irr',(gross-delta)::text),moment);
 INSERT INTO idempotency_records(scope,actor_key,idem_key,request_hash,status,response_safe_json,created_at) VALUES('public-hold-lab',owner_id::text,p_key,fingerprint,'completed',response,moment);
 RETURN response;
END; $$;
REVOKE ALL ON FUNCTION account_lab_hold(text,text,uuid,uuid,text,text,integer,text,bigint,text) FROM PUBLIC,events_runtime;
-- Fixture-only grant in QA. No public runtime grant or HTTP route in this checkpoint.
