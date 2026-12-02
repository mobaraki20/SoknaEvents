-- P0 staff manual discount, positive payable total only. Existing holds, confirm, ledger reused.
ALTER TABLE reservations ADD COLUMN manual_discount_reason text CHECK(manual_discount_reason IS NULL OR length(btrim(manual_discount_reason)) BETWEEN 1 AND 250);
CREATE FUNCTION runtime_hold_discount(p_actor uuid,p_event uuid,p_type uuid,p_first text,p_last text,p_phone text,p_source text,p_qty integer,p_key text,p_kind text,p_value bigint,p_reason text) RETURNS jsonb
LANGUAGE plpgsql SECURITY DEFINER SET search_path=pg_catalog,events_core,pg_temp AS $$
DECLARE ev events%ROWTYPE; old idempotency_records%ROWTYPE; fingerprint text; result jsonb; rid uuid; gross bigint; discount bigint;
BEGIN
 IF p_event IS NULL OR p_type IS NULL OR p_key IS NULL OR p_key !~ '^[a-f0-9]{32}$' OR p_kind IS NULL OR p_kind NOT IN('percent','fixed') OR p_value IS NULL OR p_value<1 OR p_value>100000000000000000 OR (p_kind='percent' AND p_value>99) OR p_reason IS NULL OR length(btrim(p_reason)) NOT BETWEEN 1 AND 250 OR p_reason ~ '[[:cntrl:]]' THEN RAISE EXCEPTION 'invalid discount' USING ERRCODE='22023'; END IF;
 SELECT * INTO ev FROM events WHERE id=p_event FOR UPDATE;
 IF NOT FOUND THEN RAISE EXCEPTION 'forbidden' USING ERRCODE='42501'; END IF;
 PERFORM require_event_permission(p_actor,p_event,'reservations.write');
 PERFORM require_event_permission(p_actor,p_event,'reservations.discount');
 IF NOT EXISTS(SELECT 1 FROM users WHERE id=p_actor AND org_id=ev.org_id AND enabled=1) THEN RAISE EXCEPTION 'forbidden' USING ERRCODE='42501'; END IF;
 fingerprint:=encode(sha256(convert_to(jsonb_build_array('manual-discount-v1',p_event,p_type,p_first,p_last,p_phone,p_source,p_qty,p_kind,p_value,p_reason)::text,'UTF8')),'hex');
 SELECT * INTO old FROM idempotency_records WHERE scope='hold' AND actor_key=p_actor::text AND idem_key=p_key FOR UPDATE;
 IF FOUND THEN
  IF old.request_hash<>fingerprint OR old.status<>'completed' OR NOT EXISTS(SELECT 1 FROM reservations WHERE id=(old.response_safe_json->>'reservation_id')::uuid AND event_id=p_event AND category='paid' AND manual_discount_reason IS NOT NULL) THEN RAISE EXCEPTION 'idempotency mismatch' USING ERRCODE='23514'; END IF;
  RETURN old.response_safe_json;
 END IF;
 result:=hold_reservation(p_actor,p_event,p_type,p_first,p_last,p_phone,p_source,p_qty,p_key,fingerprint);
 rid:=(result->>'reservation_id')::uuid;
 gross:=(result->>'amount_irr')::bigint;
 discount:=CASE WHEN p_kind='percent' THEN floor(gross::numeric*p_value/100)::bigint ELSE p_value END;
 IF discount<1 OR discount>=gross THEN RAISE EXCEPTION 'discount outside paid amount' USING ERRCODE='23514'; END IF;
 UPDATE reservations SET manual_discount_reason=btrim(p_reason) WHERE id=rid AND event_id=p_event AND status='held' AND category='paid' AND manual_discount_reason IS NULL;
 IF NOT FOUND THEN RAISE EXCEPTION 'invalid hold' USING ERRCODE='23514'; END IF;
 UPDATE reservation_items SET discount_irr=discount,line_total_irr=gross-discount WHERE reservation_id=rid AND event_id=p_event;
 result:=result||jsonb_build_object('amount_irr',(gross-discount)::text,'gross_irr',gross::text,'discount_irr',discount::text);
 UPDATE idempotency_records SET response_safe_json=result WHERE scope='hold' AND actor_key=p_actor::text AND idem_key=p_key;
 INSERT INTO audit_events(id,org_id,actor_id,action,entity_type,entity_id,request_id,safe_after_json,created_at) VALUES(gen_random_uuid(),ev.org_id,p_actor,'reservation.manual_discount','reservation',rid::text,p_key,jsonb_build_object('kind',p_kind,'value',p_value::text,'gross_irr',gross::text,'discount_irr',discount::text,'amount_irr',(gross-discount)::text),clock_timestamp());
 RETURN result;
END; $$;
REVOKE ALL ON FUNCTION runtime_hold_discount(uuid,uuid,uuid,text,text,text,text,integer,text,text,bigint,text) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION runtime_hold_discount(uuid,uuid,uuid,text,text,text,text,integer,text,text,bigint,text) TO events_runtime;

CREATE OR REPLACE FUNCTION runtime_registration_catalog(p_actor uuid,p_event uuid) RETURNS jsonb
LANGUAGE plpgsql STABLE SECURITY DEFINER SET search_path=pg_catalog,events_core,pg_temp AS $$
DECLARE result jsonb;
BEGIN
 PERFORM require_event_permission(p_actor,p_event,'reservations.write');
 SELECT COALESCE(jsonb_agg(jsonb_build_object('id',q.id,'name',q.name,'price_irr',q.price_irr::text,'complimentary_allowed',EXISTS(SELECT 1 FROM user_roles ur JOIN role_permissions rp ON rp.role_id=ur.role_id WHERE ur.user_id=p_actor AND rp.permission='reservations.complimentary'),'discount_allowed',EXISTS(SELECT 1 FROM user_roles ur JOIN role_permissions rp ON rp.role_id=ur.role_id WHERE ur.user_id=p_actor AND rp.permission='reservations.discount')) ORDER BY q.name,q.id),'[]'::jsonb) INTO result FROM (SELECT id,name,price_irr FROM ticket_types WHERE event_id=p_event AND enabled=1 ORDER BY name,id LIMIT 501) q;
 RETURN result;
END; $$;
CREATE OR REPLACE FUNCTION runtime_registration_page(p_actor uuid,p_event uuid,p_after uuid,p_limit integer) RETURNS jsonb
LANGUAGE plpgsql STABLE SECURITY DEFINER SET search_path=pg_catalog,events_core,pg_temp AS $$
DECLARE rows jsonb;
BEGIN
 PERFORM require_event_permission(p_actor,p_event,'reservations.write');
 IF p_limit IS NULL OR p_limit NOT BETWEEN 1 AND 50 THEN RAISE EXCEPTION 'invalid limit' USING ERRCODE='22023'; END IF;
 SELECT COALESCE(jsonb_agg(jsonb_build_object('id',q.id,'first',q.first_name_snapshot,'last',q.last_name_snapshot,'status',q.status,'quantity',q.quantity,'amount_irr',q.amount_irr,'expires_at',q.expires_at,'category',q.category,'inviter',q.inviter_name,'complimentary_reason',q.complimentary_reason,'discount_irr',q.discount_irr,'manual_discount_reason',q.manual_discount_reason) ORDER BY q.id),'[]'::jsonb) INTO rows
 FROM (SELECT r.id,r.first_name_snapshot,r.last_name_snapshot,r.status,r.quantity,r.expires_at,r.category,r.inviter_name,r.complimentary_reason,r.manual_discount_reason,(SELECT coalesce(sum(i.discount_irr::numeric),0)::text FROM reservation_items i WHERE i.reservation_id=r.id AND i.event_id=r.event_id) AS discount_irr,(SELECT sum(i.line_total_irr)::text FROM reservation_items i WHERE i.reservation_id=r.id AND i.event_id=r.event_id) AS amount_irr FROM reservations r WHERE r.event_id=p_event AND (p_after IS NULL OR r.id>p_after) ORDER BY r.id LIMIT p_limit+1) q;
 RETURN jsonb_build_object('rows',CASE WHEN jsonb_array_length(rows)>p_limit THEN rows-p_limit ELSE rows END,'next',CASE WHEN jsonb_array_length(rows)>p_limit THEN rows->(p_limit-1)->>'id' ELSE NULL END);
END; $$;
