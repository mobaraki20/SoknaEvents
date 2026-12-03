-- Bounded event-local promotion codes. New table necessary for multiple codes, independent expiry/quota and durable FK.
CREATE TABLE event_discount_codes (
 id uuid PRIMARY KEY DEFAULT gen_random_uuid(), event_id uuid NOT NULL REFERENCES events(id),
 code text NOT NULL CHECK(code ~ '^[A-Z0-9][A-Z0-9_-]{2,31}$'),
 kind text NOT NULL CHECK(kind IN('percent','fixed')), value bigint NOT NULL CHECK(value BETWEEN 1 AND 100000000000000000),
 max_uses integer NOT NULL CHECK(max_uses BETWEEN 1 AND 100000), expires_at timestamptz NOT NULL,
 enabled boolean NOT NULL DEFAULT true, created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
 CHECK(kind<>'percent' OR value<=99), UNIQUE(event_id,code), UNIQUE(id,event_id));
ALTER TABLE reservations ADD COLUMN discount_code_id uuid, ADD FOREIGN KEY(discount_code_id,event_id) REFERENCES event_discount_codes(id,event_id);
CREATE INDEX reservation_discount_code ON reservations(discount_code_id) WHERE discount_code_id IS NOT NULL;
REVOKE ALL ON event_discount_codes FROM PUBLIC,events_runtime;
CREATE FUNCTION discount_code_usage(p_code uuid,p_now timestamptz) RETURNS bigint LANGUAGE sql STABLE SET search_path=pg_catalog,events_core,pg_temp AS $$
 SELECT count(*) FROM reservations r WHERE r.discount_code_id=p_code AND (r.status='confirmed' OR (r.status='held' AND r.expires_at>p_now) OR (r.status='cancelled' AND EXISTS(SELECT 1 FROM tickets t WHERE t.reservation_id=r.id)))
$$;
CREATE FUNCTION runtime_set_discount_code(p_actor uuid,p_event uuid,p_version integer,p_code text,p_kind text,p_value bigint,p_limit integer,p_expires timestamp,p_disable boolean) RETURNS jsonb
LANGUAGE plpgsql SECURITY DEFINER SET search_path=pg_catalog,events_core,pg_temp AS $$
DECLARE ev events%ROWTYPE; cid uuid; v integer; until_at timestamptz;
BEGIN
 IF p_code IS NULL OR p_code !~ '^[A-Z0-9][A-Z0-9_-]{2,31}$' OR p_disable IS NULL THEN RAISE EXCEPTION 'invalid code' USING ERRCODE='22023'; END IF;
 PERFORM require_event_permission(p_actor,p_event,'events.manage');
 SELECT * INTO ev FROM events WHERE id=p_event FOR UPDATE;
 IF NOT FOUND OR NOT EXISTS(SELECT 1 FROM users WHERE id=p_actor AND org_id=ev.org_id AND enabled=1) THEN RAISE EXCEPTION 'forbidden' USING ERRCODE='42501'; END IF;
 IF p_version IS NULL OR p_version<>ev.version OR ev.status NOT IN('draft','scheduled') THEN RAISE EXCEPTION 'stale or immutable event' USING ERRCODE='23514'; END IF;
 IF p_disable THEN
  IF p_kind IS NOT NULL OR p_value IS NOT NULL OR p_limit IS NOT NULL OR p_expires IS NOT NULL THEN RAISE EXCEPTION 'invalid disable' USING ERRCODE='22023'; END IF;
  UPDATE event_discount_codes SET enabled=false WHERE event_id=p_event AND code=p_code AND enabled RETURNING id INTO cid;
  IF NOT FOUND THEN RAISE EXCEPTION 'unavailable code' USING ERRCODE='23514'; END IF;
 ELSE
  until_at:=p_expires AT TIME ZONE 'Asia/Tehran';
  IF p_kind IS NULL OR p_kind NOT IN('percent','fixed') OR p_value IS NULL OR p_value NOT BETWEEN 1 AND 100000000000000000 OR (p_kind='percent' AND p_value>99) OR p_limit IS NULL OR p_limit NOT BETWEEN 1 AND 100000 OR until_at IS NULL OR until_at<=clock_timestamp() OR until_at>ev.ends_at THEN RAISE EXCEPTION 'invalid code terms' USING ERRCODE='22023'; END IF;
  IF (SELECT count(*) FROM event_discount_codes WHERE event_id=p_event)>=50 THEN RAISE EXCEPTION 'code limit' USING ERRCODE='23514'; END IF;
  INSERT INTO event_discount_codes(event_id,code,kind,value,max_uses,expires_at) VALUES(p_event,p_code,p_kind,p_value,p_limit,until_at) RETURNING id INTO cid;
 END IF;
 UPDATE events SET version=version+1 WHERE id=p_event RETURNING version INTO v;
 INSERT INTO audit_events(id,org_id,actor_id,action,entity_type,entity_id,request_id,safe_after_json,created_at) VALUES(gen_random_uuid(),ev.org_id,p_actor,'event.discount_code','event',p_event::text,gen_random_uuid()::text,jsonb_build_object('code_id',cid,'disabled',p_disable,'version',v),clock_timestamp());
 RETURN jsonb_build_object('id',p_event,'version',v);
END; $$;
CREATE FUNCTION runtime_hold_code(p_actor uuid,p_event uuid,p_type uuid,p_first text,p_last text,p_phone text,p_source text,p_qty integer,p_key text,p_code text) RETURNS jsonb
LANGUAGE plpgsql SECURITY DEFINER SET search_path=pg_catalog,events_core,pg_temp AS $$
DECLARE ev events%ROWTYPE; c event_discount_codes%ROWTYPE; old idempotency_records%ROWTYPE; fingerprint text; moment timestamptz; result jsonb; rid uuid; gross bigint; delta bigint; offer jsonb; price bigint; auto_delta bigint;
BEGIN
 IF p_key IS NULL OR p_key !~ '^[a-f0-9]{32}$' OR p_code IS NULL OR p_code !~ '^[A-Z0-9][A-Z0-9_-]{2,31}$' THEN RAISE EXCEPTION 'invalid code request' USING ERRCODE='22023'; END IF;
 PERFORM require_event_permission(p_actor,p_event,'reservations.write');
 SELECT * INTO ev FROM events WHERE id=p_event FOR UPDATE;
 IF NOT FOUND OR NOT EXISTS(SELECT 1 FROM users WHERE id=p_actor AND org_id=ev.org_id AND enabled=1) THEN RAISE EXCEPTION 'forbidden' USING ERRCODE='42501'; END IF;
 fingerprint:=encode(sha256(convert_to(jsonb_build_array('discount-code-v1',p_event,p_type,p_first,p_last,p_phone,p_source,p_qty,p_code)::text,'UTF8')),'hex');
 SELECT * INTO old FROM idempotency_records WHERE scope='hold' AND actor_key=p_actor::text AND idem_key=p_key FOR UPDATE;
 IF FOUND THEN
  IF old.request_hash<>fingerprint OR old.status<>'completed' THEN RAISE EXCEPTION 'idempotency mismatch' USING ERRCODE='23514'; END IF;
  RETURN old.response_safe_json;
 END IF;
 moment:=clock_timestamp();
 SELECT * INTO c FROM event_discount_codes WHERE event_id=p_event AND code=p_code AND enabled AND expires_at>moment;
 IF NOT FOUND OR discount_code_usage(c.id,moment)>=c.max_uses THEN RAISE EXCEPTION 'code unavailable' USING ERRCODE='23514'; END IF;
 -- Reuse canonical hold and pure automatic-offer calculator; record only the winning rule.
 result:=hold_reservation(p_actor,p_event,p_type,p_first,p_last,p_phone,p_source,p_qty,p_key,fingerprint);
 rid:=(result->>'reservation_id')::uuid; gross:=coalesce(result->>'gross_irr',result->>'amount_irr')::bigint;
 delta:=CASE WHEN c.kind='percent' THEN floor(gross::numeric*c.value/100)::bigint ELSE c.value END;
 IF delta<=0 OR delta>=gross THEN RAISE EXCEPTION 'invalid code amount' USING ERRCODE='23514'; END IF;
 SELECT unit_price_irr INTO STRICT price FROM reservation_items WHERE reservation_id=rid AND event_id=p_event;
 offer:=automatic_offer_amount(p_qty,price,ev.group_min,ev.group_percent,ev.gift_paid,ev.gift_free);
 auto_delta:=coalesce((offer->>'discount_irr')::bigint,0);
 IF delta<=auto_delta THEN
  offer:=offer||jsonb_build_object('event_version',ev.version);
  UPDATE reservations SET automatic_offer=offer WHERE id=rid AND event_id=p_event;
  UPDATE reservation_items SET discount_irr=auto_delta,line_total_irr=gross-auto_delta WHERE reservation_id=rid AND event_id=p_event;
  result:=result||jsonb_build_object('code_applied',false,'gross_irr',gross::text,'discount_irr',auto_delta::text,'amount_irr',(gross-auto_delta)::text,'automatic_offer',offer);
  INSERT INTO audit_events(id,org_id,actor_id,action,entity_type,entity_id,request_id,safe_after_json,created_at) VALUES(gen_random_uuid(),ev.org_id,p_actor,'reservation.automatic_offer','reservation',rid::text,p_key,offer,clock_timestamp());
 ELSE
  offer:=jsonb_build_object('kind','code','code',c.code,'code_id',c.id,'discount_irr',delta::text,'event_version',ev.version,'value',c.value::text,'value_kind',c.kind);
  UPDATE reservations SET discount_code_id=c.id,automatic_offer=offer WHERE id=rid AND event_id=p_event;
  UPDATE reservation_items SET discount_irr=delta,line_total_irr=gross-delta WHERE reservation_id=rid AND event_id=p_event;
  result:=result||jsonb_build_object('code_applied',true,'gross_irr',gross::text,'discount_irr',delta::text,'amount_irr',(gross-delta)::text,'automatic_offer',offer);
  INSERT INTO audit_events(id,org_id,actor_id,action,entity_type,entity_id,request_id,safe_after_json,created_at) VALUES(gen_random_uuid(),ev.org_id,p_actor,'reservation.discount_code','reservation',rid::text,p_key,offer,clock_timestamp());
 END IF;
 UPDATE idempotency_records SET response_safe_json=result WHERE scope='hold' AND actor_key=p_actor::text AND idem_key=p_key;
 RETURN result;
END; $$;
REVOKE ALL ON FUNCTION discount_code_usage(uuid,timestamptz),runtime_set_discount_code(uuid,uuid,integer,text,text,bigint,integer,timestamp,boolean),runtime_hold_code(uuid,uuid,uuid,text,text,text,text,integer,text,text) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION runtime_set_discount_code(uuid,uuid,integer,text,text,bigint,integer,timestamp,boolean),runtime_hold_code(uuid,uuid,uuid,text,text,text,text,integer,text,text) TO events_runtime;

CREATE OR REPLACE FUNCTION runtime_manage_events(p_actor uuid) RETURNS jsonb
LANGUAGE sql STABLE SECURITY DEFINER SET search_path=pg_catalog,events_core,pg_temp AS $$
 SELECT coalesce(jsonb_agg(to_jsonb(q) ORDER BY q.starts_at,q.id),'[]'::jsonb) FROM (
 SELECT e.id,e.title,e.venue,to_char(e.starts_at AT TIME ZONE 'Asia/Tehran','YYYY-MM-DD"T"HH24:MI') AS starts_at,to_char(e.ends_at AT TIME ZONE 'Asia/Tehran','YYYY-MM-DD"T"HH24:MI') AS ends_at,e.capacity,e.status,e.registration_status,e.version,e.group_min,e.group_percent,e.gift_paid,e.gift_free,(SELECT coalesce(jsonb_agg(jsonb_build_object('code',dc.code,'kind',dc.kind,'value',dc.value::text,'max_uses',dc.max_uses,'used',discount_code_usage(dc.id,statement_timestamp()),'expires_at',to_char(dc.expires_at AT TIME ZONE 'Asia/Tehran','YYYY-MM-DD"T"HH24:MI'),'enabled',dc.enabled) ORDER BY dc.created_at,dc.id),'[]'::jsonb) FROM event_discount_codes dc WHERE dc.event_id=e.id) AS discount_codes,c.slug,c.summary,c.visibility,t.price_irr::text AS price_irr,t.id AS type_id,(SELECT count(*) FROM ticket_types x WHERE x.event_id=e.id) AS type_count
 FROM events e LEFT JOIN event_public_content c ON c.event_id=e.id
 LEFT JOIN LATERAL (SELECT id,price_irr FROM ticket_types WHERE event_id=e.id ORDER BY id LIMIT 1) t ON true
 WHERE EXISTS(SELECT 1 FROM users u JOIN event_access ea ON ea.user_id=u.id JOIN user_roles ur ON ur.user_id=u.id JOIN role_permissions rp ON rp.role_id=ur.role_id WHERE u.id=p_actor AND u.enabled=1 AND ea.event_id=e.id AND rp.permission='events.manage') ORDER BY e.starts_at,e.id LIMIT 201) q
$$;


CREATE OR REPLACE FUNCTION runtime_event_report(p_actor uuid,p_event uuid) RETURNS jsonb
LANGUAGE plpgsql STABLE SECURITY DEFINER SET search_path=pg_catalog,events_core,pg_temp AS $$
DECLARE result jsonb; can_finance boolean; moment timestamptz:=statement_timestamp();
BEGIN
 PERFORM require_event_permission(p_actor,p_event,'reports.read');
 SELECT EXISTS(SELECT 1 FROM users u JOIN user_roles ur ON ur.user_id=u.id JOIN role_permissions rp ON rp.role_id=ur.role_id WHERE u.id=p_actor AND u.enabled=1 AND rp.permission='reports.finance') INTO can_finance;
 WITH ev AS (SELECT id,title,status,capacity,ends_at FROM events WHERE id=p_event),
 rs AS (SELECT count(*) FILTER(WHERE status='confirmed') AS confirmed_bookings,
 count(*) FILTER(WHERE status='held' AND expires_at>moment) AS held_bookings,
 count(*) FILTER(WHERE status='cancelled') AS cancelled_bookings,
 count(*) FILTER(WHERE status='expired' OR (status='held' AND expires_at<=moment)) AS expired_bookings,
 coalesce(sum(quantity) FILTER(WHERE status='confirmed'),0) AS confirmed_people,
 coalesce(sum(quantity) FILTER(WHERE status='held' AND expires_at>moment),0) AS held_people,
 coalesce(sum(quantity) FILTER(WHERE status='confirmed' AND category='paid'),0) AS paid_people,
 coalesce(sum(quantity) FILTER(WHERE status='confirmed' AND category='free'),0) AS free_people,
 coalesce(sum(quantity) FILTER(WHERE status='confirmed' AND category='invited'),0) AS invited_people,
 coalesce(sum(admitted_count) FILTER(WHERE status='confirmed'),0) AS admitted_people
 FROM reservations WHERE event_id=p_event),
 sales AS (SELECT coalesce(sum(i.line_total_irr::numeric) FILTER(WHERE r.category='paid'),0) AS sales,coalesce(sum(i.discount_irr::numeric) FILTER(WHERE r.category='paid'),0) AS discounts,coalesce(sum(i.discount_irr::numeric) FILTER(WHERE r.category IN('free','invited')),0) AS complimentary FROM reservation_items i JOIN reservations r ON r.id=i.reservation_id AND r.event_id=i.event_id WHERE can_finance AND r.event_id=p_event AND r.status='confirmed'),
 ledger AS (SELECT coalesce(sum(p.amount_irr::numeric) FILTER(WHERE p.kind='receipt'),0) AS receipts,coalesce(sum(p.amount_irr::numeric) FILTER(WHERE p.kind='refund'),0) AS refunds FROM payment_entries p JOIN reservations r ON r.id=p.reservation_id WHERE can_finance AND r.event_id=p_event)
 SELECT jsonb_build_object('event',ev.id,'title',ev.title,'status',ev.status,'as_of',moment,'capacity',ev.capacity,'available',greatest(0,ev.capacity-rs.confirmed_people-rs.held_people),'confirmed_bookings',rs.confirmed_bookings,'held_bookings',rs.held_bookings,'cancelled_bookings',rs.cancelled_bookings,'expired_bookings',rs.expired_bookings,'confirmed_people',rs.confirmed_people,'held_people',rs.held_people,'paid_people',rs.paid_people,'free_people',rs.free_people,'invited_people',rs.invited_people,'admitted_people',rs.admitted_people,'remaining_people',rs.confirmed_people-rs.admitted_people,'absent_people',CASE WHEN ev.status='completed' OR (ev.status IN('scheduled','active') AND ev.ends_at<=moment) THEN rs.confirmed_people-rs.admitted_people ELSE NULL END,'finance',CASE WHEN can_finance THEN jsonb_build_object('sales_irr',sales.sales::text,'discount_irr',sales.discounts::text,'complimentary_value_irr',sales.complimentary::text,'receipts_irr',ledger.receipts::text,'refunds_irr',ledger.refunds::text,'net_irr',(ledger.receipts-ledger.refunds)::text) ELSE NULL END) INTO result FROM ev CROSS JOIN rs CROSS JOIN sales CROSS JOIN ledger;
 RETURN result;
END; $$;
