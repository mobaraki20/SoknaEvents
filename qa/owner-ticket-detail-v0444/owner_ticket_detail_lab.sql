-- Lab only, requires 022 and validated continuity candidate 024. No production grant.
-- An advisory display state, never permission to issue, decrypt, or admit a ticket.
CREATE FUNCTION account_lab_ticket_detail(p_token_hash text,p_browser text,p_res uuid) RETURNS jsonb
LANGUAGE sql STABLE SECURITY DEFINER SET search_path=pg_catalog,events_core,pg_temp AS $$
 SELECT jsonb_build_object(
 'reservation',r.id,'event',e.id,'booking_code',r.booking_code,
 'title',e.title,'venue',e.venue,'starts_at',e.starts_at,'quantity',r.quantity,
 'remaining',r.quantity-r.admitted_count,
 'status',CASE WHEN r.status='held' AND r.expires_at<=statement_timestamp() THEN 'expired' ELSE r.status END,
 'event_status',e.status,
 'ticket_status',CASE WHEN r.status='confirmed' AND t.id IS NOT NULL THEN 'issued'
 WHEN EXISTS(SELECT 1 FROM tickets x WHERE x.reservation_id=r.id AND x.status='revoked') THEN 'revoked' ELSE 'not_issued' END,
 'image_available',r.status='confirmed' AND t.id IS NOT NULL AND b.id IS NOT NULL
 AND e.status IN('scheduled','active') AND e.ends_at>statement_timestamp() AND r.admitted_count<r.quantity)
 FROM public_account_lab a JOIN reservations r ON r.public_account_lab_id=a.id
 JOIN events e ON e.id=r.event_id
 LEFT JOIN tickets t ON t.reservation_id=r.id AND t.status='active'
 LEFT JOIN brand_profiles b ON b.id=t.brand_profile_id AND b.org_id=e.org_id
 WHERE a.id=account_lab_session(p_token_hash,p_browser) AND a.enabled
 AND a.continuity_tag IS NOT NULL AND r.id=p_res
$$;
REVOKE ALL ON FUNCTION account_lab_ticket_detail(text,text,uuid) FROM PUBLIC,events_runtime;
