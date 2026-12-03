-- Read-only staff report candidate. Claim/observe remain private until verified recipient ownership and dispatch qualification.
-- One durable attempt per dispatch claim. Store no phone, OTP, URL, text, secret or raw response.
CREATE TABLE ticket_sms_attempts (
 id uuid PRIMARY KEY,
 event_id uuid NOT NULL,
 reservation_id uuid NOT NULL,
 ticket_id uuid NOT NULL,
 actor_id uuid NOT NULL REFERENCES users(id),
 attempt_no integer NOT NULL CHECK(attempt_no>0),
 resend_of uuid REFERENCES ticket_sms_attempts(id),
 provider text NOT NULL CHECK(provider IN('kavenegar','faraz','melipayamak','smsir')),
 account_revision uuid NOT NULL,
 template_revision integer NOT NULL CHECK(template_revision>0),
 recipient_mask text NOT NULL CHECK(recipient_mask ~ '^09[0-9]{2}\*{5}[0-9]{2}$'),
 state text NOT NULL CHECK(state IN('requesting','accepted','sent','delivered','failed','unknown')),
 message_id text CHECK(message_id ~ '^[1-9][0-9]{0,19}$'),
 provider_code text CHECK(provider_code ~ '^-?[0-9]{1,6}$'),
 created_at timestamptz NOT NULL,
 checked_at timestamptz,
 delivered_at timestamptz,
 review_required boolean NOT NULL DEFAULT false,
 version integer NOT NULL DEFAULT 1 CHECK(version>0),
 FOREIGN KEY(reservation_id,event_id) REFERENCES reservations(id,event_id),
 FOREIGN KEY(ticket_id,reservation_id) REFERENCES tickets(id,reservation_id),
 UNIQUE(ticket_id,attempt_no), UNIQUE(resend_of),
 UNIQUE(provider,account_revision,message_id),
 CHECK((attempt_no=1)=(resend_of IS NULL)),
 CHECK(state NOT IN('accepted','sent','delivered') OR message_id IS NOT NULL),
 CHECK((state='delivered')=(delivered_at IS NOT NULL))
);
CREATE INDEX ticket_sms_attempt_event ON ticket_sms_attempts(event_id,created_at DESC,id DESC);
REVOKE ALL ON ticket_sms_attempts FROM PUBLIC,events_runtime;

-- Trusted process supplies actor, provider/account revision and template. No browser access.
-- Event -> ticket -> attempt; return claim=true ONLY on insert. A replay never authorizes another dispatch.
CREATE FUNCTION runtime_sms_claim(p_actor uuid,p_event uuid,p_res uuid,p_id uuid,p_provider text,p_account uuid,p_template integer,p_resend uuid) RETURNS jsonb
LANGUAGE plpgsql SECURITY DEFINER SET search_path=pg_catalog,events_core,pg_temp AS $$
DECLARE ev events%ROWTYPE; r reservations%ROWTYPE; t tickets%ROWTYPE; old ticket_sms_attempts%ROWTYPE; prev ticket_sms_attempts%ROWTYPE; n integer;
BEGIN
 IF p_actor IS NULL OR p_event IS NULL OR p_res IS NULL OR p_id IS NULL OR p_account IS NULL OR p_template IS NULL OR p_template<1 OR p_provider IS NULL OR p_provider NOT IN('kavenegar','faraz','melipayamak','smsir') THEN RAISE EXCEPTION 'invalid sms claim' USING ERRCODE='22023'; END IF;
 PERFORM require_event_permission(p_actor,p_event,'sms.send');
 PERFORM require_event_permission(p_actor,p_event,'tickets.distribute');
 SELECT * INTO ev FROM events WHERE id=p_event FOR UPDATE;
 SELECT * INTO old FROM ticket_sms_attempts WHERE id=p_id;
 IF FOUND THEN
  IF old.actor_id<>p_actor OR old.event_id<>p_event OR old.reservation_id<>p_res OR old.provider<>p_provider OR old.account_revision<>p_account OR old.template_revision<>p_template OR old.resend_of IS DISTINCT FROM p_resend THEN RAISE EXCEPTION 'sms claim mismatch' USING ERRCODE='23514'; END IF;
  RETURN jsonb_build_object('id',old.id,'claimed',false,'state',old.state,'version',old.version);
 END IF;
 IF ev.status NOT IN('scheduled','active') OR ev.ends_at<=clock_timestamp() THEN RAISE EXCEPTION 'ticket unavailable' USING ERRCODE='23514'; END IF;
 SELECT * INTO r FROM reservations WHERE id=p_res AND event_id=p_event FOR UPDATE;
 IF NOT FOUND OR r.status<>'confirmed' OR r.admitted_count>=r.quantity OR r.phone_snapshot IS NULL OR r.phone_snapshot !~ '^09[0-9]{9}$' THEN RAISE EXCEPTION 'ticket or recipient unavailable' USING ERRCODE='23514'; END IF;
 SELECT * INTO t FROM tickets WHERE reservation_id=r.id AND status='active' FOR UPDATE;
 IF NOT FOUND THEN RAISE EXCEPTION 'ticket unavailable' USING ERRCODE='23514'; END IF;
 SELECT * INTO prev FROM ticket_sms_attempts WHERE ticket_id=t.id ORDER BY attempt_no DESC LIMIT 1 FOR UPDATE;
 IF FOUND THEN
  IF prev.state<>'failed' OR prev.review_required OR p_resend IS DISTINCT FROM prev.id THEN RAISE EXCEPTION 'previous sms unresolved or already sent' USING ERRCODE='23514'; END IF;
  n:=prev.attempt_no+1;
 ELSE
  IF p_resend IS NOT NULL THEN RAISE EXCEPTION 'invalid resend' USING ERRCODE='23514'; END IF;
  n:=1;
 END IF;
 INSERT INTO ticket_sms_attempts(id,event_id,reservation_id,ticket_id,actor_id,attempt_no,resend_of,provider,account_revision,template_revision,recipient_mask,state,created_at)
 VALUES(p_id,p_event,p_res,t.id,p_actor,n,p_resend,p_provider,p_account,p_template,left(r.phone_snapshot,4)||'*****'||right(r.phone_snapshot,2),'requesting',clock_timestamp());
 RETURN jsonb_build_object('id',p_id,'claimed',true,'state','requesting','version',1);
END; $$;

-- Only a trusted service adapter may supply validated observation; no raw vendor input or web route.
-- Exact version prevents late responses overwriting newer observations. Unknown reports preserve known progress.
CREATE FUNCTION runtime_sms_observe(p_actor uuid,p_event uuid,p_id uuid,p_version integer,p_provider text,p_account uuid,p_state text,p_message text,p_code text) RETURNS jsonb
LANGUAGE plpgsql SECURITY DEFINER SET search_path=pg_catalog,events_core,pg_temp AS $$
DECLARE a ticket_sms_attempts%ROWTYPE; next_state text; next_code text; review boolean; moment timestamptz;
BEGIN
 IF p_version IS NULL OR p_version<1 OR p_provider IS NULL OR p_account IS NULL OR p_state IS NULL OR p_state NOT IN('accepted','sent','delivered','failed','unknown') OR (p_message IS NOT NULL AND p_message !~ '^[1-9][0-9]{0,19}$') OR (p_code IS NOT NULL AND p_code !~ '^-?[0-9]{1,6}$') OR (p_state IN('accepted','sent','delivered') AND p_message IS NULL) THEN RAISE EXCEPTION 'invalid sms observation' USING ERRCODE='22023'; END IF;
 PERFORM require_event_permission(p_actor,p_event,'sms.send');
 PERFORM 1 FROM events WHERE id=p_event FOR UPDATE;
 SELECT * INTO a FROM ticket_sms_attempts WHERE id=p_id AND event_id=p_event FOR UPDATE;
 IF NOT FOUND OR a.provider<>p_provider OR a.account_revision<>p_account OR (a.message_id IS NOT NULL AND a.message_id IS DISTINCT FROM p_message) OR (a.state IN('delivered','failed') AND a.message_id IS DISTINCT FROM p_message) THEN RAISE EXCEPTION 'sms receipt mismatch' USING ERRCODE='23514'; END IF;
 IF a.version<>p_version THEN RAISE EXCEPTION 'stale sms observation' USING ERRCODE='23514'; END IF;
 -- A failed/unknown status lookup is NOT a failed delivery; adapter must emit unknown on lookup failure.
 next_state:=p_state; next_code:=p_code; review:=a.review_required; moment:=clock_timestamp();
 IF a.state IN('delivered','failed') THEN
  review:=review OR (p_state IN('delivered','failed') AND p_state<>a.state);next_state:=a.state;next_code:=a.provider_code;
 ELSIF (p_state='unknown' AND a.state IN('accepted','sent')) OR (p_state='accepted' AND a.state='sent') THEN
  next_state:=a.state;next_code:=a.provider_code;
 END IF;
 UPDATE ticket_sms_attempts SET state=next_state,provider_code=next_code,message_id=coalesce(a.message_id,p_message),checked_at=moment,
 delivered_at=CASE WHEN next_state='delivered' THEN coalesce(a.delivered_at,moment) ELSE NULL END,review_required=review,version=version+1 WHERE id=a.id;
 RETURN jsonb_build_object('id',a.id,'state',next_state,'review',review,'version',a.version+1);
END; $$;

-- Report from durable attempts, not audit or ticket material retrieval. Page bounded; no full phone or message ID.
CREATE FUNCTION runtime_sms_report(p_actor uuid,p_event uuid,p_res uuid,p_before timestamptz,p_before_id uuid,p_limit integer) RETURNS jsonb
LANGUAGE plpgsql STABLE SECURITY DEFINER SET search_path=pg_catalog,events_core,pg_temp AS $$
DECLARE result jsonb;
BEGIN
 PERFORM require_event_permission(p_actor,p_event,'sms.read');
 IF p_limit IS NULL OR p_limit NOT BETWEEN 1 AND 100 OR (p_before IS NULL)<>(p_before_id IS NULL) THEN RAISE EXCEPTION 'invalid sms report page' USING ERRCODE='22023'; END IF;
 IF p_res IS NOT NULL AND NOT EXISTS(SELECT 1 FROM reservations WHERE id=p_res AND event_id=p_event) THEN RAISE EXCEPTION 'reservation unavailable' USING ERRCODE='23514'; END IF;
 WITH all_rows AS (SELECT * FROM ticket_sms_attempts WHERE event_id=p_event AND (p_res IS NULL OR reservation_id=p_res)),
 counts AS (SELECT count(*) AS attempts,count(*) FILTER(WHERE state='requesting') AS requesting,count(*) FILTER(WHERE state='accepted') AS accepted,count(*) FILTER(WHERE state='sent') AS sent,count(*) FILTER(WHERE state='delivered') AS delivered,count(*) FILTER(WHERE state='failed') AS failed,count(*) FILTER(WHERE state='unknown') AS unknown,count(DISTINCT ticket_id) FILTER(WHERE state='delivered') AS delivered_tickets,count(*) FILTER(WHERE review_required) AS review FROM all_rows),
 page AS (SELECT id,reservation_id,ticket_id,attempt_no,provider,recipient_mask,state,created_at,checked_at,delivered_at,review_required,resend_of FROM all_rows WHERE p_before IS NULL OR (created_at,id)<(p_before,p_before_id) ORDER BY created_at DESC,id DESC LIMIT p_limit)
 SELECT jsonb_build_object('counts',to_jsonb(counts),'rows',coalesce((SELECT jsonb_agg(to_jsonb(page) ORDER BY created_at DESC,id DESC) FROM page),'[]'::jsonb)) INTO result FROM counts;
 RETURN result || jsonb_build_object('event',p_event,'reservation',p_res,'ticket_state',CASE WHEN p_res IS NULL THEN NULL WHEN EXISTS(SELECT 1 FROM tickets WHERE reservation_id=p_res AND status='active') THEN 'active' WHEN EXISTS(SELECT 1 FROM tickets WHERE reservation_id=p_res AND status='revoked') THEN 'revoked' ELSE 'not_issued' END);
END; $$;
REVOKE ALL ON FUNCTION runtime_sms_claim(uuid,uuid,uuid,uuid,text,uuid,integer,uuid),runtime_sms_observe(uuid,uuid,uuid,integer,text,uuid,text,text,text),runtime_sms_report(uuid,uuid,uuid,timestamptz,uuid,integer) FROM PUBLIC;
-- No runtime write grants. The synthetic QA driver grants/revokes these in its disposable database only.
REVOKE ALL ON FUNCTION runtime_sms_claim(uuid,uuid,uuid,uuid,text,uuid,integer,uuid),runtime_sms_observe(uuid,uuid,uuid,integer,text,uuid,text,text,text) FROM events_runtime;
GRANT EXECUTE ON FUNCTION runtime_sms_report(uuid,uuid,uuid,timestamptz,uuid,integer) TO events_runtime;
