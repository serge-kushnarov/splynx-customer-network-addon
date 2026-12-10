<?php

namespace app\models;

use app\components\Net;
use splynx\v2\helpers\ApiHelper;

/**
 * The IPAM row of one address (Networking → IPv4 networks → the network → its IP list), read and booked through the
 * Splynx API. Booking = the row's title, customer and "used" flag, so the address shows as taken in IPAM and in
 * the customer's IP list. Splynx creates a row for every host when a network is added: the add-on never creates rows.
 */
class Ipam
{
    /** @var array<int,array<string,mixed>>|null */
    private static ?array $networks = null;
    public static bool $readFailed = false;

    /**
     * The most specific IPAM network that holds $ip, and the row of $ip in it.
     * @return array{network:array<string,mixed>,row:array<string,mixed>|null}|null null = in no IPAM network
     */
    public static function find(string $ip): ?array
    {
        $best = null;
        foreach (self::networks() as $n) {
            $cidr = ((string)($n['network'] ?? '')) . '/' . (int)($n['mask'] ?? 0);
            if (Net::inCidr($ip, $cidr) && ($best === null || (int)$n['mask'] > (int)$best['mask'])) {
                $best = $n;
            }
        }
        if ($best === null) {
            return null;
        }
        return ['network' => $best, 'row' => self::row((int)$best['id'], $ip)];
    }

    /**
     * Why this address cannot be given to a device of these accounts, or null when it can.
     * @param array<string,mixed>|null $found from find()
     * @param int[] $accountIds the customer and its sub-accounts
     */
    public static function refusal(?array $found, string $ip, array $accountIds): ?string
    {
        $row = $found['row'] ?? null;
        if ($row === null) {
            return null;
        }
        $customer = (int)($row['customer_id'] ?? 0);
        if ($customer !== 0 && !in_array($customer, $accountIds, true)) {
            return "IP {$ip} is booked in IPAM for customer #{$customer}.";
        }
        $title = trim((string)($row['title'] ?? ''));
        if ($title !== '') {
            return "IP {$ip} is already booked in IPAM as \"{$title}\".";
        }
        return null;
    }

    /** Books the row: title = device description, customer = the account, used. */
    public static function book(array $found, string $title, int $accountId): bool
    {
        $row = $found['row'] ?? null;
        if ($row === null) {
            return false;
        }
        $r = ApiHelper::put('admin/networking/ipv4-ip', (int)$found['network']['id'] . '--' . (int)$row['id'], [
            'title' => mb_substr($title, 0, 64),
            'customer_id' => $accountId,
            'is_used' => 1,
        ]);
        return (bool)$r['result'];
    }

    /** Order of the network kinds in the picker, after the customer's own networks. */
    public const USAGE_ORDER = ['static' => 1, 'management' => 2, 'pool' => 3];

    /**
     * The networks offered in the Add form: the customer's own (routed to its services) first, then static,
     * management, dynamic pools and the rest, each by address.
     * @param array<int,array<string,mixed>> $networks IPAM networks as Splynx answers them
     * @param string[] $ownCidrs the customer's routed networks
     * @return array<int,array{id:int,cidr:string,title:string,usage:string,own:bool}>
     */
    public static function choices(array $networks, array $ownCidrs): array
    {
        $out = [];
        foreach ($networks as $n) {
            $cidr = ((string)($n['network'] ?? '')) . '/' . (int)($n['mask'] ?? 0);
            if (!Net::isIpv4((string)($n['network'] ?? ''))) {
                continue;
            }
            $out[] = ['id' => (int)$n['id'], 'cidr' => $cidr, 'title' => (string)($n['title'] ?? ''),
                'usage' => (string)($n['type_of_usage'] ?? ''), 'own' => in_array($cidr, $ownCidrs, true)];
        }
        usort($out, function (array $a, array $b): int {
            $rank = fn(array $x) => $x['own'] ? 0 : (self::USAGE_ORDER[$x['usage']] ?? 9);
            return [$rank($a), ip2long(explode('/', $a['cidr'])[0]), $a['id']]
                <=> [$rank($b), ip2long(explode('/', $b['cidr'])[0]), $b['id']];
        });
        return $out;
    }

    /**
     * Addresses of one IPAM network a device of this customer may take: the row has no title, is not the network or
     * broadcast address, is not in $taken (service addresses), and is either nobody's and not marked used, or
     * already this customer's (a routed network books every row for the customer).
     * @param array<int,array<string,mixed>> $rows the network's IP rows
     * @param int[] $accountIds the customer and its sub-accounts
     * @param array<string,bool> $taken
     * @return string[] sorted by address, at most $limit
     */
    public static function freeRows(array $rows, string $cidr, array $accountIds, array $taken, int $limit = 100): array
    {
        $bits = (int)(explode('/', $cidr)[1] ?? 0);
        $free = [];
        foreach ($rows as $row) {
            $ip = (string)($row['ip'] ?? '');
            if (!Net::isIpv4($ip) || !Net::inCidr($ip, $cidr) || isset($taken[$ip]) || trim((string)($row['title'] ?? '')) !== '') {
                continue;
            }
            if ($bits < 31 && Net::isEdgeAddress($ip, $cidr)) {
                continue;
            }
            $customer = (int)($row['customer_id'] ?? 0);
            $mine = $customer !== 0 && in_array($customer, $accountIds, true);
            if ($mine || ($customer === 0 && (string)($row['is_used'] ?? '0') !== '1')) {
                $free[] = $ip;
            }
        }
        usort($free, fn($a, $b) => ip2long($a) <=> ip2long($b));
        return array_slice($free, 0, $limit);
    }

    /**
     * Sets the title of one IPAM row after a fresh read: the row must still hold $ip and belong to one of $accountIds.
     * @param int[] $accountIds
     * @return array{ok:bool,error:string,before:string}
     */
    public static function setTitle(int $networkId, int $rowId, string $ip, string $title, array $accountIds): array
    {
        $title = trim($title);
        if (mb_strlen($title) > 64) {
            return ['ok' => false, 'error' => 'Title must be at most 64 characters.', 'before' => ''];
        }
        $row = null;
        foreach (self::rows($networkId) as $r) {
            if ((int)($r['id'] ?? 0) === $rowId) {
                $row = $r;
            }
        }
        if ($row === null || (string)($row['ip'] ?? '') !== $ip) {
            return ['ok' => false, 'error' => self::$readFailed ? 'IPAM could not be read from Splynx: nothing was changed.'
                : "The IPAM row of {$ip} is not where it was: reload the tab.", 'before' => ''];
        }
        if (!in_array((int)($row['customer_id'] ?? 0), $accountIds, true)) {
            return ['ok' => false, 'error' => "{$ip} is not booked for this customer in IPAM.", 'before' => ''];
        }
        $r = ApiHelper::put('admin/networking/ipv4-ip', $networkId . '--' . $rowId, ['title' => $title]);
        return $r['result'] ? ['ok' => true, 'error' => '', 'before' => (string)($row['title'] ?? '')]
            : ['ok' => false, 'error' => 'Splynx refused the IPAM update.', 'before' => ''];
    }

    /** @return array<int,array<string,mixed>> every IPAM network, [] when unreadable ($readFailed) */
    public static function allNetworks(): array
    {
        return self::networks();
    }

    /** @return array<int,array<string,mixed>> the IP rows of one network, [] when unreadable ($readFailed) */
    public static function rows(int $networkId): array
    {
        $r = ApiHelper::get('admin/networking/ipv4-ip', $networkId);
        if (!$r['result'] || !is_array($r['response'])) {
            self::$readFailed = true;
            return [];
        }
        return array_values(array_filter($r['response'], 'is_array'));
    }

    /** @return array<int,array<string,mixed>> */
    private static function networks(): array
    {
        if (self::$networks === null) {
            $r = ApiHelper::get('admin/networking/ipv4');
            if (!$r['result'] || !is_array($r['response'])) {
                self::$readFailed = true;
                return [];
            }
            self::$networks = array_values(array_filter($r['response'], 'is_array'));
        }
        return self::$networks;
    }

    /** @return array<string,mixed>|null */
    private static function row(int $networkId, string $ip): ?array
    {
        foreach (self::rows($networkId) as $row) {
            if ((string)($row['ip'] ?? '') === $ip) {
                return $row;
            }
        }
        return null;
    }
}
