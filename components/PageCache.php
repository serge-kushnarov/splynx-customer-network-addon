<?php

namespace app\components;

/**
 * The last built Devices table of each customer, so the tab opens without waiting for the Splynx API
 * (every API request costs ~0.2 s of Splynx start-up, about 10 of them per table).
 *
 * The page shows the saved copy at once and asks for a fresh build in the background; when the fresh build differs
 * the page reloads itself from it. A copy older than TTL (a day) is not shown: that first open reads Splynx. Adding or editing a device drops the copy.
 * One JSON file per customer in the add-on runtime folder (written by the web user, splynx).
 */
class PageCache
{
    public const TTL = 86400;

    public function __construct(private string $dir)
    {
    }

    /** @return array<string,mixed>|null the saved snapshot with builtAt and version, or null when none or too old */
    public function read(int $customerId, int $now): ?array
    {
        $raw = @file_get_contents($this->file($customerId));
        $data = $raw === false ? null : json_decode($raw, true);
        if (!is_array($data) || !isset($data['builtAt'], $data['version']) || $now - (int)$data['builtAt'] > self::TTL) {
            return null;
        }
        return $data;
    }

    /**
     * @param array<string,mixed> $snapshot
     * @return array<string,mixed> the snapshot with builtAt and version (a hash of its content)
     */
    public function write(int $customerId, array $snapshot, int $now): array
    {
        $snapshot['version'] = self::version($snapshot);
        $snapshot['builtAt'] = $now;
        if (!is_dir($this->dir)) {
            @mkdir($this->dir, 0775, true);
        }
        $tmp = $this->file($customerId) . '.' . getmypid() . '.tmp';
        if (@file_put_contents($tmp, json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) !== false) {
            @rename($tmp, $this->file($customerId));
        }
        return $snapshot;
    }

    public function drop(int $customerId): void
    {
        @unlink($this->file($customerId));
    }

    /** @param array<string,mixed> $snapshot */
    public static function version(array $snapshot): string
    {
        unset($snapshot['version'], $snapshot['builtAt']);
        // The time of the last ping moves every few minutes: a new time alone is not a change worth a reload.
        foreach (['rows', 'possible'] as $list) {
            foreach ($snapshot[$list] ?? [] as $i => $r) {
                unset($snapshot[$list][$i]['status']['since']);
            }
        }
        return substr(md5(json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)), 0, 12);
    }

    private function file(int $customerId): string
    {
        return $this->dir . '/customer-' . $customerId . '.json';
    }
}
