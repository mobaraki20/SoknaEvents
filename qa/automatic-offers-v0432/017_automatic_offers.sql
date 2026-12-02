-- Automatic group offers, same canonical capacity lock; no additional service or table.
ALTER TABLE events ADD COLUMN group_min integer NOT NULL DEFAULT 0, ADD COLUMN group_percent integer NOT NULL DEFAULT 0, ADD COLUMN gift_paid integer NOT NULL DEFAULT 0, ADD COLUMN gift_free integer NOT NULL DEFAULT 0,
 ADD CHECK ((group_min=0 AND group_percent=0) OR (group_min BETWEEN 2 AND 100000 AND group_percent BETWEEN 1 AND 99)),
 ADD CHECK ((gift_paid=0 AND gift_free=0) OR (gift_paid>=1 AND gift_free>=1 AND gift_paid::bigint+gift_free<=100000));
ALTER TABLE reservations ADD COLUMN automatic_offer jsonb;
CREATE FUNCTION runtime_set_offers(p_actor uuid,p_event uuid,p_version integer,p_min integer,p_percent integer,p_paid integer,p_free integer) RETURNS jsonb
LANGUAGE plpgsql SECURITY DEFINER SET search_path=pg_catalog,events_core,pg_temp AS $$
DECLARE ev events%ROWTYPE; v integer;
BEGIN
 IF p_min IS NULL OR p_percent IS NULL OR p_paid IS NULL OR p_free IS NULL OR NOT ((p_min=0 AND p_percent=0) OR (p_min BETWEEN 2 AND 100000 AND p_percent BETWEEN 1 AND 99)) OR NOT ((p_paid=0 AND p_free=0) OR (p_paid>=1 AND p_free>=1 AND p_paid::bigint+p_free<=100000)) THEN RAISE EXCEPTION 'invalid offer' USING ERRCODE='22023'; END IF;
 PERFORM require_event_permission(p_actor,p_event,'events.manage');
 SELECT * INTO ev FROM events WHERE id=p_event FOR UPDATE;
 IF NOT FOUND OR NOT EXISTS(SELECT 1 FROM users WHERE id=p_actor AND org_id=ev.org_id AND enabled=1) THEN RAISE EXCEPTION 'forbidden' USING ERRCODE='42501'; END IF;
 IF p_version IS NULL OR ev.version<>p_version OR ev.status NOT IN('draft','scheduled') THEN RAISE EXCEPTION 'stale or immutable event' USING ERRCODE='23514'; END IF;
 UPDATE events SET group_min=p_min,group_percent=p_percent,gift_paid=p_paid,gift_free=p_free,version=version+1 WHERE id=p_event RETURNING version INTO v;
 INSERT INTO audit_events(id,org_id,actor_id,action,entity_type,entity_id,request_id,safe_after_json,created_at) VALUES(gen_random_uuid(),ev.org_id,p_actor,'event.offers','event',p_event::text,gen_random_uuid()::text,jsonb_build_object('group_min',p_min,'group_percent',p_percent,'gift_paid',p_paid,'gift_free',p_free,'version',v),clock_timestamp());
 RETURN jsonb_build_object('id',p_event,'version',v);
END; $$;
-- Pure integer-rial calculation. The gift rule repeats per full group. Tie favors the gift rule.
CREATE FUNCTION automatic_offer_amount(p_qty integer,p_price bigint,p_min integer,p_percent integer,p_paid integer,p_free integer) RETURNS jsonb
LANGUAGE sql IMMUTABLE SET search_path=pg_catalog,events_core,pg_temp AS $$
 WITH d AS (SELECT CASE WHEN p_min>0 AND p_qty>=p_min THEN floor(p_price::numeric*p_qty*p_percent/100)::bigint ELSE 0 END AS group_discount,CASE WHEN p_paid>0 AND p_free>0 THEN (p_qty/(p_paid+p_free))*p_free ELSE 0 END AS gift_count), a AS (SELECT group_discount,gift_count,p_price*gift_count AS gift_discount FROM d)
 SELECT CASE WHEN gift_discount>0 AND gift_discount>=group_discount THEN jsonb_build_object('kind','gift','discount_irr',gift_discount::text,'gift_count',gift_count,'paid',p_paid,'free',p_free) WHEN group_discount>0 THEN jsonb_build_object('kind','group','discount_irr',group_discount::text,'minimum',p_min,'percent',p_percent) ELSE NULL END FROM a
$$;
CREATE FUNCTION runtime_hold_auto(p_actor uuid,p_event uuid,p_type uuid,p_first text,p_last text,p_phone text,p_source text,p_qty integer,p_key text,p_hash text) RETURNS jsonb
LANGUAGE plpgsql SECURITY DEFINER SET search_path=pg_catalog,events_core,pg_temp AS $$
DECLARE ev events%ROWTYPE; old idempotency_records%ROWTYPE; result jsonb; offer jsonb; rid uuid; gross bigint; delta bigint; price bigint;
BEGIN
 SELECT * INTO ev FROM events WHERE id=p_event FOR UPDATE;
 IF NOT FOUND THEN RAISE EXCEPTION 'event not found' USING ERRCODE='P0002'; END IF;
 PERFORM require_event_permission(p_actor,p_event,'reservations.write');
 SELECT * INTO old FROM idempotency_records WHERE scope='hold' AND actor_key=p_actor::text AND idem_key=p_key FOR UPDATE;
 IF FOUND THEN RETURN hold_reservation(p_actor,p_event,p_type,p_first,p_last,p_phone,p_source,p_qty,p_key,p_hash); END IF;
 result:=hold_reservation(p_actor,p_event,p_type,p_first,p_last,p_phone,p_source,p_qty,p_key,p_hash);
 rid:=(result->>'reservation_id')::uuid; gross:=(result->>'amount_irr')::bigint;
 SELECT unit_price_irr INTO STRICT price FROM reservation_items WHERE reservation_id=rid AND event_id=p_event;
 offer:=automatic_offer_amount(p_qty,price,ev.group_min,ev.group_percent,ev.gift_paid,ev.gift_free);
 IF offer IS NULL THEN RETURN result; END IF;
 delta:=(offer->>'discount_irr')::bigint;
 IF delta<=0 OR delta>=gross THEN RAISE EXCEPTION 'invalid offer amount' USING ERRCODE='23514'; END IF;
 offer:=offer||jsonb_build_object('event_version',ev.version);
 UPDATE reservations SET automatic_offer=offer WHERE id=rid AND event_id=p_event;
 UPDATE reservation_items SET discount_irr=delta,line_total_irr=gross-delta WHERE reservation_id=rid AND event_id=p_event;
 result:=result||jsonb_build_object('amount_irr',(gross-delta)::text,'gross_irr',gross::text,'discount_irr',delta::text,'automatic_offer',offer);
 UPDATE idempotency_records SET response_safe_json=result WHERE scope='hold' AND actor_key=p_actor::text AND idem_key=p_key;
 INSERT INTO audit_events(id,org_id,actor_id,action,entity_type,entity_id,request_id,safe_after_json,created_at) VALUES(gen_random_uuid(),ev.org_id,p_actor,'reservation.automatic_offer','reservation',rid::text,p_key,offer,clock_timestamp());
 RETURN result;
END; $$;
REVOKE ALL ON FUNCTION automatic_offer_amount(integer,bigint,integer,integer,integer,integer),runtime_set_offers(uuid,uuid,integer,integer,integer,integer,integer),runtime_hold_auto(uuid,uuid,uuid,text,text,text,text,integer,text,text) FROM PUBLIC;
REVOKE EXECUTE ON FUNCTION hold_reservation(uuid,uuid,uuid,text,text,text,text,integer,text,text) FROM events_runtime;
GRANT EXECUTE ON FUNCTION runtime_set_offers(uuid,uuid,integer,integer,integer,integer,integer),runtime_hold_auto(uuid,uuid,uuid,text,text,text,text,integer,text,text) TO events_runtime;

CREATE OR REPLACE FUNCTION runtime_hold_discount(p_actor uuid,p_event uuid,p_type uuid,p_first text,p_last text,p_phone text,p_source text,p_qty integer,p_key text,p_kind text,p_value bigint,p_reason text) RETURNS jsonb
LANGUAGE plpgsql SECURITY DEFINER SET search_path=pg_catalog,events_core,pg_temp AS $$
DECLARE ev events%ROWTYPE; old idempotency_records%ROWTYPE; fingerprint text; result jsonb; rid uuid; gross bigint; discount bigint; offer jsonb; price bigint;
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
 SELECT unit_price_irr INTO STRICT price FROM reservation_items WHERE reservation_id=rid AND event_id=p_event;
 offer:=automatic_offer_amount(p_qty,price,ev.group_min,ev.group_percent,ev.gift_paid,ev.gift_free);
 IF offer IS NOT NULL AND (offer->>'discount_irr')::bigint>=discount THEN discount:=(offer->>'discount_irr')::bigint;offer:=offer||jsonb_build_object('event_version',ev.version); ELSE offer:=NULL; END IF;
 UPDATE reservations SET manual_discount_reason=btrim(p_reason),automatic_offer=offer WHERE id=rid AND event_id=p_event AND status='held' AND category='paid' AND manual_discount_reason IS NULL;
 IF NOT FOUND THEN RAISE EXCEPTION 'invalid hold' USING ERRCODE='23514'; END IF;
 UPDATE reservation_items SET discount_irr=discount,line_total_irr=gross-discount WHERE reservation_id=rid AND event_id=p_event;
 result:=result||jsonb_build_object('amount_irr',(gross-discount)::text,'gross_irr',gross::text,'discount_irr',discount::text,'automatic_offer',offer);
 UPDATE idempotency_records SET response_safe_json=result WHERE scope='hold' AND actor_key=p_actor::text AND idem_key=p_key;
 INSERT INTO audit_events(id,org_id,actor_id,action,entity_type,entity_id,request_id,safe_after_json,created_at) VALUES(gen_random_uuid(),ev.org_id,p_actor,'reservation.manual_discount','reservation',rid::text,p_key,jsonb_build_object('kind',p_kind,'value',p_value::text,'gross_irr',gross::text,'discount_irr',discount::text,'amount_irr',(gross-discount)::text),clock_timestamp());
 RETURN result;
END; $$;

CREATE OR REPLACE FUNCTION runtime_registration_catalog(p_actor uuid,p_event uuid) RETURNS jsonb
LANGUAGE plpgsql STABLE SECURITY DEFINER SET search_path=pg_catalog,events_core,pg_temp AS $$
DECLARE result jsonb;
BEGIN
 PERFORM require_event_permission(p_actor,p_event,'reservations.write');
 SELECT COALESCE(jsonb_agg(jsonb_build_object('id',q.id,'name',q.name,'price_irr',q.price_irr::text,'group_min',q.group_min,'group_percent',q.group_percent,'gift_paid',q.gift_paid,'gift_free',q.gift_free,'complimentary_allowed',EXISTS(SELECT 1 FROM user_roles ur JOIN role_permissions rp ON rp.role_id=ur.role_id WHERE ur.user_id=p_actor AND rp.permission='reservations.complimentary'),'discount_allowed',EXISTS(SELECT 1 FROM user_roles ur JOIN role_permissions rp ON rp.role_id=ur.role_id WHERE ur.user_id=p_actor AND rp.permission='reservations.discount')) ORDER BY q.name,q.id),'[]'::jsonb) INTO result FROM (SELECT t.id,t.name,t.price_irr,e.group_min,e.group_percent,e.gift_paid,e.gift_free FROM ticket_types t JOIN events e ON e.id=t.event_id WHERE t.event_id=p_event AND t.enabled=1 ORDER BY t.name,t.id LIMIT 501) q;
 RETURN result;
END; $$;
CREATE OR REPLACE FUNCTION runtime_registration_page(p_actor uuid,p_event uuid,p_after uuid,p_limit integer) RETURNS jsonb
LANGUAGE plpgsql STABLE SECURITY DEFINER SET search_path=pg_catalog,events_core,pg_temp AS $$
DECLARE rows jsonb;
BEGIN
 PERFORM require_event_permission(p_actor,p_event,'reservations.write');
 IF p_limit IS NULL OR p_limit NOT BETWEEN 1 AND 50 THEN RAISE EXCEPTION 'invalid limit' USING ERRCODE='22023'; END IF;
 SELECT COALESCE(jsonb_agg(jsonb_build_object('id',q.id,'first',q.first_name_snapshot,'last',q.last_name_snapshot,'status',q.status,'quantity',q.quantity,'amount_irr',q.amount_irr,'expires_at',q.expires_at,'category',q.category,'inviter',q.inviter_name,'complimentary_reason',q.complimentary_reason,'discount_irr',q.discount_irr,'manual_discount_reason',q.manual_discount_reason,'automatic_offer',q.automatic_offer) ORDER BY q.id),'[]'::jsonb) INTO rows
 FROM (SELECT r.id,r.first_name_snapshot,r.last_name_snapshot,r.status,r.quantity,r.expires_at,r.category,r.inviter_name,r.complimentary_reason,r.manual_discount_reason,r.automatic_offer,(SELECT coalesce(sum(i.discount_irr::numeric),0)::text FROM reservation_items i WHERE i.reservation_id=r.id AND i.event_id=r.event_id) AS discount_irr,(SELECT sum(i.line_total_irr)::text FROM reservation_items i WHERE i.reservation_id=r.id AND i.event_id=r.event_id) AS amount_irr FROM reservations r WHERE r.event_id=p_event AND (p_after IS NULL OR r.id>p_after) ORDER BY r.id LIMIT p_limit+1) q;
 RETURN jsonb_build_object('rows',CASE WHEN jsonb_array_length(rows)>p_limit THEN rows-p_limit ELSE rows END,'next',CASE WHEN jsonb_array_length(rows)>p_limit THEN rows->(p_limit-1)->>'id' ELSE NULL END);
END; $$;

-- Additive lab boundary, as existing schema owner. No table or role changes.
CREATE OR REPLACE FUNCTION runtime_manage_events(p_actor uuid) RETURNS jsonb
LANGUAGE sql STABLE SECURITY DEFINER SET search_path=pg_catalog,events_core,pg_temp AS $$
 SELECT coalesce(jsonb_agg(to_jsonb(q) ORDER BY q.starts_at,q.id),'[]'::jsonb) FROM (
 SELECT e.id,e.title,e.venue,to_char(e.starts_at AT TIME ZONE 'Asia/Tehran','YYYY-MM-DD"T"HH24:MI') AS starts_at,to_char(e.ends_at AT TIME ZONE 'Asia/Tehran','YYYY-MM-DD"T"HH24:MI') AS ends_at,e.capacity,e.status,e.registration_status,e.version,e.group_min,e.group_percent,e.gift_paid,e.gift_free,c.slug,c.summary,c.visibility,t.price_irr::text AS price_irr,t.id AS type_id,(SELECT count(*) FROM ticket_types x WHERE x.event_id=e.id) AS type_count
 FROM events e LEFT JOIN event_public_content c ON c.event_id=e.id
 LEFT JOIN LATERAL (SELECT id,price_irr FROM ticket_types WHERE event_id=e.id ORDER BY id LIMIT 1) t ON true
 WHERE EXISTS(SELECT 1 FROM users u JOIN event_access ea ON ea.user_id=u.id JOIN user_roles ur ON ur.user_id=u.id JOIN role_permissions rp ON rp.role_id=ur.role_id WHERE u.id=p_actor AND u.enabled=1 AND ea.event_id=e.id AND rp.permission='events.manage') ORDER BY e.starts_at,e.id LIMIT 201) q
$$;

CREATE OR REPLACE FUNCTION runtime_public_events() RETURNS jsonb
LANGUAGE sql STABLE SECURITY DEFINER SET search_path=pg_catalog,events_core,pg_temp AS $$
 SELECT coalesce(jsonb_agg(to_jsonb(q) ORDER BY q.starts_at,q.slug),'[]'::jsonb) FROM (
 SELECT c.slug,e.title,e.venue,e.starts_at,e.ends_at,c.summary,e.group_min,e.group_percent,e.gift_paid,e.gift_free,(SELECT min(price_irr)::text FROM ticket_types WHERE event_id=e.id AND enabled=1) AS price_irr
 FROM events e JOIN event_public_content c ON c.event_id=e.id WHERE c.visibility='public' AND c.publish_at<=now() AND e.status IN('scheduled','active') AND e.ends_at>now() ORDER BY e.starts_at,e.id LIMIT 201) q
$$;
