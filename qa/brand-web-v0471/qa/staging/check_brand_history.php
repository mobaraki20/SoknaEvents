<?php
declare(strict_types=1);
$dsn=getenv('SOKNA_PDO_DSN');if(PHP_SAPI!=='cli'||getenv('GITHUB_ACTIONS')!=='true'||getenv('SOKNA_DISPOSABLE_DB')!=='YES'||!preg_match('/^pgsql:host=127\.0\.0\.1;port=[0-9]+;dbname=sokna_events_stage_ci$/D',$dsn))throw new RuntimeException('disposable stage CI only');
$p=new PDO($dsn,'qa','disposable-test-only',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);$p->exec('SET ROLE events_owner; SET search_path=events_core,pg_catalog');
if($p->query('SELECT current_database()')->fetchColumn()!=='sokna_events_stage_ci')throw new RuntimeException('wrong database');
$checks=[];function check(string $n,bool $v):void{global $checks;$checks[]=['name'=>$n,'passed'=>$v];if(!$v)throw new RuntimeException($n);}
try{
 $rows=$p->query('SELECT revision,display_name,organizer_logo_id,profile_json FROM brand_profiles ORDER BY revision')->fetchAll(PDO::FETCH_ASSOC);
 check('exact immutable profile history',count($rows)===3&&$rows[0]['display_name']==='QA'&&$rows[0]['organizer_logo_id']===null&&$rows[1]['display_name']==='مجموعه برند آزمایشی'&&$rows[1]['organizer_logo_id']!==null&&$rows[2]['display_name']===$rows[1]['display_name']&&$rows[2]['organizer_logo_id']===null);
 $old=json_decode($rows[1]['profile_json'],true,16,JSON_THROW_ON_ERROR);$now=json_decode($rows[2]['profile_json'],true,16,JSON_THROW_ON_ERROR);check('previous contacts and palette preserved',($old['appearance']??null)===['email'=>'qa@example.invalid','phone'=>'09000000000','palette'=>'navy']||(($old['appearance']['email']??null)==='qa@example.invalid'&&($old['appearance']['phone']??null)==='09000000000'&&($old['appearance']['palette']??null)==='navy'));
 check('current profile explicitly cleared public contacts',$now['appearance']['phone']===''&&$now['appearance']['email']===''&&$now['appearance']['palette']==='plum');
 $s=$p->prepare("SELECT count(*) FROM media_assets WHERE id=? AND status='ready' AND access_class='public_derivative'");$s->execute([$rows[1]['organizer_logo_id']]);check('historical logo asset retained',(int)$s->fetchColumn()===1);
 check('only changed revisions audited',(int)$p->query("SELECT count(*) FROM audit_events WHERE action='brand.appearance_changed'")->fetchColumn()===2);
 check('runtime lacks direct table mutation rights',!$p->query("SELECT has_table_privilege('events_runtime','events_core.brand_profiles','INSERT,UPDATE,DELETE') OR has_table_privilege('events_runtime','events_core.media_assets','INSERT,UPDATE,DELETE')")->fetchColumn());
}finally{echo json_encode(['scope'=>'owner observation of disposable stage only; immutable DB profile and media metadata','checks'=>$checks,'all_pass'=>count($checks)===6&&!in_array(false,array_column($checks,'passed'),true)],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n";}
