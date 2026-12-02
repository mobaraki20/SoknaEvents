-- LAB ONLY. Explicit ownership for future atomic public checkout. No claim/link endpoint.
ALTER TABLE reservations ADD COLUMN public_account_lab_id uuid REFERENCES public_account_lab(id);
CREATE INDEX reservations_public_account_lab_idx ON reservations(public_account_lab_id,id) WHERE public_account_lab_id IS NOT NULL;
CREATE FUNCTION account_lab_tickets(p_token_hash text,p_browser text,p_after uuid,p_limit integer) RETURNS jsonb
LANGUAGE plpgsql STABLE SECURITY DEFINER SET search_path=pg_catalog,events_core,pg_temp AS $$
DECLARE owner_id uuid; result jsonb;
BEGIN
 IF p_limit IS NULL OR p_limit<1 OR p_limit>20 THEN RAISE EXCEPTION 'invalid page' USING ERRCODE='22023'; END IF;
 owner_id:=account_lab_session(p_token_hash,p_browser);
 IF owner_id IS NULL THEN RAISE EXCEPTION 'unavailable' USING ERRCODE='42501'; END IF;
 -- A cursor from a different account must not act as an enumeration oracle.
 IF p_after IS NOT NULL AND NOT EXISTS(SELECT 1 FROM reservations WHERE id=p_after AND public_account_lab_id=owner_id) THEN RAISE EXCEPTION 'unavailable' USING ERRCODE='42501'; END IF;
 WITH page AS (
  SELECT r.id,r.booking_code,r.quantity,
   CASE WHEN r.status='held' AND r.expires_at<=statement_timestamp() THEN 'expired' ELSE r.status END AS status,
   e.status AS event_status,e.title,e.venue,e.starts_at,
   CASE WHEN r.status='confirmed' AND EXISTS(SELECT 1 FROM tickets t WHERE t.reservation_id=r.id AND t.status='active') THEN 'issued'
        WHEN EXISTS(SELECT 1 FROM tickets t WHERE t.reservation_id=r.id AND t.status='revoked') THEN 'revoked' ELSE 'not_issued' END AS ticket_status
  FROM reservations r JOIN events e ON e.id=r.event_id
  WHERE r.public_account_lab_id=owner_id AND (p_after IS NULL OR r.id>p_after) ORDER BY r.id LIMIT p_limit+1
 ), visible AS (SELECT * FROM page ORDER BY id LIMIT p_limit)
 SELECT jsonb_build_object('rows',COALESCE((SELECT jsonb_agg(to_jsonb(v) ORDER BY v.id) FROM visible v),'[]'::jsonb),
  'next',CASE WHEN (SELECT count(*) FROM page)>p_limit THEN (SELECT id FROM visible ORDER BY id DESC LIMIT 1) ELSE NULL END) INTO result;
 RETURN result;
END; $$;
REVOKE ALL ON FUNCTION account_lab_tickets(text,text,uuid,integer) FROM PUBLIC,events_runtime;
-- Fixture grants only; never grant a public role any direct table privileges.
