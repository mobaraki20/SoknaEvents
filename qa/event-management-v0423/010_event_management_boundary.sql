-- Additive lab boundary, as existing schema owner. No table or role changes.
CREATE FUNCTION runtime_manage_events(p_actor uuid) RETURNS jsonb
LANGUAGE sql STABLE SECURITY DEFINER SET search_path=pg_catalog,events_core,pg_temp AS $$
 SELECT coalesce(jsonb_agg(to_jsonb(q) ORDER BY q.starts_at,q.id),'[]'::jsonb) FROM (
 SELECT e.id,e.title,e.venue,to_char(e.starts_at AT TIME ZONE 'Asia/Tehran','YYYY-MM-DD"T"HH24:MI') AS starts_at,to_char(e.ends_at AT TIME ZONE 'Asia/Tehran','YYYY-MM-DD"T"HH24:MI') AS ends_at,e.capacity,e.status,e.registration_status,e.version,c.slug,c.summary,c.visibility,t.price_irr::text AS price_irr,t.id AS type_id,(SELECT count(*) FROM ticket_types x WHERE x.event_id=e.id) AS type_count
 FROM events e LEFT JOIN event_public_content c ON c.event_id=e.id
 LEFT JOIN LATERAL (SELECT id,price_irr FROM ticket_types WHERE event_id=e.id ORDER BY id LIMIT 1) t ON true
 WHERE EXISTS(SELECT 1 FROM users u JOIN event_access ea ON ea.user_id=u.id JOIN user_roles ur ON ur.user_id=u.id JOIN role_permissions rp ON rp.role_id=ur.role_id WHERE u.id=p_actor AND u.enabled=1 AND ea.event_id=e.id AND rp.permission='events.manage') ORDER BY e.starts_at,e.id LIMIT 201) q
$$;
CREATE FUNCTION runtime_save_event(p_actor uuid,p_id uuid,p_version integer,p_title text,p_venue text,p_start timestamp,p_end timestamp,p_capacity integer,p_price bigint,p_slug text,p_summary text) RETURNS jsonb
LANGUAGE plpgsql SECURITY DEFINER SET search_path=pg_catalog,events_core,pg_temp AS $$
DECLARE ev events%ROWTYPE; tid uuid; start_at timestamptz; end_at timestamptz; occupied bigint; moment timestamptz; next_version integer;
BEGIN
 IF p_id IS NULL OR p_version IS NULL OR p_version<0 OR p_title IS NULL OR length(btrim(p_title)) NOT BETWEEN 1 AND 160 OR p_venue IS NULL OR length(btrim(p_venue)) NOT BETWEEN 1 AND 160 OR p_start IS NULL OR p_end IS NULL OR NOT isfinite(p_start) OR NOT isfinite(p_end) OR p_end<=p_start OR p_capacity IS NULL OR p_capacity NOT BETWEEN 1 AND 100000 OR p_price IS NULL OR p_price NOT BETWEEN 0 AND 1000000000000 OR p_slug IS NULL OR p_slug !~ '^[a-z0-9][a-z0-9-]{0,79}$' OR p_summary IS NULL OR length(p_summary)>1000 THEN RAISE EXCEPTION 'invalid event' USING ERRCODE='22023'; END IF;
 start_at:=p_start AT TIME ZONE 'Asia/Tehran';end_at:=p_end AT TIME ZONE 'Asia/Tehran';
 IF p_version=0 THEN
  IF NOT EXISTS(SELECT 1 FROM users u JOIN user_roles ur ON ur.user_id=u.id JOIN role_permissions rp ON rp.role_id=ur.role_id WHERE u.id=p_actor AND u.enabled=1 AND rp.permission='events.manage') THEN RAISE EXCEPTION 'forbidden' USING ERRCODE='42501'; END IF;
  INSERT INTO events(id,org_id,title,venue,timezone,starts_at,ends_at,registration_to,admission_from,admission_to,capacity,status,registration_status,version) VALUES(p_id,'installation',btrim(p_title),btrim(p_venue),'Asia/Tehran',start_at,end_at,start_at,start_at,end_at,p_capacity,'draft','closed',1);
  INSERT INTO event_access VALUES(p_actor,p_id);
  INSERT INTO ticket_types(id,event_id,name,price_irr,enabled) VALUES(gen_random_uuid(),p_id,'بلیت عمومی',p_price,1);
  INSERT INTO event_public_content(event_id,slug,visibility,summary,policy_revision,version) VALUES(p_id,p_slug,'draft',p_summary,1,1);
  next_version:=1;
 ELSE
  PERFORM require_event_permission(p_actor,p_id,'events.manage');
  SELECT * INTO ev FROM events WHERE id=p_id FOR UPDATE;
  IF NOT FOUND OR ev.version<>p_version OR ev.status NOT IN('draft','scheduled') OR ev.timezone<>'Asia/Tehran' THEN RAISE EXCEPTION 'stale or immutable event' USING ERRCODE='23514'; END IF;
  IF (SELECT count(*) FROM ticket_types WHERE event_id=p_id)<>1 THEN RAISE EXCEPTION 'unsupported catalog' USING ERRCODE='23514'; END IF;
  SELECT id INTO tid FROM ticket_types WHERE event_id=p_id AND enabled=1 AND quota IS NULL;
  IF NOT FOUND THEN RAISE EXCEPTION 'unsupported catalog' USING ERRCODE='23514'; END IF;
  IF NOT EXISTS(SELECT 1 FROM event_public_content WHERE event_id=p_id AND slug=p_slug AND visibility IN('draft','public')) THEN RAISE EXCEPTION 'immutable slug or content' USING ERRCODE='23514'; END IF;
  moment:=clock_timestamp();
  SELECT coalesce(sum(quantity),0) INTO occupied FROM reservations WHERE event_id=p_id AND (status='confirmed' OR (status='held' AND expires_at>moment));
  IF occupied>p_capacity OR (occupied>0 AND (ev.starts_at<>start_at OR ev.ends_at<>end_at OR ev.venue<>btrim(p_venue))) THEN RAISE EXCEPTION 'active reservations' USING ERRCODE='23514'; END IF;
  IF (ev.starts_at<>start_at OR ev.ends_at<>end_at) AND (ev.registration_from IS NOT NULL OR ev.registration_to IS DISTINCT FROM ev.starts_at OR ev.admission_from IS DISTINCT FROM ev.starts_at OR ev.admission_to IS DISTINCT FROM ev.ends_at) THEN RAISE EXCEPTION 'custom windows' USING ERRCODE='23514'; END IF;
  UPDATE events SET title=btrim(p_title),venue=btrim(p_venue),registration_to=CASE WHEN starts_at<>start_at OR ends_at<>end_at THEN start_at ELSE registration_to END,admission_from=CASE WHEN starts_at<>start_at OR ends_at<>end_at THEN start_at ELSE admission_from END,admission_to=CASE WHEN starts_at<>start_at OR ends_at<>end_at THEN end_at ELSE admission_to END,starts_at=start_at,ends_at=end_at,capacity=p_capacity,version=version+1 WHERE id=p_id RETURNING version INTO next_version;
  UPDATE ticket_types SET price_irr=p_price WHERE id=tid;
  UPDATE event_public_content SET summary=p_summary,version=version+1 WHERE event_id=p_id;
 END IF;
 INSERT INTO audit_events(id,org_id,actor_id,action,entity_type,entity_id,request_id,created_at) VALUES(gen_random_uuid(),'installation',p_actor,CASE WHEN p_version=0 THEN 'event.created' ELSE 'event.edited' END,'event',p_id::text,gen_random_uuid()::text,clock_timestamp());
 RETURN jsonb_build_object('id',p_id,'version',next_version);
END; $$;
CREATE FUNCTION runtime_event_action(p_actor uuid,p_id uuid,p_version integer,p_action text) RETURNS jsonb
LANGUAGE plpgsql SECURITY DEFINER SET search_path=pg_catalog,events_core,pg_temp AS $$
DECLARE ev events%ROWTYPE; next_version integer;
BEGIN
 PERFORM require_event_permission(p_actor,p_id,'events.manage');
 SELECT * INTO ev FROM events WHERE id=p_id FOR UPDATE;
 IF NOT FOUND OR p_version IS NULL OR ev.version<>p_version OR ev.status NOT IN('draft','scheduled') THEN RAISE EXCEPTION 'stale or immutable event' USING ERRCODE='23514'; END IF;
 IF NOT EXISTS(SELECT 1 FROM event_public_content WHERE event_id=p_id AND visibility IN('draft','public')) THEN RAISE EXCEPTION 'unsupported content' USING ERRCODE='23514'; END IF;
 CASE p_action
 WHEN 'schedule' THEN
  IF ev.status<>'draft' OR ev.starts_at<=clock_timestamp() OR NOT EXISTS(SELECT 1 FROM ticket_types WHERE event_id=p_id AND enabled=1) THEN RAISE EXCEPTION 'cannot schedule' USING ERRCODE='23514'; END IF;
  UPDATE events SET status='scheduled' WHERE id=p_id;
 WHEN 'open' THEN
  IF ev.status<>'scheduled' OR ev.starts_at<=clock_timestamp() OR (ev.registration_to IS NOT NULL AND ev.registration_to<=clock_timestamp()) THEN RAISE EXCEPTION 'cannot open' USING ERRCODE='23514'; END IF;
  UPDATE events SET registration_status='open' WHERE id=p_id;
 WHEN 'close' THEN UPDATE events SET registration_status='closed' WHERE id=p_id;
 WHEN 'publish' THEN
  IF ev.status<>'scheduled' OR ev.ends_at<=clock_timestamp() OR NOT EXISTS(SELECT 1 FROM ticket_types WHERE event_id=p_id AND enabled=1) THEN RAISE EXCEPTION 'cannot publish' USING ERRCODE='23514'; END IF;
  UPDATE event_public_content SET visibility='public',publish_at=clock_timestamp(),version=version+1 WHERE event_id=p_id;
 WHEN 'unpublish' THEN UPDATE event_public_content SET visibility='draft',publish_at=NULL,version=version+1 WHERE event_id=p_id;
 ELSE RAISE EXCEPTION 'invalid action' USING ERRCODE='22023'; END CASE;
 UPDATE events SET version=version+1 WHERE id=p_id RETURNING version INTO next_version;
 INSERT INTO audit_events(id,org_id,actor_id,action,entity_type,entity_id,request_id,created_at) VALUES(gen_random_uuid(),'installation',p_actor,'event.'||p_action,'event',p_id::text,gen_random_uuid()::text,clock_timestamp());
 RETURN jsonb_build_object('id',p_id,'version',next_version);
END; $$;
CREATE FUNCTION runtime_public_events() RETURNS jsonb
LANGUAGE sql STABLE SECURITY DEFINER SET search_path=pg_catalog,events_core,pg_temp AS $$
 SELECT coalesce(jsonb_agg(to_jsonb(q) ORDER BY q.starts_at,q.slug),'[]'::jsonb) FROM (
 SELECT c.slug,e.title,e.venue,e.starts_at,e.ends_at,c.summary,(SELECT min(price_irr)::text FROM ticket_types WHERE event_id=e.id AND enabled=1) AS price_irr
 FROM events e JOIN event_public_content c ON c.event_id=e.id WHERE c.visibility='public' AND c.publish_at<=now() AND e.status IN('scheduled','active') AND e.ends_at>now() ORDER BY e.starts_at,e.id LIMIT 201) q
$$;
REVOKE ALL ON FUNCTION runtime_manage_events(uuid),runtime_save_event(uuid,uuid,integer,text,text,timestamp,timestamp,integer,bigint,text,text),runtime_event_action(uuid,uuid,integer,text),runtime_public_events() FROM PUBLIC;
GRANT EXECUTE ON FUNCTION runtime_manage_events(uuid),runtime_save_event(uuid,uuid,integer,text,text,timestamp,timestamp,integer,bigint,text,text),runtime_event_action(uuid,uuid,integer,text),runtime_public_events() TO events_runtime;
