<?php

namespace app\components;

/**
 * Suggests the module settings from what this Splynx already has (pure, no API calls; used by ./yii setup/configure).
 * Lists are [['id' => 1, 'title' => 'Main'], ...]; a suggestion is ['value' => ..., 'why' => ...] or value null when
 * nothing fits and the owner has to pick. 'sure' is true only for a match by name; ./yii setup/configure --interactive=0
 * writes only those, so a guess never switches writes on.
 */
class SetupDefaults
{
    /** Settings in the order they are asked, with the list each one is picked from. */
    public const KEYS = [
        'default_product_id' => 'products',
        'stock_new_id' => 'stocks',
        'stock_customer_id' => 'stocks',
        'hardware_type_id' => 'types',
        'hardware_group_id' => 'groups',
        'hardware_vendor_id' => 'vendors',
        'write_roles' => 'roles',
    ];

    public const LABELS = [
        'default_product_id' => 'Inventory product for new devices',
        'stock_new_id' => 'Stock where new items are created',
        'stock_customer_id' => 'Stock for items on a customer',
        'hardware_type_id' => 'Hardware type',
        'hardware_group_id' => 'Hardware group',
        'hardware_vendor_id' => 'Hardware vendor',
        'write_roles' => 'Admin roles that may add and edit devices',
    ];

    /**
     * @param array<string, array<int, array{id:int, title:string}>|null> $lists products, stocks, types, groups, vendors
     *        (null = the list could not be read)
     * @param string[] $roleNames role names of the existing administrators
     * @return array<string, array{value: int|string|null, why: string, sure: bool}>
     */
    public static function suggest(array $lists, array $roleNames): array
    {
        $out = [];

        $products = self::sorted($lists['products'] ?? null);
        $cpe = self::first($products, fn($r) => preg_match('/\bcpe\b/i', $r['title']) && !preg_match('/\b(test|demo)\b/i', $r['title']));
        $out['default_product_id'] = $cpe
            ? self::pick($cpe, 'product named CPE', true)
            : ($products ? self::pick($products[0], 'first product; change it if your CPEs use another one') : self::none($lists['products'] ?? null, 'no products in Inventory → Products'));

        $stocks = self::sorted($lists['stocks'] ?? null);
        $customer = self::first($stocks, fn($r) => preg_match('/customer/i', $r['title']));
        $out['stock_customer_id'] = $customer
            ? self::pick($customer, 'stock named "customer"', true)
            : self::none($lists['stocks'] ?? null, 'no stock named "customer": pick the customer premises stock');
        $warehouse = self::first($stocks, fn($r) => (!$customer || $r['id'] !== $customer['id']) && !preg_match('/customer|site|premises/i', $r['title']));
        $other = self::first($stocks, fn($r) => !$customer || $r['id'] !== $customer['id']);
        $out['stock_new_id'] = $warehouse
            ? self::pick($warehouse, 'first warehouse stock', true)
            : ($other ? self::pick($other, 'first stock that is not the customer one') : self::none($lists['stocks'] ?? null, 'no stock other than the customer one'));

        $types = self::sorted($lists['types'] ?? null);
        $type = self::first($types, fn($r) => strcasecmp(trim($r['title']), 'CPE') === 0)
            ?? self::first($types, fn($r) => preg_match('/\bcpe\b/i', $r['title']));
        $out['hardware_type_id'] = $type
            ? self::pick($type, 'Hardware type CPE', true)
            : self::none($lists['types'] ?? null, 'no Hardware type CPE: pick one or add it in Config → Networking');

        $groups = self::sorted($lists['groups'] ?? null);
        $out['hardware_group_id'] = $groups
            ? self::pick($groups[0], count($groups) === 1 ? 'the only monitoring group' : 'first monitoring group', count($groups) === 1)
            : self::none($lists['groups'] ?? null, 'no monitoring groups');

        $vendors = self::sorted($lists['vendors'] ?? null);
        $otherVendor = self::first($vendors, fn($r) => strcasecmp(trim($r['title']), 'Other') === 0);
        $out['hardware_vendor_id'] = $otherVendor
            ? self::pick($otherVendor, 'vendor "Other"; pick your CPE vendor if all are the same', true)
            : ($vendors ? self::pick($vendors[0], 'first vendor') : self::none($lists['vendors'] ?? null, 'no vendors'));

        $present = array_unique(array_map(fn($r) => strtolower(trim($r)), array_filter($roleNames, 'is_string')));
        $roles = array_values(array_intersect(['super-administrator', 'administrator'], $present));
        $out['write_roles'] = [
            'value' => implode(',', $roles ?: ['super-administrator']),
            'why' => $roles ? 'administrator roles in use' : 'only the super administrator until you add roles',
            'sure' => true,
        ];

        return $out;
    }

    /** Normalises an API list to [['id' => int, 'title' => string]], sorted by id; null stays null. */
    public static function listOf($response): ?array
    {
        if (!is_array($response)) {
            return null;
        }
        $rows = [];
        foreach ($response as $row) {
            if (is_array($row) && isset($row['id']) && ctype_digit((string)$row['id'])) {
                $title = (string)($row['title'] ?? $row['name'] ?? '');
                $rows[] = ['id' => (int)$row['id'], 'title' => $title];
            }
        }
        return self::sorted($rows);
    }

    private static function sorted(?array $rows): array
    {
        $rows = $rows ?? [];
        usort($rows, fn($a, $b) => $a['id'] <=> $b['id']);
        return $rows;
    }

    private static function first(array $rows, callable $test): ?array
    {
        foreach ($rows as $row) {
            if ($test($row)) {
                return $row;
            }
        }
        return null;
    }

    /** $sure: matched by name (written by --interactive=0); a fallback guess is only offered when asking. */
    private static function pick(array $row, string $why, bool $sure = false): array
    {
        return ['value' => $row['id'], 'why' => "{$row['title']} — {$why}", 'sure' => $sure];
    }

    private static function none(?array $list, string $why): array
    {
        return ['value' => null, 'why' => $list === null ? 'the list could not be read from the API' : $why, 'sure' => false];
    }
}
