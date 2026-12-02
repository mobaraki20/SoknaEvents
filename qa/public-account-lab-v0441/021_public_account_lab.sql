-- LAB ONLY; applies after 020_public_otp_lab.sql. No production or staff grants.
CREATE TABLE public_account_lab (
 id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
 phone_tag text NOT NULL UNIQUE CHECK(phone_tag ~ '^[0-9a-f]{64}$'),
 enabled boolean NOT NULL DEFAULT true,
 created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
 verified_at timestamptz NOT NULL DEFAULT clock_timestamp()
);
CREATE TABLE public_session_lab (
 token_hash text PRIMARY KEY CHECK(token_hash ~ '^[0-9a-f]{64}$'),
 account_id uuid NOT NULL REFERENCES public_account_lab(id),
 browser_tag text NOT NULL CHECK(browser_tag ~ '^[0-9a-f]{64}$'),
 issued_at timestamptz NOT NULL,
 expires_at timestamptz NOT NULL CHECK(expires_at=issued_at+interval '12 hours'),
 revoked_at timestamptz
);
CREATE INDEX public_session_lab_account ON public_session_lab(account_id);
CREATE INDEX public_session_lab_expiry ON public_session_lab(expires_at);
CREATE FUNCTION account_lab_login(p_id uuid,p_phone text,p_browser text,p_verifier text,p_token_hash text) RETURNS uuid
LANGUAGE plpgsql SECURITY DEFINER SET search_path=events_core,pg_catalog AS $$
DECLARE n timestamptz; a uuid;
BEGIN
 IF p_token_hash IS NULL OR p_token_hash !~ '^[0-9a-f]{64}$' THEN RAISE EXCEPTION 'invalid session' USING ERRCODE='22023'; END IF;
 -- Reuse the exact tested OTP consume boundary. Its xact lock remains held until commit.
 IF NOT otp_lab_consume(p_id,p_phone,p_browser,p_verifier) THEN RETURN NULL; END IF;
 n:=clock_timestamp();
 INSERT INTO public_account_lab(phone_tag,created_at,verified_at) VALUES(p_phone,n,n)
 ON CONFLICT(phone_tag) DO UPDATE SET verified_at=n WHERE public_account_lab.enabled
 RETURNING id INTO a;
 IF a IS NULL THEN RETURN NULL; END IF;
 UPDATE public_session_lab SET revoked_at=n WHERE browser_tag=p_browser AND revoked_at IS NULL;
 INSERT INTO public_session_lab(token_hash,account_id,browser_tag,issued_at,expires_at) VALUES(p_token_hash,a,p_browser,n,n+interval '12 hours');
 RETURN a;
END; $$;
CREATE FUNCTION account_lab_session(p_token_hash text,p_browser text) RETURNS uuid
LANGUAGE sql STABLE SECURITY DEFINER SET search_path=events_core,pg_catalog AS $$
 SELECT a.id FROM public_session_lab s JOIN public_account_lab a ON a.id=s.account_id
 WHERE s.token_hash=p_token_hash AND s.browser_tag=p_browser AND s.revoked_at IS NULL AND s.expires_at>statement_timestamp() AND a.enabled
$$;
CREATE FUNCTION account_lab_logout(p_token_hash text,p_browser text) RETURNS boolean
LANGUAGE plpgsql SECURITY DEFINER SET search_path=events_core,pg_catalog AS $$
BEGIN
 UPDATE public_session_lab SET revoked_at=clock_timestamp() WHERE token_hash=p_token_hash AND browser_tag=p_browser AND revoked_at IS NULL;
 RETURN FOUND;
END; $$;
REVOKE ALL ON TABLE public_account_lab,public_session_lab FROM PUBLIC,events_runtime;
REVOKE ALL ON FUNCTION account_lab_login(uuid,text,text,text,text),account_lab_session(text,text),account_lab_logout(text,text) FROM PUBLIC,events_runtime;
