<?php

namespace app\components;

/**
 * Pure helpers: IPv4 membership, MAC detection, status of a Hardware device.
 * No Splynx calls here, so the rules can be tested without a server.
 */
class Net
{
    /** A device whose last ping is older than this is shown as "stale", not up. */
    public const STALE_SECONDS = 900;

    /**
     * Networks from a service: `ipv4` (single address) plus `ipv4_route` (list of CIDRs).
     * The separator of ipv4_route is not documented: accept comma, semicolon, space, newline.
     * IPv6 and garbage entries are dropped.
     *
     * @return string[] CIDRs, e.g. ["172.16.98.10/32", "10.250.2.0/29"]
     */
    public static function serviceNetworks(string $ipv4, string $ipv4Route): array
    {
        $out = [];
        // The service address is one host: a mask written after it never widens it.
        $ipv4 = trim(explode('/', $ipv4)[0]);
        if ($ipv4 !== '' && self::parseCidr($ipv4 . '/32') !== null) {
            $out[] = $ipv4 . '/32';
        }
        foreach (preg_split('/[\s,;]+/', $ipv4Route) ?: [] as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            $cidr = strpos($part, '/') === false ? $part . '/32' : $part;
            if (self::parseCidr($cidr) !== null) {
                $out[] = $cidr;
            }
        }
        return array_values(array_unique($out));
    }

    /**
     * @return array{0:int,1:int}|null [network, mask] as unsigned ints
     */
    public static function parseCidr(string $cidr): ?array
    {
        if (!preg_match('#^(\d{1,3}(?:\.\d{1,3}){3})/(\d{1,2})$#', $cidr, $m)) {
            return null;
        }
        $ip = ip2long($m[1]);
        $bits = (int)$m[2];
        if ($ip === false || $bits > 32) {
            return null;
        }
        $mask = $bits === 0 ? 0 : (~0 << (32 - $bits)) & 0xFFFFFFFF;
        return [$ip & $mask, $mask];
    }

    public static function inCidr(string $ip, string $cidr): bool
    {
        $net = self::parseCidr($cidr);
        $addr = ip2long(trim($ip));
        if ($net === null || $addr === false) {
            return false;
        }
        return ($addr & $net[1]) === $net[0];
    }

    /** True for 00:11:22:33:44:55, 00-11-22-33-44-55, 0011.2233.4455, 001122334455. */
    public static function isMac(?string $value): bool
    {
        $v = strtolower(trim((string)$value));
        return (bool)preg_match('/^(?:[0-9a-f]{2}([:-])(?:[0-9a-f]{2}\1){4}[0-9a-f]{2}|[0-9a-f]{4}\.[0-9a-f]{4}\.[0-9a-f]{4}|[0-9a-f]{12})$/', $v);
    }

    /**
     * Status of a Hardware (monitoring) device as the grid shows it.
     * `ping_state` alone is not trusted: Splynx keeps "up" on devices with ping switched off
     * (seen in practice: is_ping=0, ping_state=up, ping_time=0).
     *
     * @param array<string,mixed>|null $device
     * @return array{code:string,label:string,since:int}
     */
    public static function status(?array $device, int $now): array
    {
        if ($device === null) {
            return ['code' => 'none', 'label' => 'Not in Hardware', 'since' => 0];
        }
        if ((string)($device['is_ping'] ?? '0') !== '1') {
            return ['code' => 'off', 'label' => 'Ping off', 'since' => 0];
        }
        $time = (int)($device['ping_time'] ?? 0);
        if ($time === 0) {
            return ['code' => 'unknown', 'label' => 'Not checked yet', 'since' => 0];
        }
        if (($device['ping_state'] ?? '') === 'down') {
            return ['code' => 'down', 'label' => 'Down', 'since' => $time];
        }
        if ($now - $time > self::STALE_SECONDS) {
            return ['code' => 'stale', 'label' => 'No recent check', 'since' => $time];
        }
        return ['code' => 'up', 'label' => 'Good', 'since' => $time];
    }

    /** Upper-case colon form AA:BB:CC:DD:EE:FF, or '' when not a MAC. */
    public static function normalizeMac(?string $value): string
    {
        if (!self::isMac($value)) {
            return '';
        }
        $hex = strtoupper((string)preg_replace('/[^0-9a-f]/i', '', (string)$value));
        return implode(':', str_split($hex, 2));
    }

    public static function isIpv4(string $ip): bool
    {
        return (bool)filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4);
    }

    /**
     * Host addresses of a CIDR without the network and broadcast addresses (all of a /31 and /32).
     * Networks larger than /24 are not expanded (returns []), to keep lookups bounded.
     * @return string[]
     */
    public static function hosts(string $cidr): array
    {
        $net = self::parseCidr($cidr);
        if ($net === null) {
            return [];
        }
        $bits = (int)explode('/', $cidr)[1];
        if ($bits < 24) {
            return [];
        }
        $size = 1 << (32 - $bits);
        if ($bits >= 31) {
            $range = range(0, $size - 1);
        } else {
            $range = range(1, $size - 2);
        }
        return array_map(fn($i) => long2ip($net[0] + $i), $range);
    }

    /** True when $ip is the network or broadcast address of $cidr (prefix /30 or wider). */
    public static function isEdgeAddress(string $ip, string $cidr): bool
    {
        $net = self::parseCidr($cidr);
        $addr = ip2long($ip);
        $bits = (int)(explode('/', $cidr)[1] ?? 32);
        if ($net === null || $addr === false || $bits >= 31) {
            return false;
        }
        $broadcast = $net[0] | (~$net[1] & 0xFFFFFFFF);
        return $addr === $net[0] || $addr === $broadcast;
    }

    /** Customer id from the card URL the tab is embedded in (/admin/customers/view?id=N on this host), or null. */
    public static function customerFromReferrer(string $referrer, string $host): ?string
    {
        $u = parse_url($referrer);
        if (!is_array($u) || ($u['host'] ?? '') !== $host || rtrim($u['path'] ?? '', '/') !== '/admin/customers/view') {
            return null;
        }
        parse_str($u['query'] ?? '', $q);
        $id = $q['id'] ?? null;
        return is_string($id) && ctype_digit($id) ? $id : null;
    }
}
