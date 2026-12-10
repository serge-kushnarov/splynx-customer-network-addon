<?php
// Run: php tests/PingHistoryTest.php  (needs pdo_sqlite; no framework)
require __DIR__ . '/../components/Net.php';
require __DIR__ . '/../components/PingHistory.php';
require __DIR__ . '/../models/Ipam.php';
require __DIR__ . '/../components/PageCache.php';
require __DIR__ . '/../components/DirectAccess.php';
require __DIR__ . '/../components/Sessions.php';
use app\components\Sessions;
use app\components\DirectAccess;
use app\components\PageCache;
use app\components\Net;
use app\components\PingHistory;
use app\models\Ipam;
$fail = 0;
function check($name, $got, $want) { global $fail; if ($got !== $want) { $fail++; echo "FAIL $name: got " . var_export($got, true) . "\n"; } }

// sampleOf: what counts as a new check
$now = 1800000000;
$d = ['id' => 7, 'is_ping' => '1', 'ping_state' => 'up', 'ping_time' => $now - 60, 'deleted' => '0'];
check('new up check', PingHistory::sampleOf($d, 0, $now), [7, $now - 60, true]);
check('same check twice', PingHistory::sampleOf($d, $now - 60, $now), null);
check('ping off', PingHistory::sampleOf(['is_ping' => '0'] + $d, 0, $now), null);
check('deleted', PingHistory::sampleOf(['deleted' => '1'] + $d, 0, $now), null);
check('never checked', PingHistory::sampleOf(['ping_time' => 0] + $d, 0, $now), null);
check('future time', PingHistory::sampleOf(['ping_time' => $now + 3600] + $d, 0, $now), null);
check('down', PingHistory::sampleOf(['ping_state' => 'down'] + $d, 0, $now)[2], false);
check('odd state', PingHistory::sampleOf(['ping_state' => ''] + $d, 0, $now), null);

// record + buckets: a stalled pinger (same ping_time) adds nothing
$h = new PingHistory(':memory:');
$t0 = intdiv($now, 900) * 900;            // start of a 15-min bucket
check('first run', $h->record([['ping_time' => $t0 + 10] + $d], $t0 + 20), 1);
check('stalled', $h->record([['ping_time' => $t0 + 10] + $d], $t0 + 80), 0);
check('next check down', $h->record([['ping_time' => $t0 + 190, 'ping_state' => 'down'] + $d], $t0 + 200), 1);
check('other bucket', $h->record([['ping_time' => $t0 + 1000] + $d], $t0 + 1010), 1);
check('buckets', $h->buckets([7, 8], $t0 - 1), [7 => [$t0 => ['up' => 1, 'down' => 1], $t0 + 900 => ['up' => 1, 'down' => 0]]]);
check('no ids', $h->buckets([], 0), []);
// old buckets are swept
$later = $t0 + 40 * 86400;
$h->record([['ping_time' => $later + 10] + $d], $later + 20);
check('swept', array_keys($h->buckets([7], 0)[7] ?? []), [$later]);

// bar: slots, states, totals
$slot = 900;
$end = $t0 + 899;                          // "now" inside bucket $t0
$b = PingHistory::bar([$t0 => ['up' => 4, 'down' => 1], $t0 - 900 => ['up' => 0, 'down' => 5], $t0 - 1800 => ['up' => 5, 'down' => 0], $t0 - 99999 => ['up' => 9, 'down' => 0]], $end, 3600, $slot);
check('slot count', count($b['slots']), 4);
check('states', array_column($b['slots'], 'state'), ['none', 'up', 'down', 'partial']);
check('last slot is now', $b['slots'][3]['from'], $t0);
check('totals ignore out of range', [$b['up'], $b['down']], [9, 6]);
check('pct', $b['pct'], 60.0);
check('last down', $b['lastDown'], $t0);
check('empty bar', PingHistory::bar([], $end, 3600, $slot)['pct'], null);
// 7-day view: 2-hour slots sum 15-min buckets
$b7 = PingHistory::bar([$t0 => ['up' => 1, 'down' => 0], $t0 - 900 => ['up' => 1, 'down' => 0]], $end, 604800, 7200);
check('7d slots', count($b7['slots']), 84);
check('7d sum', array_sum(array_column($b7['slots'], 'up')), 2);

// Ipam::refusal
$found = ['network' => ['id' => 19, 'network' => '10.150.40.0', 'mask' => 28], 'row' => ['id' => 1, 'ip' => '10.150.40.4', 'customer_id' => 0, 'title' => '']];
check('free row', Ipam::refusal($found, '10.150.40.4', [77]), null);
check('booked by route of this customer', Ipam::refusal(['row' => ['customer_id' => 77, 'title' => ''] + $found['row']] + $found, '10.150.40.4', [77]), null);
check('other customer', Ipam::refusal(['row' => ['customer_id' => 5] + $found['row']] + $found, '10.150.40.4', [77, 78]), 'IP 10.150.40.4 is booked in IPAM for customer #5.');
check('titled', Ipam::refusal(['row' => ['customer_id' => 77, 'title' => 'Office'] + $found['row']] + $found, '10.150.40.4', [77]), 'IP 10.150.40.4 is already booked in IPAM as "Office".');
check('no row', Ipam::refusal(['row' => null] + $found, '10.150.40.4', [77]), null);
check('no network', Ipam::refusal(null, '10.150.40.4', [77]), null);

// ticks: every 3 h of local time on a 24 h bar, every midnight on a 7 d bar
date_default_timezone_set('UTC');
$n = 1800000000 - (1800000000 % 86400) + 13 * 3600 + 600;   // 13:10 UTC
$tk = PingHistory::ticks($n, 86400, 900, 3, 'H:i');
check('24h tick labels', array_column($tk, 'label'), ['15:00', '18:00', '21:00', '00:00', '03:00', '06:00', '09:00', '12:00']);
check('24h ticks inside', min(array_column($tk, 'pct')) > 0 && max(array_column($tk, 'pct')) < 100, true);
$t7 = PingHistory::ticks($n, 604800, 7200, 24, 'd.m');
check('7d ticks', count($t7), 7);
check('7d first at midnight', substr((string)$t7[0]['label'], 2, 1), '.');

// PageCache: saved copy, TTL, version ignores the ping time
$dir = sys_get_temp_dir() . '/cn-cache-test-' . getmypid();
$pc = new PageCache($dir);
$snapA = ['customer' => ['id' => 77], 'rows' => [['ip' => '10.0.0.2', 'status' => ['code' => 'up', 'since' => 100]]], 'possible' => []];
$saved = $pc->write(77, $snapA, 1000);
check('read back', $pc->read(77, 1010)['version'], $saved['version']);
check('too old', $pc->read(77, 1000 + PageCache::TTL + 1), null);
$snapB = $snapA; $snapB['rows'][0]['status']['since'] = 400;
check('ping time is no change', PageCache::version($snapB), $saved['version']);
$snapC = $snapA; $snapC['rows'][0]['status']['code'] = 'down';
check('status is a change', PageCache::version($snapC) !== $saved['version'], true);
$pc->drop(77);
check('dropped', $pc->read(77, 1010), null);
@rmdir($dir);

// customer id from the card URL
check('referrer card', Net::customerFromReferrer('https://splynx.example/admin/customers/view?id=77', 'splynx.example'), '77');
check('referrer card hash', Net::customerFromReferrer('https://splynx.example/admin/customers/view?id=77#Devices', 'splynx.example'), '77');
check('referrer other host', Net::customerFromReferrer('https://evil.example/admin/customers/view?id=77', 'splynx.example'), null);
check('referrer other page', Net::customerFromReferrer('https://splynx.example/admin/tickets/view?id=77', 'splynx.example'), null);
check('referrer junk id', Net::customerFromReferrer('https://splynx.example/admin/customers/view?id=7x', 'splynx.example'), null);
check('no referrer', Net::customerFromReferrer('', 'splynx.example'), null);

// IPAM picker: network order and free rows
$nets = [
    ['id' => 1, 'network' => '100.160.10.0', 'mask' => 24, 'title' => 'CGNAT', 'type_of_usage' => 'pool'],
    ['id' => 4, 'network' => '172.16.96.32', 'mask' => 27, 'title' => 'mgmt', 'type_of_usage' => 'management'],
    ['id' => 11, 'network' => '172.16.98.0', 'mask' => 26, 'title' => 'cust', 'type_of_usage' => 'static'],
    ['id' => 19, 'network' => '10.150.40.0', 'mask' => 28, 'title' => 'WW', 'type_of_usage' => 'static'],
];
check('choices order', array_column(Ipam::choices($nets, ['10.150.40.0/28']), 'id'), [19, 11, 4, 1]);
check('choices own flag', Ipam::choices($nets, ['10.150.40.0/28'])[0]['own'], true);
$rows = [
    ['ip' => '172.16.98.0', 'customer_id' => 0, 'is_used' => '0', 'title' => ''],
    ['ip' => '172.16.98.5', 'customer_id' => 0, 'is_used' => '0', 'title' => ''],
    ['ip' => '172.16.98.2', 'customer_id' => 0, 'is_used' => '0', 'title' => ''],
    ['ip' => '172.16.98.3', 'customer_id' => 0, 'is_used' => '1', 'title' => ''],
    ['ip' => '172.16.98.4', 'customer_id' => 12, 'is_used' => '1', 'title' => ''],
    ['ip' => '172.16.98.6', 'customer_id' => 77, 'is_used' => '1', 'title' => ''],
    ['ip' => '172.16.98.7', 'customer_id' => 77, 'is_used' => '1', 'title' => 'Router'],
    ['ip' => '172.16.98.8', 'customer_id' => 0, 'is_used' => '0', 'title' => ''],
    ['ip' => '172.16.98.63', 'customer_id' => 0, 'is_used' => '0', 'title' => ''],
];
check('free rows', Ipam::freeRows($rows, '172.16.98.0/26', [77], ['172.16.98.8' => true]), ['172.16.98.2', '172.16.98.5', '172.16.98.6']);
check('free rows limit', Ipam::freeRows($rows, '172.16.98.0/26', [77], [], 2), ['172.16.98.2', '172.16.98.5']);

// Direct access: one scheme
$f = sys_get_temp_dir() . '/cn-access-' . getmypid() . '.json';
$da = new DirectAccess($f);
check('access empty', $da->all(), []);
$da->set(86, 'https'); $da->set(87, 'http');
check('access scheme', [DirectAccess::scheme($da->all()[86]), DirectAccess::scheme($da->all()[87])], ['https', 'http']);
$da->set(86, '');
check('access off forgets', array_keys($da->all()), [87]);
@unlink($f);
check('link', DirectAccess::link('10.0.0.2', ['http' => false, 'https' => true]), 'https://10.0.0.2/');
check('link both (old file) = https', DirectAccess::link('10.0.0.2', ['http' => true, 'https' => true]), 'https://10.0.0.2/');
check('link none', DirectAccess::link('10.0.0.2', null), null);
check('link not an ip', DirectAccess::link('javascript:x', ['http' => true, 'https' => false]), null);

// hourly chart series
$now = 1000 * 3600 + 1800;
$h = PingHistory::hourly([(999 * 3600) => ['up' => 3, 'down' => 1], (999 * 3600 + 900) => ['up' => 2, 'down' => 0], (1000 * 3600) => ['up' => 1, 'down' => 0], 5 => ['up' => 9, 'down' => 9]], $now, 3);
check('hourly length', count($h), 3);
check('hourly last two', [$h[1]['up'], $h[1]['down'], $h[2]['up']], [5, 1, 1]);
check('hourly oldest empty', [$h[0]['up'], $h[0]['down']], [0, 0]);

// Sessions::match: by MAC first, then IP, only within the device's account
$rows = [['account' => 86, 'deviceId' => 89, 'mac' => '00:00:5e:00:53:13', 'ip' => '10.150.40.5'],
         ['account' => 77, 'deviceId' => 87, 'mac' => '', 'ip' => '10.150.40.10'],
         ['account' => 77, 'deviceId' => 90, 'mac' => '00:00:5E:00:53:20', 'ip' => '10.150.40.12'],
         ['account' => 77, 'deviceId' => 0, 'mac' => '', 'ip' => '10.150.40.9']];
$sess = [['customer_id' => 86, 'service_id' => 68, 'login' => 'G', 'ipv4' => '10.150.40.99', 'mac' => '00005E005313', 'start_session' => '2026-12-10 02:13:27'],
         ['customer_id' => 77, 'service_id' => 60, 'login' => 'W', 'ipv4' => '10.150.40.10', 'mac' => '', 'start_session' => 'x'],
         ['customer_id' => 86, 'service_id' => 70, 'login' => 'X', 'ipv4' => '10.150.40.12', 'mac' => '', 'start_session' => 'x']];
$m = Sessions::match($rows, $sess);
check('session by mac', [$m['devices'][89]['serviceId'], $m['devices'][89]['by']], [68, 'MAC']);
check('session by ip', [$m['devices'][87]['serviceId'], $m['devices'][87]['by']], [60, 'IP']);
check('other account ignored', isset($m['devices'][90]), false);
check('no device id', count($m['devices']), 2);
check('services by id', array_keys($m['services']), [68, 60, 70]);

echo $fail === 0 ? "OK\n" : "$fail failed\n";
exit($fail === 0 ? 0 : 1);
