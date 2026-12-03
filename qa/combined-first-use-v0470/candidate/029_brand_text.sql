-- Independent private synthetic stage candidate. No automatic permission assignment.
SET search_path=events_core,pg_catalog;
CREATE FUNCTION brand_actor_org(p_actor uuid) RETURNS text
LANGUAGE plpgsql STABLE SECURITY DEFINER SET search_path=pg_catalog,events_core,pg_temp AS $$
DECLARE o text;
BEGIN
 SELECT u.org_id INTO o FROM users u WHERE u.id=p_actor AND u.enabled=1 AND u.org_id='installation'
 AND EXISTS(SELECT 1 FROM user_roles ur JOIN role_permissions rp ON rp.role_id=ur.role_id WHERE ur.user_id=u.id AND rp.permission='brand.manage');
 IF o IS NULL THEN RAISE EXCEPTION 'forbidden' USING ERRCODE='42501'; END IF;
 RETURN o;
END $$;
CREATE FUNCTION runtime_brand_read(p_actor uuid) RETURNS jsonb
LANGUAGE plpgsql STABLE SECURITY DEFINER SET search_path=pg_catalog,events_core,pg_temp AS $$
DECLARE o text; b brand_profiles%ROWTYPE;
BEGIN
 o:=brand_actor_org(p_actor);
 SELECT bp.* INTO b FROM organizations org JOIN brand_profiles bp ON bp.id=org.active_brand_profile_id AND bp.org_id=org.id WHERE org.id=o;
 IF NOT FOUND THEN RAISE EXCEPTION 'profile unavailable' USING ERRCODE='23514'; END IF;
 RETURN jsonb_build_object('revision',b.revision,'display_name',b.display_name,'product_name',b.product_name);
END $$;
CREATE FUNCTION runtime_brand_save(p_actor uuid,p_revision integer,p_display text,p_product text) RETURNS jsonb
LANGUAGE plpgsql SECURITY DEFINER SET search_path=pg_catalog,events_core,pg_temp AS $$
DECLARE o text; b brand_profiles%ROWTYPE; bid uuid; next_revision integer; active_id uuid;
BEGIN
 IF p_revision IS NULL OR p_revision<1 OR p_revision>=2147483647 OR p_display IS NULL OR p_product IS NULL
 OR length(btrim(p_display)) NOT BETWEEN 1 AND 120 OR length(btrim(p_product)) NOT BETWEEN 1 AND 120
 OR p_display ~ '[[:cntrl:]]' OR p_product ~ '[[:cntrl:]]' THEN RAISE EXCEPTION 'invalid brand' USING ERRCODE='22023'; END IF;
 o:=brand_actor_org(p_actor);
 SELECT active_brand_profile_id INTO active_id FROM organizations WHERE id=o FOR UPDATE;
 PERFORM brand_actor_org(p_actor);
 SELECT * INTO b FROM brand_profiles WHERE id=active_id AND org_id=o;
 IF NOT FOUND OR b.revision<>p_revision THEN RAISE EXCEPTION 'stale profile' USING ERRCODE='23514'; END IF;
 IF b.display_name=btrim(p_display) AND b.product_name=btrim(p_product) THEN RETURN jsonb_build_object('revision',b.revision,'display_name',b.display_name,'product_name',b.product_name); END IF;
 SELECT max(revision)+1 INTO next_revision FROM brand_profiles WHERE org_id=o;
 bid:=gen_random_uuid();
 INSERT INTO brand_profiles(id,org_id,revision,display_name,product_name,organizer_logo_id,product_logo_id,icon_id,profile_json,created_at)
 VALUES(bid,o,next_revision,btrim(p_display),btrim(p_product),b.organizer_logo_id,b.product_logo_id,b.icon_id,b.profile_json,now());
 UPDATE organizations SET active_brand_profile_id=bid WHERE id=o;
 INSERT INTO audit_events(id,org_id,actor_id,action,entity_type,entity_id,safe_before_json,safe_after_json,request_id,created_at)
 VALUES(gen_random_uuid(),o,p_actor,'brand.text_changed','brand_profile',bid::text,jsonb_build_object('revision',b.revision,'display_name',b.display_name,'product_name',b.product_name),jsonb_build_object('revision',next_revision,'display_name',btrim(p_display),'product_name',btrim(p_product)),gen_random_uuid()::text,now());
 RETURN jsonb_build_object('revision',next_revision,'display_name',btrim(p_display),'product_name',btrim(p_product));
END $$;
REVOKE ALL ON FUNCTION brand_actor_org(uuid),runtime_brand_read(uuid),runtime_brand_save(uuid,integer,text,text) FROM PUBLIC,events_runtime;
GRANT EXECUTE ON FUNCTION runtime_brand_read(uuid),runtime_brand_save(uuid,integer,text,text) TO events_runtime;
