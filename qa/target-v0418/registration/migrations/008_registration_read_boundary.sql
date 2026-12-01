-- Candidate additive read surface: no new write commands. Run as events_core owner.
CREATE FUNCTION runtime_registration_events(p_actor uuid) RETURNS jsonb
LANGUAGE sql STABLE SECURITY DEFINER SET search_path=pg_catalog,events_core,pg_temp AS $$
 SELECT COALESCE(jsonb_agg(jsonb_build_object('id',q.id,'title',q.title,'status',q.status,'registration_status',q.registration_status) ORDER BY q.starts_at,q.id),'[]'::jsonb)
 FROM (SELECT e.id,e.title,e.status,e.registration_status,e.starts_at FROM events e WHERE EXISTS(SELECT 1 FROM users u JOIN event_access ea ON ea.user_id=u.id JOIN user_roles ur ON ur.user_id=u.id JOIN role_permissions rp ON rp.role_id=ur.role_id WHERE u.id=p_actor AND u.enabled=1 AND ea.event_id=e.id AND rp.permission='reservations.write') ORDER BY e.starts_at,e.id LIMIT 501) q
$$;
CREATE FUNCTION runtime_registration_catalog(p_actor uuid,p_event uuid) RETURNS jsonb
LANGUAGE plpgsql STABLE SECURITY DEFINER SET search_path=pg_catalog,events_core,pg_temp AS $$
DECLARE result jsonb;
BEGIN
 PERFORM require_event_permission(p_actor,p_event,'reservations.write');
 SELECT COALESCE(jsonb_agg(jsonb_build_object('id',q.id,'name',q.name,'price_irr',q.price_irr::text) ORDER BY q.name,q.id),'[]'::jsonb) INTO result FROM (SELECT id,name,price_irr FROM ticket_types WHERE event_id=p_event AND enabled=1 ORDER BY name,id LIMIT 501) q;
 RETURN result;
END; $$;
CREATE FUNCTION runtime_registration_page(p_actor uuid,p_event uuid,p_after uuid,p_limit integer) RETURNS jsonb
LANGUAGE plpgsql STABLE SECURITY DEFINER SET search_path=pg_catalog,events_core,pg_temp AS $$
DECLARE rows jsonb;
BEGIN
 PERFORM require_event_permission(p_actor,p_event,'reservations.write');
 IF p_limit IS NULL OR p_limit NOT BETWEEN 1 AND 50 THEN RAISE EXCEPTION 'invalid limit' USING ERRCODE='22023'; END IF;
 SELECT COALESCE(jsonb_agg(jsonb_build_object('id',q.id,'first',q.first_name_snapshot,'last',q.last_name_snapshot,'status',q.status,'quantity',q.quantity,'amount_irr',q.amount_irr,'expires_at',q.expires_at) ORDER BY q.id),'[]'::jsonb) INTO rows
 FROM (SELECT r.id,r.first_name_snapshot,r.last_name_snapshot,r.status,r.quantity,r.expires_at,(SELECT sum(i.line_total_irr)::text FROM reservation_items i WHERE i.reservation_id=r.id AND i.event_id=r.event_id) AS amount_irr FROM reservations r WHERE r.event_id=p_event AND (p_after IS NULL OR r.id>p_after) ORDER BY r.id LIMIT p_limit+1) q;
 RETURN jsonb_build_object('rows',CASE WHEN jsonb_array_length(rows)>p_limit THEN rows-p_limit ELSE rows END,'next',CASE WHEN jsonb_array_length(rows)>p_limit THEN rows->(p_limit-1)->>'id' ELSE NULL END);
END; $$;
REVOKE ALL ON FUNCTION runtime_registration_events(uuid),runtime_registration_catalog(uuid,uuid),runtime_registration_page(uuid,uuid,uuid,integer) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION runtime_registration_events(uuid),runtime_registration_catalog(uuid,uuid),runtime_registration_page(uuid,uuid,uuid,integer) TO events_runtime;
