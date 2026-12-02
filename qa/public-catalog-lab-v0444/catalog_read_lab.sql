-- LAB ONLY. Read-only catalog detail, independent of hold/quote qualification.
-- Apply as events_owner in disposable QA. No production role grant or migration.
CREATE FUNCTION events_core.catalog_lab_detail(p_slug text) RETURNS jsonb
LANGUAGE sql STABLE SECURITY DEFINER SET search_path=pg_catalog,events_core,pg_temp AS $$
 SELECT jsonb_build_object(
  'id',e.id,'slug',c.slug,'title',e.title,'venue',e.venue,
  'starts_at',e.starts_at,'ends_at',e.ends_at,'summary',c.summary,
  'group_min',e.group_min,'group_percent',e.group_percent,
  'gift_paid',e.gift_paid,'gift_free',e.gift_free,
  'registration_state',CASE
   WHEN e.registration_status='paused' THEN 'paused'
   WHEN e.registration_status<>'open' OR (e.registration_to IS NOT NULL AND e.registration_to<=statement_timestamp()) THEN 'closed'
   WHEN e.registration_from IS NOT NULL AND e.registration_from>statement_timestamp() THEN 'not_open'
   WHEN tt.types='[]'::jsonb THEN 'unavailable'
   ELSE 'open' END,
  'types',tt.types)
 FROM events_core.events e JOIN events_core.event_public_content c ON c.event_id=e.id
 CROSS JOIN LATERAL (
  SELECT coalesce(jsonb_agg(jsonb_build_object('id',t.id,'name',t.name,'price_irr',t.price_irr::text) ORDER BY t.price_irr,t.id),'[]'::jsonb) AS types
  FROM (SELECT id,name,price_irr FROM events_core.ticket_types WHERE event_id=e.id AND enabled=1 ORDER BY price_irr,id LIMIT 101) t
 ) tt
 WHERE p_slug ~ '^[a-z0-9][a-z0-9-]{0,79}$' AND c.slug=p_slug
 AND c.visibility='public' AND c.publish_at<=statement_timestamp()
 AND e.status IN('scheduled','active') AND e.ends_at>statement_timestamp()
 AND jsonb_array_length(tt.types)<=100
$$;
REVOKE ALL ON FUNCTION events_core.catalog_lab_detail(text) FROM PUBLIC,events_runtime;
-- 'open' describes the registration window, NOT actual remaining seats or a guaranteed sale.
