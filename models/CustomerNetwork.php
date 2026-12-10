<?php

namespace app\models;

use app\components\Net;
use splynx\v2\helpers\ApiHelper;

/**
 * Builds the read-only Network grid of one customer (and its sub-accounts) from data Splynx already has.
 *
 * Correlation rule (the only one that puts a device into the grid):
 *   inventory item assigned to the account  --linked_hardware-->  Hardware (monitoring) device.
 * Everything matched by IP alone goes to "Possible matches (not confirmed)", never into the grid.
 * The add-on writes nothing.
 */
class CustomerNetwork
{
    /** @var array<string,mixed> */
    public array $customer = [];
    /** @var array<int,array<string,mixed>> account id => customer record (main first, then subs) */
    public array $accounts = [];
    /** @var array<int,array<string,mixed>> */
    public array $rows = [];
    /** @var array<int,array<string,mixed>> service IPs / IPAM hosts with no device in the grid */
    public array $unmatchedIps = [];
    /** @var array<int,array<string,mixed>> Hardware devices whose IP is inside a service network but not linked */
    public array $possible = [];
    /** @var array<int,array<string,mixed>> */
    public array $services = [];
    /** @var string[] informational notes shown under the grid */
    public array $notes = [];
    /** @var string[] API reads that failed: the grid may be incomplete and says so */
    public static array $errors = [];

    /** @var array<int,array<string,mixed>|null> */
    private array $deviceCache = [];
    /** @var array<string,array<int,array<string,mixed>>> */
    private array $byIpCache = [];

    public static function load(int $customerId): ?self
    {
        $self = new self();
        $c = self::get('admin/customers/customer', $customerId);
        if (!is_array($c) || empty($c['id'])) {
            return null;
        }
        $self->customer = $c;
        $self->accounts[(int)$c['id']] = $c;
        foreach (self::search('admin/customers/customer', ['main_attributes' => ['parent_id' => (int)$c['id']]]) as $sub) {
            $self->accounts[(int)$sub['id']] = $sub;
        }
        $self->build(time());
        return $self;
    }

    /**
     * Where an IPAM row lives: its network (id, cidr, title) and row id, for the network link and the title edit.
     * @param array<string,mixed>|null $row
     * @return array{networkId:int,rowId:int,cidr:string,network:string}|null
     */
    private function ipamRef(?array $row): ?array
    {
        if ($row === null || empty($row['ipv4_networks_id'])) {
            return null;
        }
        $id = (int)$row['ipv4_networks_id'];
        $net = null;
        foreach (Ipam::allNetworks() as $n) {
            if ((int)$n['id'] === $id) {
                $net = $n;
            }
        }
        return ['networkId' => $id, 'rowId' => (int)$row['id'],
            'cidr' => $net === null ? '' : $net['network'] . '/' . (int)$net['mask'], 'network' => (string)($net['title'] ?? '')];
    }

    private function build(int $now): void
    {
        $networks = []; // [cidr, accountId, serviceRow]
        $ipamByIp = [];
        $shownIps = [];

        foreach ($this->accounts as $accId => $acc) {
            foreach (self::search("admin/customers/customer/{$accId}/internet-services", []) as $s) {
                if (($s['status'] ?? '') === 'archived') {
                    continue;
                }
                $svc = [
                    'account' => $accId,
                    'id' => (int)$s['id'],
                    'login' => (string)($s['login'] ?? ''),
                    'description' => (string)($s['description'] ?? ''),
                    'status' => (string)($s['status'] ?? ''),
                    'ipv4' => (string)($s['ipv4'] ?? ''),
                    'route' => (string)($s['ipv4_route'] ?? ''),
                    'mac' => (string)($s['mac'] ?? ''),
                    'networks' => Net::serviceNetworks((string)($s['ipv4'] ?? ''), (string)($s['ipv4_route'] ?? '')),
                ];
                $this->services[] = $svc;
                foreach ($svc['networks'] as $cidr) {
                    $networks[] = [$cidr, $accId, $svc];
                }
            }
            foreach (self::search('admin/networking/ipv4-ip', ['main_attributes' => ['customer_id' => $accId]]) as $h) {
                $ipamByIp[(string)$h['ip']] = $h + ['account' => $accId];
            }

            $items = self::search('admin/inventory/items', ['main_attributes' => ['customer_id' => $accId]]);
            // One read for all linked Hardware, one more for their upstream devices (was one read per device).
            $this->prefetch(array_map(fn($i) => (int)($i['linked_hardware']['id'] ?? 0), $items));
            $this->prefetch(array_map(fn($d) => (int)($d['parent_id'] ?? 0), array_filter($this->deviceCache)));
            foreach ($items as $item) {
                if (($item['status'] ?? '') !== 'assigned') {
                    continue;
                }
                $hw = $item['linked_hardware'] ?? null;
                $device = is_array($hw) && !empty($hw['id']) ? $this->device((int)$hw['id']) : null;
                $ip = (string)($device['ip'] ?? '');
                $ipam = $ip !== '' ? ($ipamByIp[$ip] ?? null) : null;
                [$mac, $macSource] = $this->macOf($item);
                $svc = $this->serviceFor($ip, $mac, $networks, $accId);

                $this->rows[] = [
                    'account' => $accId,
                    'status' => Net::status($device, $now),
                    'description' => self::firstNonEmpty([
                        [$device['title'] ?? '', 'Hardware'],
                        [$ipam['title'] ?? '', 'IPAM'],
                        [$item['notes'] ?? '', 'Inventory notes'],
                    ]),
                    'mac' => $mac,
                    'macSource' => $macSource,
                    'ip' => $ip,
                    'service' => $svc,
                    'model' => (string)($device['model'] ?? ''),
                    'parent' => $device !== null && !empty($device['parent_id']) ? $this->device((int)$device['parent_id']) : null,
                    'parentId' => (int)($device['parent_id'] ?? 0),
                    'itemId' => (int)$item['id'],
                    'deviceId' => $device !== null ? (int)$device['id'] : 0,
                    'deviceMissing' => is_array($hw) && !empty($hw['id']) && $device === null,
                ];
                if ($ip !== '') {
                    $shownIps[$ip] = true;
                }
            }
        }

        // Service addresses and IPAM hosts that no device in the grid uses.
        foreach ($this->services as $svc) {
            if ($svc['ipv4'] !== '' && !isset($shownIps[$svc['ipv4']])) {
                $h = $ipamByIp[$svc['ipv4']] ?? null;
                $this->unmatchedIps[] = ['ip' => $svc['ipv4'], 'from' => 'Service ' . $svc['login'], 'account' => $svc['account'],
                    'title' => (string)($h['title'] ?? ''), 'ipam' => $this->ipamRef($h)];
            }
        }
        foreach ($ipamByIp as $ip => $h) {
            // Splynx books every host of a routed network in IPAM (customer set, no title) when the route is put on
            // the service. Those blank rows are the route itself, not hosts someone described: skip them.
            if (trim((string)($h['title'] ?? '')) === '' && trim((string)($h['hostname'] ?? '')) === '') {
                continue;
            }
            if (!isset($shownIps[$ip])) {
                $this->unmatchedIps[] = ['ip' => $ip, 'from' => 'IPAM host', 'account' => $h['account'], 'title' => (string)($h['title'] ?? ''),
                    'ipam' => $this->ipamRef($h)];
            }
        }

        // Hardware devices inside the customer's networks that no item of the customer links to.
        // Looked up by IP (IN filter, 50 per call) for networks up to /24; larger ones are not scanned.
        $linked = array_flip(array_filter(array_column($this->rows, 'deviceId')));
        $partner = (int)($this->customer['partner_id'] ?? 0);
        foreach ($networks as [$cidr, $accId, $svc]) {
            $hosts = Net::hosts($cidr);
            if ($hosts === [] && substr($cidr, -3) !== '/32') {
                $this->notes[] = "{$cidr} is larger than /24: not scanned for possible matches.";
                continue;
            }
            foreach ($this->devicesByIp($hosts) as $d) {
                if (isset($linked[(int)$d['id']])) {
                    continue;
                }
                $partners = $d['partners_ids'] ?? null;
                if (is_array($partners) && $partners !== [] && !in_array($partner, array_map('intval', $partners), true)) {
                    continue;
                }
                $linked[(int)$d['id']] = true;
                $this->possible[] = [
                    'account' => $accId,
                    'deviceId' => (int)$d['id'],
                    'title' => (string)$d['title'],
                    'ip' => (string)$d['ip'],
                    'status' => Net::status($d, $now),
                    'why' => "IP inside {$cidr} of service {$svc['login']}",
                    'parentId' => (int)($d['parent_id'] ?? 0),
                    'ping' => (string)($d['is_ping'] ?? '0') === '1',
                ];
            }
        }
    }

    /**
     * Hardware devices with one of these IPs.
     * @param string[] $ips
     * @return array<int,array<string,mixed>>
     */
    private function devicesByIp(array $ips): array
    {
        $key = implode(',', $ips);
        if (isset($this->byIpCache[$key])) {
            return $this->byIpCache[$key];
        }
        $out = [];
        foreach (array_chunk($ips, 50) as $chunk) {
            foreach (self::search('admin/networking/monitoring', ['main_attributes' => ['ip' => ['IN', $chunk]]]) as $d) {
                // Guard: keep only the asked IPs even if Splynx ignored the filter and answered with everything.
                if (in_array((string)($d['ip'] ?? ''), $chunk, true) && ($d['deleted'] ?? '0') !== '1') {
                    $out[(string)$d['ip']] = $d;
                }
            }
        }
        return $this->byIpCache[$key] = array_values($out);
    }

    /**
     * Free host addresses of the customer's routed networks: not used by any Hardware device, IPAM host
     * or service address. The gateway of a routed network is not known to Splynx: the form says so.
     * @return array<int,array{ip:string,network:string}>
     */
    public function freeIps(int $limit = 64): array
    {
        $used = [];
        foreach ($this->services as $svc) {
            $used[$svc['ipv4']] = true;
        }
        foreach ($this->unmatchedIps as $u) {
            $used[$u['ip']] = true;
        }
        $free = [];
        foreach ($this->services as $svc) {
            foreach ($svc['networks'] as $cidr) {
                if (substr($cidr, -3) === '/32') {
                    continue;
                }
                $hosts = Net::hosts($cidr);
                foreach ($this->devicesByIp($hosts) as $d) {
                    $used[(string)$d['ip']] = true;
                }
                foreach ($hosts as $h) {
                    if (!isset($used[$h])) {
                        $free[] = ['ip' => $h, 'network' => $cidr];
                        if (count($free) >= $limit) {
                            return $free;
                        }
                    }
                }
            }
        }
        return $free;
    }

    /**
     * Inventory items in stock that are not linked to Hardware yet: what can be installed at this customer.
     * @return array<int,array{id:int,label:string,mac:string}>
     */
    public function stockItems(int $limit = 200): array
    {
        $names = [];
        foreach (self::search('admin/inventory/products', []) as $p) {
            $names[(int)$p['id']] = (string)($p['name'] ?? '');
        }
        $out = [];
        foreach (self::search('admin/inventory/items', ['main_attributes' => ['status' => 'stock']]) as $item) {
            if (($item['status'] ?? '') !== 'stock' || (int)($item['customer_id'] ?? 0) !== 0 || !empty($item['linked_hardware']['id'])) {
                continue;
            }
            [$mac] = $this->macOf($item);
            $serial = trim((string)($item['serial_number'] ?? ''));
            $code = $mac !== '' ? $mac : ($serial !== '' ? $serial : trim((string)($item['barcode'] ?? '')));
            $out[] = [
                'id' => (int)$item['id'],
                'label' => ($names[(int)$item['product_id']] ?? ('Product #' . $item['product_id'])) . ($code !== '' ? " · {$code}" : '') . " · #{$item['id']}",
                'mac' => $mac,
            ];
            if (count($out) >= $limit) {
                break;
            }
        }
        return $out;
    }

    /**
     * Devices that can be picked as Upstream: the customer's own devices, then the parent of its top device
     * (usually the tower sector), so a new cabin CPE can hang off the client-side AP or the tower.
     * @return array<int,array{id:int,title:string,ip:string}>
     */
    public function upstreamChoices(): array
    {
        $out = [];
        foreach ($this->rows as $r) {
            if ($r['deviceId'] > 0) {
                $out[$r['deviceId']] = ['id' => $r['deviceId'], 'title' => $r['description']['text'], 'ip' => $r['ip']];
            }
            if ($r['parent'] !== null) {
                $p = $r['parent'];
                $out[(int)$p['id']] ??= ['id' => (int)$p['id'], 'title' => (string)$p['title'], 'ip' => (string)$p['ip']];
            }
        }
        return array_values($out);
    }

    /**
     * MAC only from an explicit field of the item, with its source. No guessing from the service.
     * @param array<string,mixed> $item
     * @return array{0:string,1:string}
     */
    private function macOf(array $item): array
    {
        foreach (['barcode' => 'Inventory barcode', 'serial_number' => 'Inventory serial'] as $field => $label) {
            if (Net::isMac($item[$field] ?? null)) {
                return [strtoupper((string)$item[$field]), $label];
            }
        }
        return ['', ''];
    }

    /**
     * @param array<int,array{0:string,1:int,2:array<string,mixed>}> $networks
     * @return array<string,mixed>|null
     */
    private function serviceFor(string $ip, string $mac, array $networks, int $accId): ?array
    {
        if ($ip !== '') {
            foreach ($networks as [$cidr, $acc, $svc]) {
                if ($acc === $accId && Net::inCidr($ip, $cidr)) {
                    return $svc;
                }
            }
        }
        // No address of the account's services holds the IP (e.g. a service whose IP comes from RADIUS):
        // the account's service with the device's MAC.
        $mac = Net::normalizeMac($mac);
        if ($mac !== '') {
            foreach ($this->services as $svc) {
                if ($svc['account'] === $accId && Net::normalizeMac($svc['mac']) === $mac) {
                    return $svc + ['matchedBy' => 'mac'];
                }
            }
        }
        return null;
    }

    /**
     * Reads these Hardware devices into the cache, 50 per API call. Ids the answer does not contain stay unread,
     * so device() still reads them one by one (and reports a failure as before).
     * @param int[] $ids
     */
    private function prefetch(array $ids): void
    {
        $ids = array_values(array_filter(array_unique($ids), fn($id) => $id > 0 && !array_key_exists($id, $this->deviceCache)));
        foreach (array_chunk($ids, 50) as $chunk) {
            foreach (self::search('admin/networking/monitoring', ['main_attributes' => ['id' => ['IN', $chunk]]]) as $d) {
                // Guard: keep only the asked ids even if Splynx ignored the filter and answered with everything.
                if (in_array((int)($d['id'] ?? 0), $chunk, true)) {
                    $this->deviceCache[(int)$d['id']] = $d;
                }
            }
        }
    }

    /** @return array<string,mixed>|null */
    private function device(int $id): ?array
    {
        if (!array_key_exists($id, $this->deviceCache)) {
            $d = self::get('admin/networking/monitoring', $id);
            $this->deviceCache[$id] = is_array($d) && !empty($d['id']) ? $d : null;
        }
        return $this->deviceCache[$id];
    }

    /**
     * @param array<int,array{0:mixed,1:string}> $candidates
     * @return array{text:string,source:string}
     */
    private static function firstNonEmpty(array $candidates): array
    {
        foreach ($candidates as [$text, $source]) {
            if (trim((string)$text) !== '') {
                return ['text' => trim((string)$text), 'source' => $source];
            }
        }
        return ['text' => '', 'source' => ''];
    }

    /** @return array<string,mixed>|null */
    private static function get(string $url, int $id): ?array
    {
        $r = ApiHelper::get($url, $id);
        if (!$r['result'] || !is_array($r['response'])) {
            self::$errors[] = "{$url}/{$id}";
            return null;
        }
        return $r['response'];
    }

    /**
     * @param array<string,mixed> $params
     * @return array<int,array<string,mixed>>
     */
    private static function search(string $url, array $params): array
    {
        $r = $params === [] ? ApiHelper::get($url) : ApiHelper::search($url, $params);
        if (!$r['result'] || !is_array($r['response'])) {
            self::$errors[] = $url;
            return [];
        }
        return array_values(array_filter($r['response'], 'is_array'));
    }
}
