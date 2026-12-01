-- Candidate only. Read-only staff commands, execute as events_core owner after 006.
CREATE FUNCTION runtime_staff_events(p_actor uuid) RETURNS jsonb
LANGUAGE sql STABLE SECURITY DEFINER SET search_path=pg_catalog,events_core,pg_temp AS $$
 SELECT COALESCE(jsonb_agg(jsonb_build_object('id',q.id,'title',q.title,'starts_at',q.starts_at,'status',q.status) ORDER BY q.starts_at,q.id),'[]'::jsonb)
 FROM (SELECT e.id,e.title,e.starts_at,e.status FROM events e WHERE e.status IN('scheduled','active') AND EXISTS(SELECT 1 FROM users u JOIN event_access ea ON ea.user_id=u.id JOIN user_roles ur ON ur.user_id=u.id JOIN role_permissions rp ON rp.role_id=ur.role_id WHERE u.id=p_actor AND u.enabled=1 AND ea.event_id=e.id AND rp.permission='admission.confirm:event') ORDER BY e.starts_at,e.id LIMIT 501) q
$$;
-- Absence is never proof of non-commit: original request may still be in flight.
CREATE FUNCTION runtime_admission_outcome(p_actor uuid,p_event uuid,p_key text) RETURNS jsonb
LANGUAGE plpgsql STABLE SECURITY DEFINER SET search_path=pg_catalog,events_core,pg_temp AS $$
BEGIN
 IF p_key IS NULL OR p_key !~ '^[0-9a-f]{32}$' THEN RAISE EXCEPTION 'invalid request' USING ERRCODE='22023'; END IF;
 PERFORM require_event_permission(p_actor,p_event,'admission.confirm:event');
 IF EXISTS(SELECT 1 FROM admissions a JOIN idempotency_records i ON i.scope='admit' AND i.actor_key=p_actor::text AND i.idem_key=p_key AND i.status='completed' WHERE a.actor_id=p_actor AND a.event_id=p_event AND a.idempotency_key=p_actor::text||':'||p_key AND a.method='qr' AND a.delta>0) THEN
 RETURN jsonb_build_object('status','committed'); END IF;
 RETURN jsonb_build_object('status','unknown');
END; $$;
REVOKE ALL ON FUNCTION runtime_staff_events(uuid),runtime_admission_outcome(uuid,uuid,text) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION runtime_staff_events(uuid),runtime_admission_outcome(uuid,uuid,text) TO events_runtime;
