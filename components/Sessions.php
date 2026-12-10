<?php

namespace app\components;

/**
 * Online RADIUS sessions (Splynx "Customers online") matched to the Devices tab: by MAC, else by IP, within the account.
 * Pure: the controller reads the sessions, this only pairs them.
 */
class Sessions
{
    /**
     * @param array<int,array<string,mixed>> $rows grid rows (account, deviceId, mac, ip)
     * @param array<int,array<string,mixed>> $sessions customers-online records
     * @return array{devices: array<int,array<string,mixed>>, services: array<int,array<string,mixed>>}
     */
    public static function match(array $rows, array $sessions): array
    {
        $views = [];
        $services = [];
        foreach ($sessions as $s) {
            $v = self::view($s);
            $views[] = $v;
            if ($v['serviceId'] > 0) {
                $services[$v['serviceId']] = $v;
            }
        }
        $devices = [];
        foreach ($rows as $r) {
            $id = (int)($r['deviceId'] ?? 0);
            if ($id <= 0) {
                continue;
            }
            $acc = (int)($r['account'] ?? 0);
            $mac = Net::normalizeMac((string)($r['mac'] ?? ''));
            $ip = (string)($r['ip'] ?? '');
            $hit = null;
            foreach ($views as $v) {
                if ($v['account'] === $acc && $mac !== '' && $v['mac'] === $mac) {
                    $hit = $v + ['by' => 'MAC'];
                    break;
                }
            }
            if ($hit === null && $ip !== '') {
                foreach ($views as $v) {
                    if ($v['account'] === $acc && $v['ipv4'] === $ip) {
                        $hit = $v + ['by' => 'IP'];
                        break;
                    }
                }
            }
            if ($hit !== null) {
                $devices[$id] = $hit;
            }
        }
        return ['devices' => $devices, 'services' => $services];
    }

    /** @param array<string,mixed> $s @return array<string,mixed> */
    private static function view(array $s): array
    {
        return [
            'account' => (int)($s['customer_id'] ?? 0),
            'serviceId' => (int)($s['service_id'] ?? 0),
            'login' => (string)($s['login'] ?? ''),
            'ipv4' => (string)($s['ipv4'] ?? ''),
            'mac' => Net::normalizeMac((string)($s['mac'] ?? '')),
            'since' => (string)($s['start_session'] ?? ''),
            'nas' => (string)($s['nas_identifier'] ?? ''),
            // The rest is what Splynx shows in "View online session" (Statistics → Online sessions → Actions).
            'routerId' => (int)($s['nas_id'] ?? 0),
            'usernameReal' => (string)($s['username_real'] ?? ''),
            'inBytes' => (int)($s['in_bytes'] ?? 0),
            'outBytes' => (int)($s['out_bytes'] ?? 0),
            'calledStation' => (string)($s['call_to'] ?? ''),
            'port' => (string)($s['port'] ?? ''),
            'timeOn' => (int)($s['time_on'] ?? 0),
            'lastChange' => (string)($s['last_change'] ?? ''),
            'type' => (string)($s['type'] ?? ''),
            'loginIs' => (string)($s['login_is'] ?? ''),
            'blocked' => (string)($s['blocked'] ?? ''),
            'ipv6' => (string)($s['ipv6'] ?? ''),
            'rawMac' => (string)($s['mac'] ?? ''),
        ];
    }
}
