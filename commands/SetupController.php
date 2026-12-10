<?php

namespace app\commands;

use app\components\SetupDefaults;
use app\models\Settings;
use splynx\helpers\ConfigHelper;
use splynx\v2\helpers\ApiHelper;
use Throwable;
use yii\console\Controller;
use yii\console\ExitCode;

/**
 * ./yii setup/configure — fills in the module settings from what this Splynx already has (asks, or --interactive=0).
 * ./yii setup/check     — checks the installation and the API key's permissions. Read only.
 *
 * Settings are written with Splynx's own command (system/script/addon config-set), the same one ./yii install uses for
 * the API key. Nothing else in Splynx is changed.
 */
class SetupController extends Controller
{
    private const MODULE = 'splynx_addon_customer_network';
    private const SPLYNX = '/var/www/splynx/';
    private const CRON_FILE = '/etc/cron.d/splynx-customer-network';
    private const NGINX_FILE = '/etc/nginx/sites-available/splynx-customer-network.addons';

    /** @var bool show what would be set, write nothing */
    public $dryRun = false;
    /** @var bool replace settings that are already filled in */
    public $force = false;
    public $product;
    public $stockNew;
    public $stockCustomer;
    public $type;
    public $group;
    public $vendor;
    public $roles;

    private const OPTION_OF = [
        'default_product_id' => 'product',
        'stock_new_id' => 'stockNew',
        'stock_customer_id' => 'stockCustomer',
        'hardware_type_id' => 'type',
        'hardware_group_id' => 'group',
        'hardware_vendor_id' => 'vendor',
        'write_roles' => 'roles',
    ];

    public function options($actionID)
    {
        $options = parent::options($actionID);
        if ($actionID === 'configure') {
            $options = array_merge($options, ['dryRun', 'force'], array_values(self::OPTION_OF));
        }
        return $options;
    }

    public function actionConfigure(): int
    {
        $lists = [
            'products' => $this->list('admin/inventory/products'),
            'stocks' => $this->list('admin/config/inventory-stocks'),
            'types' => $this->list('admin/config/monitoring-types'),
            'groups' => $this->list('admin/config/monitoring-groups'),
            'vendors' => $this->list('admin/config/monitoring-vendors'),
        ];
        $admins = $this->call('admin/administration/administrators');
        $roleNames = is_array($admins) ? array_column(array_filter($admins, 'is_array'), 'role_name') : [];
        $suggested = SetupDefaults::suggest($lists, $roleNames);

        $plan = [];
        foreach (SetupDefaults::KEYS as $key => $listName) {
            $current = trim((string)(ConfigHelper::get($key) ?? ''));
            $given = $this->{self::OPTION_OF[$key]};
            $list = $listName === 'roles' ? null : $lists[$listName];

            if ($given !== null && $given !== '') {
                $value = trim((string)$given);
                $source = 'given';
            } elseif ($current !== '' && $current !== '0' && !$this->force) {
                $plan[$key] = ['current' => $current, 'value' => $current, 'source' => 'kept'];
                continue;
            } else {
                $value = $suggested[$key]['value'];
                $source = $suggested[$key]['why'];
                if (!$this->interactive && !$suggested[$key]['sure']) {
                    $value = null;
                    $source = 'not set: no match by name (' . $suggested[$key]['why'] . '); pass --' . self::OPTION_OF[$key] . '=… or set it in Splynx';
                }
                if ($this->interactive) {
                    $value = $this->ask($key, $list, $suggested[$key], $listName === 'roles' ? $roleNames : [], $current);
                    $source = 'chosen';
                }
                if (($value === null || $value === '') && $current !== '' && $current !== '0') {
                    $plan[$key] = ['current' => $current, 'value' => $current, 'source' => 'kept: nothing to suggest'];
                    continue;
                }
            }
            if ($listName === 'roles' && $value !== null && $value !== '') {
                $value = implode(',', array_filter(array_map('trim', explode(',', strtolower((string)$value))), 'strlen'));
                if (!preg_match('/^[a-z0-9_.-]+(,[a-z0-9_.-]+)*$/', $value)) {
                    $this->stderr("write_roles: \"{$given}\" is not a comma-separated list of Splynx role names\n");
                    return ExitCode::DATAERR;
                }
            }
            if ($listName !== 'roles' && $value !== null && $value !== '' && !$this->inList((string)$value, $list)) {
                $this->stderr("{$key}: id {$value} is not in Splynx" . ($list === null ? ' (the list could not be read)' : '') . "\n");
                return ExitCode::DATAERR;
            }
            $plan[$key] = ['current' => $current, 'value' => $value === null ? '' : (string)$value, 'source' => $source];
        }

        $this->stdout("\n");
        foreach ($plan as $key => $row) {
            $mark = $row['value'] === '' ? '!' : ($row['value'] === $row['current'] ? '=' : '+');
            $this->stdout(sprintf("  %s %-44s %-34s %s\n", $mark, SetupDefaults::LABELS[$key], $row['value'] === '' ? '(not set)' : $row['value'], $row['source']));
        }

        if ($this->dryRun) {
            $this->stdout("\nDry run: nothing written.\n");
            return ExitCode::OK;
        }

        $failed = 0;
        foreach ($plan as $key => $row) {
            if ($row['value'] === '' || $row['value'] === $row['current']) {
                continue;
            }
            $command = self::SPLYNX . 'system/script/addon config-set --addon=' . escapeshellarg(self::MODULE)
                . ' --key=' . escapeshellarg($key) . ' --value=' . escapeshellarg($row['value']) . ' 2>&1';
            $output = [];
            exec($command, $output, $code);
            if ($code !== 0) {
                $failed++;
                $this->stderr("{$key}: Splynx refused the value (config-set exit {$code}): " . trim(implode(' ', array_slice($output, -3))) . "\n");
            }
        }
        ConfigHelper::reloadConfig();

        $missing = array_keys(array_filter($plan, fn($row) => $row['value'] === ''));
        if ($failed > 0) {
            return ExitCode::UNSPECIFIED_ERROR;
        }
        if ($missing) {
            $this->stdout("\nSaved. Still empty: " . implode(', ', $missing) . ". The tab stays read-only until they are set\n"
                . "(run ./yii setup/configure again, or Config → Modules list → Customer Network → Edit).\n");
            return ExitCode::OK;
        }
        $this->stdout("\nSaved. Adding and editing devices are on for: {$plan['write_roles']['value']}.\n");
        return ExitCode::OK;
    }

    public function actionCheck(): int
    {
        $rows = [];
        $add = function (string $what, ?bool $ok, string $detail) use (&$rows) {
            $rows[] = [$what, $ok, $detail];
        };

        try {
            $version = (string)(ConfigHelper::getSpynxVersion() ?? '');
        } catch (Throwable $e) {
            $version = '';
        }
        $add('Splynx version', $version !== '' && version_compare($version, '6.0', '>='), $version ?: 'unknown');
        $add('PHP SQLite (ping history)', extension_loaded('pdo_sqlite'), extension_loaded('pdo_sqlite') ? 'pdo_sqlite loaded' : 'install php-sqlite3');

        $hasKey = trim((string)(ConfigHelper::get('api_key') ?? '')) !== '' && trim((string)(ConfigHelper::get('api_secret') ?? '')) !== '';
        $add('API key in the module settings', $hasKey, $hasKey ? 'set' : 'run ./yii install');
        $missing = Settings::missing();
        $add('Settings for adding devices', $missing === [] ? true : null, $missing === [] ? 'all set' : 'empty: ' . implode(', ', $missing) . ' (tab is read-only; run ./yii setup/configure)');

        $endpoints = [
            'Administrators' => 'admin/administration/administrators',
            'Customers' => 'admin/customers/customer',
            'Customers online' => 'admin/customers/customers-online',
            'Inventory items' => 'admin/inventory/items',
            'Inventory products' => 'admin/inventory/products',
            'Hardware (monitoring)' => 'admin/networking/monitoring',
            'IPv4 networks' => 'admin/networking/ipv4',
            'Stocks' => 'admin/config/inventory-stocks',
            'Hardware types' => 'admin/config/monitoring-types',
            'Hardware groups' => 'admin/config/monitoring-groups',
            'Hardware vendors' => 'admin/config/monitoring-vendors',
        ];
        foreach ($endpoints as $label => $url) {
            try {
                $r = ApiHelper::count($url);
                $ok = (bool)$r['result'];
                $add("API: {$label}", $ok, $ok ? 'readable' : 'refused: run ./yii install/permissions');
            } catch (Throwable $e) {
                $add("API: {$label}", false, 'API not reachable: check API domain in the settings');
            }
        }

        $add('Cron (ping history collector)', is_file(self::CRON_FILE), is_file(self::CRON_FILE) ? self::CRON_FILE : 'missing: install.sh copies it');
        $add('nginx location /customer-network', is_file(self::NGINX_FILE), is_file(self::NGINX_FILE) ? self::NGINX_FILE : 'missing: install.sh copies it');
        $runtime = dirname(__DIR__) . '/runtime';
        foreach ([$runtime, $runtime . '/logs'] as $dir) {
            $owner = is_dir($dir) ? (posix_getpwuid((int)fileowner($dir))['name'] ?? '?') : null;
            $okDir = $owner === 'splynx' || (is_dir($dir) && (fileperms($dir) & 0002));
            $add(basename(dirname($dir)) === 'runtime' ? 'runtime/logs/ writable by splynx' : 'runtime/ writable by splynx', $okDir,
                $owner === null ? "missing: {$dir}" : "{$dir} (owner {$owner})");
        }

        $history = $runtime . '/ping-history.sqlite';
        if (!is_file($history)) {
            $add('Ping history', null, 'no data yet (the collector runs every minute)');
        } else {
            $age = time() - (int)filemtime($history);
            $add('Ping history', $age < 600 ? true : null, $age < 600 ? 'updated ' . intdiv($age, 60) . ' min ago' : 'not updated for ' . intdiv($age, 60) . ' min: is cron running?');
        }

        $fails = 0;
        $this->stdout("\n");
        foreach ($rows as [$what, $ok, $detail]) {
            $mark = $ok === true ? 'OK  ' : ($ok === null ? 'WARN' : 'FAIL');
            $fails += $ok === false ? 1 : 0;
            $this->stdout(sprintf("  %s  %-34s %s\n", $mark, $what, $detail));
        }
        $this->stdout("\nNot tested here: write permissions (that would change data) and the per-record reads"
            . " (a customer's internet services, IPAM addresses). ./yii install/permissions sets them all.\n");
        $this->stdout($fails === 0 ? "No problems found.\n" : "{$fails} problem(s) above.\n");
        return $fails === 0 ? ExitCode::OK : ExitCode::UNSPECIFIED_ERROR;
    }

    private function ask(string $key, ?array $list, array $suggestion, array $roleNames, string $current)
    {
        $this->stdout("\n" . SetupDefaults::LABELS[$key] . "\n");
        if ($list !== null) {
            foreach (array_slice($list, 0, 40) as $row) {
                $this->stdout(sprintf("    %4d  %s\n", $row['id'], $row['title']));
            }
            if (count($list) > 40) {
                $this->stdout('    … ' . (count($list) - 40) . " more\n");
            }
        } elseif ($roleNames) {
            $this->stdout('    roles in use: ' . implode(', ', array_unique(array_filter($roleNames))) . "\n");
        }
        if ($current !== '' && $current !== '0') {
            $this->stdout("    now: {$current}\n");
        }
        $this->stdout('    suggested: ' . ($suggestion['value'] ?? 'none') . ' (' . $suggestion['why'] . ")\n");
        $default = (string)($suggestion['value'] ?? ($current !== '0' ? $current : ''));
        $answer = $this->prompt('    value, Enter to accept:', ['default' => $default]);
        return $answer === '' ? null : $answer;
    }

    private function inList(string $value, ?array $list): bool
    {
        if (!ctype_digit($value) || (int)$value === 0) {
            return false;
        }
        return $list === null || in_array((int)$value, array_column($list, 'id'), true);
    }

    private function list(string $url): ?array
    {
        return SetupDefaults::listOf($this->call($url));
    }

    private function call(string $url)
    {
        try {
            $r = ApiHelper::get($url);
            return $r['result'] ? $r['response'] : null;
        } catch (Throwable $e) {
            return null;
        }
    }
}
