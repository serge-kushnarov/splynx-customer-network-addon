<?php

namespace app\models;

use splynx\helpers\ConfigHelper;

/**
 * Settings for writes, edited by the owner in Config → Integrations → this module (config.json block "defaults").
 * No built-in ids: ids differ per installation, so until every id and the role list are set the tab is read-only.
 */
class Settings
{
    public const IDS = ['default_product_id', 'stock_new_id', 'stock_customer_id', 'hardware_type_id', 'hardware_group_id', 'hardware_vendor_id'];

    public static function int(string $key): int
    {
        $value = ConfigHelper::get($key);
        return ($value !== null && ctype_digit(trim((string)$value))) ? (int)$value : 0;
    }

    /** @return string[] lower-case role names */
    public static function writeRoles(): array
    {
        $raw = (string)(ConfigHelper::get('write_roles') ?? '');
        return array_values(array_filter(array_map(fn($r) => strtolower(trim($r)), explode(',', $raw))));
    }

    /** @return string[] what is missing before writes are allowed */
    public static function missing(): array
    {
        $missing = [];
        foreach (self::IDS as $key) {
            if (self::int($key) === 0) {
                $missing[] = $key;
            }
        }
        if (self::writeRoles() === []) {
            $missing[] = 'write_roles';
        }
        return $missing;
    }

    /** Null when this admin may write, else the reason shown to them. */
    public static function writeRefusal(?string $roleName): ?string
    {
        if (($m = self::missing()) !== []) {
            return 'Adding and editing are off until the module settings are filled in (Config → Integrations → Customer Network): ' . implode(', ', $m) . '.';
        }
        if (!in_array(strtolower((string)$roleName), self::writeRoles(), true)) {
            return 'Your role may view this tab but not add or edit devices (module setting write_roles).';
        }
        return null;
    }
}
