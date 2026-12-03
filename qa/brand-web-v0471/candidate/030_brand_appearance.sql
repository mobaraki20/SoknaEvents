-- Private synthetic stage only, after 029. Existing profiles/assets remain immutable.
SET search_path=events_core,pg_catalog;
CREATE FUNCTION brand_public_settings(p_org text) RETURNS jsonb
LANGUAGE sql STABLE SECURITY DEFINER SET search_path=pg_catalog,events_core,pg_temp AS $$
 SELECT jsonb_build_object('revision',b.revision,'display_name',b.display_name,'product_name',b.product_name,
 'palette',CASE WHEN b.profile_json#>>'{appearance,palette}' IN('teal','navy','plum','charcoal') THEN b.profile_json#>>'{appearance,palette}' ELSE 'teal' END,
 'phone',CASE WHEN b.profile_json#>>'{appearance,phone}' ~ '^\+?[0-9]{7,15}$' THEN b.profile_json#>>'{appearance,phone}' ELSE '' END,
 'email',CASE WHEN length(b.profile_json#>>'{appearance,email}')<=120 AND b.profile_json#>>'{appearance,email}' ~ '^[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}$' THEN b.profile_json#>>'{appearance,email}' ELSE '' END,
 'logo_id',a.id)
 FROM organizations o JOIN brand_profiles b ON b.id=o.active_brand_profile_id AND b.org_id=o.id
 LEFT JOIN media_assets a ON a.id=b.organizer_logo_id AND a.org_id=o.id AND a.status='ready' AND a.access_class='public_derivative' AND a.mime='image/jpeg' AND a.storage_key=a.id::text||'.jpg' AND a.bytes BETWEEN 1 AND 1048576
 WHERE o.id=p_org
$$;
CREATE FUNCTION runtime_brand_settings_read(p_actor uuid) RETURNS jsonb
LANGUAGE sql STABLE SECURITY DEFINER SET search_path=pg_catalog,events_core,pg_temp AS $$ SELECT brand_public_settings(brand_actor_org(p_actor)) $$;
CREATE FUNCTION runtime_brand_settings_public() RETURNS jsonb
LANGUAGE sql STABLE SECURITY DEFINER SET search_path=pg_catalog,events_core,pg_temp AS $$ SELECT brand_public_settings('installation') $$;
CREATE FUNCTION runtime_brand_logo_file(p_asset uuid) RETURNS jsonb
LANGUAGE sql STABLE SECURITY DEFINER SET search_path=pg_catalog,events_core,pg_temp AS $$
 SELECT jsonb_build_object('key',a.storage_key,'bytes',a.bytes,'sha256',a.sha256) FROM organizations o JOIN brand_profiles b ON b.id=o.active_brand_profile_id AND b.org_id=o.id JOIN media_assets a ON a.id=b.organizer_logo_id AND a.org_id=o.id
 WHERE o.id='installation' AND a.id=p_asset AND a.status='ready' AND a.access_class='public_derivative' AND a.mime='image/jpeg' AND a.storage_key=a.id::text||'.jpg' AND a.bytes BETWEEN 1 AND 1048576
$$;
CREATE FUNCTION runtime_brand_settings_save(p_actor uuid,p_revision integer,p_display text,p_product text,p_palette text,p_phone text,p_email text,p_logo_action text,p_asset uuid,p_bytes bigint,p_sha text,p_width integer,p_height integer) RETURNS jsonb
LANGUAGE plpgsql SECURITY DEFINER SET search_path=pg_catalog,events_core,pg_temp AS $$
DECLARE o text; b brand_profiles%ROWTYPE; bid uuid; next_revision integer; active_id uuid; logo uuid; profile jsonb; before_settings jsonb;
BEGIN
 IF p_revision IS NULL OR p_revision<1 OR p_revision>=2147483647 OR p_display IS NULL OR p_product IS NULL
 OR length(btrim(p_display)) NOT BETWEEN 1 AND 120 OR length(btrim(p_product)) NOT BETWEEN 1 AND 120 OR p_display ~ '[[:cntrl:]]' OR p_product ~ '[[:cntrl:]]'
 OR p_palette IS NULL OR p_palette NOT IN('teal','navy','plum','charcoal') OR p_phone IS NULL OR (p_phone<>'' AND p_phone !~ '^\+?[0-9]{7,15}$')
 OR p_email IS NULL OR length(p_email)>120 OR (p_email<>'' AND p_email !~ '^[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}$')
 OR p_logo_action IS NULL OR p_logo_action NOT IN('keep','remove','replace') THEN RAISE EXCEPTION 'invalid brand' USING ERRCODE='22023'; END IF;
 IF p_logo_action='replace' THEN
  IF p_asset IS NULL OR p_bytes IS NULL OR p_bytes NOT BETWEEN 1 AND 1048576 OR p_sha IS NULL OR p_sha !~ '^[a-f0-9]{64}$' OR p_width IS NULL OR p_width NOT BETWEEN 1 AND 1600 OR p_height IS NULL OR p_height NOT BETWEEN 1 AND 1600 THEN RAISE EXCEPTION 'invalid logo' USING ERRCODE='22023'; END IF;
 ELSIF p_asset IS NOT NULL OR p_bytes IS NOT NULL OR p_sha IS NOT NULL OR p_width IS NOT NULL OR p_height IS NOT NULL THEN RAISE EXCEPTION 'unexpected logo' USING ERRCODE='22023'; END IF;
 o:=brand_actor_org(p_actor);
 SELECT active_brand_profile_id INTO active_id FROM organizations WHERE id=o FOR UPDATE;
 PERFORM brand_actor_org(p_actor);
 SELECT * INTO b FROM brand_profiles WHERE id=active_id AND org_id=o;
 IF NOT FOUND OR b.revision<>p_revision OR jsonb_typeof(b.profile_json)<>'object' THEN RAISE EXCEPTION 'stale profile' USING ERRCODE='23514'; END IF;
 before_settings:=brand_public_settings(o);
 logo:=CASE p_logo_action WHEN 'remove' THEN NULL WHEN 'replace' THEN p_asset ELSE b.organizer_logo_id END;
 -- Preserve all unrelated settings, including any previous appearance keys.
 IF b.profile_json ? 'appearance' AND jsonb_typeof(b.profile_json->'appearance')<>'object' THEN RAISE EXCEPTION 'unsupported appearance' USING ERRCODE='23514'; END IF;
 profile:=jsonb_set(b.profile_json,'{appearance}',coalesce(b.profile_json->'appearance','{}'::jsonb)||jsonb_build_object('palette',p_palette,'phone',p_phone,'email',p_email));
 IF b.display_name=btrim(p_display) AND b.product_name=btrim(p_product) AND logo IS NOT DISTINCT FROM b.organizer_logo_id AND before_settings->>'palette'=p_palette AND before_settings->>'phone'=p_phone AND before_settings->>'email'=p_email THEN RETURN before_settings; END IF;
 IF p_logo_action='replace' THEN INSERT INTO media_assets(id,org_id,storage_key,mime,bytes,sha256,width,height,status,access_class,created_at) VALUES(p_asset,o,p_asset::text||'.jpg','image/jpeg',p_bytes,p_sha,p_width,p_height,'ready','public_derivative',clock_timestamp()); END IF;
 SELECT max(revision)+1 INTO next_revision FROM brand_profiles WHERE org_id=o;
 bid:=gen_random_uuid();
 INSERT INTO brand_profiles(id,org_id,revision,display_name,product_name,organizer_logo_id,product_logo_id,icon_id,profile_json,created_at) VALUES(bid,o,next_revision,btrim(p_display),btrim(p_product),logo,b.product_logo_id,b.icon_id,profile,now());
 UPDATE organizations SET active_brand_profile_id=bid WHERE id=o;
 INSERT INTO audit_events(id,org_id,actor_id,action,entity_type,entity_id,safe_before_json,safe_after_json,request_id,created_at) VALUES(gen_random_uuid(),o,p_actor,'brand.appearance_changed','brand_profile',bid::text,before_settings,brand_public_settings(o),gen_random_uuid()::text,now());
 RETURN brand_public_settings(o);
END $$;
REVOKE ALL ON FUNCTION brand_public_settings(text),runtime_brand_settings_read(uuid),runtime_brand_settings_public(),runtime_brand_logo_file(uuid),runtime_brand_settings_save(uuid,integer,text,text,text,text,text,text,uuid,bigint,text,integer,integer) FROM PUBLIC,events_runtime;
GRANT EXECUTE ON FUNCTION runtime_brand_settings_read(uuid),runtime_brand_settings_public(),runtime_brand_logo_file(uuid),runtime_brand_settings_save(uuid,integer,text,text,text,text,text,text,uuid,bigint,text,integer,integer) TO events_runtime;
RESET search_path;
