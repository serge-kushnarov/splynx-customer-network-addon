<?php

namespace app\components;

/**
 * Which devices open from the Devices tab in the browser: per Hardware id, HTTP or HTTPS ("Direct access" in the
 * Add/Edit form). Splynx has no such field on Hardware, so the add-on keeps it: one JSON file in its runtime folder,
 * written by the web user (splynx) under a lock.
 */
class DirectAccess
{
    public function __construct(private string $file)
    {
    }

    /** @return array<int,array{http:bool,https:bool}> */
    public function all(): array
    {
        $raw = @file_get_contents($this->file);
        $data = $raw === false ? null : json_decode($raw, true);
        $out = [];
        foreach (is_array($data) ? $data : [] as $id => $v) {
            if (is_array($v)) {
                $out[(int)$id] = ['http' => !empty($v['http']), 'https' => !empty($v['https'])];
            }
        }
        return $out;
    }

    /** Saves one device's choice: 'http', 'https' or '' (= forgotten). @return bool false when not written */
    public function set(int $hardwareId, string $scheme): bool
    {
        $http = $scheme === 'http';
        $https = $scheme === 'https';
        $fh = @fopen($this->file, 'c+');
        if ($fh === false || !flock($fh, LOCK_EX)) {
            return false;
        }
        $data = json_decode((string)stream_get_contents($fh), true);
        $data = is_array($data) ? $data : [];
        if ($http || $https) {
            $data[(string)$hardwareId] = ['http' => $http, 'https' => $https];
        } else {
            unset($data[(string)$hardwareId]);
        }
        ftruncate($fh, 0);
        rewind($fh);
        $ok = fwrite($fh, json_encode($data, JSON_UNESCAPED_SLASHES)) !== false;
        fflush($fh);
        flock($fh, LOCK_UN);
        fclose($fh);
        return $ok;
    }

    /** The stored scheme of one choice ('' = none; a file from before holding both reads as https). */
    public static function scheme(?array $choice): string
    {
        return !empty($choice['https']) ? 'https' : (!empty($choice['http']) ? 'http' : '');
    }

    /** The device's link, or null. An IP that is not a plain IPv4 address gets none. */
    public static function link(string $ip, ?array $choice): ?string
    {
        $scheme = self::scheme($choice);
        return $scheme !== '' && Net::isIpv4($ip) ? $scheme . '://' . $ip . '/' : null;
    }
}
