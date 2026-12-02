-- LAB ONLY. Not a product migration. No public or staff execution grants.
-- One table; serialized short DB-only operations at current expected event volume.
CREATE TABLE public_otp_lab (
 id uuid PRIMARY KEY,
 phone_tag text NOT NULL CHECK(phone_tag ~ '^[0-9a-f]{64}$'),
 ip_tag text NOT NULL CHECK(ip_tag ~ '^[0-9a-f]{64}$'),
 browser_tag text NOT NULL CHECK(browser_tag ~ '^[0-9a-f]{64}$'),
 verifier text NOT NULL CHECK(verifier ~ '^[0-9a-f]{64}$'),
 issued_at timestamptz NOT NULL,
 expires_at timestamptz NOT NULL CHECK(expires_at=issued_at+interval '3 minutes'),
 invalidated_at timestamptz,
 consumed_at timestamptz,
 failures integer NOT NULL DEFAULT 0 CHECK(failures BETWEEN 0 AND 5),
 last_failure timestamptz,
 CHECK ((failures=0)=(last_failure IS NULL)),
 CHECK (consumed_at IS NULL OR invalidated_at IS NULL)
);
CREATE INDEX public_otp_lab_phone_time ON public_otp_lab(phone_tag,issued_at);
CREATE INDEX public_otp_lab_ip_time ON public_otp_lab(ip_tag,issued_at);
CREATE INDEX public_otp_lab_issued ON public_otp_lab(issued_at);
CREATE FUNCTION otp_lab_issue(p_id uuid,p_phone text,p_ip text,p_browser text,p_verifier text) RETURNS boolean
LANGUAGE plpgsql SECURITY DEFINER SET search_path=events_core,pg_catalog AS $$
DECLARE n timestamptz;
BEGIN
 IF current_setting('transaction_isolation') <> 'read committed' THEN RAISE EXCEPTION 'unsupported otp transaction' USING ERRCODE='23514'; END IF;
 IF p_id IS NULL OR p_phone IS NULL OR p_ip IS NULL OR p_browser IS NULL OR p_verifier IS NULL OR p_phone !~ '^[0-9a-f]{64}$' OR p_ip !~ '^[0-9a-f]{64}$' OR p_browser !~ '^[0-9a-f]{64}$' OR p_verifier !~ '^[0-9a-f]{64}$' THEN RAISE EXCEPTION 'invalid otp input' USING ERRCODE='22023'; END IF;
 PERFORM pg_advisory_xact_lock(724012,20);
 n:=clock_timestamp();
 IF EXISTS(SELECT 1 FROM public_otp_lab WHERE id=p_id)
 OR EXISTS(SELECT 1 FROM public_otp_lab WHERE phone_tag=p_phone AND issued_at>n-interval '60 seconds')
 OR (SELECT count(*) FROM public_otp_lab WHERE phone_tag=p_phone AND issued_at>n-interval '15 minutes')>=3
 OR (SELECT count(*) FROM public_otp_lab WHERE ip_tag=p_ip AND issued_at>n-interval '15 minutes')>=10
 OR (SELECT count(*) FROM public_otp_lab WHERE issued_at>n-interval '1 hour')>=100
 OR (SELECT coalesce(sum(failures),0) FROM public_otp_lab WHERE phone_tag=p_phone AND last_failure>n-interval '15 minutes')>=5
 THEN RETURN false; END IF;
 UPDATE public_otp_lab SET invalidated_at=n WHERE phone_tag=p_phone AND consumed_at IS NULL AND invalidated_at IS NULL;
 INSERT INTO public_otp_lab(id,phone_tag,ip_tag,browser_tag,verifier,issued_at,expires_at) VALUES(p_id,p_phone,p_ip,p_browser,p_verifier,n,n+interval '3 minutes');
 RETURN true;
END; $$;
CREATE FUNCTION otp_lab_consume(p_id uuid,p_phone text,p_browser text,p_verifier text) RETURNS boolean
LANGUAGE plpgsql SECURITY DEFINER SET search_path=events_core,pg_catalog AS $$
DECLARE n timestamptz; c public_otp_lab%ROWTYPE;
BEGIN
 IF current_setting('transaction_isolation') <> 'read committed' THEN RAISE EXCEPTION 'unsupported otp transaction' USING ERRCODE='23514'; END IF;
 PERFORM pg_advisory_xact_lock(724012,20);
 n:=clock_timestamp();
 SELECT * INTO c FROM public_otp_lab WHERE id=p_id;
 IF NOT FOUND OR c.phone_tag IS DISTINCT FROM p_phone OR c.browser_tag IS DISTINCT FROM p_browser OR c.consumed_at IS NOT NULL OR c.invalidated_at IS NOT NULL OR c.expires_at<=n OR p_verifier IS NULL OR p_verifier !~ '^[0-9a-f]{64}$' THEN RETURN false; END IF;
 IF (SELECT coalesce(sum(failures),0) FROM public_otp_lab WHERE phone_tag=p_phone AND last_failure>n-interval '15 minutes')>=5
 OR (SELECT coalesce(sum(failures),0) FROM public_otp_lab WHERE ip_tag=c.ip_tag AND last_failure>n-interval '15 minutes')>=30 THEN RETURN false; END IF;
 IF c.verifier<>p_verifier THEN
  UPDATE public_otp_lab SET failures=failures+1,last_failure=n WHERE id=p_id;
  RETURN false;
 END IF;
 UPDATE public_otp_lab SET consumed_at=n WHERE id=p_id;
 RETURN true;
END; $$;
REVOKE ALL ON TABLE public_otp_lab FROM PUBLIC,events_runtime;
REVOKE ALL ON FUNCTION otp_lab_issue(uuid,text,text,text,text),otp_lab_consume(uuid,text,text,text) FROM PUBLIC,events_runtime;
