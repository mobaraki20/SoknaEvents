-- Manual local operations only; same event-first locking as hold/confirm/admit.
-- No provider refund, no changes to historical ledger rows, no new tables.
CREATE FUNCTION runtime_reservation_adjustment(p_actor uuid,p_event uuid,p_res uuid) RETURNS jsonb
LANGUAGE plpgsql STABLE SECURITY DEFINER SET search_path=pg_catalog,events_core,pg_temp AS $$
DECLARE ev events%ROWTYPE; r reservations%ROWTYPE; can_cancel boolean; can_refund boolean; receipt_count bigint; receipts numeric; refunded numeric; manual boolean; clean boolean; live boolean;
BEGIN
 PERFORM require_event_permission(p_actor,p_event,'reservations.write');
 SELECT * INTO ev FROM events WHERE id=p_event;
 SELECT * INTO r FROM reservations WHERE id=p_res AND event_id=p_event;
 IF NOT FOUND OR NOT EXISTS(SELECT 1 FROM users WHERE id=p_actor AND org_id=ev.org_id AND enabled=1) THEN RAISE EXCEPTION 'forbidden' USING ERRCODE='42501'; END IF;
 SELECT EXISTS(SELECT 1 FROM user_roles ur JOIN role_permissions rp ON rp.role_id=ur.role_id WHERE ur.user_id=p_actor AND rp.permission='reservations.cancel'),EXISTS(SELECT 1 FROM user_roles ur JOIN role_permissions rp ON rp.role_id=ur.role_id WHERE ur.user_id=p_actor AND rp.permission='payments.refund') INTO can_cancel,can_refund;
 clean:=r.admitted_count=0 AND NOT EXISTS(SELECT 1 FROM admissions WHERE reservation_id=r.id) AND NOT EXISTS(SELECT 1 FROM payment_intents WHERE reservation_id=r.id);
 live:=ev.status IN('scheduled','active') AND ev.ends_at>statement_timestamp();
 SELECT count(*) FILTER(WHERE kind='receipt'),coalesce(sum(amount_irr::numeric) FILTER(WHERE kind='receipt'),0),coalesce(sum(amount_irr::numeric) FILTER(WHERE kind='refund'),0),coalesce(bool_and(attempt_id IS NULL AND method IN('cash','card_to_card','pos')),true) INTO receipt_count,receipts,refunded,manual FROM payment_entries WHERE reservation_id=r.id;
 manual:=manual AND receipt_count=1 AND receipts>=refunded AND NOT EXISTS(SELECT 1 FROM refunds f JOIN payment_entries p ON p.id=f.receipt_entry_id WHERE p.reservation_id=r.id AND f.status IN('requested','pending','unknown'));
 RETURN jsonb_build_object('id',r.id,'version',r.version,'first',r.first_name_snapshot,'last',r.last_name_snapshot,'status',r.status,'quantity',r.quantity,
 'can_correct',live AND clean AND r.status='held' AND r.expires_at>statement_timestamp() AND receipt_count=0 AND refunded=0 AND NOT EXISTS(SELECT 1 FROM tickets WHERE reservation_id=r.id),
 'can_cancel',can_cancel AND live AND clean AND r.status IN('held','confirmed'),
 'can_refund',can_refund AND clean AND r.status='cancelled' AND manual AND receipts>refunded,
 'finance',CASE WHEN can_refund THEN jsonb_build_object('received_irr',receipts::text,'refunded_irr',refunded::text,'remaining_irr',(receipts-refunded)::text) ELSE NULL END);
END; $$;
CREATE FUNCTION runtime_adjust_reservation(p_actor uuid,p_event uuid,p_res uuid,p_version integer,p_op text,p_first text,p_last text,p_amount bigint,p_method text,p_reason text,p_key text) RETURNS jsonb
LANGUAGE plpgsql SECURITY DEFINER SET search_path=pg_catalog,events_core,pg_temp AS $$
DECLARE ev events%ROWTYPE; r reservations%ROWTYPE; old idempotency_records%ROWTYPE; info jsonb; receipt payment_entries%ROWTYPE; fingerprint text; entry_id uuid; moment timestamptz; response jsonb; next_version integer;
BEGIN
 IF p_event IS NULL OR p_res IS NULL OR p_version IS NULL OR p_version<1 OR p_version>=2147483647 OR p_op IS NULL OR p_op NOT IN('correct','cancel','refund') OR p_key IS NULL OR p_key !~ '^[a-f0-9]{32}$' OR p_reason IS NULL OR length(btrim(p_reason)) NOT BETWEEN 1 AND 250 THEN RAISE EXCEPTION 'invalid adjustment' USING ERRCODE='22023'; END IF;
 IF (p_op='correct' AND (p_first IS NULL OR p_last IS NULL OR length(btrim(p_first)) NOT BETWEEN 1 AND 80 OR length(btrim(p_last)) NOT BETWEEN 1 AND 80 OR p_amount IS NOT NULL OR p_method IS NOT NULL)) OR (p_op='cancel' AND (p_first IS NOT NULL OR p_last IS NOT NULL OR p_amount IS NOT NULL OR p_method IS NOT NULL)) OR (p_op='refund' AND (p_first IS NOT NULL OR p_last IS NOT NULL OR p_amount IS NULL OR p_amount NOT BETWEEN 1 AND 100000000000000000 OR p_method IS NULL OR p_method NOT IN('cash','card_to_card','pos'))) THEN RAISE EXCEPTION 'invalid adjustment fields' USING ERRCODE='22023'; END IF;
 PERFORM require_event_permission(p_actor,p_event,'reservations.write');
 IF p_op='cancel' THEN PERFORM require_event_permission(p_actor,p_event,'reservations.cancel'); END IF;
 IF p_op='refund' THEN PERFORM require_event_permission(p_actor,p_event,'payments.refund'); END IF;
 SELECT * INTO ev FROM events WHERE id=p_event FOR UPDATE;
 SELECT * INTO r FROM reservations WHERE id=p_res AND event_id=p_event FOR UPDATE;
 IF NOT FOUND OR NOT EXISTS(SELECT 1 FROM users WHERE id=p_actor AND org_id=ev.org_id AND enabled=1) THEN RAISE EXCEPTION 'forbidden' USING ERRCODE='42501'; END IF;
 fingerprint:=encode(sha256(convert_to(jsonb_build_array(p_event,p_res,p_version,p_op,p_first,p_last,p_amount,p_method,p_reason)::text,'UTF8')),'hex');
 INSERT INTO idempotency_records(scope,actor_key,idem_key,request_hash,status,created_at) VALUES('reservation-adjustment',p_actor::text,p_key,fingerprint,'in_progress',clock_timestamp()) ON CONFLICT DO NOTHING;
 SELECT * INTO old FROM idempotency_records WHERE scope='reservation-adjustment' AND actor_key=p_actor::text AND idem_key=p_key FOR UPDATE;
 IF old.request_hash<>fingerprint THEN RAISE EXCEPTION 'idempotency mismatch' USING ERRCODE='23514'; END IF;
 IF old.status='completed' THEN RETURN old.response_safe_json; END IF;
 IF old.status<>'in_progress' OR r.version<>p_version THEN RAISE EXCEPTION 'stale reservation' USING ERRCODE='23514'; END IF;
 info:=runtime_reservation_adjustment(p_actor,p_event,p_res);
 IF NOT coalesce((info->>('can_'||p_op))::boolean,false) THEN RAISE EXCEPTION 'adjustment unavailable' USING ERRCODE='23514'; END IF;
 moment:=clock_timestamp();
 IF p_op='correct' THEN
  UPDATE reservations SET first_name_snapshot=btrim(p_first),last_name_snapshot=btrim(p_last),version=version+1 WHERE id=p_res RETURNING version INTO next_version;
 ELSIF p_op='cancel' THEN
  UPDATE tickets SET status='revoked',revoked_at=moment WHERE reservation_id=p_res AND status='active';
  UPDATE reservations SET status='cancelled',expires_at=NULL,version=version+1 WHERE id=p_res RETURNING version INTO next_version;
 ELSE
  IF p_amount::numeric>(info->'finance'->>'remaining_irr')::numeric THEN RAISE EXCEPTION 'refund exceeds balance' USING ERRCODE='23514'; END IF;
  SELECT * INTO STRICT receipt FROM payment_entries WHERE reservation_id=p_res AND kind='receipt';
  entry_id:=gen_random_uuid();
  INSERT INTO payment_entries(id,reservation_id,kind,amount_irr,method,source_key,actor_id,occurred_at,reason) VALUES(entry_id,p_res,'refund',p_amount,p_method,'manual-refund:'||entry_id::text,p_actor,moment,btrim(p_reason));
  INSERT INTO refunds(id,receipt_entry_id,amount_irr,status,idempotency_key,refund_entry_id,reason) VALUES(gen_random_uuid(),receipt.id,p_amount,'verified','manual-refund:'||entry_id::text,entry_id,btrim(p_reason));
  UPDATE reservations SET version=version+1 WHERE id=p_res RETURNING version INTO next_version;
 END IF;
 response:=jsonb_build_object('id',p_res,'version',next_version,'operation',p_op,'status',CASE WHEN p_op='cancel' THEN 'cancelled' ELSE r.status END);
 INSERT INTO audit_events(id,org_id,actor_id,action,entity_type,entity_id,request_id,reason,safe_before_json,safe_after_json,created_at) VALUES(gen_random_uuid(),ev.org_id,p_actor,'reservation.'||p_op,'reservation',p_res::text,p_key,btrim(p_reason),jsonb_build_object('version',r.version,'status',r.status),response,moment);
 UPDATE idempotency_records SET status='completed',response_safe_json=response WHERE scope='reservation-adjustment' AND actor_key=p_actor::text AND idem_key=p_key;
 RETURN response;
END; $$;
REVOKE ALL ON FUNCTION runtime_reservation_adjustment(uuid,uuid,uuid),runtime_adjust_reservation(uuid,uuid,uuid,integer,text,text,text,bigint,text,text,text) FROM PUBLIC;
GRANT EXECUTE ON FUNCTION runtime_reservation_adjustment(uuid,uuid,uuid),runtime_adjust_reservation(uuid,uuid,uuid,integer,text,text,text,bigint,text,text,text) TO events_runtime;
