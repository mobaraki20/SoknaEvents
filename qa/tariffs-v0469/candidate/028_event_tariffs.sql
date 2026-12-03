-- Independent private QA candidate. Never apply to production or enable checkout.
SET search_path=events_core,pg_catalog;
CREATE FUNCTION runtime_tariff_list(p_actor uuid,p_event uuid) RETURNS jsonb
LANGUAGE plpgsql SECURITY DEFINER SET search_path=pg_catalog,events_core,pg_temp AS $$
DECLARE ev events%ROWTYPE;
BEGIN
 PERFORM require_event_permission(p_actor,p_event,'events.manage');
 SELECT * INTO ev FROM events WHERE id=p_event FOR SHARE;
 IF NOT FOUND OR ev.org_id<>'installation' OR NOT EXISTS(SELECT 1 FROM users WHERE id=p_actor AND org_id=ev.org_id AND enabled=1) THEN RAISE EXCEPTION 'forbidden' USING ERRCODE='42501'; END IF;
 RETURN jsonb_build_object('id',p_event,'version',ev.version,'editable',ev.status='draft' AND ev.registration_status='closed'
   AND EXISTS(SELECT 1 FROM event_public_content WHERE event_id=p_event AND visibility='draft')
   AND NOT EXISTS(SELECT 1 FROM reservations WHERE event_id=p_event)
   AND NOT EXISTS(SELECT 1 FROM public_registration_requests WHERE event_id=p_event)
   AND NOT EXISTS(SELECT 1 FROM ticket_types t JOIN provider_product_map m ON m.ticket_type_id=t.id WHERE t.event_id=p_event),
 'tariffs',(SELECT coalesce(jsonb_agg(jsonb_build_object('id',t.id,'name',t.name,'price_irr',t.price_irr::text,'enabled',t.enabled=1,'quota',t.quota) ORDER BY t.name,t.id),'[]'::jsonb) FROM ticket_types t WHERE t.event_id=p_event));
END; $$;
CREATE FUNCTION runtime_tariff_save(p_actor uuid,p_event uuid,p_version integer,p_type uuid,p_name text,p_price bigint,p_enabled boolean) RETURNS jsonb
LANGUAGE plpgsql SECURITY DEFINER SET search_path=pg_catalog,events_core,pg_temp AS $$
DECLARE ev events%ROWTYPE; tid uuid; prior ticket_types%ROWTYPE; next_version integer;
BEGIN
 IF p_event IS NULL OR p_version IS NULL OR p_version<1 OR p_version>=2147483647 OR p_name IS NULL OR length(btrim(p_name)) NOT BETWEEN 1 AND 80 OR p_name ~ '[[:cntrl:]]' OR p_price IS NULL OR p_price NOT BETWEEN 0 AND 1000000000000 OR p_enabled IS NULL THEN RAISE EXCEPTION 'invalid tariff' USING ERRCODE='22023'; END IF;
 PERFORM require_event_permission(p_actor,p_event,'events.manage');
 SELECT * INTO ev FROM events WHERE id=p_event FOR UPDATE;
 IF NOT FOUND OR ev.org_id<>'installation' OR NOT EXISTS(SELECT 1 FROM users WHERE id=p_actor AND org_id=ev.org_id AND enabled=1) THEN RAISE EXCEPTION 'forbidden' USING ERRCODE='42501'; END IF;
 PERFORM require_event_permission(p_actor,p_event,'events.manage');
 IF ev.version<>p_version OR ev.status<>'draft' OR ev.registration_status<>'closed'
  OR NOT EXISTS(SELECT 1 FROM event_public_content WHERE event_id=p_event AND visibility='draft')
  OR EXISTS(SELECT 1 FROM reservations WHERE event_id=p_event)
  OR EXISTS(SELECT 1 FROM public_registration_requests WHERE event_id=p_event)
  OR EXISTS(SELECT 1 FROM ticket_types t JOIN provider_product_map m ON m.ticket_type_id=t.id WHERE t.event_id=p_event)
 THEN RAISE EXCEPTION 'stale or immutable tariff catalog' USING ERRCODE='23514'; END IF;
 IF EXISTS(SELECT 1 FROM ticket_types WHERE event_id=p_event AND lower(btrim(name))=lower(btrim(p_name)) AND id IS DISTINCT FROM p_type) THEN RAISE EXCEPTION 'duplicate tariff name' USING ERRCODE='23514'; END IF;
 IF p_type IS NULL THEN
  IF NOT p_enabled OR (SELECT count(*) FROM ticket_types WHERE event_id=p_event)>=12 THEN RAISE EXCEPTION 'tariff limit or disabled new tariff' USING ERRCODE='23514'; END IF;
  tid:=gen_random_uuid(); INSERT INTO ticket_types(id,event_id,name,price_irr,enabled) VALUES(tid,p_event,btrim(p_name),p_price,1);
 ELSE
  SELECT * INTO prior FROM ticket_types WHERE id=p_type AND event_id=p_event;
  IF NOT FOUND OR prior.quota IS NOT NULL THEN RAISE EXCEPTION 'unknown or quota tariff' USING ERRCODE='23514'; END IF;
  IF NOT p_enabled AND NOT EXISTS(SELECT 1 FROM ticket_types WHERE event_id=p_event AND id<>p_type AND enabled=1) THEN RAISE EXCEPTION 'one enabled tariff required' USING ERRCODE='23514'; END IF;
  tid:=p_type; UPDATE ticket_types SET name=btrim(p_name),price_irr=p_price,enabled=CASE WHEN p_enabled THEN 1 ELSE 0 END WHERE id=tid AND event_id=p_event;
 END IF;
 UPDATE events SET version=version+1 WHERE id=p_event RETURNING version INTO next_version;
 INSERT INTO audit_events(id,org_id,actor_id,action,entity_type,entity_id,request_id,created_at) VALUES(gen_random_uuid(),'installation',p_actor,CASE WHEN p_type IS NULL THEN 'event.tariff.created' ELSE 'event.tariff.edited' END,'event',p_event::text,gen_random_uuid()::text,clock_timestamp());
 RETURN jsonb_build_object('id',p_event,'version',next_version,'type_id',tid);
END; $$;
CREATE FUNCTION runtime_save_event_metadata(p_actor uuid,p_id uuid,p_version integer,p_title text,p_venue text,p_start timestamp,p_end timestamp,p_capacity integer,p_slug text,p_summary text) RETURNS jsonb
LANGUAGE plpgsql SECURITY DEFINER SET search_path=pg_catalog,events_core,pg_temp AS $$
DECLARE ev events%ROWTYPE; start_at timestamptz; end_at timestamptz; occupied bigint; moment timestamptz; next_version integer;
BEGIN
 IF p_id IS NULL OR p_version IS NULL OR p_version<1 OR p_version>=2147483647 OR p_title IS NULL OR length(btrim(p_title)) NOT BETWEEN 1 AND 160 OR p_venue IS NULL OR length(btrim(p_venue)) NOT BETWEEN 1 AND 160 OR p_start IS NULL OR p_end IS NULL OR NOT isfinite(p_start) OR NOT isfinite(p_end) OR p_end<=p_start OR p_capacity IS NULL OR p_capacity NOT BETWEEN 1 AND 100000 OR p_slug IS NULL OR p_slug !~ '^[a-z0-9][a-z0-9-]{0,79}$' OR p_summary IS NULL OR length(p_summary)>1000 THEN RAISE EXCEPTION 'invalid event' USING ERRCODE='22023'; END IF;
 start_at:=p_start AT TIME ZONE 'Asia/Tehran';end_at:=p_end AT TIME ZONE 'Asia/Tehran';
  PERFORM require_event_permission(p_actor,p_id,'events.manage');
  SELECT * INTO ev FROM events WHERE id=p_id FOR UPDATE;
  IF NOT FOUND OR ev.org_id<>'installation' OR NOT EXISTS(SELECT 1 FROM users WHERE id=p_actor AND org_id=ev.org_id AND enabled=1) THEN RAISE EXCEPTION 'forbidden' USING ERRCODE='42501'; END IF;
  PERFORM require_event_permission(p_actor,p_id,'events.manage');
  IF ev.version<>p_version OR ev.status NOT IN('draft','scheduled') OR ev.timezone<>'Asia/Tehran' THEN RAISE EXCEPTION 'stale or immutable event' USING ERRCODE='23514'; END IF;
  IF EXISTS(SELECT 1 FROM ticket_types WHERE event_id=p_id AND quota IS NOT NULL) THEN RAISE EXCEPTION 'unsupported quota catalog' USING ERRCODE='23514'; END IF;
  IF NOT EXISTS(SELECT 1 FROM event_public_content WHERE event_id=p_id AND slug=p_slug AND visibility IN('draft','public')) THEN RAISE EXCEPTION 'immutable slug or content' USING ERRCODE='23514'; END IF;
  moment:=clock_timestamp();
  SELECT coalesce(sum(quantity),0) INTO occupied FROM reservations WHERE event_id=p_id AND (status='confirmed' OR (status='held' AND expires_at>moment));
  IF occupied>p_capacity OR (occupied>0 AND (ev.starts_at<>start_at OR ev.ends_at<>end_at OR ev.venue<>btrim(p_venue))) THEN RAISE EXCEPTION 'active reservations' USING ERRCODE='23514'; END IF;
  IF (ev.starts_at<>start_at OR ev.ends_at<>end_at) AND (ev.registration_from IS NOT NULL OR ev.registration_to IS DISTINCT FROM ev.starts_at OR ev.admission_from IS DISTINCT FROM ev.starts_at OR ev.admission_to IS DISTINCT FROM ev.ends_at) THEN RAISE EXCEPTION 'custom windows' USING ERRCODE='23514'; END IF;
  UPDATE events SET title=btrim(p_title),venue=btrim(p_venue),registration_to=CASE WHEN starts_at<>start_at OR ends_at<>end_at THEN start_at ELSE registration_to END,admission_from=CASE WHEN starts_at<>start_at OR ends_at<>end_at THEN start_at ELSE admission_from END,admission_to=CASE WHEN starts_at<>start_at OR ends_at<>end_at THEN end_at ELSE admission_to END,starts_at=start_at,ends_at=end_at,capacity=p_capacity,version=version+1 WHERE id=p_id RETURNING version INTO next_version;
  UPDATE event_public_content SET summary=p_summary,version=version+1 WHERE event_id=p_id;
 INSERT INTO audit_events(id,org_id,actor_id,action,entity_type,entity_id,request_id,created_at) VALUES(gen_random_uuid(),'installation',p_actor,'event.edited','event',p_id::text,gen_random_uuid()::text,clock_timestamp());
 RETURN jsonb_build_object('id',p_id,'version',next_version);
END; $$;
REVOKE ALL ON FUNCTION runtime_tariff_list(uuid,uuid),runtime_tariff_save(uuid,uuid,integer,uuid,text,bigint,boolean),runtime_save_event_metadata(uuid,uuid,integer,text,text,timestamp,timestamp,integer,text,text) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION runtime_tariff_list(uuid,uuid),runtime_tariff_save(uuid,uuid,integer,uuid,text,bigint,boolean),runtime_save_event_metadata(uuid,uuid,integer,text,text,timestamp,timestamp,integer,text,text) TO events_runtime;
RESET search_path;
