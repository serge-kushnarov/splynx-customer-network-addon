<?php

namespace app\controllers;

use app\models\Ipam;
use splynx\v2\helpers\ApiHelper;
use app\components\DirectAccess;
use app\components\Net;
use app\components\PageCache;
use app\components\PingHistory;
use app\components\Sessions;
use app\models\CustomerNetwork;
use app\models\DeviceWriter;
use app\models\Settings;
use Yii;
use yii\filters\AccessControl;
use yii\filters\VerbFilter;
use yii\web\Controller;
use yii\web\ErrorAction;
use yii\web\Response;

/**
 * The customer card tab. Splynx shows it as a same-origin iframe and passes no customer id:
 * the page reads it from the parent window URL (/admin/customers/view?id=N) and reloads with ?customer_id=N.
 *
 * Reads: index. Writes (JSON, POST, CSRF-checked by Yii): add, edit, check (bulk preview, writes nothing).
 */
class NetworkController extends Controller
{
    public function actions(): array
    {
        return ['error' => ['class' => ErrorAction::class]];
    }

    public function behaviors(): array
    {
        return [
            'access' => [
                'class' => AccessControl::class,
                'rules' => [['allow' => true, 'roles' => ['@']]],
            ],
            'verbs' => [
                'class' => VerbFilter::class,
                'actions' => ['add' => ['POST'], 'edit' => ['POST'], 'ipam-title' => ['POST'], 'check' => ['POST'], 'refresh' => ['GET'],
                    'ip-networks' => ['GET'], 'free-ips' => ['GET'], 'chart' => ['GET'], 'sessions' => ['GET']],
            ],
        ];
    }

    public function actionIndex(): string
    {
        $request = Yii::$app->request;
        $raw = $request->get('customer_id');
        $this->getView()->title = 'CPE & Network';

        if ($raw === null || $raw === '') {
            // Splynx passes no customer id; the iframe's Referer is the card URL. Without it, the page asks the parent.
            $raw = Net::customerFromReferrer((string)$request->referrer, $request->hostName);
            if ($raw === null) {
                return $this->render('resolve', ['query' => $request->queryString]);
            }
        }
        if (!ctype_digit((string)$raw)) {
            return $this->render('message', ['text' => 'Customer id is not a number.']);
        }
        $customerId = (int)$raw;

        // The saved copy opens the tab at once; the page then asks for a fresh build (actionRefresh).
        // No saved copy: a light page opens at once and builds it in the background (loading.js), then comes back
        // with ?built=<time>, which shows the copy just built without checking Splynx again.
        $snap = $this->cache()->read($customerId, time());
        $built = (string)$request->get('built', '');
        $justBuilt = ctype_digit($built) && abs(time() - (int)$built) < 60;
        if ($snap === null && !$justBuilt) {
            return $this->render('loading', ['customerId' => $customerId]);
        }
        $fromCache = $snap !== null && !$justBuilt;
        if ($snap !== null && ($why = $this->partnerRefusal($snap['customer'])) !== null) {
            Yii::$app->response->statusCode = 403;
            return $this->render('message', ['text' => $why]);
        }
        if ($snap === null) {
            [$snap, $refusal] = $this->build($customerId);
            if ($snap === null) {
                return $this->render('message', ['text' => $refusal]);
            }
        }

        $range = (string)$request->get('range', '24h');
        if (!isset(PingHistory::RANGES[$range])) {
            $range = '24h';
        }
        $writeRefusal = Settings::writeRefusal($this->role());

        return $this->render('index', [
            'n' => $snap,
            'history' => $this->history($snap, $range),
            'range' => $range,
            'ranges' => PingHistory::RANGES,
            'stock' => $writeRefusal === null ? $snap['stock'] : [],
            'errors' => $snap['errors'],
            'free' => $snap['free'],
            'upstream' => $snap['upstream'],
            'writeRefusal' => $writeRefusal,
            'csrfParam' => $request->csrfParam,
            'csrfToken' => $request->getCsrfToken(),
            'fromCache' => $fromCache,
            'builtAt' => (int)$snap['builtAt'],
            'version' => (string)$snap['version'],
            'access' => $access = $this->access()->all(),
            'links' => array_column(array_map(fn(array $r) => [$r['deviceId'], DirectAccess::link((string)$r['ip'], $access[$r['deviceId']] ?? null)], $snap['rows']), 1, 0),
            'schemes' => array_map(fn($c) => DirectAccess::scheme($c), $access),
        ]);
    }

    /** Background refresh: builds the table from Splynx, saves it, answers its version. */
    public function actionRefresh(): array
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        $raw = Yii::$app->request->get('customer_id');
        if (!ctype_digit((string)$raw)) {
            return ['ok' => false, 'error' => 'Customer id is not a number.'];
        }
        [$snap, $refusal] = $this->build((int)$raw);
        return $snap === null ? ['ok' => false, 'error' => $refusal] : ['ok' => true, 'version' => $snap['version'], 'builtAt' => (int)$snap['builtAt']];
    }

    /**
     * Online RADIUS sessions of the customer and its sub-accounts, read after the page has opened (sessions.js):
     * one Splynx read per account, matched to the grid's devices by MAC, else IP.
     */
    public function actionSessions(): array
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        $raw = (string)Yii::$app->request->get('customer_id');
        if (!ctype_digit($raw)) {
            return ['ok' => false, 'error' => 'Customer id is not a number.'];
        }
        $snap = $this->cache()->read((int)$raw, time());
        if ($snap === null) {
            [$snap, $refusal] = $this->build((int)$raw);
            if ($snap === null) {
                return ['ok' => false, 'error' => $refusal];
            }
        }
        if (($why = $this->partnerRefusal($snap['customer'])) !== null) {
            Yii::$app->response->statusCode = 403;
            return ['ok' => false, 'error' => $why];
        }
        $sessions = [];
        foreach (array_keys($snap['accounts']) as $accId) {
            $r = ApiHelper::search('admin/customers/customers-online', ['main_attributes' => ['customer_id' => (int)$accId]]);
            if (!$r['result'] || !is_array($r['response'])) {
                return ['ok' => false, 'error' => 'Splynx did not give the online sessions (the add-on API key needs Customers → Customers online: view).'];
            }
            foreach ($r['response'] as $s) {
                if (is_array($s) && (int)($s['customer_id'] ?? 0) === (int)$accId) {
                    $sessions[] = $s;
                }
            }
        }
        return ['ok' => true] + Sessions::match($snap['rows'], $sessions);
    }

    /** "Addresses without a device": sets the IPAM title of one of the listed addresses. */
    public function actionIpamTitle(): array
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        $request = Yii::$app->request;
        $raw = (string)$request->post('customer_id');
        if (!ctype_digit($raw)) {
            return ['ok' => false, 'error' => 'Customer id is not a number.'];
        }
        if (($no = Settings::writeRefusal($this->role())) !== null) {
            return ['ok' => false, 'error' => $no];
        }
        // Read the customer fresh: the address must still be one of its listed addresses with an IPAM row.
        [$snap, $refusal] = $this->build((int)$raw);
        if ($snap === null) {
            return ['ok' => false, 'error' => $refusal];
        }
        if (($why = $this->partnerRefusal($snap['customer'])) !== null) {
            Yii::$app->response->statusCode = 403;
            return ['ok' => false, 'error' => $why];
        }
        $ip = (string)$request->post('ip');
        $ref = null;
        foreach ($snap['unmatchedIps'] as $u) {
            if ($u['ip'] === $ip && !empty($u['ipam'])) {
                $ref = $u['ipam'];
            }
        }
        if ($ref === null) {
            return ['ok' => false, 'error' => "{$ip} is not an address of this customer with an IPAM row."];
        }
        $title = (string)$request->post('title');
        $r = Ipam::setTitle($ref['networkId'], $ref['rowId'], $ip, $title, array_map('intval', array_keys($snap['accounts'])));
        if ($r['ok']) {
            $admin = Yii::$app->user->identity;
            DeviceWriter::auditLine('ipam-title', (string)($admin->login ?? ('admin#' . Yii::$app->user->id)), (int)$raw,
                ['ip' => $ip, 'networkId' => $ref['networkId'], 'rowId' => $ref['rowId'], 'before' => $r['before'], 'title' => trim($title)]);
            $this->cache()->drop((int)$raw);
        }
        return ['ok' => $r['ok'], 'error' => $r['error'], 'title' => trim($title)];
    }

    /** Ping chart of one device of this customer: the last 7 days, hour by hour, from the add-on's ping history. */
    public function actionChart(): array
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        $raw = (string)Yii::$app->request->get('customer_id');
        $device = (string)Yii::$app->request->get('device_id');
        if (!ctype_digit($raw) || !ctype_digit($device)) {
            return ['ok' => false, 'error' => 'Customer or device id is not a number.'];
        }
        $snap = $this->cache()->read((int)$raw, time());
        if ($snap === null) {
            [$snap, $refusal] = $this->build((int)$raw);
            if ($snap === null) {
                return ['ok' => false, 'error' => $refusal];
            }
        }
        if (($why = $this->partnerRefusal($snap['customer'])) !== null) {
            Yii::$app->response->statusCode = 403;
            return ['ok' => false, 'error' => $why];
        }
        $ids = array_merge(array_column($snap['rows'], 'deviceId'), array_column($snap['possible'], 'deviceId'));
        if (!in_array((int)$device, array_map('intval', $ids), true)) {
            return ['ok' => false, 'error' => 'This device is not on this customer.'];
        }
        $file = PingHistory::file(Yii::getAlias('@runtime'));
        if ($file === null) {
            return ['ok' => false, 'error' => 'Ping history is not collected yet.'];
        }
        $now = time();
        try {
            $b = (new PingHistory($file))->buckets([(int)$device], $now - 169 * 3600)[(int)$device] ?? [];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => 'Ping history could not be read.'];
        }
        return ['ok' => true, 'hours' => PingHistory::hourly($b, $now), 'tz' => date_default_timezone_get()];
    }

    /** Add form: the IPAM networks to pick an address from (the customer's own first). */
    public function actionIpNetworks(): array
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        [$snap, $refusal] = $this->snapshotForWrite();
        if ($snap === null) {
            return ['ok' => false, 'error' => $refusal];
        }
        $networks = Ipam::allNetworks();
        if (Ipam::$readFailed) {
            return ['ok' => false, 'error' => 'IPAM networks could not be read from Splynx.'];
        }
        $own = [];
        foreach ($snap['services'] as $svc) {
            foreach ($svc['networks'] ?? [] as $cidr) {
                $own[] = (string)$cidr;
            }
        }
        return ['ok' => true, 'networks' => Ipam::choices($networks, $own)];
    }

    /** Add form: free addresses of one IPAM network for this customer (no Hardware device, service or booking on them). */
    public function actionFreeIps(): array
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        [$snap, $refusal] = $this->snapshotForWrite();
        if ($snap === null) {
            return ['ok' => false, 'error' => $refusal];
        }
        $id = (string)Yii::$app->request->get('network_id');
        if (!ctype_digit($id)) {
            return ['ok' => false, 'error' => 'Network id is not a number.'];
        }
        $net = null;
        foreach (Ipam::allNetworks() as $n) {
            if ((int)$n['id'] === (int)$id) {
                $net = $n;
            }
        }
        if ($net === null) {
            return ['ok' => false, 'error' => Ipam::$readFailed ? 'IPAM networks could not be read from Splynx.' : 'No such IPAM network.'];
        }
        $cidr = $net['network'] . '/' . (int)$net['mask'];
        $taken = [];
        foreach ($snap['services'] as $svc) {
            $taken[(string)($svc['ipv4'] ?? '')] = true;
        }
        foreach ($snap['unmatchedIps'] as $u) {
            $taken[(string)($u['ip'] ?? '')] = true;
        }
        $rows = Ipam::rows((int)$id);
        if (Ipam::$readFailed) {
            return ['ok' => false, 'error' => 'The addresses of ' . $cidr . ' could not be read from Splynx.'];
        }
        // Up to 100 candidates by IPAM, then drop the ones a Hardware device already uses (2 searches at most).
        $free = Ipam::freeRows($rows, $cidr, array_map('intval', array_keys($snap['accounts'])), $taken);
        foreach (array_chunk($free, 50) as $chunk) {
            $r = ApiHelper::search('admin/networking/monitoring', ['main_attributes' => ['ip' => ['IN', $chunk]]]);
            if (!$r['result'] || !is_array($r['response'])) {
                return ['ok' => false, 'error' => 'Hardware devices could not be read from Splynx.'];
            }
            foreach ($r['response'] as $d) {
                if (is_array($d) && ($d['deleted'] ?? '0') !== '1') {
                    $free = array_values(array_diff($free, [(string)($d['ip'] ?? '')]));
                }
            }
        }
        return ['ok' => true, 'cidr' => $cidr, 'usage' => (string)($net['type_of_usage'] ?? ''),
            'rows' => count($rows), 'free' => $free];
    }

    /**
     * The customer's saved table (or a fresh build) for the Add form's reads: partner rule and write roles applied.
     * @return array{0:array<string,mixed>|null,1:string}
     */
    private function snapshotForWrite(): array
    {
        $raw = (string)Yii::$app->request->get('customer_id');
        if (!ctype_digit($raw)) {
            return [null, 'Customer id is not a number.'];
        }
        if (($no = Settings::writeRefusal($this->role())) !== null) {
            return [null, $no];
        }
        $snap = $this->cache()->read((int)$raw, time());
        if ($snap === null) {
            [$snap, $refusal] = $this->build((int)$raw);
            if ($snap === null) {
                return [null, $refusal];
            }
        }
        if (($why = $this->partnerRefusal($snap['customer'])) !== null) {
            Yii::$app->response->statusCode = 403;
            return [null, $why];
        }
        return [$snap, ''];
    }

    /**
     * Reads everything the tab shows from Splynx and saves it (unless a read failed: an incomplete table is shown
     * once, never saved).
     * @return array{0:array<string,mixed>|null,1:string}
     */
    private function build(int $customerId): array
    {
        [$network, $refusal] = $this->load($customerId);
        if ($network === null) {
            return [null, $refusal];
        }
        $rows = array_map(function (array $r): array {
            $p = $r['parent'];
            $r['parent'] = $p === null ? null : ['id' => (int)$p['id'], 'title' => (string)($p['title'] ?? ''), 'ip' => (string)($p['ip'] ?? '')];
            return $r;
        }, $network->rows);
        $snap = [
            'customer' => ['id' => (int)$network->customer['id'], 'partner_id' => (int)($network->customer['partner_id'] ?? 0),
                'login' => (string)($network->customer['login'] ?? '')],
            'accounts' => array_map(fn($a) => ['login' => (string)($a['login'] ?? '')], $network->accounts),
            'rows' => $rows,
            'possible' => $network->possible,
            'unmatchedIps' => $network->unmatchedIps,
            'services' => $network->services,
            'notes' => $network->notes,
            'free' => $network->freeIps(),
            'upstream' => $network->upstreamChoices(),
            'stock' => $network->stockItems(),
        ];
        $snap['errors'] = array_values(array_unique(CustomerNetwork::$errors));
        if ($snap['errors'] !== []) {
            $this->cache()->drop($customerId);
            return [$snap + ['version' => PageCache::version($snap), 'builtAt' => time()], ''];
        }
        return [$this->cache()->write($customerId, $snap, time()), ''];
    }

    /** @param array<string,mixed> $out @param array<string,mixed> $in */
    private function saveAccess(array &$out, int $hardwareId, array $in): void
    {
        $scheme = in_array($in['access'] ?? '', ['http', 'https'], true) ? (string)$in['access'] : '';
        // Only the access changed: "Nothing changed." from the writer would read as a failed save.
        $out['steps'] = array_values(array_diff($out['steps'] ?? [], ['Nothing changed.']));
        if ($this->access()->set($hardwareId, $scheme)) {
            $out['steps'][] = "Direct access of Hardware #{$hardwareId}: " . ($scheme === '' ? 'off' : strtoupper($scheme)) . '.';
        } else {
            $out['warnings'][] = "Direct access of Hardware #{$hardwareId} could not be saved.";
        }
    }

    private function access(): DirectAccess
    {
        return new DirectAccess(Yii::getAlias('@runtime') . '/direct-access.json');
    }

    private function cache(): PageCache
    {
        return new PageCache(Yii::getAlias('@runtime') . '/page-cache');
    }


    /** One device: checks, then creates (Hardware → item → assign → link → ping). */
    public function actionAdd(): array
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        [$network, $refusal] = $this->load(Yii::$app->request->post('customer_id'));
        if ($network === null) {
            return ['ok' => false, 'error' => $refusal];
        }
        if (($no = Settings::writeRefusal($this->role())) !== null) {
            return ['ok' => false, 'error' => $no];
        }
        $in = (array)Yii::$app->request->post('device', []);
        $out = $this->writer($network)->add($in);
        if ((int)($out['hardwareId'] ?? 0) > 0 && in_array($in['access'] ?? '', ['http', 'https'], true)) {
            $this->saveAccess($out, (int)$out['hardwareId'], $in);
        }
        $this->cache()->drop((int)$network->customer['id']);
        return $out;
    }

    /** Edit Description / MAC / Upstream / Ping of a row of this customer. */
    public function actionEdit(): array
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        [$network, $refusal] = $this->load(Yii::$app->request->post('customer_id'));
        if ($network === null) {
            return ['ok' => false, 'error' => $refusal];
        }
        if (($no = Settings::writeRefusal($this->role())) !== null) {
            return ['ok' => false, 'error' => $no];
        }
        $in = (array)Yii::$app->request->post('device', []);
        $out = $this->writer($network)->edit($in, $network);
        if (($out['ok'] ?? false) && array_key_exists('access', $in)) {
            // The Hardware id comes from this customer's rows, never from the request.
            foreach ($network->rows as $r) {
                if ((int)($in['itemId'] ?? 0) > 0 && $r['itemId'] === (int)$in['itemId'] && $r['deviceId'] > 0) {
                    $this->saveAccess($out, $r['deviceId'], $in);
                }
            }
            foreach ($network->possible as $p) {
                if ((int)($in['itemId'] ?? 0) === 0 && $p['deviceId'] === (int)($in['hardwareId'] ?? 0)) {
                    $this->saveAccess($out, $p['deviceId'], $in);
                }
            }
        }
        $this->cache()->drop((int)$network->customer['id']);
        return $out;
    }

    /** Bulk preview: checks every pasted row (and duplicates inside the paste). Writes nothing. */
    public function actionCheck(): array
    {
        Yii::$app->response->format = Response::FORMAT_JSON;
        [$network, $refusal] = $this->load(Yii::$app->request->post('customer_id'));
        if ($network === null) {
            return ['ok' => false, 'error' => $refusal];
        }
        if (($no = Settings::writeRefusal($this->role())) !== null) {
            return ['ok' => false, 'error' => $no];
        }
        $rows = (array)Yii::$app->request->post('rows', []);
        if (count($rows) > 50) {
            return ['ok' => false, 'error' => 'At most 50 rows per paste.'];
        }
        $writer = $this->writer($network);
        $seenMac = [];
        $seenIp = [];
        $out = [];
        foreach ($rows as $row) {
            $r = $writer->check((array)$row, $seenMac, $seenIp);
            if ($r['clean']['mac'] !== '') {
                $seenMac[$r['clean']['mac']] = true;
            }
            $seenIp[$r['clean']['ip']] = true;
            $out[] = ['errors' => $r['errors'], 'warnings' => $r['warnings'], 'mac' => $r['clean']['mac']];
        }
        return ['ok' => true, 'rows' => $out];
    }

    /**
     * Availability bars of the grid's and the possible matches' devices from the add-on's ping history.
     * @return array{ready:bool,note:string,bars:array<int,array<string,mixed>>}
     */
    /** @param array<string,mixed> $snap */
    private function history(array $snap, string $range): array
    {
        $file = PingHistory::file(Yii::getAlias('@runtime'));
        if ($file === null) {
            return ['ready' => false, 'note' => 'Ping history is not collected yet (cron ./yii history/collect).', 'bars' => [], 'ticks' => []];
        }
        $ids = array_merge(array_column($snap['rows'], 'deviceId'), array_column($snap['possible'], 'deviceId'));
        $r = PingHistory::RANGES[$range];
        $now = time();
        try {
            $buckets = (new PingHistory($file))->buckets($ids, $now - $r['span'] - PingHistory::BUCKET);
        } catch (\Throwable $e) {
            Yii::warning('customer-network: ping history unreadable: ' . $e->getMessage(), 'customer-network');
            return ['ready' => false, 'note' => 'Ping history could not be read.', 'bars' => [], 'ticks' => []];
        }
        $bars = [];
        foreach (array_unique(array_filter($ids)) as $id) {
            $bars[$id] = PingHistory::bar($buckets[$id] ?? [], $now, $r['span'], $r['slot']);
        }
        return ['ready' => true, 'note' => '', 'bars' => $bars,
            'ticks' => PingHistory::ticks($now, $r['span'], $r['slot'], $r['tickHours'], $r['tickFormat'])];
    }

    private function role(): ?string
    {
        return Yii::$app->user->identity->role_name ?? null;
    }

    private function writer(CustomerNetwork $network): DeviceWriter
    {
        $admin = Yii::$app->user->identity;
        return new DeviceWriter($network, (string)($admin->login ?? ('admin#' . Yii::$app->user->id)));
    }

    /**
     * Loads the customer and applies the partner rule.
     * @return array{0:CustomerNetwork|null,1:string}
     */
    private function load(mixed $raw): array
    {
        if (!ctype_digit((string)$raw)) {
            return [null, 'Customer id is not a number.'];
        }
        $network = CustomerNetwork::load((int)$raw);
        if ($network === null) {
            return [null, 'Customer not found or not readable by the add-on API key.'];
        }
        // The add-on API key can read every customer; the admin may not. Partner-scoped admins
        // (partner_id != 0) only see customers of their partner. Writes also need a role listed in write_roles.
        if (($why = $this->partnerRefusal($network->customer)) !== null) {
            Yii::$app->response->statusCode = 403;
            return [null, $why];
        }
        return [$network, ''];
    }

    /** @param array<string,mixed> $customer */
    private function partnerRefusal(array $customer): ?string
    {
        $adminPartner = (int)(Yii::$app->user->identity->partner_id ?? 0);
        return $adminPartner !== 0 && $adminPartner !== (int)($customer['partner_id'] ?? -1)
            ? 'This customer belongs to another partner.' : null;
    }
}
