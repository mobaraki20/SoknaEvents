-- LAB ONLY, after 021–023. Never apply to real accounts.
-- No historical account is enrolled implicitly. A second independent high-entropy proof is mandatory.
ALTER TABLE events_core.public_account_lab ADD COLUMN continuity_tag text
 CHECK (continuity_tag ~ '^[0-9a-f]{64}$');
-- Remove the OTP-only entry point entirely in this isolated candidate.
DROP FUNCTION events_core.account_lab_login(uuid,text,text,text,text);
CREATE FUNCTION events_core.account_lab_login(p_id uuid,p_phone text,p_browser text,p_verifier text,p_token_hash text,p_continuity text) RETURNS uuid
LANGUAGE plpgsql SECURITY DEFINER SET search_path=pg_catalog,events_core,pg_temp AS $$
DECLARE n timestamptz; a uuid;
BEGIN
 IF p_token_hash IS NULL OR p_token_hash !~ '^[0-9a-f]{64}$' OR p_continuity IS NULL OR p_continuity !~ '^[0-9a-f]{64}$' THEN RETURN NULL; END IF;
 IF NOT otp_lab_consume(p_id,p_phone,p_browser,p_verifier) THEN RETURN NULL; END IF;
 n:=clock_timestamp();
 INSERT INTO public_account_lab(phone_tag,continuity_tag,created_at,verified_at) VALUES(p_phone,p_continuity,n,n)
 ON CONFLICT(phone_tag) DO UPDATE SET verified_at=n
 WHERE public_account_lab.enabled AND public_account_lab.continuity_tag=excluded.continuity_tag
 RETURNING id INTO a;
 IF a IS NULL THEN RETURN NULL; END IF;
 UPDATE public_session_lab SET revoked_at=n WHERE browser_tag=p_browser AND revoked_at IS NULL;
 INSERT INTO public_session_lab(token_hash,account_id,browser_tag,issued_at,expires_at) VALUES(p_token_hash,a,p_browser,n,n+interval '12 hours');
 RETURN a;
END; $$;
REVOKE ALL ON FUNCTION events_core.account_lab_login(uuid,text,text,text,text,text) FROM PUBLIC,events_runtime;
-- Invalidate old OTP-only sessions; do not attach or re-enroll their accounts via phone alone.
UPDATE events_core.public_session_lab SET revoked_at=clock_timestamp() WHERE revoked_at IS NULL;
