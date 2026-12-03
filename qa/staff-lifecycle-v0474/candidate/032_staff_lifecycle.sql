-- Independent private IAM candidate after 026/027. No automatic route or permission activation.
SET search_path=events_core,pg_catalog;
ALTER TABLE users ADD COLUMN auth_epoch bigint NOT NULL DEFAULT 1 CHECK(auth_epoch>0);
-- Old disable and all password/enabled writes must invalidate prior sessions, even if later reversed.
CREATE FUNCTION iam_epoch_user_change() RETURNS trigger LANGUAGE plpgsql SET search_path=pg_catalog,events_core,pg_temp AS $$
BEGIN
 IF NEW.password_hash IS DISTINCT FROM OLD.password_hash OR NEW.enabled IS DISTINCT FROM OLD.enabled THEN
  NEW.auth_epoch:=OLD.auth_epoch+1;
 END IF;
 RETURN NEW;
END $$;
CREATE TRIGGER iam_epoch_user_change BEFORE UPDATE ON users FOR EACH ROW EXECUTE FUNCTION iam_epoch_user_change();
-- Invalidate sessions when roles or restricted staff scopes change.
-- An event manager automatically gains scope to a newly created event in migration 010.
-- That expected scope addition alone must not terminate the creating manager session.
CREATE FUNCTION iam_epoch_membership_change() RETURNS trigger LANGUAGE plpgsql SET search_path=pg_catalog,events_core,pg_temp AS $$
BEGIN
 IF TG_OP='DELETE' THEN UPDATE users SET auth_epoch=auth_epoch+1 WHERE id=OLD.user_id; RETURN OLD; END IF;
 IF TG_TABLE_NAME='event_access' AND TG_OP='INSERT' AND EXISTS(SELECT 1 FROM user_roles ur JOIN role_permissions rp ON rp.role_id=ur.role_id WHERE ur.user_id=NEW.user_id AND rp.permission='events.manage') THEN RETURN NEW; END IF;
 IF TG_OP='UPDATE' AND OLD.user_id<>NEW.user_id THEN UPDATE users SET auth_epoch=auth_epoch+1 WHERE id=OLD.user_id; END IF;
 UPDATE users SET auth_epoch=auth_epoch+1 WHERE id=NEW.user_id;
 RETURN NEW;
END $$;
CREATE TRIGGER iam_epoch_role_change AFTER INSERT OR UPDATE OR DELETE ON user_roles FOR EACH ROW EXECUTE FUNCTION iam_epoch_membership_change();
CREATE TRIGGER iam_epoch_scope_change AFTER INSERT OR UPDATE OR DELETE ON event_access FOR EACH ROW EXECUTE FUNCTION iam_epoch_membership_change();
-- Fetch password and epoch in the same statement; never obtain a newer epoch after verifying an older password.
CREATE FUNCTION runtime_iam_login_epoch(p_name text) RETURNS TABLE(actor uuid,hash text,epoch text) LANGUAGE sql STABLE SECURITY DEFINER SET search_path=pg_catalog,events_core,pg_temp AS $$
 SELECT id,password_hash,auth_epoch::text FROM users WHERE username=p_name AND enabled=1
$$;
CREATE FUNCTION runtime_iam_session_valid(p_actor uuid,p_epoch bigint) RETURNS boolean LANGUAGE sql STABLE SECURITY DEFINER SET search_path=pg_catalog,events_core,pg_temp AS $$
 SELECT EXISTS(SELECT 1 FROM users WHERE id=p_actor AND enabled=1 AND auth_epoch=p_epoch)
$$;
-- No manager delegation, no self change, and no expansion beyond actor's current event scope.
CREATE FUNCTION iam_lifecycle_manageable(p_actor uuid,p_target uuid,p_org text) RETURNS boolean LANGUAGE sql STABLE SECURITY DEFINER SET search_path=pg_catalog,events_core,pg_temp AS $$
 SELECT p_actor<>p_target AND EXISTS(SELECT 1 FROM users WHERE id=p_target AND org_id=p_org)
 AND (SELECT count(*) FROM user_roles WHERE user_id=p_target)=1
 AND EXISTS(SELECT 1 FROM user_roles WHERE user_id=p_target AND iam_delegable(p_actor,role_id))
 AND NOT EXISTS(SELECT 1 FROM event_access x WHERE x.user_id=p_target AND NOT EXISTS(SELECT 1 FROM event_access a JOIN events e ON e.id=a.event_id WHERE a.user_id=p_actor AND a.event_id=x.event_id AND e.org_id=p_org))
$$;
CREATE FUNCTION runtime_iam_lifecycle_directory(p_actor uuid,p_epoch bigint) RETURNS jsonb LANGUAGE plpgsql STABLE SECURITY DEFINER SET search_path=pg_catalog,events_core,pg_temp AS $$
DECLARE o text; d jsonb;
BEGIN
 IF NOT runtime_iam_session_valid(p_actor,p_epoch) THEN RAISE EXCEPTION 'unauthorized' USING ERRCODE='42501'; END IF;
 o:=iam_actor_org(p_actor);d:=runtime_iam_directory(p_actor);
 RETURN jsonb_set(d,'{users}',coalesce((SELECT jsonb_agg(x || jsonb_build_object('lifecycle_manageable',iam_lifecycle_manageable(p_actor,u.id,o),'epoch',u.auth_epoch::text,'event_ids',CASE WHEN iam_lifecycle_manageable(p_actor,u.id,o) THEN coalesce((SELECT jsonb_agg(event_id ORDER BY event_id) FROM event_access WHERE user_id=u.id),'[]'::jsonb) ELSE '[]'::jsonb END) ORDER BY u.username,u.id) FROM jsonb_array_elements(d->'users') x JOIN users u ON u.id=(x->>'id')::uuid),'[]'::jsonb));
END $$;
CREATE FUNCTION runtime_iam_lifecycle_change(p_actor uuid,p_actor_epoch bigint,p_target uuid,p_expected bigint,p_op text,p_hash text,p_role uuid,p_events uuid[]) RETURNS jsonb LANGUAGE plpgsql SECURITY DEFINER SET search_path=pg_catalog,events_core,pg_temp AS $$
DECLARE o text; prior users%ROWTYPE; after_row users%ROWTYPE; old_role uuid; old_events uuid[]; eid uuid;
BEGIN
 PERFORM pg_advisory_xact_lock(142731,2601);
 PERFORM 1 FROM users WHERE id=p_actor FOR UPDATE;
 IF NOT runtime_iam_session_valid(p_actor,p_actor_epoch) THEN RAISE EXCEPTION 'unauthorized' USING ERRCODE='42501'; END IF;
 o:=iam_actor_org(p_actor);
 SELECT * INTO prior FROM users WHERE id=p_target AND org_id=o FOR UPDATE;
 IF NOT FOUND OR NOT iam_lifecycle_manageable(p_actor,p_target,o) THEN RAISE EXCEPTION 'forbidden' USING ERRCODE='42501'; END IF;
 IF p_expected IS DISTINCT FROM prior.auth_epoch THEN RAISE EXCEPTION 'stale account' USING ERRCODE='40001'; END IF;
 SELECT role_id INTO old_role FROM user_roles WHERE user_id=p_target;
 SELECT coalesce(array_agg(event_id ORDER BY event_id),ARRAY[]::uuid[]) INTO old_events FROM event_access WHERE user_id=p_target;
 IF p_op IN('password','reenable') THEN
  IF p_hash IS NULL OR length(p_hash)>256 OR p_hash NOT LIKE '$argon2id$%' OR p_hash=prior.password_hash OR p_role IS NOT NULL OR p_events IS NOT NULL OR (p_op='password' AND prior.enabled<>1) OR (p_op='reenable' AND prior.enabled<>0) THEN RAISE EXCEPTION 'invalid change' USING ERRCODE='22023'; END IF;
  UPDATE users SET password_hash=p_hash,enabled=1 WHERE id=p_target;
 ELSIF p_op='role' THEN
  IF prior.enabled<>1 OR p_hash IS NOT NULL OR p_role IS NULL OR p_events IS NULL OR cardinality(p_events) NOT BETWEEN 1 AND 100 OR array_position(p_events,NULL) IS NOT NULL OR (SELECT count(DISTINCT x) FROM unnest(p_events) x)<>cardinality(p_events) THEN RAISE EXCEPTION 'invalid change' USING ERRCODE='22023'; END IF;
  IF NOT iam_delegable(p_actor,p_role) OR EXISTS(SELECT 1 FROM unnest(p_events) x WHERE NOT EXISTS(SELECT 1 FROM event_access a JOIN events e ON e.id=a.event_id WHERE a.user_id=p_actor AND a.event_id=x AND e.org_id=o)) THEN RAISE EXCEPTION 'forbidden' USING ERRCODE='42501'; END IF;
  IF old_role=p_role AND old_events=(SELECT array_agg(x ORDER BY x) FROM unnest(p_events) x) THEN RETURN jsonb_build_object('id',p_target,'enabled',true,'epoch',prior.auth_epoch::text,'changed',false); END IF;
  DELETE FROM user_roles WHERE user_id=p_target AND role_id<>p_role;
  INSERT INTO user_roles VALUES(p_target,p_role) ON CONFLICT DO NOTHING;
  DELETE FROM event_access WHERE user_id=p_target AND NOT(event_id=ANY(p_events));
  FOREACH eid IN ARRAY p_events LOOP INSERT INTO event_access VALUES(p_target,eid) ON CONFLICT DO NOTHING; END LOOP;
 ELSE RAISE EXCEPTION 'invalid action' USING ERRCODE='22023'; END IF;
 SELECT * INTO STRICT after_row FROM users WHERE id=p_target;
 INSERT INTO audit_events(id,org_id,actor_id,action,entity_type,entity_id,safe_before_json,safe_after_json,request_id,created_at)
 VALUES(gen_random_uuid(),o,p_actor,'iam.staff_'||p_op,'user',p_target::text,jsonb_build_object('enabled',prior.enabled=1,'role',old_role,'events',old_events,'epoch',prior.auth_epoch::text),jsonb_build_object('enabled',after_row.enabled=1,'role',coalesce(p_role,old_role),'events',coalesce(p_events,old_events),'epoch',after_row.auth_epoch::text),gen_random_uuid()::text,now());
 RETURN jsonb_build_object('id',p_target,'enabled',after_row.enabled=1,'epoch',after_row.auth_epoch::text,'changed',true);
END $$;
REVOKE ALL ON FUNCTION iam_epoch_user_change(),iam_epoch_membership_change(),iam_lifecycle_manageable(uuid,uuid,text),runtime_iam_login_epoch(text),runtime_iam_session_valid(uuid,bigint),runtime_iam_lifecycle_directory(uuid,bigint),runtime_iam_lifecycle_change(uuid,bigint,uuid,bigint,text,text,uuid,uuid[]) FROM PUBLIC,events_runtime;
GRANT EXECUTE ON FUNCTION runtime_iam_login_epoch(text),runtime_iam_session_valid(uuid,bigint),runtime_iam_lifecycle_directory(uuid,bigint),runtime_iam_lifecycle_change(uuid,bigint,uuid,bigint,text,text,uuid,uuid[]) TO events_runtime;
RESET search_path;
