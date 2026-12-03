-- Existing media tables, immutable JPEG derivatives. No new table, role or direct grants.
CREATE FUNCTION runtime_manage_media(p_actor uuid,p_event uuid) RETURNS jsonb
LANGUAGE plpgsql STABLE SECURITY DEFINER SET search_path=pg_catalog,events_core,pg_temp AS $$
BEGIN
 PERFORM require_event_permission(p_actor,p_event,'events.manage');
 RETURN (SELECT jsonb_build_object('version',e.version,'status',e.status,'visibility',(SELECT c.visibility FROM event_public_content c WHERE c.event_id=e.id),'images',coalesce((SELECT jsonb_agg(jsonb_build_object('id',a.id,'role',m.role,'sort_order',m.sort_order) ORDER BY m.role,m.sort_order) FROM event_media m JOIN media_assets a ON a.id=m.asset_id WHERE m.event_id=e.id AND m.role IN('cover','gallery') AND a.status='ready' AND a.access_class='public_derivative' AND a.org_id=e.org_id AND a.mime='image/jpeg' AND a.storage_key=a.id::text||'.jpg'),'[]'::jsonb)) FROM events e WHERE e.id=p_event);
END; $$;
CREATE FUNCTION runtime_public_media() RETURNS jsonb
LANGUAGE sql STABLE SECURITY DEFINER SET search_path=pg_catalog,events_core,pg_temp AS $$
 SELECT coalesce(jsonb_agg(to_jsonb(q) ORDER BY q.slug,q.role,q.sort_order),'[]'::jsonb) FROM (
 SELECT c.slug,a.id,m.role,m.sort_order FROM event_media m JOIN events e ON e.id=m.event_id JOIN event_public_content c ON c.event_id=e.id JOIN media_assets a ON a.id=m.asset_id
 WHERE c.visibility='public' AND c.publish_at<=now() AND e.status IN('scheduled','active') AND e.ends_at>now() AND m.role IN('cover','gallery') AND a.status='ready' AND a.access_class='public_derivative' AND a.org_id=e.org_id AND a.mime='image/jpeg' AND a.storage_key=a.id::text||'.jpg' ORDER BY c.slug,m.role,m.sort_order LIMIT 1801) q
$$;
CREATE FUNCTION runtime_media_file(p_actor uuid,p_asset uuid) RETURNS jsonb
LANGUAGE sql STABLE SECURITY DEFINER SET search_path=pg_catalog,events_core,pg_temp AS $$
 SELECT jsonb_build_object('key',a.storage_key,'bytes',a.bytes,'sha256',a.sha256) FROM media_assets a WHERE a.id=p_asset AND a.status='ready' AND a.access_class='public_derivative' AND a.mime='image/jpeg' AND a.storage_key=a.id::text||'.jpg' AND EXISTS(
 SELECT 1 FROM event_media m JOIN events e ON e.id=m.event_id LEFT JOIN event_public_content c ON c.event_id=e.id WHERE m.asset_id=a.id AND e.org_id=a.org_id AND m.role IN('cover','gallery') AND ((c.visibility='public' AND c.publish_at<=now() AND e.status IN('scheduled','active') AND e.ends_at>now()) OR EXISTS(SELECT 1 FROM users u JOIN event_access ea ON ea.user_id=u.id JOIN user_roles ur ON ur.user_id=u.id JOIN role_permissions rp ON rp.role_id=ur.role_id WHERE u.id=p_actor AND u.enabled=1 AND ea.event_id=e.id AND rp.permission='events.manage')))
$$;
CREATE FUNCTION runtime_change_media(p_actor uuid,p_event uuid,p_version integer,p_op text,p_asset uuid,p_bytes bigint,p_sha text,p_width integer,p_height integer) RETURNS jsonb
LANGUAGE plpgsql SECURITY DEFINER SET search_path=pg_catalog,events_core,pg_temp AS $$
DECLARE ev events%ROWTYPE; pos integer; next_version integer;
BEGIN
 PERFORM require_event_permission(p_actor,p_event,'events.manage');
 SELECT * INTO ev FROM events WHERE id=p_event FOR UPDATE;
 IF NOT FOUND OR p_version IS NULL OR ev.version<>p_version OR ev.status NOT IN('draft','scheduled') THEN RAISE EXCEPTION 'stale or immutable event' USING ERRCODE='23514'; END IF;
 IF p_asset IS NULL OR p_op IS NULL OR p_op NOT IN('cover','gallery','remove') THEN RAISE EXCEPTION 'invalid media operation' USING ERRCODE='22023'; END IF;
 IF p_op='remove' THEN
  IF p_bytes IS NOT NULL OR p_sha IS NOT NULL OR p_width IS NOT NULL OR p_height IS NOT NULL THEN RAISE EXCEPTION 'invalid removal' USING ERRCODE='22023'; END IF;
  DELETE FROM event_media m USING media_assets a WHERE m.event_id=p_event AND m.asset_id=p_asset AND m.asset_id=a.id AND m.role IN('cover','gallery') AND a.org_id=ev.org_id AND a.storage_key=a.id::text||'.jpg' AND a.mime='image/jpeg' AND a.access_class='public_derivative' AND a.status='ready';
  IF NOT FOUND THEN RAISE EXCEPTION 'image unavailable' USING ERRCODE='23514'; END IF;
 ELSE
  IF p_bytes IS NULL OR p_bytes NOT BETWEEN 1 AND 1048576 OR p_sha IS NULL OR p_sha !~ '^[a-f0-9]{64}$' OR p_width IS NULL OR p_width NOT BETWEEN 1 AND 1600 OR p_height IS NULL OR p_height NOT BETWEEN 1 AND 1600 THEN RAISE EXCEPTION 'invalid media descriptor' USING ERRCODE='22023'; END IF;
  IF p_op='cover' THEN
   IF EXISTS(SELECT 1 FROM event_media m JOIN media_assets a ON a.id=m.asset_id WHERE m.event_id=p_event AND m.role='cover' AND (a.org_id<>ev.org_id OR a.storage_key<>a.id::text||'.jpg' OR a.mime<>'image/jpeg' OR a.access_class<>'public_derivative' OR a.status<>'ready')) THEN RAISE EXCEPTION 'unsupported cover' USING ERRCODE='23514'; END IF;
   DELETE FROM event_media WHERE event_id=p_event AND role='cover';pos:=0;
  ELSE
   IF (SELECT count(*) FROM event_media WHERE event_id=p_event AND role='gallery')>=8 THEN RAISE EXCEPTION 'gallery limit' USING ERRCODE='23514'; END IF;
   SELECT coalesce(max(sort_order),-1)+1 INTO pos FROM event_media WHERE event_id=p_event AND role='gallery';
  END IF;
  INSERT INTO media_assets(id,org_id,storage_key,mime,bytes,sha256,width,height,status,access_class,created_at) VALUES(p_asset,ev.org_id,p_asset::text||'.jpg','image/jpeg',p_bytes,p_sha,p_width,p_height,'ready','public_derivative',clock_timestamp());
  INSERT INTO event_media(event_id,asset_id,role,sort_order) VALUES(p_event,p_asset,p_op,pos);
 END IF;
 UPDATE events SET version=version+1 WHERE id=p_event RETURNING version INTO next_version;
 INSERT INTO audit_events(id,org_id,actor_id,action,entity_type,entity_id,request_id,created_at) VALUES(gen_random_uuid(),ev.org_id,p_actor,'event.media.'||p_op,'event',p_event::text,gen_random_uuid()::text,clock_timestamp());
 RETURN jsonb_build_object('id',p_event,'version',next_version);
END; $$;
REVOKE ALL ON FUNCTION runtime_manage_media(uuid,uuid),runtime_public_media(),runtime_media_file(uuid,uuid),runtime_change_media(uuid,uuid,integer,text,uuid,bigint,text,integer,integer) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION runtime_manage_media(uuid,uuid),runtime_public_media(),runtime_media_file(uuid,uuid),runtime_change_media(uuid,uuid,integer,text,uuid,bigint,text,integer,integer) TO events_runtime;
