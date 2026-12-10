<?php

namespace app\commands;

use splynx\base\BaseInstallController;

/**
 * Customer Network tab (prototype): grid of a customer's devices + add / edit / paste.
 * Creates: API key (permissions below; writes only items and Hardware, never delete), module row, one admin tab entry point.
 * Creates no additional fields, hooks or Splynx tables. Ping history is kept in runtime/ping-history.sqlite by the
 * collector (./yii history/collect, cron file build/package-files/etc/cron.d/splynx-customer-network).
 */
class InstallController extends BaseInstallController
{
    public $module_status = self::MODULE_STATUS_ENABLED;

    public static $minimumSplynxVersion = '6.0';

    public function getAddOnTitle(): string
    {
        return 'Customer Network (prototype)';
    }

    public function getModuleName(): string
    {
        return 'splynx_addon_customer_network';
    }

    /**
     * Reads everything it shows; writes only inventory items, Hardware devices (add, update, link) and IPAM rows (update). No delete.
     */
    public function getApiPermissions(): array
    {
        return [
            ['controller' => 'api\admin\administration\Administrators', 'actions' => ['index', 'view']],
            ['controller' => 'api\admin\customers\Customer', 'actions' => ['index', 'view']],
            ['controller' => 'api\admin\customers\CustomerInternetServices', 'actions' => ['index', 'view']],
            // v1 writes: create/update items and Hardware, link them. Still no delete.
            ['controller' => 'api\admin\inventory\Items', 'actions' => ['index', 'view', 'add', 'update', 'bulklinkhardware']],
            ['controller' => 'api\admin\inventory\Products', 'actions' => ['index', 'view']],
            ['controller' => 'api\admin\networking\Monitoring', 'actions' => ['index', 'view', 'add', 'update']],
            // IPAM: find the network of an address and book its row (title, customer, used). No add, no delete.
            ['controller' => 'api\admin\networking\Ipv4', 'actions' => ['index', 'view']],
            ['controller' => 'api\admin\networking\Ipv4Ip', 'actions' => ['index', 'view', 'update']],
            // Online RADIUS sessions, shown after the tab has opened. Read only.
            ['controller' => 'api\admin\customers\CustomersOnline', 'actions' => ['index', 'view']],
            // Lists that ./yii setup/configure reads to suggest the settings ids. Read only.
            ['controller' => 'api\admin\config\InventoryStocks', 'actions' => ['index']],
            ['controller' => 'api\admin\config\MonitoringTypes', 'actions' => ['index']],
            ['controller' => 'api\admin\config\MonitoringGroups', 'actions' => ['index']],
            ['controller' => 'api\admin\config\MonitoringVendors', 'actions' => ['index']],
        ];
    }

    /**
     * ./yii install/permissions — finds the add-on's API key (creates it if missing) and sets the permissions above.
     * Used by install.sh --update: unlike ./yii install it does not restart nginx. Grants only; never revokes.
     */
    public function actionPermissions(): int
    {
        $apiKeyId = $this->createApiKey();
        if (!$apiKeyId) {
            $this->stderr("The add-on API key could not be found or created.\n");
            return 1;
        }
        // add-or-get finds the key by title: if the owner renamed it, a new empty key was found instead of ours.
        $found = static::getApiKeyAndSecretById($apiKeyId);
        $configured = trim((string)(\splynx\helpers\ConfigHelper::get('api_key') ?? ''));
        if ($configured !== '' && (!is_array($found) || ($found['key'] ?? '') !== $configured)) {
            $this->stderr("API key #{$apiKeyId} titled \"{$this->getAddOnTitle()}\" is not the key in the module settings.\n"
                . "Was the add-on's key renamed? Give it back that title in Administration → API keys, then run this again.\n"
                . "No permissions were changed.\n");
            return 1;
        }
        $this->setApiPermissions($apiKeyId);
        $count = 0;
        foreach ($this->getApiPermissions() as $permission) {
            $count += count((array)($permission['actions'] ?? ['index']));
        }
        $this->stdout("API key #{$apiKeyId}: {$count} permissions set.\n");
        return 0;
    }

    public function getEntryPoints(): array
    {
        return [
            [
                'name' => 'customer_network_tab',
                'title' => 'CPE & Network',
                'root' => 'controllers\admin\customers\ViewController',
                'place' => 'admin',
                'type' => 'tab',
                'url' => '%2Fcustomer-network%2F',
                'icon' => 'fa-sitemap',
            ],
        ];
    }
}
