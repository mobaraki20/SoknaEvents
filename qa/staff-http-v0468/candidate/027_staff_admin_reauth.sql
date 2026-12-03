-- Independent private IAM qualification candidate, after 026; never part of 001–019.
SET search_path=events_core,pg_catalog;
CREATE TABLE iam_reauth_window (
 actor uuid PRIMARY KEY REFERENCES users(id),
 opened_at timestamptz NOT NULL,
 attempts integer NOT NULL CHECK(attempts BETWEEN 1 AND 5)
);
REVOKE ALL ON iam_reauth_window FROM PUBLIC,events_runtime;
-- Shared per actor; server clock only; atomic slot acquisition across sessions/workers.
-- Count all actual reauthentication attempts, including success. Never reset on login/logout.
CREATE FUNCTION runtime_iam_reauth_slot(p_actor uuid) RETURNS boolean
LANGUAGE plpgsql SECURITY DEFINER SET search_path=pg_catalog,events_core,pg_temp AS $$
DECLARE t timestamptz; admitted integer;
BEGIN
 PERFORM iam_actor_org(p_actor);
 t:=clock_timestamp();
 INSERT INTO iam_reauth_window AS w(actor,opened_at,attempts) VALUES(p_actor,t,1)
 ON CONFLICT(actor) DO UPDATE SET
  opened_at=CASE WHEN w.opened_at<=t-interval '5 minutes' THEN t ELSE w.opened_at END,
  attempts=CASE WHEN w.opened_at<=t-interval '5 minutes' THEN 1 ELSE w.attempts+1 END
 WHERE w.opened_at<=t-interval '5 minutes' OR w.attempts<5
 RETURNING attempts INTO admitted;
 RETURN admitted IS NOT NULL;
END $$;
REVOKE ALL ON FUNCTION runtime_iam_reauth_slot(uuid) FROM PUBLIC,events_runtime;
GRANT EXECUTE ON FUNCTION runtime_iam_reauth_slot(uuid) TO events_runtime;
