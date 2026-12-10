<?php
// Run: php tests/SetupDefaultsTest.php  (no framework needed)
require __DIR__ . '/../components/SetupDefaults.php';
use app\components\SetupDefaults;
$fail = 0;
function check($name, $got, $want) { global $fail; if ($got !== $want) { $fail++; echo "FAIL $name: got " . var_export($got, true) . "\n"; } }
$l = fn(array $titles) => array_map(fn($id, $t) => ['id' => $id, 'title' => $t], array_keys($titles), $titles);
$lists = [
    'products' => $l([1 => 'ePMP 3000', 4 => 'NanoBeam 5AC Gen2']),
    'stocks' => $l([1 => 'Main', 2 => 'Customer premises', 3 => 'Network site premises']),
    'types' => $l([1 => 'Router', 7 => 'CPE', 8 => 'PTMP']),
    'groups' => $l([3 => 'Towers', 1 => 'Main']),
    'vendors' => $l([1 => 'MikroTik', 6 => 'Ubiquiti', 8 => 'Other']),
];
$s = SetupDefaults::suggest($lists, ['super-administrator', 'administrator', null, 'engineer']);
check('product: first when none named CPE', $s['default_product_id']['value'], 1);
check('customer stock', $s['stock_customer_id']['value'], 2);
check('new-items stock', $s['stock_new_id']['value'], 1);
check('type CPE', $s['hardware_type_id']['value'], 7);
check('group: lowest id', $s['hardware_group_id']['value'], 1);
check('vendor Other', $s['hardware_vendor_id']['value'], 8);
check('roles', $s['write_roles']['value'], 'super-administrator,administrator');
check('first product is a guess', $s['default_product_id']['sure'], false);
check('customer stock sure', $s['stock_customer_id']['sure'], true);
check('one of two groups is a guess', $s['hardware_group_id']['sure'], false);
check('vendor Other sure', $s['hardware_vendor_id']['sure'], true);

$s = SetupDefaults::suggest(['products' => $l([2 => 'Router', 5 => 'Generic CPE kit']), 'stocks' => $l([4 => 'Warehouse']), 'types' => null, 'groups' => [], 'vendors' => $l([3 => 'Cambium'])], ['Engineer']);
check('test CPE product skipped', SetupDefaults::suggest(['products' => $l([3 => 'TEST sub-CPE', 9 => 'Outdoor CPE'])], [])['default_product_id']['value'], 9);
check('product named CPE', $s['default_product_id']['value'], 5);
check('no customer stock', $s['stock_customer_id']['value'], null);
check('new stock without customer stock', $s['stock_new_id']['value'], 4);
check('warehouse stock sure', $s['stock_new_id']['sure'], true);
check('site stock only a guess', SetupDefaults::suggest(['stocks' => $l([2 => 'Customer premises', 3 => 'Network site'])], [])['stock_new_id'], ['value' => 3, 'why' => 'Network site — first stock that is not the customer one', 'sure' => false]);
check('type unreadable', $s['hardware_type_id'], ['value' => null, 'why' => 'the list could not be read from the API', 'sure' => false]);
check('no groups', $s['hardware_group_id']['value'], null);
check('vendor: first', $s['hardware_vendor_id']['value'], 3);
check('first vendor is a guess', $s['hardware_vendor_id']['sure'], false);
check('product named CPE is sure', $s['default_product_id']['sure'], true);
check('roles fallback', $s['write_roles']['value'], 'super-administrator');

check('listOf', SetupDefaults::listOf([['id' => '3', 'name' => 'B'], ['id' => 1, 'title' => 'A'], ['x' => 1], 'junk']), [['id' => 1, 'title' => 'A'], ['id' => 3, 'title' => 'B']]);
check('listOf error', SetupDefaults::listOf('error'), null);
echo $fail ? "$fail failed\n" : "all passed\n";
exit($fail ? 1 : 0);
