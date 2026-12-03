-- Candidate only. Never grant a new historical-media public URL. Existing permission and
-- ticket material locks are reused; old 001-019 and 026-030 remain unchanged.
SET search_path=events_core,pg_catalog;
CREATE FUNCTION visual_profile_snapshot(p_profile uuid,p_org text) RETURNS jsonb
LANGUAGE sql STABLE SECURITY DEFINER SET search_path=pg_catalog,events_core,pg_temp AS $$
 SELECT jsonb_build_object('revision',b.revision,'display_name',b.display_name,'product_name',b.product_name,
 'palette',CASE WHEN b.profile_json#>>'{appearance,palette}' IN('teal','navy','plum','charcoal') THEN b.profile_json#>>'{appearance,palette}' ELSE 'teal' END,
 'logo',CASE WHEN b.organizer_logo_id IS NULL OR NOT (b.profile_json ? 'appearance') THEN NULL ELSE
   CASE WHEN a.id IS NULL THEN jsonb_build_object('unavailable',true) ELSE jsonb_build_object('id',a.id,'key',a.storage_key,'bytes',a.bytes,'sha256',a.sha256) END END)
 FROM brand_profiles b LEFT JOIN media_assets a ON a.id=b.organizer_logo_id AND a.org_id=b.org_id AND a.status='ready' AND a.access_class='public_derivative' AND a.mime='image/jpeg' AND a.storage_key=a.id::text||'.jpg' AND a.bytes BETWEEN 1 AND 1048576
 WHERE b.id=p_profile AND b.org_id=p_org
$$;
CREATE FUNCTION runtime_ticket_visual_material(p_actor uuid,p_event uuid,p_res uuid) RETURNS jsonb
LANGUAGE plpgsql SECURITY DEFINER SET search_path=pg_catalog,events_core,pg_temp AS $$
DECLARE m jsonb; v jsonb;
BEGIN
 -- Reuse the authoritative release, permission, status, reservation/ticket locks and single audit.
 m:=runtime_ticket_material(p_actor,p_event,p_res);
 SELECT visual_profile_snapshot(t.brand_profile_id,e.org_id) INTO v FROM tickets t JOIN reservations r ON r.id=t.reservation_id JOIN events e ON e.id=r.event_id
 WHERE r.id=p_res AND e.id=p_event AND t.status='active' AND t.token_hash=m->>'token_hash';
 IF v IS NULL THEN RAISE EXCEPTION 'ticket appearance unavailable' USING ERRCODE='23514'; END IF;
 RETURN m||jsonb_build_object('visual',v);
END $$;
CREATE FUNCTION runtime_event_report_visual(p_actor uuid,p_event uuid) RETURNS jsonb
LANGUAGE plpgsql STABLE SECURITY DEFINER SET search_path=pg_catalog,events_core,pg_temp AS $$
DECLARE m jsonb; v jsonb;
BEGIN
 -- Same statement snapshot, same report permission and finance masking; no extra audit/export persistence.
 m:=runtime_event_report(p_actor,p_event);
 SELECT visual_profile_snapshot(o.active_brand_profile_id,o.id) INTO v FROM events e JOIN organizations o ON o.id=e.org_id JOIN users u ON u.id=p_actor AND u.org_id=o.id AND u.enabled=1 WHERE e.id=p_event;
 IF m IS NULL OR v IS NULL THEN RAISE EXCEPTION 'report appearance unavailable' USING ERRCODE='23514'; END IF;
 RETURN m||jsonb_build_object('visual',v);
END $$;
REVOKE ALL ON FUNCTION visual_profile_snapshot(uuid,text),runtime_ticket_visual_material(uuid,uuid,uuid),runtime_event_report_visual(uuid,uuid) FROM PUBLIC,events_runtime;
GRANT EXECUTE ON FUNCTION runtime_ticket_visual_material(uuid,uuid,uuid),runtime_event_report_visual(uuid,uuid) TO events_runtime;
RESET search_path;
