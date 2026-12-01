-- Candidate, dedicated database only. Run as trusted schema owner after 001-004.
-- Provision events_runtime LOGIN externally, NOINHERIT, no admin/DDL privileges.
DO $$ BEGIN
 IF EXISTS(SELECT 1 FROM pg_roles WHERE rolname=current_user AND (rolsuper OR rolcreaterole OR rolcreatedb OR rolbypassrls OR rolreplication)) THEN RAISE EXCEPTION 'nonprivileged schema owner required'; END IF;
 IF NOT EXISTS(SELECT 1 FROM pg_namespace n JOIN pg_roles r ON r.oid=n.nspowner WHERE n.nspname='events_core' AND r.rolname=current_user) THEN RAISE EXCEPTION 'execute as schema owner'; END IF;
 IF current_schema() <> 'events_core' THEN RAISE EXCEPTION 'expected events_core schema'; END IF;
 IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname='events_runtime' AND NOT rolsuper AND NOT rolcreaterole AND NOT rolcreatedb AND NOT rolbypassrls AND NOT rolinherit AND rolcanlogin AND NOT rolreplication) THEN RAISE EXCEPTION 'restricted runtime role required'; END IF;
 IF EXISTS(SELECT 1 FROM pg_auth_members m JOIN pg_roles r ON r.oid=m.member WHERE r.rolname='events_runtime') THEN RAISE EXCEPTION 'runtime must not inherit or assume other roles'; END IF;
 IF EXISTS(SELECT 1 FROM pg_namespace n JOIN pg_roles r ON r.oid=n.nspowner WHERE n.nspname='events_core' AND r.rolname='events_runtime') THEN RAISE EXCEPTION 'runtime must not own schema'; END IF;
END $$;
ALTER DEFAULT PRIVILEGES REVOKE EXECUTE ON FUNCTIONS FROM PUBLIC;
REVOKE ALL ON SCHEMA events_core FROM PUBLIC,events_runtime;
REVOKE ALL ON ALL TABLES IN SCHEMA events_core FROM PUBLIC,events_runtime;
REVOKE ALL ON ALL SEQUENCES IN SCHEMA events_core FROM PUBLIC,events_runtime;
REVOKE ALL ON ALL FUNCTIONS IN SCHEMA events_core FROM PUBLIC,events_runtime;
GRANT USAGE ON SCHEMA events_core TO events_runtime;
-- No direct table writes/reads. The trusted PHP process supplies actor; DB role alone is not user authentication.
CREATE FUNCTION runtime_login_lookup(p_username text) RETURNS TABLE(actor uuid,hash text) LANGUAGE sql SECURITY DEFINER SET search_path=pg_catalog,events_core,pg_temp AS $$
 SELECT id,password_hash FROM events_core.users WHERE username=p_username AND enabled=1
$$;
CREATE FUNCTION runtime_actor_enabled(p_actor uuid) RETURNS boolean LANGUAGE sql SECURITY DEFINER SET search_path=pg_catalog,events_core,pg_temp AS $$
 SELECT EXISTS(SELECT 1 FROM events_core.users WHERE id=p_actor AND enabled=1)
$$;
-- Existing signatures/bodies preserved. Restrict lookup to trusted schema; pg_temp last.
ALTER FUNCTION hold_reservation(UUID,UUID,UUID,TEXT,TEXT,TEXT,TEXT,INTEGER,TEXT,TEXT) SECURITY DEFINER SET search_path=pg_catalog,events_core,pg_temp;
ALTER FUNCTION admit_group(UUID,UUID,UUID,UUID,INTEGER,TEXT,TEXT) SECURITY DEFINER SET search_path=pg_catalog,events_core,pg_temp;
ALTER FUNCTION confirm_manual_reservation(UUID,UUID,UUID,BIGINT,TEXT,TEXT,TEXT,TEXT,TEXT,TEXT) SECURITY DEFINER SET search_path=pg_catalog,events_core,pg_temp;
ALTER FUNCTION expire_event_holds(UUID,UUID,INTEGER) SECURITY DEFINER SET search_path=pg_catalog,events_core,pg_temp;
REVOKE ALL ON ALL FUNCTIONS IN SCHEMA events_core FROM PUBLIC,events_runtime;
GRANT EXECUTE ON FUNCTION runtime_login_lookup(TEXT),runtime_actor_enabled(UUID),hold_reservation(UUID,UUID,UUID,TEXT,TEXT,TEXT,TEXT,INTEGER,TEXT,TEXT),admit_group(UUID,UUID,UUID,UUID,INTEGER,TEXT,TEXT),confirm_manual_reservation(UUID,UUID,UUID,BIGINT,TEXT,TEXT,TEXT,TEXT,TEXT,TEXT),expire_event_holds(UUID,UUID,INTEGER) TO events_runtime;
-- Apply in dedicated DB with public CREATE/TEMP and CONNECT policies separately hardened; no app role provisioning password here.
