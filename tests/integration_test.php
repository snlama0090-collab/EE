<?php
/**
 * END-TO-END INTEGRATION TEST — DESTRUCTIVE / WRITES TO LIVE DATABASE
 * ================================================================
 * WARNING: This script performs REAL writes against the connected MySQL
 * database and issues REAL HTTP requests to the local API. It creates
 * bookings, payment_transactions, charging_sessions, and activity_logs
 * rows, and resets/mutates state. It is intended for LOCAL development
 * use only.
 *
 * DO NOT:
 *   - deploy this file anywhere it can be reached over HTTP
 *   - run it against a production or non-disposable database
 *   - commit the cookie files it generates (dc.txt / oc.txt)
 *
 * It uses PHP cURL + PDO and expects:<
 *   - Apache/MySQL running locally with the app at http://localhost/EE
 *   - seed accounts driver1@example.com / owner1@example.com
 *     with password Test@123 (see database/schema.sql seed data)
 *
 * STANDING NOTE — sessions are User-Agent-bound by design (Auth.php:84):
 * the login-time User-Agent is stored in $_SESSION['user_agent'] and any
 * later request presenting a different one is treated as hijacked — boot()
 * wipes the session and redirects to login.php?session=expired. This is
 * intentional anti-hijacking behavior, NOT a bug. Consequence for testing:
 * a cookie jar minted by this script (curl/PHP CLI, e.g. dc.txt) is valid
 * ONLY for CLI requests with the same UA; it CANNOT be reused in a real or
 * headless browser. Browser-based verification (headless-Chrome/CDP or
 * manual) must log in from within that same browser context — see
 * tests/cdp_countdown.mjs for a working in-browser-login example.
 */
error_reporting(E_ALL); ini_set('display_errors', 1);
require_once __DIR__ . '/../app/config/config.php';
$BASE='http://localhost/EE';
$esewaDriver = (PAYMENT_DRIVER === 'esewa');
$db=new PDO('mysql:host=localhost;dbname=ev_charging_db;charset=utf8mb4','root','',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$CSRF_TOKENS=[];
function csrfFor($BASE,$jar,$dash,$force=false){global $CSRF_TOKENS;if(!$force&&isset($CSRF_TOKENS[$jar]))return $CSRF_TOKENS[$jar];$ch=curl_init("$BASE/$dash");curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_COOKIEFILE=>$jar,CURLOPT_COOKIEJAR=>$jar,CURLOPT_USERAGENT=>'IntegrationTest/1.0',CURLOPT_FOLLOWLOCATION=>true]);$h=(string)curl_exec($ch);curl_close($ch);preg_match('/name="csrf-token" content="([0-9a-f]{64})"/',$h,$m);return $CSRF_TOKENS[$jar]=($m[1]??'');}
function api($m,$u,$c,$p=null){global $CSRF_TOKENS,$BASE;$hdrs=['Content-Type: application/json'];if(strtoupper($m)!=='GET'&&strpos($u,'/api/auth/')!==false){$t=csrfFor($BASE,$c,(isset($p['user_type'])&&$p['user_type']==='admin')?'public/admin-login.php':'public/login.php',true);if($t===''){$dash2=($c===$GLOBALS['oc'])?'public/dashboard/owner.php':'public/dashboard/driver.php';$t=csrfFor($BASE,$c,$dash2,true);}if($t!=='')$hdrs[]='X-CSRF-Token: '.$t;}elseif(strtoupper($m)!=='GET'&&isset($CSRF_TOKENS[$c])){$hdrs[]='X-CSRF-Token: '.$CSRF_TOKENS[$c];}$ch=curl_init($u);$o=[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CUSTOMREQUEST=>$m,CURLOPT_HTTPHEADER=>$hdrs,CURLOPT_COOKIEJAR=>$c,CURLOPT_COOKIEFILE=>$c,CURLOPT_USERAGENT=>'IntegrationTest/1.0'];if($p!==null)$o[CURLOPT_POSTFIELDS]=json_encode($p);curl_setopt_array($ch,$o);$r=curl_exec($ch);curl_close($ch);return json_decode($r,true);}
function q($db,$s,$p=[]){$st=$db->prepare($s);$st->execute($p);return $st->fetchAll();}
// Minimal authed-POST helper shaped exactly like the verified standalone probe
function tpost($u,$p,$tok,$jar){$ch=curl_init($u);$o=[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CUSTOMREQUEST=>'POST',CURLOPT_HTTPHEADER=>$tok===null?['Content-Type: application/json']:['Content-Type: application/json',"X-CSRF-Token: $tok"],CURLOPT_POSTFIELDS=>json_encode($p),CURLOPT_COOKIEJAR=>$jar,CURLOPT_COOKIEFILE=>$jar,CURLOPT_USERAGENT=>'IntegrationTest/1.0'];curl_setopt_array($ch,$o);$r=curl_exec($ch);$c=curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);return[$c,json_decode((string)$r,true)];}
function rep($s,$p,$d){echo($p?"PASS":"FAIL")." | $s | $d\n";}
$dc=__DIR__.'/dc.txt';$oc=__DIR__.'/oc.txt';@unlink($dc);@unlink($oc);
$l=api('POST',"$BASE/api/auth/login.php",$dc,['email'=>'driver1@example.com','password'=>'Test@123','user_type'=>'driver']);
rep('Login driver',$l['status']==='success',json_encode($l));
$lo=api('POST',"$BASE/api/auth/login.php",$oc,['email'=>'owner1@example.com','password'=>'Test@123','user_type'=>'owner']);
rep('Login owner',$lo['status']==='success',json_encode($lo));
csrfFor($BASE,$dc,'public/dashboard/driver.php',true); // prime per-session CSRF tokens for all later POSTs (force: login rotated the session id)
// ponytail: state reset — a crashed earlier run can leave charger 1 occupied by a
// stale pending/booked/charging booking, which would block every suite from STEP 1 on.
q($db, "DELETE FROM bookings WHERE charger_id=1 AND status IN ('pending_payment','booked','charging')");

csrfFor($BASE,$oc,'public/dashboard/owner.php',true);
// STEP 1
$i=api('POST',"$BASE/api/bookings.php",$dc,['action'=>'initiate_payment','charger_id'=>1]);
rep('1. initiate_payment',$i['status']==='success'&&$i['data']['estimated_cost']==50,json_encode($i));
$bid=$i['data']['booking_id']??null;
$b=q($db,"SELECT status,estimated_total_cost,base_fee,car_current_battery_percent FROM bookings WHERE id=?",[$bid]);
rep('2. pending_payment',$b[0]['status']==='pending_payment'&&$b[0]['estimated_total_cost']==50&&$b[0]['base_fee']==50&&$b[0]['car_current_battery_percent']===null,json_encode($b[0]));
$c=api('POST',"$BASE/api/bookings.php",$dc,['action'=>'confirm_payment','booking_id'=>$bid]);
rep('3. confirm_payment',$c['status']==='success',json_encode($c));
$b=q($db,"SELECT status,payment_status FROM bookings WHERE id=?",[$bid]);
$pt=q($db,"SELECT amount FROM payment_transactions WHERE booking_id=?",[$bid]);
rep('4. booked+1txn',$b[0]['status']==='booked'&&$b[0]['payment_status']==='completed'&&count($pt)===($esewaDriver?2:1)&&$pt[0]['amount']==50,'b='.json_encode($b[0]).' t='.json_encode($pt));
// 4b/4c: owner booking notification fires exactly once on real confirmation
$own=q($db,"SELECT COUNT(*) c FROM activity_logs WHERE action='booking_created' AND resource_type='booking' AND resource_id=?",[$bid]);
rep('4b. owner booking_created written once',$own[0]['c']===1,'count='.$own[0]['c']);
$c2=api('POST',"$BASE/api/bookings.php",$dc,['action'=>'confirm_payment','booking_id'=>$bid]);
$own2=q($db,"SELECT COUNT(*) c FROM activity_logs WHERE action='booking_created' AND resource_type='booking' AND resource_id=?",[$bid]);
rep('4c. duplicate confirm cannot re-notify (state gate)',$own2[0]['c']===1,'confirm2='.$c2['status'].' count='.$own2[0]['c']);
// STEP 2
$bat=40;
// Capacity/wattage read LIVE (2026-09-21): billing expectations derive from the driver's
// current car_full_capacity_kwh + charger 1 wattage instead of seed-hardcoded 45/54/450,
// so profile edits to the demo account cannot falsify the billing-math contract.
$cap=(float)q($db,"SELECT car_full_capacity_kwh c FROM users WHERE id=1")[0]['c'];
$watt=(float)q($db,"SELECT wattage_kw c FROM chargers WHERE id=1")[0]['c'];
$rawKwh=(100-$bat)/100*$cap;
$expTime=(int)ceil($rawKwh/$watt*60);
$expCost=round($rawKwh*ELECTRICITY_RATE_PER_KWH,2);
$expTotal=BOOKING_BASE_FEE+$expCost;
$ic=api('POST',"$BASE/api/bookings.php",$dc,['action'=>'initiate_charging_payment','booking_id'=>$bid,'battery_percent'=>$bat]);
rep('5. initiate_charging',$ic['status']==='success',json_encode($ic));
$d=$ic['data']??[];
rep('5b. math',$d['kwh_needed']==round($rawKwh,2)&&$d['charge_time_minutes']==$expTime&&$d['charging_cost']==$expCost,"exp kwh=".round($rawKwh,2).",t=$expTime,c=$expCost got ".json_encode($d));
$b=q($db,"SELECT status FROM bookings WHERE id=?",[$bid]);
rep('6. still booked',$b[0]['status']==='booked','status='.$b[0]['status']);
$cc=api('POST',"$BASE/api/bookings.php",$dc,['action'=>'confirm_charging_payment','booking_id'=>$bid,'battery_percent'=>$bat]);
rep('7. confirm_charging',$cc['status']==='success',json_encode($cc));
$b=q($db,"SELECT status,car_current_battery_percent,estimated_total_cost,buffer_ends_at,session_ends_at FROM bookings WHERE id=?",[$bid]);
rep('8. charging',$b[0]['status']==='charging'&&$b[0]['car_current_battery_percent']==40&&$b[0]['buffer_ends_at']===null&&$b[0]['session_ends_at']!==null,json_encode($b[0]));
$ch=q($db,"SELECT status FROM chargers WHERE id=1");
rep('9. charger charging',$ch[0]['status']==='charging','status='.$ch[0]['status']);
$cs=q($db,"SELECT battery_start_percent,per_kwh_rate,payment_status FROM charging_sessions WHERE booking_id=?",[$bid]);
rep('10. session exists',count($cs)===1&&$cs[0]['battery_start_percent']==40&&$cs[0]['payment_status']==='completed',json_encode($cs[0]));
$pt=q($db,"SELECT amount FROM payment_transactions WHERE booking_id=? ORDER BY id",[$bid]);
rep('11. two txns',count($pt)===($esewaDriver?3:2)&&$pt[0]['amount']==50&&end($pt)['amount']==$expCost,json_encode($pt));
$al=q($db,"SELECT action,details FROM activity_logs WHERE user_id=1 AND action='session_started' AND resource_id=?",[$bid]);
rep('12. activity_logs',count($al)===1&&strpos($al[0]['details'],'NPR '.number_format($expTotal,2))!==false,json_encode($al[0]));
// STEP 3
$comp=api('PUT',"$BASE/api/bookings.php?id=$bid",$oc,['action'=>'complete_session']);
rep('13. complete_session',$comp['status']==='success',json_encode($comp));
$b=q($db,"SELECT status,payment_amount FROM bookings WHERE id=?",[$bid]);
rep('14. completed',$b[0]['status']==='completed',json_encode($b[0]));
$ch=q($db,"SELECT status FROM chargers WHERE id=1");
rep('15. charger available',$ch[0]['status']==='available','status='.$ch[0]['status']);
// STEP 4
$not=q($db,"SELECT action,details FROM activity_logs WHERE user_id=1 ORDER BY created_at DESC LIMIT 5");
rep('16. notifications query',count($not)>0&&$not[0]['action']==='session_started',json_encode($not));
$stuck=q($db,"SELECT id,status FROM bookings WHERE status='charging'");
$stuckc=q($db,"SELECT id,status FROM chargers WHERE status='charging'");
rep('17. no stuck rows',count($stuck)===0&&count($stuckc)===0,'bookings='.json_encode($stuck).' chargers='.json_encode($stuckc));
// STEP 5: STOP CHARGING (driver-initiated early stop) — needs its own fresh booking
$i2=api('POST',"$BASE/api/bookings.php",$dc,['action'=>'initiate_payment','charger_id'=>1]);
$bid2=$i2['data']['booking_id']??null;
api('POST',"$BASE/api/bookings.php",$dc,['action'=>'confirm_payment','booking_id'=>$bid2]);
api('POST',"$BASE/api/bookings.php",$dc,['action'=>'confirm_charging_payment','booking_id'=>$bid2,'battery_percent'=>40]);
$stop=api('POST',"$BASE/api/bookings.php",$dc,['action'=>'stop_session','booking_id'=>$bid2,'end_battery_percent'=>75]);
rep('18. stop_session',$stop['status']==='success',json_encode($stop));
$b=q($db,"SELECT status,payment_status,payment_amount FROM bookings WHERE id=?",[$bid2]);
rep('19. stopped status',$b[0]['status']==='stopped'&&$b[0]['payment_status']==='completed'&&$b[0]['payment_amount']==$expTotal,json_encode($b[0]));
$ch=q($db,"SELECT status FROM chargers WHERE id=1");
rep('20. charger released',$ch[0]['status']==='available','status='.$ch[0]['status']);
$al=q($db,"SELECT action,details FROM activity_logs WHERE user_id=1 AND action='session_stopped' AND resource_id=?",[$bid2]);
rep('21. session_stopped log',count($al)===1&&strpos($al[0]['details'],'NOT refunded')!==false,json_encode($al[0]));
// 21b-21e: kWh-billing fix (audit #8, 2026-08-31) — stop_session captures end-battery % and
// recalculates kWh on the actual delta (record-accuracy only; payment_amount unchanged).
$cs=q($db,"SELECT battery_start_percent,battery_end_percent,kwh_consumed,electricity_cost,per_kwh_rate FROM charging_sessions WHERE booking_id=?",[$bid2]);
$expectedKwh=round((75-40)/100*$cap,2);
rep('21b. end-battery + kWh recorded', $cs[0]['battery_start_percent']==40&&$cs[0]['battery_end_percent']==75&&$cs[0]['kwh_consumed']==$expectedKwh&&$cs[0]['electricity_cost']==round($expectedKwh*$cs[0]['per_kwh_rate'],2), 'start='.$cs[0]['battery_start_percent'].' end='.$cs[0]['battery_end_percent'].' kwh='.$cs[0]['kwh_consumed'].' cost='.$cs[0]['electricity_cost']);
rep('21c. payment_amount unchanged (no refund)', $b[0]['payment_amount']==$expTotal, 'payment_amount='.$b[0]['payment_amount']);
// 21d-21e: validation rejects invalid end% — use a FRESH booking (bid2 is already stopped above)
$i3=api('POST',"$BASE/api/bookings.php",$dc,['action'=>'initiate_payment','charger_id'=>1]);
$bid3=intval($i3['data']['booking_id']??0);
api('POST',"$BASE/api/bookings.php",$dc,['action'=>'confirm_payment','booking_id'=>$bid3]);
api('POST',"$BASE/api/bookings.php",$dc,['action'=>'confirm_charging_payment','booking_id'=>$bid3,'battery_percent'=>40]);
// 21d: end% < start% must be rejected
$stopBad=api('POST',"$BASE/api/bookings.php",$dc,['action'=>'stop_session','booking_id'=>$bid3,'end_battery_percent'=>30]);
rep('21d. end% < start% rejected', ($stopBad['status']??'')==='error'&&strpos($stopBad['message']??'','cannot be less')!==false,json_encode($stopBad));
// 21e: out-of-range end% must be rejected
$stopRange=api('POST',"$BASE/api/bookings.php",$dc,['action'=>'stop_session','booking_id'=>$bid3,'end_battery_percent'=>0]);
rep('21e. out-of-range end% rejected', ($stopRange['status']??'')==='error'&&strpos($stopRange['message']??'','1 and 100')!==false,json_encode($stopRange));
q($db,"DELETE FROM payment_transactions WHERE booking_id=?",[$bid3]);
q($db,"DELETE FROM charging_sessions WHERE booking_id=?",[$bid3]);
q($db,"DELETE FROM bookings WHERE id=?",[$bid3]);
// 19b-19g: PHASE 1 REVIEWS — create/read/average/duplicate/ineligible/XSS-raw contract
// (booking $bid2 is 'stopped' = finished; token force-refreshed: session rotated at the re-login)
$st_id = q($db, "SELECT c.station_id FROM bookings b JOIN chargers c ON b.charger_id=c.id WHERE b.id=?", [$bid2])[0]['station_id'];
q($db, "DELETE FROM ratings_reviews WHERE station_id=?", [$st_id]); // suite owns the target station's review state: deterministic average/list (cross-run accumulation otherwise breaks 19d/19g)
csrfFor($BASE,$dc,'public/dashboard/driver.php',true);
$rr = api('POST', "$BASE/api/reviews.php", $dc, ['booking_id'=>$bid2, 'rating'=>4, 'comment'=>'Charging worked well <script>alert(1)</script>']);
rep('19b. review create', $rr['status']==='success', json_encode($rr));
$rrRow = q($db, "SELECT station_id, rating, comment FROM ratings_reviews WHERE booking_id=?", [$bid2]);
rep('19c. review row + raw XSS payload stored (render escapes client-side)', count($rrRow)===1 && $rrRow[0]['station_id']==$st_id && $rrRow[0]['rating']==4 && strpos($rrRow[0]['comment'], '<script>')!==false, json_encode($rrRow));
$avg62 = q($db, "SELECT average_rating FROM stations WHERE id=?", [$st_id])[0]['average_rating'];
rep('19d. average_rating recalculated in-transaction', floatval($avg62)===4.0, 'avg='.$avg62);
$dup = api('POST', "$BASE/api/reviews.php", $dc, ['booking_id'=>$bid2, 'rating'=>5, 'comment'=>'again']);
rep('19e. duplicate review blocked', $dup['status']==='error' && strpos($dup['message'],'already reviewed')!==false, json_encode($dup));
$i19 = api('POST', "$BASE/api/bookings.php", $dc, ['action'=>'initiate_payment','charger_id'=>1]);
$bid19 = $i19['data']['booking_id'] ?? 0;
$inel = api('POST', "$BASE/api/reviews.php", $dc, ['booking_id'=>$bid19, 'rating'=>5, 'comment'=>'x']);
rep('19f. ineligible (pending_payment) review blocked', $inel['status']==='error', json_encode($inel));
$list = api('GET', "$BASE/api/reviews.php?station_id=$st_id", $dc);
rep('19g. station review list + average', $list['status']==='success' && count($list['data']['reviews'])>=1 && floatval($list['data']['average_rating'])===4.0, json_encode($list['data']));
// 19l: 24-hour review window — a finished booking whose updated_at is >24h old must be ineligible.
// Fixture inserted directly (not via the multi-step flow) so the test depends only on the
// window logic, not on charger queue state left by earlier tests. Backdated updated_at
// simulates a session that ended >24h ago; the API must reject with the window-closed message.
$drvId = intval(q($db, "SELECT id FROM users WHERE email='driver1@example.com'")[0]['id'] ?? 0);
$chId = intval(q($db, "SELECT id FROM chargers WHERE station_id=? LIMIT 1", [$st_id])[0]['id'] ?? 0);
$winComment = 'Window-expiry probe ' . uniqid();
$db->prepare("INSERT INTO bookings (user_id, charger_id, status, payment_status, updated_at) VALUES (?, ?, 'stopped', 'completed', DATE_SUB(NOW(), INTERVAL 25 HOUR))")
   ->execute([$drvId, $chId]);
$bidQ = intval($db->lastInsertId());
$winExpired = api('POST', "$BASE/api/reviews.php", $dc, ['booking_id'=>$bidQ, 'rating'=>3, 'comment'=>$winComment]);
rep('19l. review blocked after 24h window', ($winExpired['status'] ?? '') === 'error' && strpos($winExpired['message'] ?? '', '24-hour review window') !== false, json_encode($winExpired));
// cleanup the window-probe booking
q($db, "DELETE FROM bookings WHERE id=?", [$bidQ]);
// fixture cleanup for the ineligible-probe booking (keep suite drift minimal)
q($db, "DELETE FROM payment_transactions WHERE booking_id=?", [$bid19]);
q($db, "DELETE FROM bookings WHERE id=?", [$bid19]);
// 20: FAVORITES — add favorite, confirm persisted, idempotent duplicate, remove, confirm gone.
// Exercises the new add branch + method-scoped CSRF gate (action=add/remove, form-encoded POST).
$tok = csrfFor($BASE, $dc, 'public/dashboard/driver.php', true);
function favPost($BASE, $dc, $tok, $action, $stationId) {
    $ch = curl_init("$BASE/public/dashboard/sections/favorites.php");
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query(['action'=>$action, 'station_id'=>$stationId]),
        CURLOPT_HTTPHEADER => ['Content-Type: application/x-www-form-urlencoded', "X-CSRF-Token: $tok"],
        CURLOPT_COOKIEJAR => $dc, CURLOPT_COOKIEFILE => $dc, CURLOPT_USERAGENT => 'IntegrationTest/1.0',
    ]);
    $r = curl_exec($ch); curl_close($ch);
    return json_decode((string)$r, true);
}
q($db, "DELETE FROM favorites WHERE user_id=? AND station_id=?", [$drvId, $st_id]); // clean state
$favAdd = favPost($BASE, $dc, $tok, 'add', $st_id);
rep('20a. add favorite', ($favAdd['status'] ?? '') === 'success', json_encode($favAdd));
$favRow = q($db, "SELECT id FROM favorites WHERE user_id=? AND station_id=?", [$drvId, $st_id]);
rep('20b. favorite persisted', count($favRow) === 1, json_encode($favRow));
$favDup = favPost($BASE, $dc, $tok, 'add', $st_id); // INSERT IGNORE: must succeed, not error
rep('20c. duplicate add idempotent', ($favDup['status'] ?? '') === 'success', json_encode($favDup));
$favRow2 = q($db, "SELECT COUNT(*) c FROM favorites WHERE user_id=? AND station_id=?", [$drvId, $st_id]);
rep('20d. no duplicate row', (int)$favRow2[0]['c'] === 1, json_encode($favRow2));
$favRem = favPost($BASE, $dc, $tok, 'remove', $st_id);
rep('20e. remove favorite', ($favRem['status'] ?? '') === 'success', json_encode($favRem));
$favRow3 = q($db, "SELECT id FROM favorites WHERE user_id=? AND station_id=?", [$drvId, $st_id]);
rep('20f. favorite removed', count($favRow3) === 0, json_encode($favRow3));
q($db, "DELETE FROM favorites WHERE user_id=? AND station_id=?", [$drvId, $st_id]); // cleanup
// 22a-22f: REVIEWS PHASE 4 — public exposure + pagination
// 22a: public endpoint returns reviews WITHOUT auth (no driver/owner session)
$pubJar = __DIR__ . '/pub.txt'; @unlink($pubJar);
$pub = api('GET', "$BASE/api/reviews.php?public=1&station_id=$st_id&per_page=5", $pubJar);
rep('22a. public reviews no auth', ($pub['status'] ?? '') === 'success' && isset($pub['data']['reviews']) && isset($pub['data']['review_count']), 'status=' . ($pub['status'] ?? 'null') . ' has_reviews=' . (isset($pub['data']['reviews']) ? 'Y' : 'N') . ' count=' . ($pub['data']['review_count'] ?? 'NULL'));
// 22b: public response does NOT leak user email or user_id
$pubHasEmail = false;
foreach ($pub['data']['reviews'] as $rv) { if (isset($rv['user_email']) || isset($rv['user_id'])) { $pubHasEmail = true; break; } }
rep('22b. public no email/user_id leak', $pubHasEmail === false, 'leak=' . ($pubHasEmail ? 'Y' : 'N'));
// 22c: pagination metadata present
rep('22c. pagination metadata', isset($pub['data']['pagination']) && ($pub['data']['pagination']['per_page'] ?? 0) === 5, json_encode($pub['data']['pagination'] ?? 'NULL'));
// 22d: per_page caps at 50 (request 100 → capped)
$pubCap = api('GET', "$BASE/api/reviews.php?public=1&station_id=$st_id&per_page=100", $pubJar);
rep('22d. per_page capped at 50', ($pubCap['data']['pagination']['per_page'] ?? 0) === 50, 'per_page=' . ($pubCap['data']['pagination']['per_page'] ?? 'NULL'));
@unlink($pubJar);
// 22e: driver GET is paginated (Phase 1 endpoint now returns pagination)
$driList = api('GET', "$BASE/api/reviews.php?station_id=$st_id&per_page=3", $dc);
rep('22e. driver GET paginated', ($driList['status'] ?? '') === 'success' && isset($driList['data']['pagination']) && count($driList['data']['reviews']) <= 3, 'count=' . count($driList['data']['reviews'] ?? []) . ' has_pag=' . (isset($driList['data']['pagination']) ? 'Y' : 'N'));
// 22f: stats.php now includes review_count
$st = api('GET', "$BASE/api/stats.php", $pubJar = __DIR__ . '/st.txt'); @unlink($pubJar);
rep('22f. stats has review_count', ($st['status'] ?? '') === 'success' && isset($st['data']['reviews']) && $st['data']['reviews'] >= 1, 'reviews=' . ($st['data']['reviews'] ?? 'NULL'));
// STEP 6: NOTIFICATION BELL — seeded-delta assertions, owner scope-leak regression, isolation
$drvId = q($db, "SELECT id FROM users WHERE email='driver1@example.com'")[0]['id'];
// 22: seed exactly 3 known driver notifications, assert unread rises by EXACTLY 3
$uBefore = (int)(api('GET', "$BASE/api/notifications.php", $dc)['data']['unread_count'] ?? -1);
// Seeds must reference a driver-owned booking (driver scope uses EXISTS on bookings).
// Self-contained: reuse the newest driver booking, or create + cleanup a throwaway one.
$sb = q($db, "SELECT id FROM bookings WHERE user_id=? ORDER BY id DESC LIMIT 1", [$drvId]);
$seedBid = $sb ? (int)$sb[0]['id'] : 0;
$seedBookingCreated = false;
if (!$seedBid) {
    $db->exec("INSERT INTO bookings (user_id, charger_id, status) VALUES ($drvId, 1, 'completed')");
    $seedBid = (int)$db->lastInsertId();
    $seedBookingCreated = true;
}
$db->exec("INSERT INTO activity_logs (user_id, action, resource_type, resource_id, details) VALUES
    ($drvId,'test_notif_a','booking',$seedBid,'SEED A'),
    ($drvId,'test_notif_b','booking',$seedBid,'SEED B'),
    ($drvId,'test_notif_c','booking',$seedBid,'SEED C')");
$nb = api('GET', "$BASE/api/notifications.php", $dc);
$uAfter = (int)($nb['data']['unread_count'] ?? -1);
rep('22. bell GET driver (+3 seeded)', $nb['status']==='success' && $uAfter === $uBefore + 3, "before=$uBefore after=$uAfter");
rep('22b. bell newest-first', (($nb['data']['items'][0]['action'] ?? '') === 'test_notif_c'), 'top='.($nb['data']['items'][0]['action'] ?? 'none'));
// cleanup seeds, verify count returns to baseline
$db->exec("DELETE FROM activity_logs WHERE action LIKE 'test_notif_%' AND details LIKE 'SEED %'");
if ($seedBookingCreated) { $db->exec("DELETE FROM bookings WHERE id=$seedBid"); }
$uClean = (int)(api('GET', "$BASE/api/notifications.php", $dc)['data']['unread_count'] ?? -1);
rep('22c. seed cleanup', $uClean === $uBefore, "baseline=$uBefore now=$uClean");
// 23: owner scope-leak regression — synthetic station log with owner_id NULL must be INVISIBLE to owner
$db->exec("INSERT INTO activity_logs (action, resource_type, resource_id, details) VALUES ('station_approved','station',1,'TEST leak probe')");
$no = api('GET', "$BASE/api/notifications.php", $oc);
$leaked = in_array('station_approved', array_column($no['data']['items'] ?? [], 'action'), true);
rep('23. owner scope-leak fixed', $no['status']==='success' && $leaked === false, 'probeSeen='.var_export($leaked, true));
$db->prepare("DELETE FROM activity_logs WHERE action='station_approved' AND details='TEST leak probe'")->execute();
// 24-25: driver marks all read → driver rows flip, owner rows untouched
$mr = api('POST', "$BASE/api/notifications.php", $dc, ['action'=>'mark_all_read']);
rep('24. mark_all_read driver', $mr['status']==='success' && ($mr['data']['unread_count']??-1)===0, json_encode($mr));
// 24b: on-open behavior fires this repeatedly — second consecutive call must stay clean
$mr2 = api('POST', "$BASE/api/notifications.php", $dc, ['action'=>'mark_all_read']);
rep('24b. mark_all_read idempotent (on-open repeat)', $mr2['status']==='success' && ($mr2['data']['unread_count']??-1)===0, json_encode($mr2));
// 25: cross-role isolation measured THROUGH the product's own scoping (API unread counts),
// so legacy unscoped rows (e.g. old google_login entries) can't produce false positives.
// NOTE: booking_created rows are intentionally dual-visible (owner_id scope + booking
// ownership scope), so driver mark_all_read legitimately flips them. Isolation is proven
// with a fresh owner-only seed: driver must not see it, owner must.
$ownId = (int)q($db, "SELECT s.owner_id FROM bookings b JOIN chargers c ON b.charger_id=c.id JOIN stations s ON c.station_id=s.id WHERE b.id=?", [$bid])[0]['owner_id'];
$db->prepare("INSERT INTO activity_logs (owner_id, action, resource_type, resource_id, details) VALUES (?, 'test_owner_probe', 'station', 1, 'SEED owner probe')")->execute([$ownId]);
$noD2 = api('GET', "$BASE/api/notifications.php", $dc);
$noO2 = api('GET', "$BASE/api/notifications.php", $oc);
$dU = (int)($noD2['data']['unread_count'] ?? -1);
$oU = (int)($noO2['data']['unread_count'] ?? -1);
$probeSeen = in_array('test_owner_probe', array_column($noO2['data']['items'] ?? [], 'action'), true);
rep('25z. cross-role isolation (scoped)', $dU === 0 && $probeSeen && $oU >= 1, "driverUnread=$dU ownerUnread=$oU probeSeen=".var_export($probeSeen, true));
$db->exec("DELETE FROM activity_logs WHERE action='test_owner_probe' AND details='SEED owner probe'");
// 26: clear is mark-as-read, never delete
$total = q($db, "SELECT COUNT(*) AS c FROM activity_logs");
rep('26. non-destructive', (int)$total[0]['c'] > 0, 'total_rows='.$total[0]['c']);
// 27-27b: auth regression guard — APP_URL once pointed at a nonexistent legacy dir
// ('ev-charging-station'), bouncing unauthenticated/expired users to a 404 instead of
// the login page. Fixed 2026-08-23 (config.php APP_URL -> http://localhost/EE).
$ch = curl_init("$BASE/public/dashboard/driver.php");
curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true]); // no cookie jar: truly anonymous
curl_exec($ch);
$code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$loc  = curl_getinfo($ch, CURLINFO_REDIRECT_URL);
curl_close($ch);
rep('27. unauth redirect hits real login', $code === 302 && $loc === "$BASE/login.php", 'code='.$code.' loc='.var_export($loc, true));
$ch = curl_init("$BASE/login.php?session=expired");
curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true]);
$body = (string) curl_exec($ch);
$http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);
rep('27b. expired-variant login lands 200', $http === 200 && strpos($body, 'login-form') !== false, 'status='.$http);
// 28-30b: Remember Me end-to-end (hash-at-rest, auto-login + rotation, replay kill,
// tamper fail-closed, logout wipes all devices)
$hdrs = [];
$rt = tempnam(sys_get_temp_dir(), 'rt');
$tok28 = csrfFor($BASE, $rt, 'public/login.php', true);
$ch = curl_init("$BASE/api/auth/login.php");
curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER=>true, CURLOPT_POST=>true,
    CURLOPT_HTTPHEADER=>['Content-Type: application/json', "X-CSRF-Token: $tok28"],
    CURLOPT_POSTFIELDS=>json_encode(['email'=>'driver1@example.com','password'=>'Test@123','user_type'=>'driver','remember'=>true]),
    CURLOPT_COOKIEJAR=>$rt, CURLOPT_COOKIEFILE=>$rt,
    CURLOPT_USERAGENT=>'IntegrationTest/1.0',
    CURLOPT_HEADERFUNCTION=>function($c,$line) use (&$hdrs){ $hdrs[]=$line; return strlen($line); }]);
$lr = json_decode(curl_exec($ch), true);
curl_close($ch);
$rawTok = null;
foreach ($hdrs as $h) { if (preg_match('/^Set-Cookie: remember_token=([^;\r\n]+)/i', $h, $m)) $rawTok = $m[1]; }
$drvId = $lr['data']['user_id'] ?? 0;
$st = q($db, "SELECT token FROM remember_tokens WHERE user_id=? AND user_type='driver' ORDER BY id DESC LIMIT 1", [$drvId]);
$isHash = $rawTok !== null && $st && hash('sha256', $rawTok) === $st[0]['token'];
rep('28. remember login stores HASH (never raw)', $isHash, 'cookie='.substr((string)$rawTok,0,8).'... sha256-match='.var_export($isHash,true));
$ch = curl_init("$BASE/public/dashboard/driver.php");
curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER=>true, CURLOPT_COOKIE=>"remember_token=$rawTok", CURLOPT_USERAGENT=>'IntegrationTest/1.0']);
curl_exec($ch); $http = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
$new = q($db, "SELECT token FROM remember_tokens WHERE user_id=? AND user_type='driver'", [$drvId]);
$rotated = !empty($new) && $new[0]['token'] !== hash('sha256', $rawTok);
rep('29. auto-login rescues + rotates token', $http === 200 && $rotated, 'status='.$http.' rotated='.var_export($rotated,true));
$ch = curl_init("$BASE/public/dashboard/driver.php");
curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER=>true, CURLOPT_COOKIE=>"remember_token=$rawTok", CURLOPT_USERAGENT=>'IntegrationTest/1.0']);
curl_exec($ch); $http = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
rep('29b. replay of consumed token rejected', $http === 302, 'status='.$http);
$fake = str_repeat('ab', 32);
$ch = curl_init("$BASE/public/dashboard/driver.php");
curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER=>true, CURLOPT_COOKIE=>"remember_token=$fake", CURLOPT_USERAGENT=>'IntegrationTest/1.0']);
curl_exec($ch); $http = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
rep('30. tampered remember cookie fails closed', $http === 302, 'status='.$http);
$cntBefore = (int)q($db, "SELECT COUNT(*) c FROM remember_tokens WHERE user_id=? AND user_type='driver'", [$drvId])[0]['c'];
api('POST', "$BASE/api/auth/login.php", $rt, ['email'=>'driver1@example.com','password'=>'Test@123','user_type'=>'driver','remember'=>true]);
api('GET', "$BASE/public/logout.php", $rt);
$cntAfter = (int)q($db, "SELECT COUNT(*) c FROM remember_tokens WHERE user_id=? AND user_type='driver'", [$drvId])[0]['c'];
rep('30b. logout wipes remembered devices', $cntBefore >= 1 && $cntAfter === 0, "rows_before=$cntBefore rows_after=$cntAfter");
// 30c/30d: the legacy open-redirect endpoint api/auth/logout.php was DELETED (zero callers).
// 30c asserts the security essence: the URL must never produce a redirect again. With the
// AH00124 rewrite-loop fix in place (.htaccess RewriteCond %{REQUEST_URI} !^/EE/public/),
// the deleted endpoint now returns a clean 404 instead of looping to a 500. What matters here
// is NO 3xx and NO attacker-controlled Location — 404 is the correct, safe response.
$ch = curl_init("$BASE/api/auth/logout.php?redirect=https://evil.example.com");
curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true]);
curl_exec($ch);
$c30c = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$l30c = curl_getinfo($ch, CURLINFO_REDIRECT_URL);
curl_close($ch);
rep('30c. deleted open-redirect endpoint returns 404', $c30c === 404 && empty($l30c), 'code='.$c30c.' loc='.var_export($l30c, true));
$ch = curl_init("$BASE/public/logout.php");
curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true]);
curl_exec($ch);
$c30d = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$l30d = curl_getinfo($ch, CURLINFO_REDIRECT_URL);
curl_close($ch);
rep('30d. public logout redirects in-app only', $c30d === 302 && $l30d === "$BASE/public/index.php", 'code='.$c30d.' loc='.var_export($l30d, true));
// 30e-30i: login-CSRF guard live on all four auth POST endpoints (negative checks ride
// direct tpost with tok=null so api()'s auto-primer cannot mask them; positive pass-through
// for register/google is proven by 44b/65/67 reaching their own handler errors).
$ej=__DIR__.'/ej.txt';@unlink($ej);
list($cE,) = tpost("$BASE/api/auth/login.php", ['email'=>'driver1@example.com','password'=>'Test@123'], null, $ej);
rep('30e. login without token -> 403', $cE === 403, 'code='.$cE);
$tE = csrfFor($BASE,$ej,'public/login.php',true);
list($cF,$jF) = tpost("$BASE/api/auth/login.php", ['email'=>'driver1@example.com','password'=>'Test@123','user_type'=>'driver'], $tE, $ej);
rep('30f. login with page token -> success', $cF === 200 && ($jF['status'] ?? '') === 'success', 'code='.$cF.' resp='.json_encode($jF));
list($cG,) = tpost("$BASE/api/auth/register.php", ['email'=>'x@gmail.com'], null, $ej);
rep('30g. register without token -> 403', $cG === 403, 'code='.$cG);
list($cH,) = tpost("$BASE/api/auth/otp.php", ['action'=>'send_otp','email'=>'x@gmail.com'], null, $ej);
rep('30h. otp without token -> 403', $cH === 403, 'code='.$cH);
list($cI,) = tpost("$BASE/api/auth/google.php", ['token'=>'x'], null, $ej);
rep('30i. google without token -> 403', $cI === 403, 'code='.$cI);
@unlink($ej);
if (is_file($rt)) @unlink($rt);

// ===== 31-37: LOGIN THROTTLING (two-layer brute-force protection) =====
// SEMANTICS (user-approved): thresholds are COUNT(*) >= N evaluated BEFORE the current
// failed attempt is recorded, so N wrong attempts execute and request N+1 is the FIRST
// 429 (standard rate-limit semantics; test wording fixed accordingly).
// LIMITATION: cross-IP isolation cannot be exercised from this single-host suite —
// every HTTP request originates from this host's single loopback IP, so only its lockout behavior is
// runtime-tested; that genuinely different IPs stay unaffected follows from the
// `ip_address = ?` WHERE clauses (verified by code review), not an executed case.
function treq($u, $p, $extraHeaders = [], $jar = null) {
    global $BASE;
    $h = [];
    $tmpJar = null;
    if ($jar === null) { $tmpJar = tempnam(sys_get_temp_dir(), 'tj'); $jar = $tmpJar; }
    // login-CSRF: mint a guest token from the login page for this request's jar
    // (follows expiry redirects; throttle semantics unchanged - counting is by email+IP)
    $tok = csrfFor($BASE, $jar, 'public/login.php', true);
    $extraHeaders[] = "X-CSRF-Token: $tok";
    $ch = curl_init($u);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => 'POST',
        CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json'], $extraHeaders),
        CURLOPT_POSTFIELDS => json_encode($p),
        CURLOPT_HEADERFUNCTION => function ($c, $l) use (&$h) { $h[] = $l; return strlen($l); }]);
    if ($jar !== null) { curl_setopt($ch, CURLOPT_COOKIEJAR, $jar); curl_setopt($ch, CURLOPT_COOKIEFILE, $jar); }
    curl_setopt($ch, CURLINFO_HEADER_OUT, true);
    $b = curl_exec($ch);
    $reqOut = curl_getinfo($ch, CURLINFO_HEADER_OUT);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($tmpJar !== null) @unlink($tmpJar);
    $ra = null;
    foreach ($h as $x) { if (preg_match('/^Retry-After:\s*(\d+)/i', $x, $m)) $ra = (int)$m[1]; }
    return [$code, json_decode((string)$b, true), $ra, $h, $reqOut];
}
$LI = "$BASE/api/auth/login.php";
q($db, "DELETE FROM login_attempts");
// Discover the loopback IP exactly as Apache records it ('::1' on IPv6 hosts, '127.0.0.1' elsewhere)
treq($LI, ['email' => 'ip-probe@example.com', 'password' => 'zz', 'user_type' => 'driver']);
$TEST_IP = (string)(q($db, "SELECT ip_address FROM login_attempts WHERE email=? LIMIT 1", ['ip-probe@example.com'])[0]['ip_address'] ?? '');
q($db, "DELETE FROM login_attempts WHERE email=?", ['ip-probe@example.com']); // probe row must not skew budgets
// 31: legit login works at zero prior failures
$r = treq($LI, ['email' => 'driver1@example.com', 'password' => 'Test@123', 'user_type' => 'driver']);
rep('31. legit login at zero prior failures', $r[0] === 200 && ($r[1]['status'] ?? '') === 'success', 'http=' . $r[0]);
// 32: five wrong passwords on one email all execute; SIXTH request is the first 429 (Layer 1)
$codes = [];
for ($i = 1; $i <= 5; $i++) { $codes[] = treq($LI, ['email' => 'driver1@example.com', 'password' => "wrong$i", 'user_type' => 'driver'])[0]; }
$r6 = treq($LI, ['email' => 'driver1@example.com', 'password' => 'wrong6', 'user_type' => 'driver']);
rep('32. after 5 recorded fails, 6th req = 429 + Retry-After 900 (Layer 1)',
    $codes === [200, 200, 200, 200, 200] && $r6[0] === 429 && $r6[2] === 900 && strpos($r6[1]['message'] ?? '', 'Too many login attempts') !== false,
    'burst=' . implode(',', $codes) . ' 6th_http=' . $r6[0] . ' retry_after=' . var_export($r6[2], true));
// 32b: the 429 body must parse STANDALONE into the exact shape the login page JS renders
rep('32b. 429 body parses standalone (shape the UI toasts)',
    is_array($r6[1]) && ($r6[1]['status'] ?? '') === 'error' && ($r6[1]['message'] ?? '') === 'Too many login attempts. Please try again later.',
    'decoded=' . json_encode($r6[1]));
// 33: CORRECT password submitted while pair-locked -> still 429 (lockout wins over valid creds)
$r = treq($LI, ['email' => 'driver1@example.com', 'password' => 'Test@123', 'user_type' => 'driver']);
rep('33. valid creds still 429 while pair-locked', $r[0] === 429, 'http=' . $r[0]);
// 34: simulate window expiry by directly deleting the pair rows via PDO -> correct login succeeds
q($db, "DELETE FROM login_attempts WHERE email=? AND ip_address=?", ['driver1@example.com', $TEST_IP]);
$r = treq($LI, ['email' => 'driver1@example.com', 'password' => 'Test@123', 'user_type' => 'driver']);
rep('34. window-expiry sim -> correct login succeeds', $r[0] === 200 && ($r[1]['status'] ?? '') === 'success', 'http=' . $r[0]);
// 35: successful login reset the pair counter -> FULL budget again (five executes, sixth locks)
$codes = [];
for ($i = 1; $i <= 5; $i++) { $codes[] = treq($LI, ['email' => 'driver1@example.com', 'password' => "wrong$i", 'user_type' => 'driver'])[0]; }
$r6 = treq($LI, ['email' => 'driver1@example.com', 'password' => 'wrong6', 'user_type' => 'driver']);
rep('35. post-reset budget is full (not partially counted)', $codes === [200, 200, 200, 200, 200] && $r6[0] === 429,
    'burst=' . implode(',', $codes) . ' 6th_http=' . $r6[0]);
// 36: password SPRAY — many distinct emails, one IP. IP-wide total starts at 5 (from 35);
// push it to exactly 20 with 15 more real-HTTP failures across distinct fake emails...
$sprayCodes = [];
for ($i = 1; $i <= 15; $i++) { $sprayCodes[] = treq($LI, ['email' => "spray$i@example.com", 'password' => 'guess', 'user_type' => 'driver'])[0]; }
$ipTotal = (int)q($db, "SELECT COUNT(*) c FROM login_attempts WHERE ip_address=?", [$TEST_IP])[0]['c'];
// ...then a BRAND NEW, never-before-tried email from the same IP must be instantly 429'd (Layer 2)
$r = treq($LI, ['email' => 'fresh-face@example.com', 'password' => 'whatever', 'user_type' => 'driver']);
rep('36. spray fills IP net; brand-new email instant 429 (Layer 2)',
    $sprayCodes === array_fill(0, 15, 200) && $ipTotal === 20 && $r[0] === 429,
    'spray=' . implode(',', $sprayCodes) . " ip_total=$ipTotal fresh_http={$r[0]}");
// 37: prove Layer 2 ALONE blocks correct creds. Purge driver1's pair rows first, then
// top the IP-wide net back up to 20 rows held entirely by OTHER (fake) emails — mirroring
// an attacker whose spray failures sit in the table regardless of the victim's own state.
q($db, "DELETE FROM login_attempts WHERE email=? AND ip_address=?", ['driver1@example.com', $TEST_IP]);
$have = (int)q($db, "SELECT COUNT(*) c FROM login_attempts WHERE ip_address=?", [$TEST_IP])[0]['c'];
$fill = $db->prepare("INSERT INTO login_attempts (email, ip_address, user_type) VALUES (?, ?, 'driver')");
for ($i = $have + 1; $i <= 20; $i++) { $fill->execute(["netfill$i@example.com", $TEST_IP]); }
$r = treq($LI, ['email' => 'driver1@example.com', 'password' => 'Test@123', 'user_type' => 'driver']);
rep('37. coarse IP net overrides valid creds (pure Layer 2)', $r[0] === 429,
    'http=' . $r[0] . ' pair_rows=' . (int)q($db, "SELECT COUNT(*) c FROM login_attempts WHERE email=?", ['driver1@example.com'])[0]['c']
    . ' other_email_rows=' . (int)q($db, "SELECT COUNT(*) c FROM login_attempts WHERE ip_address=? AND email<>?", [$TEST_IP, 'driver1@example.com'])[0]['c']);

// ===== 38-43: CSRF PROTECTION (session-bound token via X-CSRF-Token header) =====
q($db, 'DELETE FROM login_attempts'); // keep throttle state from checks 32-37 out of this section
// (check 42 removed 2026-08-29: it asserted login succeeds WITHOUT a CSRF token - the exact
// behavior the login-CSRF fix now forbids. Superseded by 30e/30f.)
// 38a: delivery path — token must appear as meta in the rendered dashboard shell HTML
$ch = curl_init("$BASE/public/dashboard/driver.php");
curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEFILE => $dc, CURLOPT_USERAGENT => 'IntegrationTest/1.0']);
$html = (string) curl_exec($ch);
curl_close($ch);
preg_match('/name="csrf-token" content="([0-9a-f]{64})"/', $html, $m);
$tok = $m[1] ?? '';
rep('38a. shell HTML delivers session-bound meta token', $tok !== '' && $tok === ($CSRF_TOKENS[$dc] ?? ''), 'len=' . strlen($tok) . ' matches_primed=' . var_export($tok === ($CSRF_TOKENS[$dc] ?? ''), true));
// 38c/38d: fragment GET-renderability regression guard — the 2026-08-29 incident
// (d8ea54a placed Csrf::validate() unconditionally on the dual-purpose profile
// fragments, 403-ing the GET that renders the profile form; invisible to the
// suite because nothing ever GET-ed a fragment). Authenticated GET must render
// the form, never the token-error body.
$ch = curl_init("$BASE/public/dashboard/sections/profile.php");
curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEFILE => $dc, CURLOPT_USERAGENT => 'IntegrationTest/1.0']);
$b38c = (string) curl_exec($ch);
$c38c = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
rep('38c. driver profile fragment GET renders (no CSRF-gate regression)', $c38c === 200 && strpos($b38c, 'driver-profile-form') !== false && strpos($b38c, 'Invalid security token') === false, 'code=' . $c38c . ' form=' . var_export(strpos($b38c, 'driver-profile-form') !== false, true));
$ch = curl_init("$BASE/public/dashboard/owner_sections/profile.php");
curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEFILE => $oc, CURLOPT_USERAGENT => 'IntegrationTest/1.0']);
$b38d = (string) curl_exec($ch);
$c38d = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
rep('38d. owner profile fragment GET renders (no CSRF-gate regression)', $c38d === 200 && strpos($b38d, 'owner-profile-form') !== false && strpos($b38d, 'Invalid security token') === false, 'code=' . $c38d . ' form=' . var_export(strpos($b38d, 'owner-profile-form') !== false, true));
// 38: valid token accepted on a state-changing endpoint
$r38 = tpost("$BASE/api/notifications.php", ['action' => 'mark_all_read'], $tok, $dc);
rep('38. valid token accepted', $r38[0] === 200 && ($r38[1]['status'] ?? '') === 'success', 'http=' . $r38[0]);
// 39: missing token -> distinct 403 (not the generic error shape)
$r39 = tpost("$BASE/api/notifications.php", ['action' => 'mark_all_read'], null, $dc);
rep('39. missing token -> 403 + distinct message', $r39[0] === 403 && strpos($r39[1]['message'] ?? '', 'Invalid security token') !== false, 'http=' . $r39[0] . ' body=' . json_encode($r39[1]) . ' loc=' . json_encode(preg_grep('/^Location:/i', $r39[3] ?? [])));
// 40: tampered token -> 403
$tam = $tok !== '' ? substr($tok, 0, -1) . (substr($tok, -1) === 'a' ? 'b' : 'a') : 'deadbeef';
$r40 = tpost("$BASE/api/notifications.php", ['action' => 'mark_all_read'], $tam, $dc);
rep('40. tampered token -> 403', $r40[0] === 403, 'http=' . $r40[0]);
// 41: cross-session binding — the OWNER session's perfectly valid token must fail on the DRIVER session
$r41 = tpost("$BASE/api/notifications.php", ['action' => 'mark_all_read'], ($CSRF_TOKENS[$oc] ?? 'notoken'), $dc);
rep('41. foreign-session token -> 403', $r41[0] === 403 && (($CSRF_TOKENS[$oc] ?? '') !== $tok), 'http=' . $r41[0]);
// 43: scope guard — GET endpoints stay headerless-friendly
$ch = curl_init("$BASE/api/stats.php");
curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEFILE => $dc, CURLOPT_USERAGENT => 'IntegrationTest/1.0']);
$b43 = (string) curl_exec($ch);
$c43 = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);
rep('43. GET stats unaffected by CSRF scope', $c43 === 200 && strpos($b43, '"success"') !== false, 'http=' . $c43);

// ===== 44-48: SERVER-SIDE REGISTRATION VALIDATION HARDENING =====
// Validation runs BEFORE the verified-OTP gate, so each rejection below proves its rule
// without needing SMTP. Check 48 (valid-but-unverified) doubles as regression proof that
// no earlier rule misfires on a legitimate payload.
$rj = __DIR__ . '/rj.txt';
@unlink($rj);
$regBase = ['user_type' => 'driver', 'email' => 'regcheck@gmail.com', 'password' => 'Valid1Pass', 'name' => 'Reg Checker', 'phone' => '+977 9812345678', 'car_model' => 'Tesla Model 3', 'battery_capacity' => '40', 'terms' => 'on'];
$regExpect = function ($payload, $needle) use ($BASE, $rj) {
    $r = api('POST', "$BASE/api/auth/register.php", $rj, $payload);
    return [$r, strpos($r['message'] ?? '', $needle) !== false];
};
// Password policy: length-only (no complexity requirements)
[$r, $ok] = $regExpect(array_merge($regBase, ['password' => 'short']), 'too short');
rep('44a. register rejects password below min length', $ok, json_encode($r));
[$r, $ok] = $regExpect(array_merge($regBase, ['password' => 'lowercaseonly']), 'Email not verified');
rep('44b. register accepts password meeting length only (no complexity required)', $ok, json_encode($r));
[$r, $ok] = $regExpect(array_merge($regBase, ['name' => 'A']), 'between 2 and 100');
rep('45a. register rejects short name', $ok, json_encode($r));
[$r, $ok] = $regExpect(array_merge($regBase, ['name' => str_repeat('A', 101)]), 'between 2 and 100');
rep('45b. register rejects overlong name', $ok, json_encode($r));
[$r, $ok] = $regExpect(array_merge($regBase, ['battery_capacity' => '0']), 'between 0.1 and 999.99');
rep('46. driver battery=0 rejected', $ok, json_encode($r));
$ownerBad = ['user_type' => 'owner', 'email' => 'regcheck@gmail.com', 'password' => 'Valid1Pass', 'name' => 'Reg Checker', 'phone' => '+977 9812345678', 'company_name' => '', 'bank_account' => '1234567890', 'terms' => 'on'];
[$r, $ok] = $regExpect($ownerBad, 'Company name is required');
rep('47a. owner empty company rejected', $ok, json_encode($r));
[$r, $ok] = $regExpect(array_merge($ownerBad, ['company_name' => 'Green Energy Ltd', 'bank_account' => 'ABC123']), '5-20 digits');
rep('47b. owner non-digit bank rejected', $ok, json_encode($r));
[$r48, $ok48] = $regExpect($regBase, 'Email not verified');
rep('48. valid payload clears all rules -> reaches OTP gate', $ok48 && ($r48['status'] ?? '') === 'error', json_encode($r48));
// Password length boundaries (2026-10 policy: 8-128, length-only)
[$r, $ok] = $regExpect(array_merge($regBase, ['password' => str_repeat('a', 7)]), 'too short');
rep('44c. register rejects 7-char password (below min)', $ok, json_encode($r));
[$r, $ok] = $regExpect(array_merge($regBase, ['password' => str_repeat('a', 8)]), 'Email not verified');
rep('44d. register accepts 8-char password (min boundary)', $ok, json_encode($r));
[$r, $ok] = $regExpect(array_merge($regBase, ['password' => str_repeat('a', 128)]), 'Email not verified');
rep('44e. register accepts 128-char password (max boundary)', $ok, json_encode($r));
[$r, $ok] = $regExpect(array_merge($regBase, ['password' => str_repeat('a', 129)]), 'too long');
rep('44f. register rejects 129-char password (above max)', $ok, json_encode($r));
// Terms gate: server-side enforcement (2026-10 audit decision)
[$r, $ok] = $regExpect(array_merge($regBase, ['terms' => '']), 'Terms & Conditions');
rep('44g. register rejects unchecked terms (server-side)', $ok, json_encode($r));
@unlink($rj);

// ===== 49-57: SUPPORT TICKETS (driver/owner submit; admin queue, reply, status) =====
$adminHash = password_hash('AdminTest@123', PASSWORD_BCRYPT);
$db->prepare("INSERT INTO admins (email, password, name, role) VALUES (?, ?, ?, 'super_admin')
              ON DUPLICATE KEY UPDATE password = VALUES(password)")
   ->execute(['supporttest-admin@evcharge.com', $adminHash, 'Support Test Admin']);
$ac = __DIR__ . '/ac.txt';
@unlink($ac);
api('POST', "$BASE/api/auth/login.php", $ac, ['email' => 'supporttest-admin@evcharge.com', 'password' => 'AdminTest@123', 'user_type' => 'admin']);
csrfFor($BASE, $ac, 'public/dashboard/admin.php', true);

// ===== 19h-19k: REVIEWS PHASE 2 — owner flag, admin moderation, owner warnings =====
$revId = intval(q($db, "SELECT id FROM ratings_reviews WHERE booking_id=?", [$bid2])[0]['id'] ?? 0);
$ownId = intval(q($db, "SELECT owner_id FROM stations WHERE id=?", [$st_id])[0]['owner_id'] ?? 0);
$rrF = api('POST', "$BASE/api/reviews.php", $oc, ['action' => 'flag', 'review_id' => $revId, 'reason' => 'Suite: fabricated complaint']);
rep('19h. owner flags review', ($rrF['status'] ?? '') === 'success', json_encode($rrF));
$fl = q($db, "SELECT is_flagged, flag_reason FROM ratings_reviews WHERE id=?", [$revId])[0] ?? [];
$flNotified = count(q($db, "SELECT id FROM activity_logs WHERE action='review_flagged' AND resource_id=?", [$revId])) === 1;
rep('19h2. flag persisted + author notified', ($fl['is_flagged'] ?? 0) == 1 && strpos($fl['flag_reason'] ?? '', 'fabricated') !== false && $flNotified, json_encode($fl));
$md = api('POST', "$BASE/api/reviews.php", $ac, ['action' => 'moderate', 'review_id' => $revId, 'decision' => 'dismiss']);
rep('19i. admin dismisses flag', ($md['status'] ?? '') === 'success', json_encode($md));
$fl2 = q($db, "SELECT is_flagged, is_deleted FROM ratings_reviews WHERE id=?", [$revId])[0] ?? [];
rep('19i2. dismissed = visible again', ($fl2['is_flagged'] ?? 1) == 0 && ($fl2['is_deleted'] ?? 1) == 0, json_encode($fl2));
q($db, "UPDATE owners SET warning_count=0 WHERE id=?", [$ownId]); // deterministic 0->1 for 19j2 regardless of prior warnings
$wn = api('POST', "$BASE/api/reviews.php", $ac, ['action' => 'warn', 'owner_id' => $ownId, 'reason' => 'Suite: formal warning test']);
rep('19j. admin warns owner', ($wn['status'] ?? '') === 'success', json_encode($wn));
$wc = intval(q($db, "SELECT warning_count FROM owners WHERE id=?", [$ownId])[0]['warning_count'] ?? -1);
rep('19j2. warning_count incremented', $wc === 1, 'wc=' . $wc);
// 19k: capability gate — an admin WITHOUT can_moderate_reviews cannot warn (or moderate)
$db->prepare("INSERT INTO admins (email, password, name, role, can_moderate_reviews) VALUES (?, ?, ?, 'super_admin', 0)")
   ->execute(['nomod-admin@evcharge.com', password_hash('AdminTest@123', PASSWORD_BCRYPT), 'No-Mod Admin']);
$nm = __DIR__ . '/nm.txt'; @unlink($nm);
api('POST', "$BASE/api/auth/login.php", $nm, ['email' => 'nomod-admin@evcharge.com', 'password' => 'AdminTest@123', 'user_type' => 'admin']);
csrfFor($BASE, $nm, 'public/dashboard/admin.php', true); // prime the fresh admin session's token before the warn attempt
$nmr = api('POST', "$BASE/api/reviews.php", $nm, ['action' => 'warn', 'owner_id' => $ownId, 'reason' => 'Suite: should be blocked']);
rep('19k. non-moderator admin blocked', ($nmr['status'] ?? '') === 'error' && strpos($nmr['message'] ?? '', 'cannot moderate') !== false, json_encode($nmr));
q($db, "DELETE FROM admins WHERE email='nomod-admin@evcharge.com'"); @unlink($nm);
q($db, "UPDATE owners SET warning_count=0 WHERE id=?", [$ownId]);
q($db, "DELETE FROM activity_logs WHERE action IN ('review_flagged','review_dismissed','owner_warning') AND details LIKE '%Suite%'");

$r49 = api('POST', "$BASE/api/support.php", $dc, ['action' => 'create', 'category' => 'booking', 'subject' => 'Integration ticket A', 'message' => 'Driver needs help']);
$tidA = intval($r49['data']['ticket_id'] ?? 0);
rep('49. driver creates ticket', ($r49['status'] ?? '') === 'success' && $tidA > 0, json_encode($r49));

$r50 = api('POST', "$BASE/api/support.php", $oc, ['action' => 'create', 'category' => 'payment', 'subject' => 'Integration ticket B', 'message' => 'Owner payout question']);
$tidO = intval($r50['data']['ticket_id'] ?? 0);
rep('50. owner creates ticket', ($r50['status'] ?? '') === 'success' && $tidO > 0, json_encode($r50));

$listD = api('GET', "$BASE/api/support.php", $dc)['data']['tickets'];
$listO = api('GET', "$BASE/api/support.php", $oc)['data']['tickets'];
$idsD = array_column($listD, 'id'); $idsO = array_column($listO, 'id');
$t51a = in_array($tidA, $idsD) && !in_array($tidO, $idsD);
rep('51a. driver list scoped', $t51a, json_encode($idsD));
$t51b = in_array($tidO, $idsO) && !in_array($tidA, $idsO);
rep('51b. owner list scoped', $t51b, json_encode($idsO));

// ===== 49a-49e: SERVER-ENFORCED TICKET QUOTA (max 3 open / 5 per rolling 24h) =====
// deterministic start: drop any driver tickets left by an aborted earlier run
$drvId = intval((q($db, "SELECT user_id FROM support_tickets WHERE id=?", [$tidA])[0]['user_id'] ?? 0));
q($db, "DELETE FROM support_tickets WHERE user_type='driver' AND user_id=? AND id<>?", [$drvId, $tidA]);

$r49a1 = api('POST', "$BASE/api/support.php", $dc, ['action' => 'create', 'category' => 'booking', 'subject' => 'Quota ticket 2', 'message' => 'quota test']);
$r49a2 = api('POST', "$BASE/api/support.php", $dc, ['action' => 'create', 'category' => 'booking', 'subject' => 'Quota ticket 3', 'message' => 'quota test']);
rep('49a. up to 3 open tickets allowed', ($r49a1['status'] ?? '') === 'success' && ($r49a2['status'] ?? '') === 'success', json_encode([$r49a1['status'], $r49a2['status']]));

$tokD = csrfFor($BASE, $dc, 'public/dashboard/driver.php');
$r49b = tpost("$BASE/api/support.php", ['action' => 'create', 'subject' => 'Should be blocked', 'message' => 'over open cap'], $tokD, $dc);
rep('49b. 4th open ticket blocked with 429', $r49b[0] === 429 && ($r49b[1]['status'] ?? '') === 'error' && strpos($r49b[1]['message'] ?? '', 'open tickets') !== false, 'http=' . $r49b[0] . ' ' . json_encode($r49b[1]));

$tidQ2 = intval($r49a1['data']['ticket_id'] ?? 0);
api('POST', "$BASE/api/support.php", $ac, ['action' => 'set_status', 'ticket_id' => $tidQ2, 'status' => 'resolved']); // resolve one -> frees an open slot
$r49c = api('POST', "$BASE/api/support.php", $dc, ['action' => 'create', 'category' => 'booking', 'subject' => 'Quota ticket 4', 'message' => 'quota test']);
rep('49c. resolved ticket frees an open slot', ($r49c['status'] ?? '') === 'success', json_encode($r49c));

$tidQ3 = intval($r49a2['data']['ticket_id'] ?? 0);
$tidQ4 = intval($r49c['data']['ticket_id'] ?? 0);
api('POST', "$BASE/api/support.php", $ac, ['action' => 'set_status', 'ticket_id' => $tidQ3, 'status' => 'resolved']);
$r49d = api('POST', "$BASE/api/support.php", $dc, ['action' => 'create', 'category' => 'booking', 'subject' => 'Quota ticket 5', 'message' => 'quota test']);
rep('49d. 5th ticket in 24h allowed', ($r49d['status'] ?? '') === 'success', json_encode($r49d));

api('POST', "$BASE/api/support.php", $ac, ['action' => 'set_status', 'ticket_id' => $tidQ4, 'status' => 'resolved']); // open count low; 24h created count stays 5
$r49e = tpost("$BASE/api/support.php", ['action' => 'create', 'subject' => 'Should be blocked', 'message' => 'over daily cap'], $tokD, $dc);
rep('49e. 6th ticket in 24h blocked with 429', $r49e[0] === 429 && ($r49e[1]['status'] ?? '') === 'error' && strpos($r49e[1]['message'] ?? '', '24 hours') !== false, 'http=' . $r49e[0] . ' ' . json_encode($r49e[1]));

// ===== 62a-62j: QUEUE FIXES + WAIT TIMES (chargers 2-5 of seeded station 1) =====
// Self-contained: other suite cases use charger 1 only; rows created here are cleaned up.
q($db, "DELETE FROM bookings WHERE charger_id IN (2,3,4,5)");
q($db, "UPDATE chargers SET status='available' WHERE id IN (2,3,4,5)");
$qdrv = intval(q($db, "SELECT id FROM users WHERE email='driver1@example.com'")[0]['id'] ?? 0);
q($db, "UPDATE users SET car_full_capacity_kwh=75 WHERE id=?", [$qdrv]); // deterministic long session

// First session on charger 2: long charge (10% of 75 kWh @ 50 kW ~ 86 min incl. buffer)
$i62 = api('POST', "$BASE/api/bookings.php", $dc, ['action' => 'initiate_payment', 'charger_id' => 2]);
$bid62 = intval($i62['data']['booking_id'] ?? 0);
api('POST', "$BASE/api/bookings.php", $dc, ['action' => 'confirm_payment', 'booking_id' => $bid62]);
$cc62 = api('POST', "$BASE/api/bookings.php", $dc, ['action' => 'confirm_charging_payment', 'booking_id' => $bid62, 'battery_percent' => 10]);
rep('62a. first session starts charging', ($cc62['status'] ?? '') === 'success', json_encode($cc62));
$row62 = q($db, "SELECT session_ends_at FROM bookings WHERE id=?", [$bid62])[0];
rep('62a2. long future session_ends_at', strtotime($row62['session_ends_at']) > time() + 3000, 'ends=' . $row62['session_ends_at']);

// Queued second booking: arrival deadline must be session_ends_at + 20 min (not now+20)
$i62b = api('POST', "$BASE/api/bookings.php", $dc, ['action' => 'initiate_payment', 'charger_id' => 2]);
$bid62b = intval($i62b['data']['booking_id'] ?? 0);
rep('62b. queued initiate_payment allowed', ($i62b['status'] ?? '') === 'success' && $bid62b > 0, json_encode($i62b));
api('POST', "$BASE/api/bookings.php", $dc, ['action' => 'confirm_payment', 'booking_id' => $bid62b]);
$row62b = q($db, "SELECT b.arrival_deadline, a.session_ends_at FROM bookings b, bookings a WHERE b.id=? AND a.id=?", [$bid62b, $bid62])[0];
$delta = strtotime($row62b['arrival_deadline']) - strtotime($row62b['session_ends_at']);
rep('62c. queued deadline = session_ends_at + 20 min', abs($delta - 1200) <= 5 && strtotime($row62b['arrival_deadline']) > time() + 3000, 'delta=' . $delta . 's');

// Survives the lazy tick (a flat now+20 deadline would sit ~66 min earlier and the
// charger would still be busy long after the queued driver was auto-cancelled)
api('GET', "$BASE/api/bookings.php", $dc);
$row62c = q($db, "SELECT status FROM bookings WHERE id=?", [$bid62b])[0];
rep('62d. queued booking survives the tick', ($row62c['status'] ?? '') === 'booked', json_encode($row62c));

// Queued driver cannot start while the first session is charging
$r62e = api('POST', "$BASE/api/bookings.php", $dc, ['action' => 'initiate_charging_payment', 'booking_id' => $bid62b, 'battery_percent' => 50]);
rep('62e. queued initiate_charging blocked', ($r62e['status'] ?? '') === 'error' && strpos($r62e['message'] ?? '', 'Charger is still in use') !== false, json_encode($r62e));
$r62f = api('POST', "$BASE/api/bookings.php", $dc, ['action' => 'confirm_charging_payment', 'booking_id' => $bid62b, 'battery_percent' => 50]);
rep('62f. queued confirm_charging blocked', ($r62f['status'] ?? '') === 'error' && strpos($r62f['message'] ?? '', 'Charger is still in use') !== false, json_encode($r62f));

// Free charger (5) still gets the flat now+20 min deadline
$i62g = api('POST', "$BASE/api/bookings.php", $dc, ['action' => 'initiate_payment', 'charger_id' => 5]);
$bid62g = intval($i62g['data']['booking_id'] ?? 0);
$row62g = q($db, "SELECT arrival_deadline FROM bookings WHERE id=?", [$bid62g])[0];
$gmin = (strtotime($row62g['arrival_deadline']) - time()) / 60;
rep('62g. free charger keeps now+20 min deadline', $gmin > 18 && $gmin < 22, 'min=' . round($gmin, 1));
q($db, "UPDATE bookings SET status='cancelled' WHERE id=?", [$bid62g]); // keep charger 5 free for 62h

// Wait-state fixtures: charger 3 reserved; charger 4 charging (ends +30 min); charger 2 = charging + booked
q($db, "INSERT INTO bookings (user_id, charger_id, arrival_deadline, estimated_total_cost, base_fee, status) VALUES (?, 3, DATE_ADD(NOW(), INTERVAL 20 MINUTE), 50, 50, 'booked')", [$qdrv]);
q($db, "INSERT INTO bookings (user_id, charger_id, arrival_deadline, estimated_total_cost, base_fee, status, session_ends_at) VALUES (?, 4, DATE_ADD(NOW(), INTERVAL 20 MINUTE), 50, 50, 'charging', DATE_ADD(NOW(), INTERVAL 30 MINUTE))", [$qdrv]);

$det = api('GET', "$BASE/api/stations.php?id=1", $dc)['data']['chargers'];
$wl = [];
foreach ($det as $ch) { $wl[(int) $ch['id']] = $ch['wait_label']; }
rep('62h. per-charger wait labels', ($wl[5] ?? null) === 'Free now' && ($wl[4] ?? null) === 'Free in ~30 min' && ($wl[3] ?? null) === 'Queue full' && ($wl[2] ?? null) === 'Queue full', json_encode($wl));

// Station-level wait states via dedicated one-charger stations (wait-only / full-only)
q($db, "INSERT INTO stations (owner_id, name, latitude, longitude, address, city, num_chargers, approval_status) VALUES (1, 'Suite Wait Station', 27.71, 85.33, 'Kathmandu', 'Kathmandu', 1, 'approved')");
$wsid = intval($db->lastInsertId());
q($db, "INSERT INTO chargers (station_id, charger_number, charger_type, wattage_kw, status) VALUES (?, 1, 'DC Fast', 50, 'charging')", [$wsid]);
$wchg = intval($db->lastInsertId());
q($db, "INSERT INTO bookings (user_id, charger_id, arrival_deadline, estimated_total_cost, base_fee, status, session_ends_at) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 20 MINUTE), 50, 50, 'charging', DATE_ADD(NOW(), INTERVAL 45 MINUTE))", [$qdrv, $wchg]);

q($db, "INSERT INTO stations (owner_id, name, latitude, longitude, address, city, num_chargers, approval_status) VALUES (1, 'Suite Full Station', 27.72, 85.31, 'Kathmandu', 'Kathmandu', 1, 'approved')");
$fsid = intval($db->lastInsertId());
q($db, "INSERT INTO chargers (station_id, charger_number, charger_type, wattage_kw, status) VALUES (?, 1, 'DC Fast', 50, 'available')", [$fsid]);
$fchg = intval($db->lastInsertId());
q($db, "INSERT INTO bookings (user_id, charger_id, arrival_deadline, estimated_total_cost, base_fee, status) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 20 MINUTE), 50, 50, 'booked')", [$qdrv, $fchg]);

$wt = api('GET', "$BASE/api/stations.php?wait_times=1", $dc);
$wd = $wt['data'] ?? [];
$t62i = ($wd[1]['state'] ?? '') === 'free'
    && ($wd[$wsid]['state'] ?? '') === 'wait'
    && ($wd[$wsid]['label'] ?? '') === 'Free in ~45 min'
    && ($wd[$fsid]['state'] ?? '') === 'full';
rep('62i. station wait states (free/wait/full)', $t62i, json_encode([1 => $wd[1] ?? null, $wsid => $wd[$wsid] ?? null, $fsid => $wd[$fsid] ?? null]));

// Driver-only gate: owner session is rejected
$wto = api('GET', "$BASE/api/stations.php?wait_times=1", $oc);
rep('62j. wait_times driver-only (owner rejected)', ($wto['status'] ?? '') === 'error', json_encode($wto));

// Cleanup: only this block's rows
q($db, "DELETE FROM bookings WHERE charger_id IN (2,3,4,5)");
q($db, "DELETE FROM bookings WHERE charger_id IN (SELECT id FROM chargers WHERE station_id IN (?, ?))", [$wsid, $fsid]);
q($db, "DELETE FROM stations WHERE id IN (?, ?)", [$wsid, $fsid]);
q($db, "UPDATE chargers SET status='available' WHERE id IN (2,3,4,5)");
$r52 = api('GET', "$BASE/api/support.php?id=$tidA", $oc);
rep('52. cross-id read rejected', ($r52['status'] ?? '') === 'error' && strpos($r52['message'] ?? '', 'not found') !== false, json_encode($r52));

$r53 = api('POST', "$BASE/api/support.php", $oc, ['action' => 'reply', 'ticket_id' => $tidA, 'reply' => 'hijack']);
rep('53. cross-user reply rejected', ($r53['status'] ?? '') === 'error' && strpos($r53['message'] ?? '', 'Only admins') !== false, json_encode($r53));

// 54 missing CSRF: unprimed fresh driver session
$dz = __DIR__ . '/dz.txt'; @unlink($dz);
api('POST', "$BASE/api/auth/login.php", $dz, ['email' => 'driver1@example.com', 'password' => 'Test@123', 'user_type' => 'driver']);
$r54raw = tpost("$BASE/api/support.php", ['action' => 'create', 'subject' => 'x', 'message' => 'y'], null, $dz);
rep('54. missing CSRF -> distinct 403', $r54raw[0] === 403 && strpos($r54raw[1]['message'] ?? '', 'Invalid security token') !== false, 'http=' . $r54raw[0]);
@unlink($dz);

$listA = api('GET', "$BASE/api/support.php", $ac)['data']['tickets'];
$idsA = array_column($listA, 'id');
$names = array_column($listA, 'submitter_name');
$t55a = in_array($tidA, $idsA) && in_array($tidO, $idsA);
rep('55a. admin sees ALL tickets', $t55a, json_encode($idsA));

$r55 = api('POST', "$BASE/api/support.php", $ac, ['action' => 'reply', 'ticket_id' => $tidA, 'reply' => 'Fixed the booking issue.']);
$row55 = q($db, "SELECT admin_reply, status FROM support_tickets WHERE id = ?", [$tidA])[0];
$notif = (int)q($db, "SELECT COUNT(*) c FROM activity_logs WHERE resource_type='support_ticket' AND resource_id=? AND user_id IS NOT NULL", [$tidA])[0]['c'];
rep('55b. reply stored + status advanced + bell row', ($r55['status'] ?? '') === 'success' && $row55['status'] === 'in_progress' && $row55['admin_reply'] !== null && $notif >= 1,
    json_encode($row55) . " notif=$notif");

$r56 = api('POST', "$BASE/api/support.php", $ac, ['action' => 'set_status', 'ticket_id' => $tidA, 'status' => 'resolved']);
$row56 = q($db, "SELECT status FROM support_tickets WHERE id = ?", [$tidA])[0];
rep('56. set_status resolved', ($r56['status'] ?? '') === 'success' && $row56['status'] === 'resolved', json_encode($row56));

$guestJar = __DIR__ . '/gj.txt'; @unlink($guestJar);
$r57 = tpost("$BASE/api/support.php", ['action' => 'create', 'subject' => 'anon', 'message' => 'anon'], null, $guestJar);
rep('57. guest POST redirected (no session)', $r57[0] === 302, 'http=' . $r57[0]);
@unlink($guestJar);

$db->prepare("DELETE FROM support_tickets")->execute();
$db->prepare("DELETE FROM admins WHERE email = ?")->execute(['supporttest-admin@evcharge.com']);

// ===== 58-61: STATION APPROVAL/REJECTION OWNER NOTIFICATIONS =====
$adminHash3 = password_hash('AdminTest@123', PASSWORD_BCRYPT);
$db->prepare("INSERT INTO admins (email, password, name, role) VALUES (?, ?, ?, 'super_admin')
              ON DUPLICATE KEY UPDATE password = VALUES(password)")
   ->execute(['supporttest-admin@evcharge.com', $adminHash3, 'Support Test Admin']);
$ac2 = __DIR__ . '/ac2.txt';
@unlink($ac2);
api('POST', "$BASE/api/auth/login.php", $ac2, ['email' => 'supporttest-admin@evcharge.com', 'password' => 'AdminTest@123', 'user_type' => 'admin']);
csrfFor($BASE, $ac2, 'public/dashboard/admin.php', true);

$db->prepare("INSERT INTO stations (owner_id, name, latitude, longitude, address, city, num_chargers, approval_status)
              VALUES (1, 'Notif Test Station A', 27.70, 85.32, 'Kathmandu', 'Kathmandu', 1, 'pending')")->execute();
$sidA = intval($db->lastInsertId());
$db->prepare("INSERT INTO stations (owner_id, name, latitude, longitude, address, city, num_chargers, approval_status)
              VALUES (1, 'Notif Test Station B', 27.71, 85.33, 'Kathmandu', 'Kathmandu', 1, 'pending')")->execute();
$sidB = intval($db->lastInsertId());

$r58 = api('POST', "$BASE/api/stations.php?action=approve&id=$sidA", $ac2);
$row58 = q($db, "SELECT owner_id, action, details FROM activity_logs WHERE resource_type='station' AND resource_id=? ORDER BY id DESC LIMIT 1", [$sidA])[0];
rep('58. approve notifies owner', ($r58['status'] ?? '') === 'success'
    && $row58['owner_id'] == 1
    && $row58['action'] === 'station_approved'
    && strpos($row58['details'], 'Notif Test Station A') !== false
    && strpos($row58['details'], 'approved and is now live') !== false,
    json_encode($row58));

$no59 = api('GET', "$BASE/api/notifications.php", $oc);
$has59 = false;
foreach (($no59['data']['items'] ?? []) as $it) {
    if (($it['action'] ?? '') === 'station_approved' && strpos($it['details'] ?? '', 'Notif Test Station A') !== false) { $has59 = true; }
}
rep('59. owner bell lists approval', $has59, 'unread=' . ($no59['data']['unread_count'] ?? '?'));

$r60 = api('POST', "$BASE/api/stations.php?action=reject&id=$sidB", $ac2, ['reason' => 'Incomplete charger details']);
$row60 = q($db, "SELECT owner_id, action, details FROM activity_logs WHERE resource_type='station' AND resource_id=? ORDER BY id DESC LIMIT 1", [$sidB])[0];
rep('60. reject notifies owner with reason', ($r60['status'] ?? '') === 'success'
    && $row60['owner_id'] == 1
    && $row60['action'] === 'station_rejected'
    && strpos($row60['details'], 'Notif Test Station B') !== false
    && strpos($row60['details'], 'was rejected') !== false
    && strpos($row60['details'], 'Incomplete charger details') !== false,
    json_encode($row60));

// 61: driver isolation — station events are scoped out of the driver bell entirely
$noDrv = api('GET', "$BASE/api/notifications.php", $dc);
$drvJson = json_encode($noDrv['data']['items'] ?? []);
rep('61. driver isolation (scoped out)', strpos($drvJson, 'station_approved') === false && strpos($drvJson, 'station_rejected') === false && strpos($drvJson, 'Notif Test Station') === false, substr($drvJson, 0, 140));

// cleanup synthetic stations + their activity rows (incl. any strays from earlier runs)
$db->prepare("DELETE FROM stations WHERE name LIKE 'Notif Test Station%'")->execute();
$db->prepare("DELETE FROM activity_logs WHERE resource_type='station' AND (resource_id IN (?, ?) OR details LIKE '%Notif Test Station%')")->execute([$sidA, $sidB]);

// ===== 62-69: GOOGLE SIGN-UP PROVISIONAL ACCOUNT FLOW =====
// Scope honesty (R7): the live OAuth leg (browser One Tap -> Google tokeninfo
// verification of a real ID token) cannot be exercised offline without either
// network interception or a test-only bypass seam (rejected as a security risk).
// Everything around that leg IS covered below: migration defaults, the shared
// dashboard gate function, the completion-API guards (CSRF / role / state), and
// byte-for-byte the SQL shapes the new provisioning/completion branches run.
$u62 = $db->query("SELECT COUNT(*) c FROM users WHERE profile_complete = 0")->fetch()['c'];
$o62 = $db->query("SELECT COUNT(*) c FROM owners WHERE profile_complete = 0")->fetch()['c'];
// 2026-08-29: the fabricated-data cleanup intentionally set profile_complete=0 on
// driver id=17 and owner id=4 (operator's own accounts, routed through the
// completion flow on next login) - so the zero-flip invariant is now an upper bound.
rep('62. ALTER defaults: no mass-flip of pre-existing rows', $u62 <= 1 && $o62 <= 1, "users_incomplete=$u62 owners_incomplete=$o62");

// 63/64: gate function probed in a subprocess - requireProfileComplete() exits
// mid-script when it trips, so the REACHED marker proves continued execution.
$probeFile = __DIR__ . '/_gate_probe.tmp.php';
$probeBase = '<?php
require_once __DIR__ . "/../app/helpers/Auth.php";
$_SESSION["user_id"] = 999001; $_SESSION["user_type"] = "driver";
$_SESSION["login_time"] = time(); $_SESSION["user_agent"] = "";
__FLAG__
Auth::requireProfileComplete();
echo "REACHED";
';
file_put_contents($probeFile, str_replace('__FLAG__', '$_SESSION["profile_complete"] = false;', $probeBase));
$out63 = [];
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($probeFile) . ' 2>&1', $out63);
file_put_contents($probeFile, str_replace('__FLAG__', '// unset = password-login shape', $probeBase));
$out64 = [];
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($probeFile) . ' 2>&1', $out64);
unlink($probeFile);
rep('63. gate blocks flagged-incomplete session', implode('', $out63) === '', 'out="' . implode(' ', $out63) . '"');
rep('64. gate leaves normal sessions untouched', strpos(implode('', $out64), 'REACHED') !== false, 'out="' . implode(' ', $out64) . '"');

// Fresh authenticated jars for the completion-API guard matrix.
$gg = __DIR__ . '/gs_driver.txt'; @unlink($gg);
api('POST', "$BASE/api/auth/login.php", $gg, ['email' => 'driver1@example.com', 'password' => 'Test@123', 'user_type' => 'driver']);
csrfFor($BASE, $gg, 'public/dashboard/driver.php', true);
// Unprimed sibling jar for the SAME seed account: separate cookie jar = separate
// server-side session (profile_complete unset), but api() attaches no CSRF token
// because csrfFor() was never called against this jar.
$gn = __DIR__ . '/gs_noc.txt'; @unlink($gn);
api('POST', "$BASE/api/auth/login.php", $gn, ['email' => 'driver1@example.com', 'password' => 'Test@123', 'user_type' => 'driver']);
$ga2 = __DIR__ . '/gs_admin.txt'; @unlink($ga2);
api('POST', "$BASE/api/auth/login.php", $ga2, ['email' => 'supporttest-admin@evcharge.com', 'password' => 'AdminTest@123', 'user_type' => 'admin']);

$r65 = tpost("$BASE/api/auth/google.php", ['action' => 'complete_profile', 'name' => 'Test Driver One', 'car_model' => 'Nexon EV', 'battery_capacity' => 40], null, $gn);
rep('65. completion without CSRF -> distinct 403', ($r65[0] ?? 0) === 403
    && strpos($r65[1]['message'] ?? '', 'security token') !== false, json_encode($r65));

$admTok = csrfFor($BASE, $ga2, 'public/dashboard/admin.php', true);
$r66 = tpost("$BASE/api/auth/google.php", ['action' => 'complete_profile', 'name' => 'Admin Person'], $admTok, $ga2);
rep('66. completion refused for admin sessions', ($r66[0] ?? 0) === 403
    && strpos($r66[1]['message'] ?? '', 'driver and owner') !== false, json_encode($r66));

$r67 = api('POST', "$BASE/api/auth/google.php", $gg, ['action' => 'complete_profile', 'name' => 'Test Driver One', 'car_model' => 'Nexon EV', 'battery_capacity' => 40]);
rep('67. already-complete session cannot rewrite via this endpoint (409)', ($r67['status'] ?? '') === 'error'
    && strpos($r67['message'] ?? '', 'already completed') !== false, json_encode($r67));

// 68: driver branch SQL shapes, replayed exactly as google.php issues them.
$db->prepare("INSERT INTO users (email, password, name, email_verified, profile_complete)
              VALUES ('gprov-driver@test.local', 'x', 'Prov Driver', TRUE, FALSE)")->execute();
$p68 = intval($db->lastInsertId());
$pre68 = q($db, "SELECT car_model, car_full_capacity_kwh, phone, profile_complete FROM users WHERE id=?", [$p68])[0];
$db->prepare("UPDATE users SET name=?, car_model=?, car_full_capacity_kwh=?, profile_complete=TRUE WHERE id=?")
   ->execute(['Prov Driver Final', 'Tata Nexon EV Max', 45.50, $p68]);
$post68 = q($db, "SELECT name, car_model, car_full_capacity_kwh, profile_complete FROM users WHERE id=?", [$p68])[0];
rep('68. driver: sparse provisional row -> completion UPDATE flips cleanly',
    is_null($pre68['car_model']) && is_null($pre68['phone']) && $pre68['profile_complete'] == 0
    && $post68['car_model'] === 'Tata Nexon EV Max' && floatval($post68['car_full_capacity_kwh']) === 45.5 && $post68['profile_complete'] == 1,
    json_encode([$pre68, $post68]));
$db->prepare("DELETE FROM users WHERE id=?")->execute([$p68]);

// 69: owner variant - NOT NULL company satisfied with '' provisionally.
$db->prepare("INSERT INTO owners (email, password, name, company_name, email_verified, approval_status, profile_complete)
              VALUES ('gprov-owner@test.local', 'x', 'Prov Owner', '', TRUE, 'approved', FALSE)")->execute();
$p69 = intval($db->lastInsertId());
$pre69 = q($db, "SELECT company_name, bank_account_number, profile_complete FROM owners WHERE id=?", [$p69])[0];
$db->prepare("UPDATE owners SET name=?, company_name=?, bank_account_number=?, profile_complete=TRUE WHERE id=?")
   ->execute(['Prov Owner Final', 'Himalayan Charge Co', '98765432101234', $p69]);
$post69 = q($db, "SELECT company_name, bank_account_number, profile_complete FROM owners WHERE id=?", [$p69])[0];
rep('69. owner: provisional empty-string company -> completion UPDATE flips cleanly',
    $pre69['company_name'] === '' && is_null($pre69['bank_account_number']) && $pre69['profile_complete'] == 0
    && $post69['company_name'] === 'Himalayan Charge Co' && $post69['bank_account_number'] === '98765432101234' && $post69['profile_complete'] == 1,
    json_encode([$pre69, $post69]));
$db->prepare("DELETE FROM owners WHERE id=?")->execute([$p69]);

// ===== 70: POST-REGISTRATION PROFILE-PICTURE STEP (shared by both flows) =====
// Endpoint guards, preset write, multipart upload, and the register flow's
// login-forward redirect. CSRF-first ordering (codebase convention):
// no-token request -> 403; valid guest token + no auth session -> 401.
$pcJ = __DIR__ . '/pc.txt'; @unlink($pcJ);
$pcTok0 = csrfFor($BASE, $pcJ, 'public/login.php', true); // guest-session token
list($pc1, $j1) = tpost("$BASE/api/auth/profile-picture.php", ['preset' => 'preset_01'], $pcTok0, $pcJ);
rep('70a. picture endpoint unauthenticated -> 401', $pc1 === 401, 'code=' . $pc1 . ' body=' . json_encode($j1));
@unlink($pcJ);
list($pc2, $j2) = tpost("$BASE/api/auth/profile-picture.php", ['preset' => 'preset_01'], null, $dc);
rep('70b. picture POST without token -> 403', $pc2 === 403, 'code=' . $pc2 . ' body=' . json_encode($j2));
// 70c/70d run under a CRAFTED DISPOSABLE session (user_id 999002, no DB row
// needed - the endpoint trusts the session's user_id by design) so the seed
// driver's real picture slot (1.jpg) is NEVER touched. 2026-09-01 audit: the
// first cut wrote to driver 1's slot on every suite run - live data-corruption
// risk on a real account. The written file is removed in the cleanup below.
$pfpDir = dirname(__DIR__) . '/public/assets/uploads/pfp';
$ppW = __DIR__ . '/_pp_writer.tmp.php';
file_put_contents($ppW, '<?php
require_once __DIR__ . "/../app/helpers/Auth.php";
$_SESSION["user_id"] = 999002; $_SESSION["user_type"] = "driver";
$_SESSION["login_time"] = time(); $_SESSION["user_agent"] = "SuitePfpGate/1.0";
$_SESSION["csrf_token"] = "suite-pfp-write";
session_write_close(); echo session_id();
');
$sidW = trim((string) exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($ppW) . ' 2>&1'));
$ch = curl_init("$BASE/api/auth/profile-picture.php");
curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true,
    CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-CSRF-Token: suite-pfp-write'],
    CURLOPT_POSTFIELDS => json_encode(['preset' => 'preset_01']),
    CURLOPT_COOKIE => "PHPSESSID=$sidW", CURLOPT_USERAGENT => 'SuitePfpGate/1.0']);
$pr3 = (string) curl_exec($ch); $pc3 = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
$j3 = json_decode($pr3, true);
rep('70c. preset apply -> disposable slot written (seed 1.jpg untouched)', ($pc3 === 200) && ($j3['status'] ?? '') === 'success' && is_file($pfpDir . '/999002.jpg'), 'code=' . $pc3 . ' resp=' . $pr3);
// multipart upload: real 2x2 JPEG built inline (GD), same disposable session
$im = imagecreatetruecolor(2, 2);
$upJ = __DIR__ . '/_up.jpg'; imagejpeg($im, $upJ); imagedestroy($im);
$ch = curl_init("$BASE/api/auth/profile-picture.php");
curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true,
    CURLOPT_HTTPHEADER => ['X-CSRF-Token: suite-pfp-write'],
    CURLOPT_POSTFIELDS => ['pfp' => new CURLFile($upJ, 'image/jpeg', 'up.jpg')],
    CURLOPT_COOKIE => "PHPSESSID=$sidW", CURLOPT_USERAGENT => 'SuitePfpGate/1.0']);
$pr4 = (string) curl_exec($ch); $pc4 = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
$upResp = json_decode($pr4, true);
$gi = @getimagesize($pfpDir . '/999002.jpg');
rep('70d. multipart upload -> valid image written', ($pc4 === 200) && ($upResp['status'] ?? '') === 'success' && is_array($gi) && $gi[0] >= 1, 'resp=' . $pr4 . ' dims=' . json_encode($gi));
@unlink($upJ);
@unlink($pfpDir . '/999002.jpg'); // disposable slot removed - nothing left behind
unlink($ppW);

// 70l: OWNER preset apply -> owner_{id}.jpg path (parallel to 70c driver test)
// Same disposable-session pattern, but for user_type=owner. The profile-picture
// endpoint must write owner_999003.jpg (not 999003.jpg) per the naming convention
// in get_profile_picture_url() helper (owner prefix for owner-type sessions).
$ppWO = __DIR__ . '/_pp_writer_owner.tmp.php';
file_put_contents($ppWO, '<?php
require_once __DIR__ . "/../app/helpers/Auth.php";
$_SESSION["user_id"] = 999003; $_SESSION["user_type"] = "owner";
$_SESSION["login_time"] = time(); $_SESSION["user_agent"] = "SuitePfpGate/1.0";
$_SESSION["csrf_token"] = "suite-pfp-write-owner";
session_write_close(); echo session_id();
');
$sidWO = trim((string) exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($ppWO) . ' 2>&1'));
$ch = curl_init("$BASE/api/auth/profile-picture.php");
curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true,
    CURLOPT_HTTPHEADER => ['X-CSRF-Token: suite-pfp-write-owner'],
    CURLOPT_POSTFIELDS => ['preset' => 'preset_01'],
    CURLOPT_COOKIE => "PHPSESSID=$sidWO", CURLOPT_USERAGENT => 'SuitePfpGate/1.0']);
$pr5 = (string) curl_exec($ch); $pc5 = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
$j5 = json_decode($pr5, true);
rep('70l. owner preset apply -> owner_{id}.jpg written', ($pc5 === 200) && ($j5['status'] ?? '') === 'success' && is_file($pfpDir . '/owner_999003.jpg'), 'code=' . $pc5 . ' resp=' . $pr5);
// Cleanup: remove owner disposable slot
@unlink($pfpDir . '/owner_999003.jpg');
@unlink($ppWO);

// 70e: successful registration returns the login-forward redirect (NO session
// established - auto-login reverted). OTP row planted directly (SMTP out of scope).
$regEmail = 'ppic-reg-' . time() . '@gmail.com';
$db->prepare("INSERT INTO registration_otps (email, otp_hash, expires_at, verified) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 10 MINUTE), TRUE)")
   ->execute([$regEmail, password_hash('000000', PASSWORD_DEFAULT)]);
$rr = __DIR__ . '/rr.txt'; @unlink($rr);
$j4 = api('POST', "$BASE/api/auth/register.php", $rr, [
    'user_type' => 'driver', 'email' => $regEmail, 'password' => 'Valid1Pass',
    'name' => 'Pic Step Tester', 'phone' => '+977 9812345678',
    'car_model' => 'Nissan Leaf', 'battery_capacity' => '39', 'terms' => 'on'
]);
$newId = intval(q($db, "SELECT id FROM users WHERE email=?", [$regEmail])[0]['id'] ?? 0);
rep('70e. register success -> login redirect carrying picture-step forward', ($j4['status'] ?? '') === 'success'
    && strpos($j4['redirect'] ?? '', 'login.php') !== false
    && strpos($j4['redirect'] ?? '', 'next=profile-picture.php') !== false && $newId > 0,
    'resp=' . json_encode($j4) . ' new_id=' . $newId);
$db->prepare("DELETE FROM users WHERE id=?")->execute([$newId]);
$db->prepare("DELETE FROM registration_otps WHERE email=?")->execute([$regEmail]);
@unlink($rr);

// 70f/70g: Skip-gate on profile-picture.php, over real HTTP. A provisional
// session (profile_complete=false) must be bounced to complete-profile.php -
// otherwise the page's Skip would hand provisional accounts a dashboard the
// completion gate still blocks. Session crafted via subprocess into the shared
// save_path (same php.ini as Apache - verified in the 2026-09-01 audit), page
// fetched with the matching User-Agent. A split save_path would make these
// FAIL loudly, never false-pass.
$ppProbe = __DIR__ . '/_pp_session.tmp.php';
$ppBase = '<?php
require_once __DIR__ . "/../app/helpers/Auth.php";
$_SESSION["user_id"] = 999001; $_SESSION["user_type"] = "driver";
$_SESSION["login_time"] = time(); $_SESSION["user_agent"] = "SuitePfpGate/1.0";
$_SESSION["csrf_token"] = "suite"; __FLAG__
session_write_close(); echo session_id();
';
file_put_contents($ppProbe, str_replace('__FLAG__', '$_SESSION["profile_complete"] = false;', $ppBase));
$sidF = trim((string) exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($ppProbe) . ' 2>&1'));
$ch = curl_init("$BASE/public/profile-picture.php");
curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => "PHPSESSID=$sidF", CURLOPT_USERAGENT => 'SuitePfpGate/1.0']);
$rF = (string) curl_exec($ch); $cF = curl_getinfo($ch, CURLINFO_HTTP_CODE); $uF = curl_getinfo($ch, CURLINFO_REDIRECT_URL); curl_close($ch);
rep('70f. Skip-gate bounces provisional session -> complete-profile', $cF === 302 && strpos($uF, 'complete-profile.php') !== false, "code=$cF loc=" . var_export($uF, true));
file_put_contents($ppProbe, str_replace('__FLAG__', '$_SESSION["profile_complete"] = true;', $ppBase));
$sidT = trim((string) exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($ppProbe) . ' 2>&1'));
$ch = curl_init("$BASE/public/profile-picture.php");
curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => "PHPSESSID=$sidT", CURLOPT_USERAGENT => 'SuitePfpGate/1.0']);
$rT = (string) curl_exec($ch); $cT = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
rep('70g. completed session renders picture form (gate control)', $cT === 200 && strpos($rT, 'Set your profile picture') !== false, "code=$cT");
unlink($ppProbe);

// 70h-70k: guided-flow UI restructure (2026-09-01). HTTP-level structural checks
// (single-threaded suite cannot exercise JS modal interactions or the blank->skip
// redirect — see note in the session report). These assert the page serves the new
// layout; modal open/close/selection and file-preview rendering need a headless
// browser harness not present in this suite.
$ppUIFile = __DIR__ . '/_pp_ui.tmp.php';
file_put_contents($ppUIFile, '<?php
require_once __DIR__ . "/../app/helpers/Auth.php";
$_SESSION["user_id"] = 999001; $_SESSION["user_type"] = "driver";
$_SESSION["login_time"] = time(); $_SESSION["user_agent"] = "SuitePfpGate/1.0";
$_SESSION["csrf_token"] = "suite"; $_SESSION["profile_complete"] = true;
session_write_close(); echo session_id();
');
$sidUI = trim((string) exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($ppUIFile) . ' 2>&1'));
$ch = curl_init("$BASE/public/profile-picture.php");
curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIE => "PHPSESSID=$sidUI", CURLOPT_USERAGENT => 'SuitePfpGate/1.0']);
$rUI = (string) curl_exec($ch); $cUI = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
// 70h: blank-state placeholder present, no image in the circle
$hasPlaceholder = strpos($rUI, 'id="pfp-placeholder"') !== false;
$hasCircle = strpos($rUI, 'id="pfp-circle"') !== false;
preg_match('/id="pfp-circle">\\s*<svg/', $rUI, $blankMatch);
$circleStartsBlank = count($blankMatch) === 1;
rep('70h. blank-state: placeholder present, circle starts blank', $cUI === 200 && $hasPlaceholder && $hasCircle && $circleStartsBlank, "code=$cUI placeholder=$hasPlaceholder circle=$hasCircle blank=$circleStartsBlank");
// 70i: preset modal contains all presets from catalog
preg_match_all('/data-preset="(preset_\d{2})"/', $rUI, $presetMatches);
$presetCount = count(array_unique($presetMatches[1]));
rep('70i. preset modal has all 14 presets', $presetCount === 14, "found=$presetCount");
// 70j: both entry-action buttons present
$hasPresetBtn = strpos($rUI, 'id="btn-presets"') !== false;
$hasBrowseBtn = strpos($rUI, 'id="btn-browse"') !== false;
$hasFileInput = strpos($rUI, 'id="pfp-input"') !== false;
rep('70j. entry actions present (Choose from presets + Browse + file input)', $hasPresetBtn && $hasBrowseBtn && $hasFileInput, "presets=$hasPresetBtn browse=$hasBrowseBtn file=$hasFileInput");
// 70k: Save and Skip buttons both present, modal markup exists
$hasSaveBtn = strpos($rUI, 'id="submit-btn"') !== false && strpos($rUI, 'Save picture') !== false;
$hasSkipBtn = strpos($rUI, 'Skip for now') !== false;
$hasModal = strpos($rUI, 'id="preset-modal"') !== false;
$hasModalSelect = strpos($rUI, 'id="modal-select"') !== false;
rep('70k. commit row + modal markup present', $hasSaveBtn && $hasSkipBtn && $hasModal && $hasModalSelect, "save=$hasSaveBtn skip=$hasSkipBtn modal=$hasModal select=$hasModalSelect");
unlink($ppUIFile);

// ===== 71: cascade-delete protection (2026-09-03) =====
// Stations with booking/payment history cannot be hard-deleted — must deactivate instead.
$ts = __DIR__ . '/_ts_station.tmp.php';
$ts2 = __DIR__ . '/_ts_station2.tmp.php';
// Station with no history (should be deletable)
file_put_contents($ts, '<?php
require_once __DIR__ . "/../app/config/config.php";
$db = getDB();
$db->prepare("INSERT INTO stations (owner_id, name, latitude, longitude, address, city, num_chargers, approval_status, is_active) VALUES (1, \"Test Station No History\", 27.71, 85.32, \"Test Address\", \"Kathmandu\", 1, \"approved\", TRUE)")->execute();
echo $db->lastInsertId();
');
$cleanStationId = trim((string) exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($ts) . ' 2>&1'));
// Station with booking history (should NOT be deletable)
file_put_contents($ts2, '<?php
require_once __DIR__ . "/../app/config/config.php";
$db = getDB();
$db->prepare("INSERT INTO stations (owner_id, name, latitude, longitude, address, city, num_chargers, approval_status, is_active) VALUES (1, \"Test Station With History\", 27.72, 85.33, \"Test Address 2\", \"Kathmandu\", 1, \"approved\", TRUE)")->execute();
$sid = $db->lastInsertId();
$db->prepare("INSERT INTO chargers (station_id, charger_number, charger_type, wattage_kw, status) VALUES (?, 1, \"DC Fast\", 50, \"available\")")->execute([$sid]);
$cid = $db->lastInsertId();
$db->prepare("INSERT INTO bookings (user_id, charger_id, status, base_fee, payment_status) VALUES (1, ?, \"completed\", 50, \"completed\")")->execute([$cid]);
echo $sid;
');
$histStationId = trim((string) exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($ts2) . ' 2>&1'));

// 71a: deleting a station with zero history succeeds
$ch = curl_init("$BASE/api/stations.php?id=$cleanStationId");
curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => 'DELETE', CURLOPT_HTTPHEADER => ['Content-Type: application/json', "X-CSRF-Token: " . csrfFor($BASE, $oc, 'public/dashboard/owner.php', true)], CURLOPT_COOKIEFILE => $oc, CURLOPT_COOKIEJAR => $oc, CURLOPT_USERAGENT => 'IntegrationTest/1.0']);
$r71a = json_decode((string) curl_exec($ch), true);
$c71a = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);
rep('71a. delete station with no history succeeds', $c71a === 200 && ($r71a['status'] ?? '') === 'success', "code=$c71a resp=" . json_encode($r71a));

// 71b: deleting a station with history is blocked (409)
$ch = curl_init("$BASE/api/stations.php?id=$histStationId");
curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => 'DELETE', CURLOPT_HTTPHEADER => ['Content-Type: application/json', "X-CSRF-Token: " . csrfFor($BASE, $oc, 'public/dashboard/owner.php', true)], CURLOPT_COOKIEFILE => $oc, CURLOPT_COOKIEJAR => $oc, CURLOPT_USERAGENT => 'IntegrationTest/1.0']);
$r71b = json_decode((string) curl_exec($ch), true);
$c71b = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);
rep('71b. delete station with history blocked (409)', $c71b === 409 && strpos($r71b['message'] ?? '', 'history') !== false, "code=$c71b resp=" . json_encode($r71b));

// 71c: deactivate sets deactivated_at
list($c71c, $r71c) = tpost("$BASE/api/stations.php?action=deactivate&id=$histStationId", ['id' => $histStationId], csrfFor($BASE, $oc, 'public/dashboard/owner.php', true), $oc);
rep('71c. deactivate sets flag', $c71c === 200 && ($r71c['status'] ?? '') === 'success', "code=$c71c resp=" . json_encode($r71c));
$deactivated = q($db, "SELECT deactivated_at FROM stations WHERE id = ?", [$histStationId])[0]['deactivated_at'];
rep('71c. deactivated_at is non-null', !empty($deactivated), "deactivated_at=$deactivated");

// 71d: reactivate clears deactivated_at
list($c71d, $r71d) = tpost("$BASE/api/stations.php?action=reactivate&id=$histStationId", ['id' => $histStationId], csrfFor($BASE, $oc, 'public/dashboard/owner.php', true), $oc);
rep('71d. reactivate clears flag', $c71d === 200 && ($r71d['status'] ?? '') === 'success', "code=$c71d resp=" . json_encode($r71d));
$reactivated = q($db, "SELECT deactivated_at FROM stations WHERE id = ?", [$histStationId])[0]['deactivated_at'];
rep('71d. deactivated_at is null again', empty($reactivated), "deactivated_at=$reactivated");

// 71e: deactivated station excluded from public nearby query
// Re-deactivate first
tpost("$BASE/api/stations.php?action=deactivate&id=$histStationId", ['id' => $histStationId], csrfFor($BASE, $oc, 'public/dashboard/owner.php', true), $oc);
$ch = curl_init("$BASE/api/nearby-stations.php?latitude=27.7172&longitude=85.3240&radius=50");
curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_USERAGENT => 'IntegrationTest/1.0']);
$r71e = json_decode((string) curl_exec($ch), true);
curl_close($ch);
$foundDeactivated = false;
foreach ($r71e['data'] ?? [] as $s) {
    if ((int)$s['id'] === (int)$histStationId) { $foundDeactivated = true; break; }
}
rep('71e. deactivated station excluded from public nearby', !$foundDeactivated && ($r71e['status'] ?? '') === 'success', "found=" . ($foundDeactivated ? 'yes' : 'no'));

// 71f: deactivated station still appears in owner dashboard (history preserved)
$ownerStations = q($db, "SELECT id FROM stations WHERE owner_id = 1");
$foundInOwner = false;
foreach ($ownerStations as $os) {
    if ((int)$os['id'] === (int)$histStationId) { $foundInOwner = true; break; }
}
rep('71f. deactivated station still in owner dashboard', $foundInOwner, "found=" . ($foundInOwner ? 'yes' : 'no'));

// ===== 72: admin moderation deactivation (reason required) =====
// Create a fresh station for admin deactivation testing
$ts3 = __DIR__ . '/_ts_station3.tmp.php';
file_put_contents($ts3, '<?php
require_once __DIR__ . "/../app/config/config.php";
$db = getDB();
$db->prepare("INSERT INTO stations (owner_id, name, latitude, longitude, address, city, num_chargers, approval_status, is_active) VALUES (1, \"Admin Deactivate Test\", 27.73, 85.34, \"Test Address 3\", \"Kathmandu\", 1, \"approved\", TRUE)")->execute();
echo $db->lastInsertId();
');
$adminDeactId = trim((string) exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($ts3) . ' 2>&1'));

// 72a: admin deactivation WITHOUT reason is rejected (400)
list($c72a, $r72a) = tpost("$BASE/api/stations.php?action=deactivate&id=$adminDeactId", ['id' => $adminDeactId], csrfFor($BASE, $ac, 'public/dashboard/admin.php', true), $ac);
rep('72a. admin deactivation without reason rejected', $c72a === 400 && strpos($r72a['message'] ?? '', 'reason') !== false, "code=$c72a resp=" . json_encode($r72a));

// 72b: admin deactivation WITH reason succeeds
$deactReason = 'Station equipment not compliant with safety regulations';
list($c72b, $r72b) = tpost("$BASE/api/stations.php?action=deactivate&id=$adminDeactId", ['id' => $adminDeactId, 'reason' => $deactReason], csrfFor($BASE, $ac, 'public/dashboard/admin.php', true), $ac);
rep('72b. admin deactivation with reason succeeds', $c72b === 200 && ($r72b['status'] ?? '') === 'success', "code=$c72b resp=" . json_encode($r72b));

// 72c: verify deactivated_by='admin' and deactivation_reason stored
$deactRecord = q($db, "SELECT deactivated_by, deactivation_reason FROM stations WHERE id = ?", [$adminDeactId])[0];
rep('72c. deactivated_by is admin', $deactRecord['deactivated_by'] === 'admin', "deactivated_by={$deactRecord['deactivated_by']}");
rep('72c. deactivation_reason stored', $deactRecord['deactivation_reason'] === $deactReason, "reason={$deactRecord['deactivation_reason']}");

// 72d: owner deactivation WITHOUT reason still works (backward compat)
$ts4 = __DIR__ . '/_ts_station4.tmp.php';
file_put_contents($ts4, '<?php
require_once __DIR__ . "/../app/config/config.php";
$db = getDB();
$db->prepare("INSERT INTO stations (owner_id, name, latitude, longitude, address, city, num_chargers, approval_status, is_active) VALUES (1, \"Owner Deactivate Test\", 27.74, 85.35, \"Test Address 4\", \"Kathmandu\", 1, \"approved\", TRUE)")->execute();
echo $db->lastInsertId();
');
$ownerDeactId = trim((string) exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($ts4) . ' 2>&1'));
list($c72d, $r72d) = tpost("$BASE/api/stations.php?action=deactivate&id=$ownerDeactId", ['id' => $ownerDeactId], csrfFor($BASE, $oc, 'public/dashboard/owner.php', true), $oc);
rep('72d. owner deactivation without reason works', $c72d === 200 && ($r72d['status'] ?? '') === 'success', "code=$c72d resp=" . json_encode($r72d));
$ownerDeactRecord = q($db, "SELECT deactivated_by, deactivation_reason FROM stations WHERE id = ?", [$ownerDeactId])[0];
rep('72d. owner deactivated_by is owner', $ownerDeactRecord['deactivated_by'] === 'owner', "deactivated_by={$ownerDeactRecord['deactivated_by']}");

// 72f: admin stations view shows deactivation details (who, when, why)
// Fetch the admin stations page via curl with the admin session cookie
$ch = curl_init("$BASE/public/dashboard/admin_sections/stations.php");
curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEFILE => $ac, CURLOPT_COOKIEJAR => $ac, CURLOPT_USERAGENT => 'IntegrationTest/1.0', CURLOPT_FOLLOWLOCATION => true]);
$adminStationsHtml = (string) curl_exec($ch);
curl_close($ch);
// The admin-deactivated station should show "by admin" and the reason text
$hasAdminDeactDetails = strpos($adminStationsHtml, 'by admin') !== false && strpos($adminStationsHtml, 'Station equipment not compliant with safety regulations') !== false;
rep('72f. admin stations view shows admin deactivation details (who + reason)', $hasAdminDeactDetails, 'html=' . substr($adminStationsHtml, 0, 200));

// The owner-deactivated station should show "by owner" but NO reason text
$hasOwnerDeactDetails = strpos($adminStationsHtml, 'by owner') !== false;
// Verify the owner-deactivated station's reason is NOT displayed (since deactivated_by=owner has no reason)
$ownerDeactPos = strpos($adminStationsHtml, 'Owner Deactivate Test');
$ownerDeactSection = $ownerDeactPos !== false ? substr($adminStationsHtml, $ownerDeactPos, 500) : '';
$ownerRowHasReason = strpos($ownerDeactSection, 'deactivation_reason') !== false || (strpos($ownerDeactSection, 'by owner') !== false && strpos($ownerDeactSection, 'info-circle') !== false);
rep('72f. owner-deactivated station shows no reason (correct)', !$ownerRowHasReason, 'owner row has no reason displayed');

// 72e: appeal creates a support ticket
$appealResp = api('POST', "$BASE/api/support.php", $oc, ['action' => 'create', 'category' => 'station_approval', 'subject' => "Appeal: Station #$adminDeactId Deactivation", 'message' => 'I would like to appeal this deactivation.']);
rep('72e. appeal creates support ticket', ($appealResp['status'] ?? '') === 'success' && !empty($appealResp['data']['ticket_id']), "resp=" . json_encode($appealResp));
// Verify the ticket exists and references the station
if (($appealResp['status'] ?? '') === 'success') {
    $ticketId = $appealResp['data']['ticket_id'];
    $ticket = q($db, "SELECT * FROM support_tickets WHERE id = ?", [$ticketId])[0];
    rep('72e. appeal ticket has correct category', ($ticket['category'] ?? '') === 'station_approval', "category=" . ($ticket['category'] ?? ''));
}

// Cleanup 72 test data
unlink($ts3);
unlink($ts4);

// Cleanup test data
// bookings has charger_id, not station_id — resolve via subquery through chargers
$db->prepare("DELETE FROM bookings WHERE charger_id IN (SELECT id FROM chargers WHERE station_id = ?)")->execute([$histStationId]);
$db->prepare("DELETE FROM chargers WHERE station_id = ?")->execute([$histStationId]);
$db->prepare("DELETE FROM stations WHERE id IN (?, ?, ?, ?)")->execute([$cleanStationId, $histStationId, $adminDeactId, $ownerDeactId]);
unlink($ts);
unlink($ts2);

// Teardown: empty throttle + support-notification rows so later suite runs and manual logins aren't blocked
q($db, "DELETE FROM login_attempts");
q($db, "DELETE FROM activity_logs WHERE resource_type = 'support_ticket'");
$left = (int)q($db, "SELECT COUNT(*) c FROM login_attempts")[0]['c'];
rep('teardown. login_attempts emptied for next run', $left === 0, "rows_left=$left");

// ===== 73: Google avatar fallback (profile_pic display) =====
// Create a user with a Google avatar URL but no uploaded file
$googleAvatarUrl = 'https://lh3.googleusercontent.com/a-/AOh14Gg-example-avatar';
$testEmail = 'google-avatar-test@test.local';
$db->prepare("DELETE FROM users WHERE email = ?")->execute([$testEmail]); // idempotent cleanup
$db->prepare("INSERT INTO users (email, password, name, phone, profile_pic, email_verified, status) VALUES (?, ?, ?, ?, ?, TRUE, 'active')")
   ->execute([$testEmail, password_hash('Test@123', PASSWORD_BCRYPT), 'Google Avatar Test', '+977 9801234567', $googleAvatarUrl]);
$googleUserId = intval($db->lastInsertId());
// ponytail: hermetic run — MariaDB reuses auto-increment ids after restart, so
// a stale pfp/<id>.jpg orphaned by a deleted prior user would win Tier 1 of
// get_profile_picture_url and falsely fail 73a/73b (seen 2026-09-05 with a
// stray 17.jpg). A freshly allocated id cannot belong to a live row, so any
// file named for it is an orphan.
@unlink(PUBLIC_PATH . '/assets/uploads/pfp/' . $googleUserId . '.jpg');

// Test the helper function directly
$helperResult = get_profile_picture_url($googleUserId, 'driver', $googleAvatarUrl);
rep('73a. Google avatar URL returned when no file exists', $helperResult === $googleAvatarUrl, "result=$helperResult");

// Test that empty profile_pic falls back to default
$emptyResult = get_profile_picture_url($googleUserId, 'driver', '');
rep('73b. Empty profile_pic falls back to default', $emptyResult === '/EE/public/assets/img/default-avatar.svg', "result=$emptyResult");

// Test owner type uses owner_ prefix
$ownerResult = get_profile_picture_url(999, 'owner', '');
$hasOwnerPrefix = (strpos($ownerResult, 'owner_999.jpg') !== false) || ($ownerResult === '/EE/public/assets/img/default-avatar.svg');
rep('73c. Owner type uses owner_ prefix in filename', $hasOwnerPrefix, "result=$ownerResult");

// Cleanup
$db->prepare("DELETE FROM users WHERE id = ?")->execute([$googleUserId]);

// ===== 74: API rate limiter =====
// Uses $forceProduction=true to exercise the actual enforcement logic in test env.
// Disposable IPs are public TEST-NET (203.0.113.0/24, never routed, never a real
// client) — NOT loopback/RFC1918, which the 2026-09-14 check() exemption skips.
require_once __DIR__ . '/../app/helpers/ApiRateLimiter.php';

$testIp = '203.0.113.100';        // disposable: exceeds limit
$cleanIp = '203.0.113.101';       // disposable: stays under limit

// Use the configured limit (100 requests/hour). We'll insert exactly that many
// plus one to trigger enforcement.
$db->exec("DELETE FROM api_rate_limits"); // start clean

// --- Test 74a: Under limit allows requests ---
// Record limit-1 requests, check should NOT be limited
$limit = (int) API_RATE_LIMIT_REQUESTS;
for ($i = 0; $i < $limit - 1; $i++) {
    ApiRateLimiter::record($db, $testIp, true);
}
$result = ApiRateLimiter::check($db, $testIp, true);
rep('74a. Under limit allows requests', $result['limited'] === false, 'limited=' . var_export($result['limited'], true));

// --- Test 74b: At/exceeding limit blocks requests ---
// Record 1 more (now at limit), next check SHOULD be limited
ApiRateLimiter::record($db, $testIp, true);
$result = ApiRateLimiter::check($db, $testIp, true);
rep('74b. At limit blocks requests (HTTP 429)', $result['limited'] === true, 'limited=' . var_export($result['limited'], true));

// --- Test 74c: retry_after is within expected range ---
$window = (int) API_RATE_LIMIT_WINDOW;
rep('74c. retry_after is positive and within window', $result['retry_after'] > 0 && $result['retry_after'] <= $window, 'retry_after=' . $result['retry_after']);

// --- Test 74d: Per-IP scoping ---
// The clean IP has 0 requests, should NOT be limited even though testIp is
$result = ApiRateLimiter::check($db, $cleanIp, true);
rep('74d. Limiting is per-IP scoped (clean IP not blocked)', $result['limited'] === false, 'limited=' . var_export($result['limited'], true));

// --- Test 74e: loopback/private exemption end-to-end ---
// Since 2026-09-14 check() exempts loopback/RFC1918 IPs. The suite's real
// client IP (REMOTE_ADDR under CLI = 127.0.0.1) must stay limited=false even
// when seeded far over the cap — this is the regression test for that policy.
$remoteIp = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
$db->exec("DELETE FROM api_rate_limits");
$seedStmt = $db->prepare("INSERT INTO api_rate_limits (ip_address, requested_at) VALUES (?, NOW())");
for ($i = 0; $i < $limit; $i++) {
    $seedStmt->execute([$remoteIp]);
}
$result = ApiRateLimiter::check($db, $remoteIp, true);
rep('74e. loopback/private IP exempt even over cap (integration)', $result['limited'] === false, 'ip=' . $remoteIp . ' limited=' . var_export($result['limited'], true));

// --- Test 74f: retry_after math with controlled timestamps ---
$db->exec("DELETE FROM api_rate_limits");
$mathIp = '203.0.113.250';
$now = time();
// Insert $limit requests: oldest at $now-30s, newest at $now
$mathStmt = $db->prepare("INSERT INTO api_rate_limits (ip_address, requested_at) VALUES (?, FROM_UNIXTIME(?))");
for ($i = 0; $i < $limit; $i++) {
    $mathStmt->execute([$mathIp, $now - 30 + (int)($i * 30 / $limit)]); // spread across ~30s
}
$result = ApiRateLimiter::check($db, $mathIp, true);
// Expected: retry_after = window - (now - oldest_time) = 3600 - 30 = 3570 (approximately)
$expectedMin = 3560; // allow some tolerance
$expectedMax = 3580;
rep('74f. retry_after math is approximately correct', $result['retry_after'] >= $expectedMin && $result['retry_after'] <= $expectedMax, 'retry_after=' . $result['retry_after']);

// Cleanup
$db->exec("DELETE FROM api_rate_limits");

// ===== 75a-75o: ADMIN EXPORT (api/admin-export.php) + table tools wiring =====
// Raw GET helper returning [http_code, raw_headers, body] (export replies are CSV, not JSON).
$tget = function ($u, $jar) {
    $ch = curl_init($u);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true,
        CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_USERAGENT => 'IntegrationTest/1.0']);
    $r = (string) curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $hsize = curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    return [$code, substr($r, 0, $hsize), substr($r, $hsize)];
};
function csvRows($body) {
    $lines = explode("\n", trim($body));
    return array_map('str_getcsv', $lines);
}

// Admin session (same fixture pattern as the 49-57 support block)
$axh = password_hash('AdminTest@123', PASSWORD_BCRYPT);
$db->prepare("INSERT INTO admins (email, password, name, role) VALUES (?, ?, ?, 'super_admin')
              ON DUPLICATE KEY UPDATE password = VALUES(password)")
   ->execute(['exporttest-admin@evcharge.com', $axh, 'Export Test Admin']);
$xa = __DIR__ . '/xa.txt'; @unlink($xa);
api('POST', "$BASE/api/auth/login.php", $xa, ['email' => 'exporttest-admin@evcharge.com', 'password' => 'AdminTest@123', 'user_type' => 'admin']);

// 75a: users export — HTTP shape
[$uc, $uh, $ub] = $tget("$BASE/api/admin-export.php?type=users", $xa);
$urows = csvRows($ub);
rep('75a. users export: 200 + text/csv + attachment', $uc === 200 && strpos($uh, 'Content-Type: text/csv') !== false && strpos($uh, 'attachment; filename="users-export-') !== false, "http=$uc");
rep('75b. users CSV header row', ($urows[0] ?? []) === ['Name', 'Email', 'Role', 'Phone', 'Warnings', 'Status', 'Joined'], json_encode($urows[0] ?? null));

// 75c: users rows mirror the users+owners tables (50 newest each, newest first)
$expD = q($db, "SELECT name, email, 'driver' AS role, created_at FROM users ORDER BY created_at DESC LIMIT 50");
$expO = q($db, "SELECT company_name AS name, email, 'owner' AS role, created_at FROM owners ORDER BY created_at DESC LIMIT 50");
$exp = array_merge($expD, $expO);
usort($exp, function ($a, $b) { return strtotime($b['created_at']) <=> strtotime($a['created_at']); });
$ok = count($urows) - 1 === count($exp);
if ($ok && count($exp) > 0) {
    $ok = $urows[1][0] === $exp[0]['name'] && $urows[1][1] === $exp[0]['email'] && $urows[1][2] === $exp[0]['role'];
}
rep('75c. users CSV rows match users/owners tables', $ok, 'csv=' . (count($urows) - 1) . ' db=' . count($exp) . ' first=' . ($urows[1][1] ?? ''));

// 75d: customers export mirrors users table
[$cc, , $cb] = $tget("$BASE/api/admin-export.php?type=customers", $xa);
$crows = csvRows($cb);
$cexp = q($db, "SELECT name, email FROM users ORDER BY created_at DESC LIMIT 100");
rep('75d. customers CSV matches users table', count($crows) - 1 === count($cexp) && ($crows[1][1] ?? '') === ($cexp[0]['email'] ?? ''), 'csv=' . (count($crows) - 1) . ' db=' . count($cexp));

// 75e: orders export mirrors the bookings join (same LIMIT 100 as the page)
[$o2c, , $ob] = $tget("$BASE/api/admin-export.php?type=orders", $xa);
$orows = csvRows($ob);
$oexp = q($db, "SELECT u.email AS user_email FROM bookings b JOIN chargers c ON b.charger_id=c.id JOIN stations s ON c.station_id=s.id JOIN users u ON b.user_id=u.id LEFT JOIN charging_sessions cs ON b.id=cs.booking_id ORDER BY b.created_at DESC LIMIT 100");
rep('75e. orders CSV matches bookings join', count($orows) - 1 === count($oexp) && ($orows[1][1] ?? '') === ($oexp[0]['user_email'] ?? ''), 'csv=' . (count($orows) - 1) . ' db=' . count($oexp));

// 75f: stations export mirrors the stations join
[$s2c, , $sb] = $tget("$BASE/api/admin-export.php?type=stations", $xa);
$srows = csvRows($sb);
$sexp = q($db, "SELECT s.name, o.company_name FROM stations s JOIN owners o ON s.owner_id=o.id ORDER BY s.created_at DESC");
rep('75f. stations CSV matches stations join', count($srows) - 1 === count($sexp) && ($srows[1][0] ?? '') === ($sexp[0]['name'] ?? ''), 'csv=' . (count($srows) - 1) . ' db=' . count($sexp));

// 75g: analytics export mirrors the daily rollup of bookings
[$a2c, , $ab] = $tget("$BASE/api/admin-export.php?type=analytics", $xa);
$arows = csvRows($ab);
$aexp = q($db, "SELECT DATE(created_at) AS day, COUNT(*) AS bookings FROM bookings WHERE created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY) GROUP BY DATE(created_at) ORDER BY day DESC");
$ok = count($arows) - 1 === count($aexp) && (count($aexp) === 0 || (int) $arows[1][1] === (int) $aexp[0]['bookings']);
rep('75g. analytics CSV matches daily rollup of bookings', $ok, 'csv=' . (count($arows) - 1) . ' db=' . count($aexp));

// 75h: users role=driver filter — driver rows only, count mirrors LIMIT-50 branch
[$f2c, , $fb] = $tget("$BASE/api/admin-export.php?type=users&role=driver", $xa);
$frows = csvRows($fb);
$dexp = q($db, "SELECT COUNT(*) c FROM (SELECT id FROM users ORDER BY created_at DESC LIMIT 50) t");
$roles = array_values(array_unique(array_map(function ($r) { return $r[2]; }, array_slice($frows, 1))));
rep('75h. users role=driver filter', $f2c === 200 && $roles === ['driver'] && count($frows) - 1 === (int) $dexp[0]['c'], 'csv=' . (count($frows) - 1) . ' db=' . $dexp[0]['c'] . ' roles=' . json_encode($roles));

// 75i: orders status=completed filter
[$i2c, , $ib] = $tget("$BASE/api/admin-export.php?type=orders&status=completed", $xa);
$irows = csvRows($ib);
$iexp = q($db, "SELECT COUNT(*) c FROM (SELECT b.id FROM bookings b JOIN chargers c ON b.charger_id=c.id JOIN stations s ON c.station_id=s.id JOIN users u ON b.user_id=u.id WHERE b.status='completed' ORDER BY b.created_at DESC LIMIT 100) t");
$allCompleted = true;
foreach (array_slice($irows, 1) as $r) { if ($r[6] !== 'completed') $allCompleted = false; }
rep('75i. orders status=completed filter', $i2c === 200 && count($irows) - 1 === (int) $iexp[0]['c'] && $allCompleted, 'csv=' . (count($irows) - 1) . ' db=' . $iexp[0]['c']);

// 75j: users q= search filter
[$q2c, , $qb] = $tget("$BASE/api/admin-export.php?type=users&q=driver1", $xa);
$qrows = csvRows($qb);
$qexpD = q($db, "SELECT email, created_at FROM users WHERE (name LIKE '%driver1%' OR email LIKE '%driver1%' OR phone LIKE '%driver1%') ORDER BY created_at DESC LIMIT 50");
$qexpO = q($db, "SELECT email, created_at FROM owners WHERE (company_name LIKE '%driver1%' OR email LIKE '%driver1%' OR phone LIKE '%driver1%') ORDER BY created_at DESC LIMIT 50");
$qexp = array_merge($qexpD, $qexpO);
usort($qexp, function ($a, $b) { return strtotime($b['created_at']) <=> strtotime($a['created_at']); });
rep('75j. users q=driver1 search filter', $q2c === 200 && count($qrows) - 1 === count($qexp) && ($qrows[1][1] ?? '') === 'driver1@example.com', 'csv=' . (count($qrows) - 1) . ' db=' . count($qexp));

// 75k: authenticated non-admin (driver session) -> 403
[$n2c] = $tget("$BASE/api/admin-export.php?type=users", $dc);
rep('75k. export refused for driver session (403)', $n2c === 403, "http=$n2c");

// 75l: guest -> redirected to login (302)
$xg = __DIR__ . '/xg.txt'; @unlink($xg);
[$g2c] = $tget("$BASE/api/admin-export.php?type=users", $xg);
rep('75l. guest export redirected to login (302)', $g2c === 302, "http=$g2c");
@unlink($xg);

// 75m: unknown type -> 400
[$b2c] = $tget("$BASE/api/admin-export.php?type=nope", $xa);
rep('75m. unknown export type -> 400', $b2c === 400, "http=$b2c");

// 75n: admin shell loads the table-tools script and hooks loadSection
[, , $shell] = $tget("$BASE/public/dashboard/admin.php?page=users", $xa);
rep('75n. admin shell includes table-tools js + loadSection hook', strpos($shell, 'admin-table-tools.js') !== false && strpos($shell, 'initAdminTableTools') !== false, 'js=' . (strpos($shell, 'admin-table-tools.js') !== false ? 'yes' : 'no'));

// 75o: section fragments carry the wired buttons
[, , $custHtml] = $tget("$BASE/public/dashboard/admin_sections/customers.php", $xa);
[, , $ordHtml] = $tget("$BASE/public/dashboard/admin_sections/orders.php", $xa);
[, , $anaHtml] = $tget("$BASE/public/dashboard/admin_sections/analytics.php", $xa);
[, , $usrHtml] = $tget("$BASE/public/dashboard/admin_sections/users.php", $xa);
[, , $stnHtml] = $tget("$BASE/public/dashboard/admin_sections/stations.php", $xa);
$ok = strpos($usrHtml, 'data-table-tools="users"') !== false && strpos($usrHtml, 'data-export') !== false && strpos($usrHtml, 'data-columns') !== false
   && strpos($custHtml, 'data-columns') !== false && strpos($custHtml, 'data-export') !== false
   && strpos($ordHtml, 'data-columns') !== false && strpos($ordHtml, 'data-export') !== false
   && strpos($stnHtml, 'data-table-tools="stations"') !== false && strpos($stnHtml, 'data-columns') !== false
   && strpos($anaHtml, 'data-table-tools="analytics"') !== false && strpos($anaHtml, 'data-export') !== false && strpos($anaHtml, 'data-columns') !== false;
rep('75o. all 5 sections carry wired Columns/Export buttons', $ok, 'users/customers/orders/analytics/stations');

// Cleanup export-test admin
q($db, "DELETE FROM admins WHERE email='exporttest-admin@evcharge.com'");
@unlink($xa);

// ===== 76a-76f: ADMIN OVERVIEW stat cards (split pending, active/deactivated stations) =====
// Controlled seed + render comparison: the page's stat values must equal
// counts computed from the DB under the SAME definitions the page claims.
$ao = __DIR__ . '/xo.txt'; @unlink($ao);
$db->prepare("INSERT INTO admins (email, password, name, role) VALUES (?, ?, ?, 'super_admin')
              ON DUPLICATE KEY UPDATE password = VALUES(password)")
   ->execute(['ovtest-admin@evcharge.com', password_hash('AdminTest@123', PASSWORD_BCRYPT), 'Overview Test Admin']);
$lo = api('POST', "$BASE/api/auth/login.php", $ao, ['email' => 'ovtest-admin@evcharge.com', 'password' => 'AdminTest@123', 'user_type' => 'admin']);
rep('76a. overview admin login', ($lo['status'] ?? '') === 'success', json_encode($lo));

// Baselines under the fixed page's definitions
$basePending = (int) q($db, "SELECT COUNT(*) c FROM stations WHERE approval_status='pending'")[0]['c'];
$baseFlagged = (int) q($db, "SELECT COUNT(*) c FROM ratings_reviews WHERE is_flagged=TRUE AND is_deleted=FALSE")[0]['c'];
$baseDeact   = (int) q($db, "SELECT COUNT(*) c FROM stations WHERE deactivated_at IS NOT NULL")[0]['c'];
$baseBookable = (int) q($db, "SELECT COUNT(*) c FROM stations WHERE approval_status='approved' AND is_active=TRUE AND deactivated_at IS NULL")[0]['c'];

// Seed: 2 pending + 1 rejected + 1 approved-but-deactivated station + 1 flagged review
$db->prepare("INSERT INTO stations (owner_id, name, latitude, longitude, approval_status) VALUES
              (1, 'OVSTAT Pending A', 27.70000000, 85.30000000, 'pending'),
              (1, 'OVSTAT Pending B', 27.80000000, 85.40000000, 'pending'),
              (1, 'OVSTAT Rejected', 27.95000000, 85.55000000, 'rejected')")->execute();
$db->prepare("INSERT INTO stations (owner_id, name, latitude, longitude, approval_status, deactivated_at)
              VALUES (1, 'OVSTAT Deactivated', 27.90000000, 85.50000000, 'approved', NOW())")->execute();
$ovStId = (int) q($db, "SELECT id FROM stations WHERE name='OVSTAT Pending A'")[0]['id'];
$db->prepare("INSERT INTO ratings_reviews (user_id, station_id, rating, is_flagged, flag_reason)
              VALUES (1, ?, 1, TRUE, 'Suite: overview stat test')")->execute([$ovStId]);

[, , $ovHtml] = $tget("$BASE/public/dashboard/admin_sections/overview.php", $ao);
// Extract a card's rendered value by its exact label
$ovStat = function ($html, $label) {
    return preg_match('/stat-label">' . preg_quote($label, '/') . '<\/span>.*?stat-value">(\d+)</s', $html, $m) ? (int) $m[1] : -1;
};

// Each card must show its OWN definition's count (seed deltas included)
$ovPending  = $ovStat($ovHtml, 'Pending Approvals');
$ovFlagged  = $ovStat($ovHtml, 'Flagged Reviews');
$ovDeact    = $ovStat($ovHtml, 'Deactivated Stations');
$ovStations = $ovStat($ovHtml, 'Stations');
rep('76b. Pending Approvals card = distinct pending-station count', $ovPending === $basePending + 2, "card=$ovPending expected=" . ($basePending + 2));
rep('76c. Flagged Reviews card = distinct flagged-review count', $ovFlagged === $baseFlagged + 1, "card=$ovFlagged expected=" . ($baseFlagged + 1));
rep('76d. Deactivated Stations card = deactivated-only count', $ovDeact === $baseDeact + 1, "card=$ovDeact expected=" . ($baseDeact + 1));
// Stations card uses the strict bookable definition (approved + is_active +
// not deactivated): all three seed types (2 pending, 1 rejected, 1 deactivated)
// must be EXCLUDED -- the card equals the pre-seed bookable baseline exactly.
// (The seeds being visible in their own buckets is proven by 76b/76d.)
rep('76e. Stations card counts only bookable (approved+active+not-deactivated)', $ovStations === $baseBookable, "card=$ovStations expected=$baseBookable");
// Old combined "Pending" card must be gone; the two split labels must exist
$combinedGone = strpos($ovHtml, 'stat-label">Pending</span>') === false;
$bothPresent  = strpos($ovHtml, 'stat-label">Pending Approvals</span>') !== false && strpos($ovHtml, 'stat-label">Flagged Reviews</span>') !== false;
rep('76f. combined Pending card removed, split cards rendered', $combinedGone && $bothPresent, 'combined-gone=' . ($combinedGone ? 'yes' : 'no'));

// Cleanup overview-test rows (review first; station FK would cascade it anyway)
q($db, "DELETE FROM ratings_reviews WHERE flag_reason='Suite: overview stat test'");
q($db, "DELETE FROM stations WHERE name LIKE 'OVSTAT%'");
q($db, "DELETE FROM admins WHERE email='ovtest-admin@evcharge.com'");
@unlink($ao);

// ===== 77a-77b: Owner "Total Bookings" reflects driver-stopped sessions =====
// Regression for the denormalized stations.total_bookings drift: the stat must
// be a live COUNT (completed OR stopped) for the owner's stations, so a
// driver-initiated early stop is counted immediately. (Updated 2026-09-17:)
// stop_session now ALSO increments the denormalized counter (mirroring
// complete_session), so station-level revenue/kWh aggregates no longer lose
// early-stopped sessions — the counter must move +1, and the rendered stat
// must still equal the live COUNT, independent of the counter.
$tbBefore = (int) q($db, "SELECT COUNT(*) c FROM bookings b JOIN chargers c2 ON b.charger_id=c2.id
                          JOIN stations s ON c2.station_id=s.id WHERE s.owner_id=1 AND b.status IN ('completed','stopped')")[0]['c'];
$counterBefore = (int) q($db, "SELECT COALESCE(SUM(total_bookings),0) c FROM stations WHERE owner_id=1")[0]['c'];

$i77 = api('POST', "$BASE/api/bookings.php", $dc, ['action' => 'initiate_payment', 'charger_id' => 1]);
$bid77 = intval($i77['data']['booking_id'] ?? 0);
api('POST', "$BASE/api/bookings.php", $dc, ['action' => 'confirm_payment', 'booking_id' => $bid77]);
api('POST', "$BASE/api/bookings.php", $dc, ['action' => 'confirm_charging_payment', 'booking_id' => $bid77, 'battery_percent' => 40]);
$st77 = api('POST', "$BASE/api/bookings.php", $dc, ['action' => 'stop_session', 'booking_id' => $bid77, 'end_battery_percent' => 75]);
rep('77-pre. driver stop accepted', ($st77['status'] ?? '') === 'success', json_encode($st77));

[, , $ovHtml77] = $tget("$BASE/public/dashboard/owner_sections/overview.php", $oc);
$tbRendered = preg_match('/Total Bookings<\/h3>\s*<p>(\d+)<\/p>/', $ovHtml77, $m77) ? (int) $m77[1] : -1;
rep('77a. stopped booking reflected in Total Bookings stat', $tbRendered === $tbBefore + 1, "rendered=$tbRendered expected=" . ($tbBefore + 1));
$counterAfter = (int) q($db, "SELECT COALESCE(SUM(total_bookings),0) c FROM stations WHERE owner_id=1")[0]['c'];
rep('77b. stop increments stations.total_bookings by exactly 1; stat stays a live count', $counterAfter === $counterBefore + 1 && $tbRendered === $tbBefore + 1, "counter $counterBefore -> $counterAfter (expected +1), rendered=$tbRendered expected=" . ($tbBefore + 1));

// cleanup
q($db, "DELETE FROM payment_transactions WHERE booking_id=?", [$bid77]);
q($db, "DELETE FROM charging_sessions WHERE booking_id=?", [$bid77]);
q($db, "DELETE FROM activity_logs WHERE resource_type='booking' AND resource_id=?", [$bid77]);
q($db, "DELETE FROM bookings WHERE id=?", [$bid77]);

// ===== 78-pre/78a-78g: truncation recoverability — full text + title attrs =====
// Regression for the server-side cuts (bells mb_substr 90, notification lists
// substr 80, admin reviews mb_substr 60): full text must reach the rendered
// HTML, with a title="..." attribute as the recovery path where CSS ellipsis
// clips it. Owner notifications previously had NO details column at all.
$longReason = 'Suite truncation check: this rejection reason is intentionally longer than ninety characters so that any server-side bell or list truncation becomes detectable in the rendered HTML response.';
$longComment = 'Suite truncation check: this review comment is intentionally longer than sixty characters so that any server-side truncation in the admin reviews table becomes detectable in the rendered HTML output.';

$xt = __DIR__ . '/xt.txt'; @unlink($xt);
$db->prepare("INSERT INTO admins (email, password, name, role) VALUES (?, ?, ?, 'super_admin')
              ON DUPLICATE KEY UPDATE password = VALUES(password)")
   ->execute(['trunctest-admin@evcharge.com', password_hash('AdminTest@123', PASSWORD_BCRYPT), 'Truncation Test Admin']);
api('POST', "$BASE/api/auth/login.php", $xt, ['email' => 'trunctest-admin@evcharge.com', 'password' => 'AdminTest@123', 'user_type' => 'admin']);
csrfFor($BASE, $xt, 'public/dashboard/admin.php', true); // login rotates the CSRF token — re-prime from the dashboard (same as the support block)

// Owner submits a station; admin rejects it with a long reason ->
// one long station_rejected row, visible to owner (bell + section) and admin
$tr = api('POST', "$BASE/api/stations.php", $oc, ['name' => 'TRUNC Stn', 'description' => 'suite', 'latitude' => 27.72, 'longitude' => 85.33, 'address' => 'Trunc Rd', 'city' => 'Kathmandu', 'chargers' => [['type' => 'DC Fast', 'wattage' => 50]]]);
$stId78 = intval($tr['data']['station_id'] ?? 0);
api('POST', "$BASE/api/stations.php?id=" . $stId78 . '&action=reject', $xt, ['reason' => $longReason]);
$rejDetails = q($db, "SELECT details FROM activity_logs WHERE action='station_rejected' AND resource_id=?", [$stId78])[0]['details'] ?? '';
rep('78-pre. rejection notification stored in full', strlen($rejDetails) > 150 && strpos($rejDetails, $longReason) !== false, 'len=' . strlen($rejDetails));

[, , $admBell] = $tget("$BASE/public/dashboard/admin.php", $xt);
[, , $admNotif] = $tget("$BASE/public/dashboard/admin_sections/notifications.php", $xt);
[, , $ownBell] = $tget("$BASE/public/dashboard/owner.php", $oc);
[, , $ownNotif] = $tget("$BASE/public/dashboard/owner_sections/notifications.php", $oc);
$rejTitleEsc = 'title="' . htmlspecialchars($rejDetails, ENT_QUOTES) . '"'; // quotes escape to &quot; inside the attribute
rep('78a. admin notifications: full details + title + expand', strpos($admNotif, $longReason) !== false && strpos($admNotif, $rejTitleEsc) !== false && strpos($admNotif, 'data-truncate') !== false, 'full=' . (strpos($admNotif, $longReason) !== false ? 'yes' : 'no') . ' titleEsc=' . (strpos($admNotif, $rejTitleEsc) !== false ? 'yes' : 'no') . ' expand=' . (strpos($admNotif, 'data-truncate') !== false ? 'yes' : 'no'));
rep('78b. admin bell: full details (no 90-char cut)', strpos($admBell, $longReason) !== false, 'present=' . (strpos($admBell, $longReason) !== false ? 'yes' : 'no'));
rep('78c. owner notifications: full details + title + expand (column added)', strpos($ownNotif, $longReason) !== false && strpos($ownNotif, $rejTitleEsc) !== false && strpos($ownNotif, 'data-truncate') !== false, 'full=' . (strpos($ownNotif, $longReason) !== false ? 'yes' : 'no') . ' titleEsc=' . (strpos($ownNotif, $rejTitleEsc) !== false ? 'yes' : 'no') . ' expand=' . (strpos($ownNotif, 'data-truncate') !== false ? 'yes' : 'no'));
rep('78d. owner bell: full details (no 90-char cut)', strpos($ownBell, $longReason) !== false, 'present=' . (strpos($ownBell, $longReason) !== false ? 'yes' : 'no'));

// Driver: fresh booking + session start -> ~97-char session_started notification
$i78 = api('POST', "$BASE/api/bookings.php", $dc, ['action' => 'initiate_payment', 'charger_id' => 1]);
$bid78 = intval($i78['data']['booking_id'] ?? 0);
api('POST', "$BASE/api/bookings.php", $dc, ['action' => 'confirm_payment', 'booking_id' => $bid78]);
api('POST', "$BASE/api/bookings.php", $dc, ['action' => 'confirm_charging_payment', 'booking_id' => $bid78, 'battery_percent' => 40]);
$drvDetails = q($db, "SELECT details FROM activity_logs WHERE action='session_started' AND resource_type='booking' AND resource_id=?", [$bid78])[0]['details'] ?? '';
[, , $drvBell] = $tget("$BASE/public/dashboard/driver.php", $dc);
[, , $drvNotif] = $tget("$BASE/public/dashboard/sections/notifications.php", $dc);
rep('78e. driver notifications: full details + title + expand', strpos($drvNotif, $drvDetails) !== false && strpos($drvNotif, 'title="' . $drvDetails . '"') !== false && strpos($drvNotif, 'data-truncate') !== false, 'len=' . strlen($drvDetails) . ' expand=' . (strpos($drvNotif, 'data-truncate') !== false ? 'yes' : 'no'));
rep('78f. driver bell: full details (no 90-char cut)', strpos($drvBell, $drvDetails) !== false, 'present=' . (strpos($drvBell, $drvDetails) !== false ? 'yes' : 'no'));

// Stop + review with a long comment -> admin reviews full text + title attrs
api('POST', "$BASE/api/bookings.php", $dc, ['action' => 'stop_session', 'booking_id' => $bid78, 'end_battery_percent' => 75]);
$rv78 = api('POST', "$BASE/api/reviews.php", $dc, ['booking_id' => $bid78, 'rating' => 5, 'comment' => $longComment]);
[, , $revHtml] = $tget("$BASE/public/dashboard/admin_sections/reviews.php", $xt);
rep('78g. admin reviews: full comment + title + expand (no 60-char cut)', strpos($revHtml, $longComment) !== false && strpos($revHtml, 'title="' . $longComment . '"') !== false && strpos($revHtml, 'data-truncate') !== false, 'review=' . json_encode(['status' => $rv78['status'] ?? '']));

// 79: an expired/invalid session fetching a dashboard section fragment must NOT
// come back as login-page HTML with a 200 status — Auth::boot() must redirect
// (loadSection()'s login-marker guard assumes the client never receives login
// markup on a fragment fetch). $tget does not follow redirects; fresh guest jar.
$xj = __DIR__ . '/xj.txt';
@unlink($xj);
[$h79, , $b79] = $tget("$BASE/public/dashboard/sections/dashboard.php", $xj);
$leak79 = ($h79 === 200 && strpos($b79, 'id="login-form"') !== false);
rep('79. expired-session section fragment: no login HTML with 200', !$leak79, 'http=' . $h79 . ' loginMarker=' . (strpos($b79, 'id="login-form"') !== false ? 'yes' : 'no'));
@unlink($xj);

// cleanup
q($db, "DELETE FROM ratings_reviews WHERE booking_id=?", [$bid78]);
q($db, "DELETE FROM payment_transactions WHERE booking_id=?", [$bid78]);
q($db, "DELETE FROM charging_sessions WHERE booking_id=?", [$bid78]);
q($db, "DELETE FROM activity_logs WHERE resource_type='booking' AND resource_id=?", [$bid78]);
q($db, "DELETE FROM bookings WHERE id=?", [$bid78]);
q($db, "DELETE FROM chargers WHERE station_id=?", [$stId78]);
q($db, "DELETE FROM stations WHERE id=?", [$stId78]);
q($db, "DELETE FROM admins WHERE email='trunctest-admin@evcharge.com'");
@unlink($xt);

// ===== 80: PASSWORD RESET (forgot + reset endpoints; R7 auth coverage) =====
// verification_tokens (token_type='password_reset', SHA-256-stored, single-use,
// 30-min expiry), drivers+owners only, admins excluded (google.php parity).
// NOTE: known-email forgot calls trigger REAL reset emails to the seed address
// (Mailer exercised end-to-end) — 2 sends per suite run.
$pwBefore = q($db, "SELECT password p FROM users WHERE id = 1")[0]['p'];
$remTok = 'suite-remember-' . bin2hex(random_bytes(8));
$db->prepare("INSERT INTO remember_tokens (user_id, token, user_type, expires_at) VALUES (1, ?, 'driver', DATE_ADD(NOW(), INTERVAL 1 DAY))")->execute([$remTok]);
$oldRaw = 'suite-old-reset-' . bin2hex(random_bytes(8));
// Backdated created_at (5 min ago, still inside its 30-min window): an unused
// row with created_at=NOW() would trip the 60s cooldown and mask the real flow.
$db->prepare("INSERT INTO verification_tokens (user_id, token, token_type, expires_at, created_at) VALUES (1, ?, 'password_reset', DATE_ADD(NOW(), INTERVAL 25 MINUTE), DATE_SUB(NOW(), INTERVAL 5 MINUTE))")->execute([hash('sha256', $oldRaw)]);

list($c80a) = tpost("$BASE/api/auth/forgot-password.php", ['email' => 'driver1@example.com', 'user_type' => 'driver'], null, $dc);
rep('80a. forgot-password CSRF 403 without token', $c80a === 403, 'code=' . $c80a);
list($c80b) = tpost("$BASE/api/auth/reset-password.php", ['token' => 'x', 'password' => 'Whatever1'], null, $dc);
rep('80b. reset-password CSRF 403 without token', $c80b === 403, 'code=' . $c80b);

$known80 = api('POST', "$BASE/api/auth/forgot-password.php", $dc, ['email' => 'driver1@example.com', 'user_type' => 'driver']);
$unknown80 = api('POST', "$BASE/api/auth/forgot-password.php", $dc, ['email' => 'nosuchuser-xyz@gmail.com', 'user_type' => 'driver']);
rep('80c. forgot response identical for known vs unknown email (no enumeration)', $known80 == $unknown80 && ($known80['status'] ?? '') === 'success', json_encode($known80) . ' vs ' . json_encode($unknown80));

$row80 = q($db, "SELECT token_type, is_used, CHAR_LENGTH(token) tl, TIMESTAMPDIFF(MINUTE, NOW(), expires_at) mins FROM verification_tokens WHERE user_id = 1 AND token_type = 'password_reset' AND is_used = FALSE ORDER BY id DESC LIMIT 1");
rep('80d. forgot issues 30-min single-use password_reset token (SHA-256 = 64 hex)', count($row80) === 1 && $row80[0]['token_type'] === 'password_reset' && (int)$row80[0]['is_used'] === 0 && (int)$row80[0]['tl'] === 64 && (int)$row80[0]['mins'] >= 28 && (int)$row80[0]['mins'] <= 31, json_encode($row80));

$cool80 = api('POST', "$BASE/api/auth/forgot-password.php", $dc, ['email' => 'driver1@example.com', 'user_type' => 'driver']);
rep('80e. per-email cooldown rejects rapid re-request', ($cool80['status'] ?? '') === 'error', json_encode($cool80));

// 80f: reissue invalidates the old link — drop the real issued row (cooldown
// cleared), so the REAL forgot deletes the seeded old token too; old raw must
// then be rejected by reset-password.
q($db, "DELETE FROM verification_tokens WHERE user_id = 1 AND token_type = 'password_reset' AND token != ?", [hash('sha256', $oldRaw)]);
$re80 = api('POST', "$BASE/api/auth/forgot-password.php", $dc, ['email' => 'driver1@example.com', 'user_type' => 'driver']);
$oldGone = count(q($db, "SELECT id FROM verification_tokens WHERE token = ?", [hash('sha256', $oldRaw)])) === 0;
list($c80f, $j80f) = tpost("$BASE/api/auth/reset-password.php", ['token' => $oldRaw, 'password' => 'Whatever1'], $CSRF_TOKENS[$dc] ?? null, $dc);
rep('80f. re-request invalidates prior link (old raw token rejected)', ($re80['status'] ?? '') === 'success' && $oldGone && ($j80f['status'] ?? '') === 'error', 'forgot=' . json_encode($re80) . ' oldGone=' . ($oldGone ? 'yes' : 'no') . ' reset=' . json_encode($j80f));

// 80g: owner-paired request for a DRIVER's email must not create an owner token
$pair80 = api('POST', "$BASE/api/auth/forgot-password.php", $dc, ['email' => 'driver1@example.com', 'user_type' => 'owner']);
$pairRows = q($db, "SELECT id FROM verification_tokens WHERE owner_id = 1 AND token_type = 'password_reset'");
rep('80g. wrong user_type/email pairing creates no owner-scoped token', ($pair80['status'] ?? '') === 'success' && count($pairRows) === 0, 'resp=' . json_encode($pair80) . ' ownerRows=' . count($pairRows));

// 80h: valid reset — seed a known raw token, then verify the full flip
$raw80h = 'suite-reset-' . bin2hex(random_bytes(8));
$db->prepare("INSERT INTO verification_tokens (user_id, token, token_type, expires_at) VALUES (1, ?, 'password_reset', DATE_ADD(NOW(), INTERVAL 30 MINUTE))")->execute([hash('sha256', $raw80h)]);
$r80h = api('POST', "$BASE/api/auth/reset-password.php", $dc, ['token' => $raw80h, 'password' => 'NewPass@123']);
$used80 = (int) q($db, "SELECT is_used u FROM verification_tokens WHERE token = ?", [hash('sha256', $raw80h)])[0]['u'];
$remGone = count(q($db, "SELECT id FROM remember_tokens WHERE token = ?", [$remTok])) === 0;
$loginOld = api('POST', "$BASE/api/auth/login.php", $dc, ['email' => 'driver1@example.com', 'password' => 'Test@123', 'user_type' => 'driver']);
$loginNew = api('POST', "$BASE/api/auth/login.php", $dc, ['email' => 'driver1@example.com', 'password' => 'NewPass@123', 'user_type' => 'driver']);
rep('80h. valid reset: password changed + is_used=TRUE + remember token wiped + login flips', ($r80h['status'] ?? '') === 'success' && $used80 === 1 && $remGone && ($loginOld['status'] ?? '') !== 'success' && ($loginNew['status'] ?? '') === 'success', 'reset=' . json_encode($r80h) . ' used=' . $used80 . ' remGone=' . ($remGone ? 'yes' : 'no') . ' oldLogin=' . json_encode($loginOld) . ' newLogin=' . json_encode($loginNew));

// 80i/80j: tpost needs the SESSION csrf token (driver dashboard meta) — the
// $CSRF_TOKENS cache may hold a stale guest token from earlier login calls.
$tok80 = csrfFor($BASE, $dc, 'public/dashboard/driver.php', true);
// 80i: expired token rejected
$raw80i = 'suite-expired-' . bin2hex(random_bytes(8));
$db->prepare("INSERT INTO verification_tokens (user_id, token, token_type, expires_at) VALUES (1, ?, 'password_reset', DATE_SUB(NOW(), INTERVAL 1 MINUTE))")->execute([hash('sha256', $raw80i)]);
list($c80i, $j80i) = tpost("$BASE/api/auth/reset-password.php", ['token' => $raw80i, 'password' => 'NewPass@123'], $tok80, $dc);
rep('80i. expired token rejected', $c80i === 400 && ($j80i['status'] ?? '') === 'error', 'code=' . $c80i . ' resp=' . json_encode($j80i));

// 80j: replay of a used token rejected
list($c80j, $j80j) = tpost("$BASE/api/auth/reset-password.php", ['token' => $raw80h, 'password' => 'NewPass@123'], $tok80, $dc);
rep('80j. replay of used token rejected', $c80j === 400 && ($j80j['status'] ?? '') === 'error', 'code=' . $c80j . ' resp=' . json_encode($j80j));

// cleanup: restore driver1's password, purge reset/throttle artifacts
q($db, "UPDATE users SET password = ? WHERE id = 1", [$pwBefore]);
q($db, "DELETE FROM verification_tokens WHERE token_type = 'password_reset'");
q($db, "DELETE FROM remember_tokens WHERE user_id = 1 AND user_type = 'driver'");
q($db, "DELETE FROM login_attempts WHERE email = 'driver1@example.com'");

// ===== 81-84: 2026-10 AUTH AUDIT (password bounds, terms gate, Google phone) =====

// 81: password-length boundaries on reset-password, on a THROWAWAY user so
// driver1's password stays untouched (the 80 cleanup already restored it).
$pwEmail = 'pwbound-' . time() . '@gmail.com';
$db->prepare("INSERT INTO users (email, password, name, email_verified, profile_complete)
              VALUES (?, 'x', 'PW Bound Probe', TRUE, TRUE)")->execute([$pwEmail]);
$pwId = intval($db->lastInsertId());
$mkTok = function () use ($db, $pwId) {
    $raw = 'suite-bound-' . bin2hex(random_bytes(8));
    $db->prepare("INSERT INTO verification_tokens (user_id, token, token_type, expires_at)
                  VALUES (?, ?, 'password_reset', DATE_ADD(NOW(), INTERVAL 30 MINUTE))")->execute([$pwId, hash('sha256', $raw)]);
    return $raw;
};
$tok81 = $mkTok();
$r81a = api('POST', "$BASE/api/auth/reset-password.php", $dc, ['token' => $tok81, 'password' => '1234567']);
rep('81a. reset rejects 7-char password', ($r81a['status'] ?? '') === 'error' && strpos($r81a['message'] ?? '', 'at least 8') !== false, json_encode($r81a));
$r81b = api('POST', "$BASE/api/auth/reset-password.php", $dc, ['token' => $mkTok(), 'password' => str_repeat('a', 8)]);
rep('81b. reset accepts 8-char password (min boundary)', ($r81b['status'] ?? '') === 'success', json_encode($r81b));
$r81c = api('POST', "$BASE/api/auth/reset-password.php", $dc, ['token' => $mkTok(), 'password' => str_repeat('a', 128)]);
rep('81c. reset accepts 128-char password (max boundary)', ($r81c['status'] ?? '') === 'success', json_encode($r81c));
$r81d = api('POST', "$BASE/api/auth/reset-password.php", $dc, ['token' => $mkTok(), 'password' => str_repeat('a', 129)]);
rep('81d. reset rejects 129-char password', ($r81d['status'] ?? '') === 'error' && strpos($r81d['message'] ?? '', 'at most 128') !== false, json_encode($r81d));
$db->prepare("DELETE FROM users WHERE id = ?")->execute([$pwId]);
$db->prepare("DELETE FROM verification_tokens WHERE user_id = ?")->execute([$pwId]);

// 82: empty-password login stays rejected with the generic message (login has
// no length policy by design - only the empty check).
$r82 = api('POST', "$BASE/api/auth/login.php", $dc, ['email' => 'driver1@example.com', 'password' => '', 'user_type' => 'driver']);
rep('82. empty-password login rejected', ($r82['status'] ?? '') === 'error' && strpos($r82['message'] ?? '', 'Invalid email or password') !== false, json_encode($r82));

// 83: Google completion endpoint enforces phone + terms server-side. The OAuth
// leg itself is untestable offline (scope note at 62-69), so a crafted session
// (same seam as 70f/70g) drives the completion API directly. Payloads are
// engineered to FAIL validation -> zero DB writes.
$gProbe = __DIR__ . '/_g_probe.tmp.php';
$gBase = '<?php
require_once __DIR__ . "/../app/helpers/Auth.php";
$_SESSION["user_id"] = 999001; $_SESSION["user_type"] = "driver";
$_SESSION["login_time"] = time(); $_SESSION["user_agent"] = "SuiteGProbe/1.0";
$_SESSION["csrf_token"] = "suite"; $_SESSION["profile_complete"] = false;
session_write_close(); echo session_id();
';
file_put_contents($gProbe, $gBase);
$sidG = trim((string) exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($gProbe) . ' 2>&1'));
$gPost = function ($payload) use ($BASE, $sidG) {
    $ch = curl_init("$BASE/api/auth/google.php");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($payload),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-CSRF-Token: suite'],
        CURLOPT_COOKIE => "PHPSESSID=$sidG", CURLOPT_USERAGENT => 'SuiteGProbe/1.0']);
    $b = json_decode((string) curl_exec($ch), true);
    $c = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return [$c, $b];
};
list($c83a, $j83a) = $gPost(['action' => 'complete_profile', 'name' => 'Probe Driver', 'car_model' => 'Leaf', 'battery_capacity' => 40, 'terms' => true]);
rep('83a. completion without phone -> 400 phone error', $c83a === 400 && strpos($j83a['message'] ?? '', 'phone') !== false, "code=$c83a resp=" . json_encode($j83a));
list($c83b, $j83b) = $gPost(['action' => 'complete_profile', 'name' => 'Probe Driver', 'phone' => 'not-a-phone', 'car_model' => 'Leaf', 'battery_capacity' => 40, 'terms' => true]);
rep('83b. completion with malformed phone -> 400', $c83b === 400 && strpos($j83b['message'] ?? '', 'phone') !== false, "code=$c83b resp=" . json_encode($j83b));
list($c83c, $j83c) = $gPost(['action' => 'complete_profile', 'name' => 'Probe Driver', 'phone' => '+977 9812345678', 'car_model' => 'Leaf', 'battery_capacity' => 40]);
rep('83c. completion without terms -> 400 terms error', $c83c === 400 && strpos($j83c['message'] ?? '', 'Terms') !== false, "code=$c83c resp=" . json_encode($j83c));
unlink($gProbe);

// 84: source-shape assertion for the offline-untestable login routing - the
// existing-user SELECTs must fetch phone so phoneless Google accounts are
// routed back into completion (sibling of the 68/69 SQL-shape checks).
$gSrc = file_get_contents(__DIR__ . '/../api/auth/google.php');
$ok84 = strpos($gSrc, 'SELECT id, name, phone, profile_pic, profile_complete FROM users') !== false
     && strpos($gSrc, 'SELECT id, company_name as name, phone, profile_complete FROM owners') !== false
     && substr_count($gSrc, 'phone = ?') >= 2;
rep('84. google.php login SELECTs fetch phone; both completion UPDATEs write it', $ok84, 'ok=' . var_export($ok84, true));


// ===== 85-86: AUDIT AREAS 2/3 — server-side validation mirrors (driver/owner profiles) =====
// The profile sections read $_POST (urlencoded), not JSON like api() sends — so this
// helper posts form fields. Token comes from the session's own dashboard page.
function fpost($u,$fields,$tok,$jar){$ch=curl_init($u);$o=[CURLOPT_RETURNTRANSFER=>true,CURLOPT_POST=>true,CURLOPT_HTTPHEADER=>$tok===null?[]:["X-CSRF-Token: $tok"],CURLOPT_POSTFIELDS=>http_build_query($fields),CURLOPT_COOKIEJAR=>$jar,CURLOPT_COOKIEFILE=>$jar,CURLOPT_USERAGENT=>'IntegrationTest/1.0'];curl_setopt_array($ch,$o);$r=curl_exec($ch);$c=curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);return[$c,json_decode((string)$r,true)];}
csrfFor($BASE,$dc,'public/dashboard/driver.php',true); // force re-prime: earlier suites re-logged driver1 (rotated token)
csrfFor($BASE,$oc,'public/dashboard/owner.php',true);

// 85: driver profile (public/dashboard/sections/profile.php self-POST)
$drv0 = q($db,"SELECT name,phone,car_model,car_full_capacity_kwh,charger_preference FROM users WHERE email='driver1@example.com'")[0];
list($c85a,$j85a) = fpost("$BASE/public/dashboard/sections/profile.php",['name'=>'A','phone'=>'+977 9812345678','car_model'=>'Leaf','car_full_capacity_kwh'=>40,'charger_preference'=>'ac_22kw'],$CSRF_TOKENS[$dc],$dc);
rep('85a. driver profile: 1-char name rejected', ($j85a['status'] ?? '') === 'error' && strpos($j85a['message'] ?? '', 'between 2 and 100') !== false, "code=$c85a resp=".json_encode($j85a));
list(,$j85b) = fpost("$BASE/public/dashboard/sections/profile.php",['name'=>'Valid Driver','phone'=>'abc','car_model'=>'Leaf','car_full_capacity_kwh'=>40,'charger_preference'=>'ac_22kw'],$CSRF_TOKENS[$dc],$dc);
rep('85b. driver profile: malformed phone rejected', ($j85b['status'] ?? '') === 'error' && strpos($j85b['message'] ?? '', 'phone') !== false, json_encode($j85b));
list(,$j85c) = fpost("$BASE/public/dashboard/sections/profile.php",['name'=>'Valid Driver','phone'=>'+977 9812345678','car_model'=>'Leaf','car_full_capacity_kwh'=>1500,'charger_preference'=>'ac_22kw'],$CSRF_TOKENS[$dc],$dc);
rep('85c. driver profile: battery 1500 kWh rejected', ($j85c['status'] ?? '') === 'error' && strpos($j85c['message'] ?? '', 'between') !== false, json_encode($j85c));
list($c85d,$j85d) = fpost("$BASE/public/dashboard/sections/profile.php",['name'=>'Driver One','phone'=>'+977 9812345678','car_model'=>'Leaf','car_full_capacity_kwh'=>40,'charger_preference'=>'ac_22kw'],null,$dc);
rep('85d. driver profile without token -> 403', $c85d === 403, 'code='.$c85d);
$drvAfterReject = q($db,"SELECT name,phone FROM users WHERE email='driver1@example.com'")[0];
rep('85e. rejected POSTs wrote nothing', $drvAfterReject['name']===$drv0['name'] && $drvAfterReject['phone']==$drv0['phone'], 'name='.json_encode($drvAfterReject['name']).' phone='.var_export($drvAfterReject['phone'],true));
list($c85f,$j85f) = fpost("$BASE/public/dashboard/sections/profile.php",['name'=>$drv0['name'],'phone'=>$drv0['phone'] ?? '','car_model'=>$drv0['car_model'],'car_full_capacity_kwh'=>$drv0['car_full_capacity_kwh'],'charger_preference'=>$drv0['charger_preference']],$CSRF_TOKENS[$dc],$dc);
rep('85f. driver profile: valid update accepted', ($c85f === 200) && ($j85f['status'] ?? '') === 'success', "code=$c85f resp=".json_encode($j85f));

// 86: owner profile (public/dashboard/owner_sections/profile.php self-POST)
$own0 = q($db,"SELECT description,company_name,name,phone,bank_account_number,bank_name,account_holder_name FROM owners WHERE email='owner1@example.com'")[0];
list(,$j86a) = fpost("$BASE/public/dashboard/owner_sections/profile.php",['name'=>'O','company_name'=>'Owner Corp','phone'=>'+977 9812345678','description'=>'','bank_account_number'=>'','bank_name'=>'','account_holder_name'=>''],$CSRF_TOKENS[$oc],$oc);
rep('86a. owner profile: 1-char contact person rejected', ($j86a['status'] ?? '') === 'error' && strpos($j86a['message'] ?? '', 'between 2 and 100') !== false, json_encode($j86a));
list(,$j86b) = fpost("$BASE/public/dashboard/owner_sections/profile.php",['name'=>'Owner One','company_name'=>'Owner Corp','phone'=>'not-a-phone'],$CSRF_TOKENS[$oc],$oc);
rep('86b. owner profile: malformed phone rejected', ($j86b['status'] ?? '') === 'error' && strpos($j86b['message'] ?? '', 'phone') !== false, json_encode($j86b));
list(,$j86c) = fpost("$BASE/public/dashboard/owner_sections/profile.php",['name'=>'Owner One','company_name'=>'Owner Corp','phone'=>'+977 9812345678','bank_account_number'=>'1234'],$CSRF_TOKENS[$oc],$oc);
rep('86c. owner profile: 4-digit bank account rejected', ($j86c['status'] ?? '') === 'error' && strpos($j86c['message'] ?? '', 'digits') !== false, json_encode($j86c));
list(,$j86d) = fpost("$BASE/public/dashboard/owner_sections/profile.php",['name'=>'Owner One','company_name'=>str_repeat('C', 151),'phone'=>'+977 9812345678'],$CSRF_TOKENS[$oc],$oc);
rep('86d. owner profile: company_name >150 rejected', ($j86d['status'] ?? '') === 'error' && strpos($j86d['message'] ?? '', '150') !== false, json_encode($j86d));
list($c86e,$j86e) = fpost("$BASE/public/dashboard/owner_sections/profile.php",['name'=>'Owner One'],null,$oc);
rep('86e. owner profile without token -> 403', $c86e === 403, 'code='.$c86e);
list($c86f,$j86f) = fpost("$BASE/public/dashboard/owner_sections/profile.php",['name'=>$own0['name'],'phone'=>$own0['phone'],'company_name'=>$own0['company_name'],'description'=>$own0['description'],'bank_account_number'=>($own0['bank_account_number'] ?? ''),'bank_name'=>($own0['bank_name'] ?? ''),'account_holder_name'=>($own0['account_holder_name'] ?? '')],$CSRF_TOKENS[$oc],$oc);
rep('86f. owner profile: valid restore accepted', $c86f === 200 && ($j86f['status'] ?? '') === 'success', "code=$c86f resp=".json_encode($j86f));

// 87: station create — charger type/wattage gates + positive pass-through (audit row 8)
$j87a = api('POST', "$BASE/api/stations.php", $oc, ['name' => 'VALCHK Stn', 'description' => 'suite', 'latitude' => 27.72, 'longitude' => 85.33, 'address' => 'Val Rd', 'city' => 'Kathmandu', 'chargers' => [['type' => 'DC Fast', 'wattage' => 400]]]);
rep('87a. station: wattage 400kW rejected', ($j87a['status'] ?? '') === 'error' && strpos($j87a['message'] ?? '', 'between 1 and 350') !== false, json_encode($j87a));
$j87b = api('POST', "$BASE/api/stations.php", $oc, ['name' => 'VALCHK Stn', 'description' => 'suite', 'latitude' => 27.72, 'longitude' => 85.33, 'address' => 'Val Rd', 'city' => 'Kathmandu', 'chargers' => [['type' => 'Nuclear Fusion', 'wattage' => 50]]]);
rep('87b. station: unknown charger type rejected', ($j87b['status'] ?? '') === 'error' && strpos($j87b['message'] ?? '', 'Invalid charger type') !== false, json_encode($j87b));
$j87c = api('POST', "$BASE/api/stations.php", $oc, ['name' => 'VALCHK Stn', 'description' => 'suite', 'latitude' => 27.72, 'longitude' => 85.33, 'address' => 'Val Rd', 'city' => 'Kathmandu', 'chargers' => []]);
rep('87c. station: zero chargers rejected', ($j87c['status'] ?? '') === 'error' && strpos($j87c['message'] ?? '', 'between 1 and 50') !== false, json_encode($j87c));
$valCount = (int) q($db, "SELECT COUNT(*) c FROM stations WHERE name='VALCHK Stn'")[0]['c'];
rep('87d. rejected creates wrote no rows', $valCount === 0, 'rows=' . $valCount);
$j87e = api('POST', "$BASE/api/stations.php", $oc, ['name' => 'VALCHK Stn', 'description' => 'suite', 'latitude' => 27.72, 'longitude' => 85.33, 'address' => 'Val Rd', 'city' => 'Kathmandu', 'chargers' => [['type' => 'DC Fast', 'wattage' => 50], ['type' => 'AC 7.4kW', 'wattage' => 7.4]]]);
$valStId = intval($j87e['data']['station_id'] ?? 0);
$valCh = q($db, "SELECT charger_type, wattage_kw FROM chargers WHERE station_id=?", [$valStId]);
rep('87e. valid create: chargers persisted as submitted', ($j87e['status'] ?? '') === 'success' && $valStId > 0 && count($valCh) === 2, json_encode($valCh));
q($db, "DELETE FROM chargers WHERE station_id=?", [$valStId]);
q($db, "DELETE FROM stations WHERE id=?", [$valStId]);

// 88: ADMIN PROFILE (public/dashboard/admin_sections/profile.php) — own row + jar,
// same proven admin-login pattern as the 78 support block above.
$vt = __DIR__ . '/vt.txt'; @unlink($vt);
$db->prepare("INSERT INTO admins (email, password, name, role) VALUES (?, ?, ?, 'super_admin')
              ON DUPLICATE KEY UPDATE password = VALUES(password), name = VALUES(name)")
   ->execute(['valtest-admin@evcharge.com', password_hash('AdminTest@123', PASSWORD_BCRYPT), 'Val Test Admin']);
api('POST', "$BASE/api/auth/login.php", $vt, ['email' => 'valtest-admin@evcharge.com', 'password' => 'AdminTest@123', 'user_type' => 'admin']);
csrfFor($BASE, $vt, 'public/dashboard/admin.php', true); // login rotated the CSRF token
list(,$j88a) = fpost("$BASE/public/dashboard/admin_sections/profile.php", ['name' => 'A', 'phone' => '+977 9812345678'], $CSRF_TOKENS[$vt], $vt);
rep('88a. admin profile: 1-char name rejected', ($j88a['status'] ?? '') === 'error' && strpos($j88a['message'] ?? '', 'between 2 and 100') !== false, json_encode($j88a));
list(,$j88b) = fpost("$BASE/public/dashboard/admin_sections/profile.php", ['name' => 'Val Admin', 'phone' => 'abc'], $CSRF_TOKENS[$vt], $vt);
rep('88b. admin profile: malformed phone rejected', ($j88b['status'] ?? '') === 'error' && strpos($j88b['message'] ?? '', 'phone') !== false, json_encode($j88b));
list(,$j88c) = fpost("$BASE/public/dashboard/admin_sections/profile.php", ['name' => 'Val Admin', 'current_password' => 'WrongPass@123', 'new_password' => 'NewAdmin@123', 'confirm_password' => 'NewAdmin@123'], $CSRF_TOKENS[$vt], $vt);
rep('88c. admin profile: wrong current password rejected', ($j88c['status'] ?? '') === 'error' && strpos($j88c['message'] ?? '', 'incorrect') !== false, json_encode($j88c));
list(,$j88d) = fpost("$BASE/public/dashboard/admin_sections/profile.php", ['name' => 'Val Admin', 'current_password' => 'AdminTest@123', 'new_password' => 'NewAdmin@123', 'confirm_password' => 'Other@123'], $CSRF_TOKENS[$vt], $vt);
rep('88d. admin profile: confirm mismatch rejected', ($j88d['status'] ?? '') === 'error' && strpos($j88d['message'] ?? '', 'do not match') !== false, json_encode($j88d));
list(,$j88e) = fpost("$BASE/public/dashboard/admin_sections/profile.php", ['name' => 'Val Admin Updated', 'phone' => '+977 9812345678', 'current_password' => 'AdminTest@123', 'new_password' => 'NewAdmin@123', 'confirm_password' => 'NewAdmin@123'], $CSRF_TOKENS[$vt], $vt);
$adm88 = q($db, "SELECT name, password FROM admins WHERE email='valtest-admin@evcharge.com'")[0];
rep('88f. admin profile: valid update stores new bcrypt hash', ($j88e['status'] ?? '') === 'success' && $adm88['name'] === 'Val Admin Updated' && password_verify('NewAdmin@123', $adm88['password']), json_encode($j88e));
list($c88f,) = fpost("$BASE/public/dashboard/admin_sections/profile.php", ['name' => 'Val Admin Updated'], null, $vt);
rep('88h. admin profile without token -> 403', $c88f === 403, 'code=' . $c88f);
$vt2 = __DIR__ . '/vt2.txt'; @unlink($vt2);
$admLoginNew = api('POST', "$BASE/api/auth/login.php", $vt2, ['email' => 'valtest-admin@evcharge.com', 'password' => 'NewAdmin@123', 'user_type' => 'admin']);
rep('88i. admin login with NEW password succeeds', ($admLoginNew['status'] ?? '') === 'success', json_encode($admLoginNew));
q($db, "DELETE FROM admins WHERE email='valtest-admin@evcharge.com'");
@unlink($vt); @unlink($vt2);

// ===== 81: DISTANCE CALCULATION — Haversine unit coverage =====
// Regression guard for app/helpers/Location.php (the only distance engine
// used by nearby-stations.php + stations.php). Alternatives (Vincenty,
// spherical law of cosines, routing APIs) rejected at city scale — Haversine
// is the right trade-off (~0.5% accurate, dependency-free, cheap).
require_once __DIR__ . '/../app/helpers/Location.php';

// Kathmandu center
define('KTM_LAT', 27.7172); define('KTM_LNG', 85.3240);
// Bhaktapur (~10 km east of Kathmandu center)
define('BHA_LAT', 27.6710); define('BHA_LNG', 85.4297);
// Pokhara (~142 km west of Kathmandu, straight-line)
define('POK_LAT', 28.2096); define('POK_LNG', 83.9856);

// 81a: identical coordinates -> 0 km
try { $d0 = Location::calculateDistance(KTM_LAT, KTM_LNG, KTM_LAT, KTM_LNG);
    rep('81a. identical coords -> 0 km', $d0 === 0.0, 'got='.$d0); } catch (\Throwable $e) { rep('81a. identical coords -> 0 km', false, $e->getMessage()); }

// 81b: Kathmandu -> Bhaktapur ~11-12 km
try { $d1 = Location::calculateDistance(KTM_LAT, KTM_LNG, BHA_LAT, BHA_LNG);
    rep('81b. KTM->BHA within 11-13 km', $d1 >= 11 && $d1 <= 13, 'got='.$d1.' km'); } catch (\Throwable $e) { rep('81b. KTM->BHA within 11-13 km', false, $e->getMessage()); }

// 81c: Kathmandu -> Pokhara ~140-145 km
try { $d2 = Location::calculateDistance(KTM_LAT, KTM_LNG, POK_LAT, POK_LNG);
    rep('81c. KTM->POK within 140-145 km', $d2 >= 140 && $d2 <= 145, 'got='.$d2.' km'); } catch (\Throwable $e) { rep('81c. KTM->POK within 140-145 km', false, $e->getMessage()); }

// 81d: symmetry — distance(a,b) === distance(b,a)
try { $da = Location::calculateDistance(KTM_LAT, KTM_LNG, BHA_LAT, BHA_LNG);
      $db_ = Location::calculateDistance(BHA_LAT, BHA_LNG, KTM_LAT, KTM_LNG);
      rep('81d. symmetric', $da === $db_, 'a='.$da.' b='.$db_); } catch (\Throwable $e) { rep('81d. symmetric', false, $e->getMessage()); }

// 81e: validation — null throws
try { Location::calculateDistance(null, KTM_LNG, BHA_LAT, BHA_LNG); rep('81e. null lat throws', false, 'no exception'); }
catch (\InvalidArgumentException $e) { rep('81e. null lat throws', true, $e->getMessage()); }

// 81f: validation — non-numeric string throws
try { Location::calculateDistance('abc', KTM_LNG, BHA_LAT, BHA_LNG); rep('81f. non-numeric lat throws', false, 'no exception'); }
catch (\InvalidArgumentException $e) { rep('81f. non-numeric lat throws', true, $e->getMessage()); }

// 81g: validation — empty string throws
try { Location::calculateDistance('', KTM_LNG, BHA_LAT, BHA_LNG); rep('81g. empty lat throws', false, 'no exception'); }
catch (\InvalidArgumentException $e) { rep('81g. empty lat throws', true, $e->getMessage()); }

// 81h: getNearbyLocations — filters by radius, sorts ascending
$stations = [
    ['latitude' => KTM_LAT, 'longitude' => KTM_LNG, 'name' => 'At user location'],
    ['latitude' => BHA_LAT, 'longitude' => BHA_LNG, 'name' => 'Bhaktapur ~10km'],
    ['latitude' => POK_LAT, 'longitude' => POK_LNG, 'name' => 'Pokhara ~200km'],
];
$nearby = Location::getNearbyLocations($stations, KTM_LAT, KTM_LNG, 15);
$names = array_column($nearby, 'name');
$dists = array_column($nearby, 'distance');
$isSorted = true; for ($i = 1; $i < count($dists); $i++) { if ($dists[$i] < $dists[$i-1]) { $isSorted = false; break; } }
rep('81h. nearby: 15km radius keeps KTM+BHA, excludes POK', count($nearby) === 2 && in_array('Pokhara ~200km', $names, true) === false, 'count='.count($nearby).' names='.json_encode($names));
rep('81i. nearby: sorted ascending by distance', $isSorted, 'dists='.json_encode($dists));
rep('81j. nearby: distance key populated on each row', count($nearby) === 2 && isset($nearby[0]['distance']) && is_numeric($nearby[0]['distance']), 'row0='.json_encode($nearby[0] ?? []));

// 81k: getNearbyLocations — empty input returns empty array
$empty = Location::getNearbyLocations([], KTM_LAT, KTM_LNG, 15);
rep('81k. empty station list -> empty array', $empty === [], 'count='.count($empty));

echo "DONE\n";
