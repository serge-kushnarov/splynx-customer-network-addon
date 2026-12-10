<?php
// Run: php tests/NetTest.php  (no framework needed)
require __DIR__ . '/../components/Net.php';
use app\components\Net;
$fail = 0;
function check($name, $got, $want) { global $fail; if ($got !== $want) { $fail++; echo "FAIL $name: got " . var_export($got, true) . "\n"; } }
check('single ip', Net::serviceNetworks('172.16.98.10', ''), ['172.16.98.10/32']);
check('route list', Net::serviceNetworks('', '10.250.2.0/29, 10.1.1.1;2001:db8::/64 junk'), ['10.250.2.0/29', '10.1.1.1/32']);
check('mask on ipv4 ignored', Net::serviceNetworks('10.0.0.5/24', ''), ['10.0.0.5/32']);
check('in /29', Net::inCidr('10.250.2.6', '10.250.2.0/29'), true);
check('out /29', Net::inCidr('10.250.2.8', '10.250.2.0/29'), false);
check('/0', Net::inCidr('8.8.8.8', '0.0.0.0/0'), true);
check('bad ip', Net::inCidr('x', '10.0.0.0/8'), false);
check('mac colon', Net::isMac('00:00:5E:00:53:01'), true);
check('mac dash', Net::isMac('00-00-5e-00-53-01'), true);
check('mac cisco', Net::isMac('0000.5e00.5301'), true);
check('mac bare', Net::isMac('00005E005301'), true);
check('mac mixed sep', Net::isMac('00:00-5E:00:53:01'), false);
check('not mac', Net::isMac('SITE-CPE-01-01'), false);
$now = 1800000000;
check('no device', Net::status(null, $now)['code'], 'none');
check('ping off but state up', Net::status(['is_ping' => '0', 'ping_state' => 'up', 'ping_time' => 0], $now)['code'], 'off');
check('never checked', Net::status(['is_ping' => '1', 'ping_state' => 'up', 'ping_time' => 0], $now)['code'], 'unknown');
check('down', Net::status(['is_ping' => '1', 'ping_state' => 'down', 'ping_time' => $now - 60], $now)['code'], 'down');
check('stale', Net::status(['is_ping' => '1', 'ping_state' => 'up', 'ping_time' => $now - 3600], $now)['code'], 'stale');
check('up', Net::status(['is_ping' => '1', 'ping_state' => 'up', 'ping_time' => $now - 60], $now)['code'], 'up');
check('norm mac', Net::normalizeMac('00005e-005301'), '');
check('norm mac2', Net::normalizeMac('0000.5e00.5301'), '00:00:5E:00:53:01');
check('norm mac3', Net::normalizeMac('00-00-5e-00-53-01'), '00:00:5E:00:53:01');
check('hosts /29', Net::hosts('10.0.0.0/29'), ['10.0.0.1','10.0.0.2','10.0.0.3','10.0.0.4','10.0.0.5','10.0.0.6']);
check('hosts /32', Net::hosts('10.0.0.9/32'), ['10.0.0.9']);
check('hosts /20 skipped', Net::hosts('10.0.0.0/20'), []);
check('edge net', Net::isEdgeAddress('10.0.0.0', '10.0.0.0/28'), true);
check('edge bcast', Net::isEdgeAddress('10.0.0.15', '10.0.0.0/28'), true);
check('edge host', Net::isEdgeAddress('10.0.0.1', '10.0.0.0/28'), false);
echo $fail ? "$fail failed\n" : "all passed\n";
exit($fail ? 1 : 0);
