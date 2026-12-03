-- Independent candidate; not part of the 001–019 installation and no automatic IAM permission grant.
-- Apply only as events_owner in disposable QA. Existing manager roles remain unchanged.
SET search_path=events_core,pg_catalog;
INSERT INTO roles(id,name) VALUES(gen_random_uuid(),'stage-admission'),(gen_random_uuid(),'stage-report-reader'),(gen_random_uuid(),'stage-registration');
INSERT INTO role_permissions(role_id,permission) SELECT id,'admission.confirm:event' FROM roles WHERE name='stage-admission';
INSERT INTO role_permissions(role_id,permission) SELECT id,'reports.read' FROM roles WHERE name='stage-report-reader';
INSERT INTO role_permissions(role_id,permission) SELECT id,p FROM roles CROSS JOIN unnest(ARRAY['reservations.write','reservations.confirm','payments.manual','tickets.distribute']) p WHERE name='stage-registration';
CREATE FUNCTION iam_actor_org(p_actor uuid) RETURNS text LANGUAGE plpgsql STABLE SECURITY DEFINER SET search_path=pg_catalog,events_core,pg_temp AS $$
DECLARE o text;
BEGIN
 SELECT u.org_id INTO o FROM users u WHERE u.id=p_actor AND u.enabled=1 AND EXISTS(SELECT 1 FROM user_roles ur JOIN role_permissions rp ON rp.role_id=ur.role_id WHERE ur.user_id=u.id AND rp.permission='iam.manage');
 IF o IS NULL THEN RAISE EXCEPTION 'forbidden' USING ERRCODE='42501'; END IF;
 RETURN o;
END $$;
CREATE FUNCTION iam_delegable(p_actor uuid,p_role uuid) RETURNS boolean LANGUAGE sql STABLE SECURITY DEFINER SET search_path=pg_catalog,events_core,pg_temp AS $$
 SELECT EXISTS(SELECT 1 FROM roles r WHERE r.id=p_role AND
  (SELECT array_agg(permission ORDER BY permission) FROM role_permissions WHERE role_id=r.id)=CASE r.name
   WHEN 'stage-admission' THEN ARRAY['admission.confirm:event']
   WHEN 'stage-report-reader' THEN ARRAY['reports.read']
   WHEN 'stage-registration' THEN ARRAY['payments.manual','reservations.confirm','reservations.write','tickets.distribute']
   ELSE NULL END
  AND NOT EXISTS(SELECT 1 FROM role_permissions p WHERE p.role_id=r.id AND NOT EXISTS(SELECT 1 FROM user_roles ur JOIN role_permissions a ON a.role_id=ur.role_id WHERE ur.user_id=p_actor AND a.permission=p.permission)))
$$;
CREATE FUNCTION iam_manageable(p_actor uuid,p_target uuid,p_org text) RETURNS boolean LANGUAGE sql STABLE SECURITY DEFINER SET search_path=pg_catalog,events_core,pg_temp AS $$
 SELECT p_actor<>p_target AND EXISTS(SELECT 1 FROM users u WHERE u.id=p_target AND u.org_id=p_org AND u.enabled=1)
 AND (SELECT count(*) FROM user_roles WHERE user_id=p_target)=1
 AND EXISTS(SELECT 1 FROM user_roles ur WHERE ur.user_id=p_target AND iam_delegable(p_actor,ur.role_id))
 AND NOT EXISTS(SELECT 1 FROM event_access x WHERE x.user_id=p_target AND NOT EXISTS(SELECT 1 FROM event_access a JOIN events e ON e.id=a.event_id WHERE a.user_id=p_actor AND a.event_id=x.event_id AND e.org_id=p_org))
$$;
CREATE FUNCTION runtime_iam_directory(p_actor uuid) RETURNS jsonb LANGUAGE plpgsql STABLE SECURITY DEFINER SET search_path=pg_catalog,events_core,pg_temp AS $$
DECLARE o text; result jsonb;
BEGIN
 o:=iam_actor_org(p_actor);
 IF (SELECT count(*) FROM users WHERE org_id=o)>500 OR (SELECT count(*) FROM event_access WHERE user_id=p_actor)>200 THEN RAISE EXCEPTION 'directory limit' USING ERRCODE='22023'; END IF;
 SELECT jsonb_build_object('users',coalesce((SELECT jsonb_agg(jsonb_build_object('id',u.id,'username',u.username,'enabled',u.enabled=1,'roles',coalesce((SELECT jsonb_agg(r.name ORDER BY r.name) FROM user_roles ur JOIN roles r ON r.id=ur.role_id WHERE ur.user_id=u.id),'[]'::jsonb),'scope_count',(SELECT count(*) FROM event_access WHERE user_id=u.id),'manageable',iam_manageable(p_actor,u.id,o)) ORDER BY u.username,u.id) FROM users u WHERE u.org_id=o),'[]'::jsonb),
 'roles',coalesce((SELECT jsonb_agg(jsonb_build_object('id',r.id,'name',r.name,'permissions',(SELECT jsonb_agg(permission ORDER BY permission) FROM role_permissions WHERE role_id=r.id)) ORDER BY r.name) FROM roles r WHERE iam_delegable(p_actor,r.id)),'[]'::jsonb),
 'events',coalesce((SELECT jsonb_agg(jsonb_build_object('id',e.id,'title',e.title) ORDER BY e.starts_at,e.id) FROM event_access a JOIN events e ON e.id=a.event_id WHERE a.user_id=p_actor AND e.org_id=o),'[]'::jsonb)) INTO result;
 RETURN result;
END $$;
CREATE FUNCTION runtime_iam_create(p_actor uuid,p_id uuid,p_username text,p_hash text,p_role uuid,p_events uuid[]) RETURNS jsonb LANGUAGE plpgsql SECURITY DEFINER SET search_path=pg_catalog,events_core,pg_temp AS $$
DECLARE o text; eid uuid;
BEGIN
 -- Serialize candidate IAM writes; no locking of reservation or payment paths.
 PERFORM pg_advisory_xact_lock(142731,2601);
 o:=iam_actor_org(p_actor);
 IF p_id IS NULL OR p_username IS NULL OR p_username !~ '^[a-z][a-z0-9._-]{2,63}$' OR p_hash IS NULL OR length(p_hash)>256 OR p_hash NOT LIKE '$argon2id$%' OR p_events IS NULL OR cardinality(p_events) NOT BETWEEN 1 AND 100 OR array_position(p_events,NULL) IS NOT NULL OR (SELECT count(DISTINCT x) FROM unnest(p_events) x)<>cardinality(p_events) THEN RAISE EXCEPTION 'invalid staff fields' USING ERRCODE='22023'; END IF;
 IF NOT iam_delegable(p_actor,p_role) OR EXISTS(SELECT 1 FROM unnest(p_events) x WHERE NOT EXISTS(SELECT 1 FROM event_access a JOIN events e ON e.id=a.event_id WHERE a.user_id=p_actor AND a.event_id=x AND e.org_id=o)) THEN RAISE EXCEPTION 'forbidden' USING ERRCODE='42501'; END IF;
 IF (SELECT count(*) FROM users WHERE org_id=o)>=500 THEN RAISE EXCEPTION 'directory limit' USING ERRCODE='22023'; END IF;
 INSERT INTO users VALUES(p_id,o,p_username,p_hash,1,now());
 INSERT INTO user_roles VALUES(p_id,p_role);
 FOREACH eid IN ARRAY p_events LOOP INSERT INTO event_access VALUES(p_id,eid); END LOOP;
 INSERT INTO audit_events(id,org_id,actor_id,action,entity_type,entity_id,safe_after_json,request_id,created_at) VALUES(gen_random_uuid(),o,p_actor,'iam.staff_created','user',p_id::text,jsonb_build_object('role',p_role,'events',p_events,'enabled',true),gen_random_uuid()::text,now());
 RETURN jsonb_build_object('id',p_id,'enabled',true);
END $$;
CREATE FUNCTION runtime_iam_disable(p_actor uuid,p_target uuid) RETURNS jsonb LANGUAGE plpgsql SECURITY DEFINER SET search_path=pg_catalog,events_core,pg_temp AS $$
DECLARE o text;
BEGIN
 PERFORM pg_advisory_xact_lock(142731,2601);
 o:=iam_actor_org(p_actor);
 IF NOT iam_manageable(p_actor,p_target,o) THEN RAISE EXCEPTION 'forbidden' USING ERRCODE='42501'; END IF;
 UPDATE users SET enabled=0 WHERE id=p_target AND org_id=o AND enabled=1;
 IF NOT FOUND THEN RAISE EXCEPTION 'not found' USING ERRCODE='42501'; END IF;
 INSERT INTO audit_events(id,org_id,actor_id,action,entity_type,entity_id,safe_before_json,safe_after_json,request_id,created_at) VALUES(gen_random_uuid(),o,p_actor,'iam.staff_disabled','user',p_target::text,'{"enabled":true}', '{"enabled":false}',gen_random_uuid()::text,now());
 RETURN jsonb_build_object('id',p_target,'enabled',false);
END $$;
REVOKE ALL ON FUNCTION iam_actor_org(uuid),iam_delegable(uuid,uuid),iam_manageable(uuid,uuid,text),runtime_iam_directory(uuid),runtime_iam_create(uuid,uuid,text,text,uuid,uuid[]),runtime_iam_disable(uuid,uuid) FROM PUBLIC,events_runtime;
GRANT EXECUTE ON FUNCTION runtime_iam_directory(uuid),runtime_iam_create(uuid,uuid,text,text,uuid,uuid[]),runtime_iam_disable(uuid,uuid) TO events_runtime;
