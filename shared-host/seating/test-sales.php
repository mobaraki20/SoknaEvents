<?php
declare(strict_types=1);
require __DIR__.'/test-venue.php';
use SoknaEvents\SharedHost\TransactionCore;
$p->exec(file_get_contents(__DIR__.'/allocation-candidate.sql'));
$g=new TransactionCore($p,true,true);$closed=new TransactionCore($p,true);
function sel(string $k,int $n=1):array{return ['place'=>$k,'quantity'=>$n];}
function staff(string $e,array $places,?string $key=null):array{return ['event'=>$e,'first'=>'مهمان','last'=>'آزمون','phone'=>null,'source'=>'in_person','places'=>$places,'quantity'=>array_sum(array_column($places,'quantity')),'key'=>$key??key16()];}
$one='seat:'.id(3);$two='seat:'.id(4);$three='seat:'.id(7);$zone='section:'.id(9);
$v=$g->saveTariff($actor,$a,$event,5,$base,'پایه','100000',true,1,true)['version'];
$v=$g->setOffers($actor,$a,$event,$v,0,0,1,1)['version'];
$v=$g->setDiscountCode($actor,$a,$event,$v,'SEATQA','percent',80,1,$end,false)['version'];
foreach(['schedule','open','publish'] as $action)$v=$g->eventAction($actor,$a,$event,$v,$action)['version'];
check('ordinary installed composition remains closed',$closed->publicDetail('venue-qa')['registration_state']==='unavailable'&&!isset($closed->publicDetail('venue-qa')['seating']));
reject(fn()=>$closed->holdStandard($actor,$a,staff($event,[sel($one)])),'seating sales unavailable','closed staff gate');
$detail=$g->publicDetail('venue-qa');check('public aggregate seating and blocked seat projection',isset($detail['seating']['places'][$one])&&$detail['seating']['places']['seat:'.id(5)]['remaining']===0&&!isset($detail['seating']['reservations']));
$selection=['event'=>$event,'places'=>[sel($one),sel($two)],'quantity'=>2,'code'=>null];$q=$g->quotePublic($selection);check('public quote mixed tariffs cheapest gift',$q['gross_irr']==='700000'&&$q['discount_irr']==='300000'&&$q['amount_irr']==='400000'&&count($q['lines'])===2);
$buyer='+989120000000';$req=$selection+['first'=>'خریدار','last'=>'آزمون','key'=>key16(),'event_version'=>$q['event_version'],'expected_amount_irr'=>$q['amount_irr']];
$bad=$req;$bad['expected_amount_irr']='1';reject(fn()=>$g->holdPublic($buyer,$bad),'quote changed','stale public amount cannot allocate');
$pub=$g->holdPublic($buyer,$req);check('public hold uses quote and same idempotency',same($pub,$g->holdPublic($buyer,$req))&&$pub['amount_irr']==='400000');
check('public lookup authorized by phone and key with labels',count($g->publicReservation($buyer,$pub['reservation_id'],$req['key'])['seats'])===2&&$g->publicReservation('+989120000001',$pub['reservation_id'],$req['key'])===null);
reject(fn()=>$g->holdStandard($actor,$a,staff($event,[sel($one),sel($three)])),'place unavailable','staff cannot overlap public hold');
reject(fn()=>$g->holdStandard($actor,$a,staff($event,[sel($zone,2)])),'capacity insufficient','independent tariff quota enforced');
$manual=$g->holdDiscount($actor,$a,staff($event,[sel($three),sel($zone)]),'fixed',100001,'آزمون');check('manual mixed discount exact',$manual['gross_irr']==='300000'&&$manual['discount_irr']==='100001'&&$manual['amount_irr']==='199999');
$g->confirmManual($actor,$a,['event'=>$event,'reservation'=>$manual['reservation_id'],'amount_irr'=>'199999','method'=>'cash','reference'=>null,'key'=>key16()],$ring->activeCrypto());$ticket=$g->retrieveTicket($actor,$a,$event,$manual['reservation_id'],$ring,null,$r.'/media');check('confirmed staff ticket keeps immutable seat labels',count($ticket['display']['seats'])===2);
$prev=$g->previewQr($actor,$a,$event,$ticket['token']);check('QR preview includes selected places',count($prev['seats'])===2);
$p->prepare('UPDATE reservations SET expires_at=UTC_TIMESTAMP(6)-INTERVAL 1 SECOND WHERE id=?')->execute([$pub['reservation_id']]);
$gift=$g->holdGuest($actor,$a,staff($event,[sel($one)]),'invited','سکنا','آزمون');check('expired ordinary public hold releases seat for invited staff',$gift['amount_irr']==='0');
$p->prepare('UPDATE reservations SET expires_at=UTC_TIMESTAMP(6)-INTERVAL 1 SECOND WHERE id=?')->execute([$gift['reservation_id']]);
$free=$g->holdGuest($actor,$a,staff($event,[sel($one)]),'free',null,'آزمون');check('free seat allocated by shared engine',$free['amount_irr']==='0');
check('confirmed quota excludes further standing places',$g->publicDetail('venue-qa')['seating']['places'][$zone]['remaining']===0);
$report=$g->eventReport($actor,$a,$event);check('historical seating financial totals reconcile with existing ledger report',array_sum(array_map(fn($r)=>(int)$r['sales_irr'],$report['seating']['groups']['section']))===199999&&$report['finance']['sales_irr']==='199999');
require_once __DIR__.'/../payment/PaymentDecision.php';
// Free expired hold above can be replaced only after expiry. This follows the real public intent and reconciler, not a row-state shortcut.
$p->prepare('UPDATE reservations SET expires_at=UTC_TIMESTAMP(6)-INTERVAL 1 SECOND WHERE id=?')->execute([$free['reservation_id']]);
$codeSel=['event'=>$event,'places'=>[sel($one),sel($two)],'quantity'=>2,'code'=>'SEATQA'];$q=$g->quotePublic($codeSel);check('public discount code wins over gift',($q['code_applied']??false)&&$q['amount_irr']==='140000');
$req=$codeSel+['first'=>'خریدار','last'=>'پرداخت','key'=>key16(),'event_version'=>$q['event_version'],'expected_amount_irr'=>$q['amount_irr']];$paid=$g->holdPublic($buyer,$req);$intent=$g->preparePayment($buyer,$paid['reservation_id'],$req['key'],'synthetic');check('payment amount sourced from allocated item total',$intent['amount_irr']==='140000'&&$g->claimPaymentDispatch($intent['intent']));
$g->bindPaymentAuthority($intent['intent'],'synthetic','test-authority');$proof=['intent'=>$intent['intent'],'provider'=>'synthetic','authority'=>'test-authority','outcome'=>'verified','amount_irr'=>'140000','receipt'=>'synthetic-receipt'];$credit=$g->reconcilePayment($intent['intent'],$proof,$ring->activeCrypto());check('online mixed checkout credits exactly once and issues ticket',$credit['state']==='credited'&&same($g->reconcilePayment($intent['intent'],$proof,$ring->activeCrypto()),$credit));
$paidTicket=$g->retrievePublicTicket($buyer,$paid['reservation_id'],$req['key'],$ring,$r.'/media');check('owner ticket shows paid seats',count($paidTicket['display']['seats'])===2);
$p->prepare("UPDATE events SET admission_from=UTC_TIMESTAMP(6)-INTERVAL 1 HOUR,admission_to=UTC_TIMESTAMP(6)+INTERVAL 1 HOUR WHERE id=?")->execute([$event]);$pk=key16();$ad=$g->admitQr($actor,$a,$event,$paidTicket['token'],1,$pk);check('group QR partial admission idempotent',same($ad,$g->admitQr($actor,$a,$event,$paidTicket['token'],1,$pk))&&$g->previewQr($actor,$a,$event,$paidTicket['token'])['remaining']===1);
$g->admitQr($actor,$a,$event,$paidTicket['token'],1,key16());check('group QR completes without over-admission',$g->previewQr($actor,$a,$event,$paidTicket['token'])['status']==='used');
echo "GATED_SEAT_SALES_CORE_PASS\n";
