-- Read-only scoped aggregate report, no new tables or direct grants.
CREATE FUNCTION runtime_report_events(p_actor uuid) RETURNS jsonb
LANGUAGE sql STABLE SECURITY DEFINER SET search_path=pg_catalog,events_core,pg_temp AS $$
 SELECT coalesce(jsonb_agg(to_jsonb(q) ORDER BY q.starts_at,q.id),'[]'::jsonb) FROM (
 SELECT e.id,e.title,e.starts_at,e.status FROM events e WHERE EXISTS(SELECT 1 FROM users u JOIN event_access ea ON ea.user_id=u.id JOIN user_roles ur ON ur.user_id=u.id JOIN role_permissions rp ON rp.role_id=ur.role_id WHERE u.id=p_actor AND u.enabled=1 AND ea.event_id=e.id AND rp.permission='reports.read') ORDER BY e.starts_at,e.id LIMIT 201) q
$$;
CREATE FUNCTION runtime_event_report(p_actor uuid,p_event uuid) RETURNS jsonb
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
 sales AS (SELECT coalesce(sum(i.line_total_irr::numeric),0) AS sales FROM reservation_items i JOIN reservations r ON r.id=i.reservation_id AND r.event_id=i.event_id WHERE can_finance AND r.event_id=p_event AND r.status='confirmed' AND r.category='paid'),
 ledger AS (SELECT coalesce(sum(p.amount_irr::numeric) FILTER(WHERE p.kind='receipt'),0) AS receipts,coalesce(sum(p.amount_irr::numeric) FILTER(WHERE p.kind='refund'),0) AS refunds FROM payment_entries p JOIN reservations r ON r.id=p.reservation_id WHERE can_finance AND r.event_id=p_event)
 SELECT jsonb_build_object('event',ev.id,'title',ev.title,'status',ev.status,'as_of',moment,'capacity',ev.capacity,'available',greatest(0,ev.capacity-rs.confirmed_people-rs.held_people),'confirmed_bookings',rs.confirmed_bookings,'held_bookings',rs.held_bookings,'cancelled_bookings',rs.cancelled_bookings,'expired_bookings',rs.expired_bookings,'confirmed_people',rs.confirmed_people,'held_people',rs.held_people,'paid_people',rs.paid_people,'free_people',rs.free_people,'invited_people',rs.invited_people,'admitted_people',rs.admitted_people,'remaining_people',rs.confirmed_people-rs.admitted_people,'absent_people',CASE WHEN ev.status='completed' OR (ev.status IN('scheduled','active') AND ev.ends_at<=moment) THEN rs.confirmed_people-rs.admitted_people ELSE NULL END,'finance',CASE WHEN can_finance THEN jsonb_build_object('sales_irr',sales.sales::text,'receipts_irr',ledger.receipts::text,'refunds_irr',ledger.refunds::text,'net_irr',(ledger.receipts-ledger.refunds)::text) ELSE NULL END) INTO result FROM ev CROSS JOIN rs CROSS JOIN sales CROSS JOIN ledger;
 RETURN result;
END; $$;
REVOKE ALL ON FUNCTION runtime_report_events(uuid),runtime_event_report(uuid,uuid) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION runtime_report_events(uuid),runtime_event_report(uuid,uuid) TO events_runtime;
