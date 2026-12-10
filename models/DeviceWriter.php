<?php

namespace app\models;

use app\components\Net;
use splynx\v2\helpers\ApiHelper;
use Yii;

/**
 * The only class that writes to Splynx. It creates or edits a customer's device as Splynx already models it:
 * an inventory item (MAC in barcode) assigned to the customer + a Hardware device (IP, parent, ping) + their link.
 * It books the device's IP in IPAM (title, customer, used); it never touches services or billing, and it never deletes.
 *
 * Duplicates are refused with a pointer to the record found: the add-on never takes over a record that
 * exists elsewhere (another customer's item, a tower device).
 */
class DeviceWriter
{
    /** @var array<string,mixed> */
    private array $customer;
    /** @var array<int,array<string,mixed>> */
    private array $accounts;
    /** @var string[] networks of all accounts' services */
    private array $networks;
    private string $adminLogin;

    public function __construct(CustomerNetwork $network, string $adminLogin)
    {
        $this->customer = $network->customer;
        $this->accounts = $network->accounts;
        $this->adminLogin = $adminLogin;
        $this->networks = [];
        foreach ($network->services as $svc) {
            foreach ($svc['networks'] as $cidr) {
                $this->networks[] = $cidr;
            }
        }
    }

    /**
     * Checks one device before any write.
     * @param array<string,mixed> $in  account, description, mac, ip, parent_id, product_id
     * @param array<string,bool> $seenMac MACs used earlier in the same paste
     * @param array<string,bool> $seenIp  IPs used earlier in the same paste
     * @return array{errors:string[],warnings:string[],clean:array<string,mixed>}
     */
    public function check(array $in, array $seenMac = [], array $seenIp = []): array
    {
        $errors = [];
        $warnings = [];
        $account = (int)($in['account'] ?? $this->customer['id']);
        if (!isset($this->accounts[$account])) {
            $errors[] = 'Account is not this customer or one of its sub-accounts.';
        }
        $description = trim((string)($in['description'] ?? ''));
        if ($description === '') {
            $errors[] = 'Description is required (e.g. "Office CPE").';
        } elseif (mb_strlen($description) > 64) {
            $errors[] = 'Description is longer than 64 characters (Splynx Hardware title limit).';
        }

        $itemId = (int)($in['item_id'] ?? 0);
        $stockItem = null;
        $itemMac = '';
        if ($itemId > 0) {
            $stockItem = self::get('admin/inventory/items', $itemId);
            if ($stockItem === null) {
                $errors[] = "Inventory item #{$itemId} does not exist.";
            } elseif (($stockItem['status'] ?? '') !== 'stock' || (int)($stockItem['customer_id'] ?? 0) !== 0) {
                $errors[] = "Inventory item #{$itemId} is not in stock (status {$stockItem['status']}).";
            } elseif (!empty($stockItem['linked_hardware']['id'])) {
                $errors[] = "Inventory item #{$itemId} is already linked to Hardware #{$stockItem['linked_hardware']['id']}.";
            } else {
                foreach (['barcode', 'serial_number'] as $field) {
                    if ($itemMac === '' && Net::isMac($stockItem[$field] ?? null)) {
                        $itemMac = Net::normalizeMac((string)$stockItem[$field]);
                    }
                }
            }
        }

        $macRaw = trim((string)($in['mac'] ?? ''));
        $mac = Net::normalizeMac($macRaw);
        if ($macRaw === '' && $itemMac !== '') {
            $mac = $itemMac;
        }
        if ($itemMac !== '' && $mac !== $itemMac) {
            $errors[] = "Item #{$itemId} carries MAC {$itemMac}: leave MAC empty or type the same one.";
        } elseif ($stockItem !== null && $itemMac === '' && $mac !== '' && trim((string)($stockItem['barcode'] ?? '')) !== '') {
            $warnings[] = "Item #{$itemId} barcode already holds \"{$stockItem['barcode']}\": the MAC will not be stored.";
        }
        if ($macRaw !== '' && $mac === '') {
            $errors[] = "MAC \"{$macRaw}\" is not a MAC address.";
        } elseif ($mac === '') {
            $warnings[] = 'No MAC: the row will show "—" until one is added.';
        } elseif (isset($seenMac[$mac])) {
            $errors[] = "MAC {$mac} appears twice in this paste.";
        } else {
            $found = array_values(array_filter(self::itemsWithMac($mac), fn($f) => (int)$f['id'] !== $itemId));
            if ($found !== []) {
                $f = $found[0];
                $where = !empty($f['customer_id']) ? "customer #{$f['customer_id']}" : "stock ({$f['status']})";
                $errors[] = "MAC {$mac} is already on inventory item #{$f['id']} ({$where}).";
            }
        }

        $ip = trim((string)($in['ip'] ?? ''));
        if ($ip === '' || !Net::isIpv4($ip)) {
            $errors[] = $ip === '' ? 'IP is required.' : "IP \"{$ip}\" is not an IPv4 address.";
        } elseif (isset($seenIp[$ip])) {
            $errors[] = "IP {$ip} appears twice in this paste.";
        } else {
            $dev = self::search('admin/networking/monitoring', ['main_attributes' => ['ip' => $ip]]);
            if ($dev !== []) {
                $errors[] = "IP {$ip} is already used by Hardware #{$dev[0]['id']} \"{$dev[0]['title']}\".";
            }
            $inside = false;
            foreach ($this->networks as $cidr) {
                if (Net::inCidr($ip, $cidr)) {
                    $inside = true;
                    if (Net::isEdgeAddress($ip, $cidr)) {
                        $errors[] = "IP {$ip} is the network or broadcast address of {$cidr}.";
                    }
                }
            }
            if (!$inside) {
                $warnings[] = "IP {$ip} is not on any service of this customer: a router or Preseem that authorises by the service IPs will not let it through.";
            }
            $ipam = Ipam::find($ip);
            if (($why = Ipam::refusal($ipam, $ip, array_keys($this->accounts))) !== null) {
                $errors[] = $why;
            } elseif ($ipam === null && !Ipam::$readFailed) {
                $warnings[] = "IP {$ip} is in no IPAM network: it will not be booked in IPAM.";
            } elseif ($ipam !== null && $ipam['row'] === null && !Ipam::$readFailed) {
                $warnings[] = "IP {$ip} has no row in IPAM network {$ipam['network']['network']}/{$ipam['network']['mask']}: it will not be booked in IPAM.";
            }
            if ($ipam !== null && ($ipam['network']['type_of_usage'] ?? '') === 'pool') {
                $warnings[] = "IP {$ip} is in the dynamic pool {$ipam['network']['network']}/{$ipam['network']['mask']} \"{$ipam['network']['title']}\": RADIUS hands its addresses to PPPoE/DHCP sessions and may give this one to another subscriber. Booking it in IPAM does not stop that unless the router excludes it from the pool.";
            }
        }

        $parentId = (int)($in['parent_id'] ?? 0);
        if ($parentId > 0 && self::get('admin/networking/monitoring', $parentId) === null) {
            $errors[] = "Upstream Hardware #{$parentId} does not exist.";
        }

        $productId = $stockItem !== null ? (int)$stockItem['product_id'] : ((int)($in['product_id'] ?? 0) ?: Settings::int('default_product_id'));
        $product = self::get('admin/inventory/products', $productId);
        if ($product === null) {
            $errors[] = "Inventory product #{$productId} does not exist (module settings).";
        }

        if (self::$readFailed || Ipam::$readFailed) {
            self::$readFailed = false;
            Ipam::$readFailed = false;
            $errors[] = 'Could not check Splynx for duplicates (API read failed): try again.';
        }

        return [
            'errors' => $errors,
            'warnings' => $warnings,
            'clean' => [
                'account' => $account,
                'description' => $description,
                'mac' => $mac,
                'ip' => $ip,
                'parent_id' => $parentId,
                'product_id' => $productId,
                'model' => (string)($product['name'] ?? ''),
                'ping' => !isset($in['ping']) || (bool)$in['ping'],
                'ipam' => $ipam ?? null,
                'item_id' => $stockItem !== null ? $itemId : 0,
                'set_barcode' => $stockItem !== null && $itemMac === '' && $mac !== '' && trim((string)($stockItem['barcode'] ?? '')) === '',
            ],
        ];
    }

    /**
     * Creates the device. Order: Hardware with ping off → item → assign → link → ping on.
     * A failure stops the chain and the answer says what exists so far; nothing is deleted.
     * @param array<string,mixed> $in
     * @return array{ok:bool,steps:string[],error:string,hardwareId:int,itemId:int,warnings:string[],errors:string[]}
     */
    public function add(array $in): array
    {
        $check = $this->check($in);
        $out = ['ok' => false, 'steps' => [], 'error' => '', 'hardwareId' => 0, 'itemId' => 0,
            'warnings' => $check['warnings'], 'errors' => $check['errors']];
        if ($check['errors'] !== []) {
            $out['error'] = 'Not saved: fix the errors first.';
            return $out;
        }
        if ($check['warnings'] !== [] && empty($in['confirm'])) {
            $out['error'] = 'Confirm the warnings to save.';
            return $out;
        }
        $d = $check['clean'];
        $account = $this->accounts[$d['account']];

        $hw = self::post('admin/networking/monitoring', [
            'title' => $d['description'],
            'ip' => $d['ip'],
            'parent_id' => $d['parent_id'],
            'model' => $d['model'],
            'producer' => Settings::int('hardware_vendor_id'),
            'type' => Settings::int('hardware_type_id'),
            'monitoring_group' => Settings::int('hardware_group_id'),
            'partners_ids' => [(int)$account['partner_id']],
            'location_id' => (int)$account['location_id'],
            'is_ping' => false,
            'active' => false,
            'send_notifications' => false,
        ]);
        if ($hw === null) {
            $out['error'] = 'Hardware device was not created: ' . self::lastError();
            return $out;
        }
        $out['hardwareId'] = $hw;
        $out['steps'][] = "Hardware #{$hw} created (ping off until linked).";

        if ($d['item_id'] > 0) {
            $item = $d['item_id'];
            $out['itemId'] = $item;
            $out['steps'][] = "Inventory item #{$item} taken from stock.";
        } else {
            $item = self::post('admin/inventory/items', [
                'product_id' => $d['product_id'],
                'barcode' => $d['mac'],
                'notes' => $d['description'] . ' · added by ' . $this->adminLogin . ' (Network tab)',
                'stock_id' => Settings::int('stock_new_id'),
                'status' => 'stock',
                'mark' => 'new',
            ]);
            if ($item === null) {
                return $this->orphan($out, $hw, $d['description'], 'Inventory item was not created: ' . self::lastError());
            }
            $out['itemId'] = $item;
            $out['steps'][] = "Inventory item #{$item} created.";
        }

        $assign = [
            'status' => 'assigned',
            'customer_id' => $d['account'],
            'mark' => 'used',
            'stock_id' => Settings::int('stock_customer_id'),
        ];
        if ($d['set_barcode']) {
            $assign['barcode'] = $d['mac'];
        }
        if (!self::put('admin/inventory/items', $item, $assign)) {
            return $this->orphan($out, $hw, $d['description'], "Item #{$item} was not assigned: " . self::lastError() . " It stays in stock.");
        }
        $out['steps'][] = "Item #{$item} assigned to customer #{$d['account']}.";

        $link = ApiHelper::post('admin/inventory/items/link-hardware', ['links' => [['item_id' => $item, 'hardware_id' => $hw]]]);
        // The PHP client reports result=false for this endpoint's 200 answer: judge by linked_count only.
        if (!is_array($link['response']) || (int)($link['response']['linked_count'] ?? 0) !== 1) {
            return $this->orphan($out, $hw, $d['description'], "Item #{$item} and Hardware #{$hw} were not linked.");
        }
        $out['steps'][] = 'Item and Hardware linked.';

        if (($d['ipam']['row'] ?? null) !== null) {
            $net = $d['ipam']['network']['network'] . '/' . $d['ipam']['network']['mask'];
            if (Ipam::book($d['ipam'], $d['description'], $d['account'])) {
                $out['steps'][] = "IP {$d['ip']} booked in IPAM ({$net}) for this customer.";
            } else {
                $out['warnings'][] = "IP {$d['ip']} was not booked in IPAM ({$net}): book it in Networking → IPv4 networks.";
            }
        }

        if ($d['ping']) {
            if (self::put('admin/networking/monitoring', $hw, ['is_ping' => true])) {
                $out['steps'][] = 'Ping on: status appears after ~3 minutes (Splynx needs 3 equal results).';
            } else {
                $out['warnings'][] = 'Ping could not be switched on: turn it on in Hardware.';
            }
        }
        $out['ok'] = true;
        $this->audit('add', $out);
        return $out;
    }

    /**
     * Edits Description (Hardware title), MAC (item barcode), Upstream and Ping.
     * IP is not editable here: changing it must be checked against the service by a person.
     * @param array<string,mixed> $in itemId, hardwareId, description?, mac?, parent_id?, ping?
     * @return array{ok:bool,steps:string[],error:string}
     */
    public function edit(array $in, CustomerNetwork $network): array
    {
        $out = ['ok' => false, 'steps' => [], 'error' => ''];
        $row = null;
        foreach ($network->rows as $r) {
            if ((int)($in['itemId'] ?? 0) > 0 && $r['itemId'] === (int)$in['itemId']) {
                $row = $r;
            }
        }
        // A possible match: a Hardware device in this customer's addresses with no item. Only its Hardware fields edit.
        if ($row === null && (int)($in['itemId'] ?? 0) === 0) {
            foreach ($network->possible as $p) {
                if ($p['deviceId'] === (int)($in['hardwareId'] ?? 0)) {
                    $row = ['itemId' => 0, 'deviceId' => $p['deviceId']];
                }
            }
            if ($row !== null && isset($in['mac'])) {
                $out['error'] = 'This device has no inventory item: its MAC is kept on the item.';
                return $out;
            }
        }
        if ($row === null) {
            $out['error'] = 'This device is not on this customer.';
            return $out;
        }
        // Only fields the form actually changed are sent; each is compared with a fresh read before writing.
        $hwPatch = [];
        $itemPatch = [];
        $device = $row['deviceId'] > 0 ? self::get('admin/networking/monitoring', $row['deviceId']) : null;
        $wantsHardware = isset($in['description']) || isset($in['parent_id']) || isset($in['ping']);
        if ($wantsHardware && $device === null) {
            $out['error'] = $row['deviceId'] > 0
                ? "Hardware #{$row['deviceId']} could not be read: nothing was changed."
                : 'This item has no Hardware device: Description, Upstream and Ping live on the Hardware device.';
            return $out;
        }
        if (isset($in['description'])) {
            $desc = trim((string)$in['description']);
            if ($desc === '' || mb_strlen($desc) > 64) {
                $out['error'] = 'Description must be 1–64 characters.';
                return $out;
            }
            if ($desc !== (string)$device['title']) {
                $hwPatch['title'] = $desc;
            }
        }
        if (isset($in['parent_id'])) {
            $parent = (int)$in['parent_id'];
            if ($parent !== (int)$device['parent_id']) {
                if ($parent > 0 && self::get('admin/networking/monitoring', $parent) === null) {
                    $out['error'] = "Upstream Hardware #{$parent} does not exist.";
                    return $out;
                }
                if ($parent > 0 && self::wouldLoop($row['deviceId'], $parent)) {
                    $out['error'] = 'That upstream is this device, one of its downstream devices, or its chain could not be read.';
                    return $out;
                }
                $hwPatch['parent_id'] = $parent;
            }
        }
        if (isset($in['ping']) && (bool)$in['ping'] !== ((string)$device['is_ping'] === '1')) {
            $hwPatch['is_ping'] = (bool)$in['ping'];
        }
        if (isset($in['mac'])) {
            $raw = trim((string)$in['mac']);
            $mac = Net::normalizeMac($raw);
            if ($raw === '' || $mac === '') {
                $out['error'] = $raw === '' ? 'MAC cannot be emptied here.' : "MAC \"{$raw}\" is not a MAC address.";
                return $out;
            }
            $item = self::get('admin/inventory/items', $row['itemId']);
            if ($item === null) {
                $out['error'] = "Item #{$row['itemId']} could not be read: nothing was changed.";
                return $out;
            }
            $current = (string)($item['barcode'] ?? '');
            if (Net::normalizeMac($current) !== $mac) {
                if ($current !== '' && !Net::isMac($current)) {
                    $out['error'] = "Item #{$row['itemId']} barcode holds \"{$current}\" (not a MAC): change it in Inventory, not here.";
                    return $out;
                }
                foreach (self::itemsWithMac($mac) as $f) {
                    if ((int)$f['id'] !== $row['itemId']) {
                        $out['error'] = "MAC {$mac} is already on inventory item #{$f['id']}.";
                        return $out;
                    }
                }
                if (self::$readFailed) {
                    self::$readFailed = false;
                    $out['error'] = 'Could not check Splynx for duplicates (API read failed): try again.';
                    return $out;
                }
                $itemPatch['barcode'] = $mac;
            }
        }
        if ($hwPatch === [] && $itemPatch === []) {
            $out['ok'] = true;
            $out['steps'][] = 'Nothing changed.';
            return $out;
        }
        if ($hwPatch !== []) {
            if (!self::put('admin/networking/monitoring', $row['deviceId'], $hwPatch)) {
                $out['error'] = 'Hardware was not updated: ' . self::lastError();
                return $out;
            }
            $out['steps'][] = "Hardware #{$row['deviceId']} updated: " . implode(', ', array_keys($hwPatch)) . '.';
        }
        if ($itemPatch !== []) {
            if (!self::put('admin/inventory/items', $row['itemId'], $itemPatch)) {
                $out['error'] = 'Item was not updated: ' . self::lastError();
                return $out;
            }
            $out['steps'][] = "Item #{$row['itemId']} barcode updated.";
        }
        $out['ok'] = true;
        $before = [];
        foreach (array_keys($hwPatch) as $k) {
            $before['hardware'][$k] = $device[$k] ?? null;
        }
        if ($itemPatch !== []) {
            $before['item']['barcode'] = $current ?? null;
        }
        $this->audit('edit', $out + ['itemId' => $row['itemId'], 'before' => $before, 'hardware' => $hwPatch, 'item' => $itemPatch]);
        return $out;
    }

    /**
     * Items whose barcode or serial is this MAC in any common spelling.
     * @return array<int,array<string,mixed>>
     */
    private static function itemsWithMac(string $mac): array
    {
        $hex = strtolower(str_replace(':', '', $mac));
        $pairs = str_split($hex, 2);
        $spellings = array_values(array_unique([
            $mac, strtolower($mac), implode('-', $pairs), strtoupper(implode('-', $pairs)),
            $hex, strtoupper($hex), implode('.', str_split($hex, 4)), strtoupper(implode('.', str_split($hex, 4))),
        ]));
        $out = [];
        foreach (['barcode', 'serial_number'] as $field) {
            foreach (self::search('admin/inventory/items', ['main_attributes' => [$field => ['IN', $spellings]]]) as $f) {
                // Guard: keep only real matches even if Splynx ignored the filter.
                if (Net::normalizeMac((string)($f[$field] ?? '')) === $mac) {
                    $out[(int)$f['id']] = $f;
                }
            }
        }
        return array_values($out);
    }

    /** True when $candidate is $deviceId or one of its descendants (walks up from $candidate). */
    private static function wouldLoop(int $deviceId, int $candidate): bool
    {
        $seen = [];
        $id = $candidate;
        for ($i = 0; $i < 32 && $id > 0 && !isset($seen[$id]); $i++) {
            if ($id === $deviceId) {
                return true;
            }
            $seen[$id] = true;
            $d = self::get('admin/networking/monitoring', $id);
            if ($d === null) {
                return true; // could not read the chain: refuse rather than risk a loop
            }
            $id = (int)($d['parent_id'] ?? 0);
        }
        return false;
    }

    /**
     * Leaves a half-made device visible instead of deleting it (the key has no delete right).
     * @param array<string,mixed> $out
     * @return array<string,mixed>
     */
    private function orphan(array $out, int $hw, string $description, string $error): array
    {
        $renamed = self::put('admin/networking/monitoring', $hw, ['title' => mb_substr('[unlinked] ' . $description, 0, 64)]);
        $left = $renamed ? "Hardware #{$hw} was renamed \"[unlinked] …\" with ping off" : "Hardware #{$hw} is left with ping off (rename failed)";
        if ($out['itemId'] > 0) {
            $left .= "; inventory item #{$out['itemId']} exists";
        }
        $out['error'] = $error . ' ' . $left . ': fix or delete them in Splynx.';
        $this->audit('add-failed', $out);
        return $out;
    }

    private static string $lastError = '';
    private static bool $readFailed = false;

    private static function lastError(): string
    {
        return self::$lastError !== '' ? self::$lastError : 'unknown error';
    }

    /** @param array<string,mixed> $data */
    private static function post(string $url, array $data): ?int
    {
        $r = ApiHelper::post($url, $data);
        if ($r['result'] && is_array($r['response']) && !empty($r['response']['id'])) {
            return (int)$r['response']['id'];
        }
        self::$lastError = self::describe($r['response']);
        return null;
    }

    /** @param array<string,mixed> $data */
    private static function put(string $url, int $id, array $data): bool
    {
        $r = ApiHelper::put($url, $id, $data);
        if (!$r['result']) {
            self::$lastError = self::describe($r['response']);
        }
        return (bool)$r['result'];
    }

    /** @return array<string,mixed>|null */
    private static function get(string $url, int $id): ?array
    {
        $r = ApiHelper::get($url, $id);
        return $r['result'] && is_array($r['response']) && !empty($r['response']['id']) ? $r['response'] : null;
    }

    /**
     * @param array<string,mixed> $params
     * @return array<int,array<string,mixed>>
     */
    private static function search(string $url, array $params): array
    {
        $r = ApiHelper::search($url, $params);
        if (!$r['result'] || !is_array($r['response'])) {
            // A failed duplicate check must never read as "no duplicate".
            self::$readFailed = true;
            return [];
        }
        return array_values(array_filter($r['response'], 'is_array'));
    }

    /** Splynx validation answers: [{field, message}] → "field: message; …". Never echoes request data. */
    private static function describe(mixed $response): string
    {
        if (is_array($response)) {
            $parts = [];
            foreach ($response as $e) {
                if (is_array($e) && isset($e['message'])) {
                    $parts[] = (isset($e['field']) ? $e['field'] . ': ' : '') . $e['message'];
                }
            }
            if ($parts !== []) {
                return implode('; ', $parts);
            }
        }
        return 'Splynx API refused the request';
    }

    /**
     * One JSON line per write in runtime/logs/writes.log: who, which customer, what. Splynx's own Activity log
     * records the same writes under the API key's name, not the admin's.
     * @param array<string,mixed> $data
     */
    private function audit(string $action, array $data): void
    {
        self::auditLine($action, $this->adminLogin, (int)($this->customer['id'] ?? 0), $data);
    }

    /** One line of runtime/logs/writes.log for every write the add-on makes. */
    public static function auditLine(string $action, string $admin, int $customerId, array $data): void
    {
        $line = json_encode([
            'ts' => date('c'),
            'action' => $action,
            'adminId' => Yii::$app->user->id ?? 0,
            'admin' => $admin,
            'customerId' => $customerId,
        ] + $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $dir = Yii::getAlias('@runtime/logs');
        if ((!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir))
            || @file_put_contents($dir . '/writes.log', $line . "\n", FILE_APPEND | LOCK_EX) === false) {
            Yii::warning('customer-network: audit line not written: ' . $line, 'customer-network');
        }
    }
}
