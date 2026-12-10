<?php

namespace app\components;

use PDO;

/**
 * Ping history of Hardware devices, kept by the add-on itself: Splynx logs up/down changes only for devices with
 * monitoring "active" and does not expose that log in its API.
 *
 * The collector (./yii history/collect, every minute from cron) reads every Hardware device with ping on and counts
 * each new Splynx check (a new ping_time) as one sample, up or down, in a 15-minute bucket. Buckets older than
 * KEEP_DAYS are deleted. Storage: one SQLite file in the add-on runtime folder; nothing is written to Splynx.
 */
class PingHistory
{
    public const BUCKET = 900;
    public const KEEP_DAYS = 31;

    /** Ranges the tab offers: span and slot width in seconds. */
    public const RANGES = [
        '24h' => ['span' => 86400, 'slot' => 900, 'label' => 'Last 24 hours', 'tickHours' => 3, 'tickFormat' => 'H:i'],
        '7d' => ['span' => 604800, 'slot' => 7200, 'label' => 'Last 7 days', 'tickHours' => 24, 'tickFormat' => 'd.m'],
    ];

    private PDO $db;

    /** The add-on's history file, or null when the collector has not run yet (the tab then says so). */
    public static function file(string $runtimeDir): ?string
    {
        $file = $runtimeDir . '/ping-history.sqlite';
        return is_file($file) ? $file : null;
    }

    public function __construct(string $file)
    {
        $this->db = new PDO('sqlite:' . $file);
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->db->exec('PRAGMA busy_timeout = 5000');
        $this->db->exec('PRAGMA journal_mode = WAL');
        $this->db->exec('CREATE TABLE IF NOT EXISTS buckets (device_id INTEGER NOT NULL, bucket INTEGER NOT NULL,'
            . ' up INTEGER NOT NULL DEFAULT 0, down INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (device_id, bucket))');
        $this->db->exec('CREATE TABLE IF NOT EXISTS last_check (device_id INTEGER PRIMARY KEY, ping_time INTEGER NOT NULL)');
    }

    /**
     * Counts the new Splynx checks of these devices. A device is sampled only when its ping_time moved since the
     * last run, so a stalled Splynx pinger leaves a gap ("no data") instead of repeating the old state.
     * @param array<int,array<string,mixed>> $devices Hardware records from the Splynx API
     * @return int samples written
     */
    public function record(array $devices, int $now): int
    {
        $last = [];
        foreach ($this->db->query('SELECT device_id, ping_time FROM last_check') as $r) {
            $last[(int)$r['device_id']] = (int)$r['ping_time'];
        }
        $up = $this->db->prepare('INSERT INTO buckets (device_id, bucket, up, down) VALUES (?, ?, 1, 0)'
            . ' ON CONFLICT (device_id, bucket) DO UPDATE SET up = up + 1');
        $down = $this->db->prepare('INSERT INTO buckets (device_id, bucket, up, down) VALUES (?, ?, 0, 1)'
            . ' ON CONFLICT (device_id, bucket) DO UPDATE SET down = down + 1');
        $seen = $this->db->prepare('INSERT INTO last_check (device_id, ping_time) VALUES (?, ?)'
            . ' ON CONFLICT (device_id) DO UPDATE SET ping_time = excluded.ping_time');

        $written = 0;
        $this->db->beginTransaction();
        foreach ($devices as $d) {
            $sample = self::sampleOf($d, $last[(int)($d['id'] ?? 0)] ?? 0, $now);
            if ($sample === null) {
                continue;
            }
            [$id, $time, $isUp] = $sample;
            ($isUp ? $up : $down)->execute([$id, intdiv($time, self::BUCKET) * self::BUCKET]);
            $seen->execute([$id, $time]);
            $written++;
        }
        $this->db->prepare('DELETE FROM buckets WHERE bucket < ?')->execute([$now - self::KEEP_DAYS * 86400]);
        $this->db->commit();
        return $written;
    }

    /**
     * One sample from one Hardware record, or null: ping off, deleted, never checked, nothing new since the last run,
     * or a check time in the future (clock skew).
     * @param array<string,mixed> $d
     * @return array{0:int,1:int,2:bool}|null device id, check time, up
     */
    public static function sampleOf(array $d, int $lastTime, int $now): ?array
    {
        $id = (int)($d['id'] ?? 0);
        $time = (int)($d['ping_time'] ?? 0);
        if ($id <= 0 || (string)($d['is_ping'] ?? '0') !== '1' || (string)($d['deleted'] ?? '0') === '1') {
            return null;
        }
        if ($time <= 0 || $time <= $lastTime || $time > $now + 300) {
            return null;
        }
        $state = (string)($d['ping_state'] ?? '');
        if ($state !== 'up' && $state !== 'down') {
            return null;
        }
        return [$id, $time, $state === 'up'];
    }

    /**
     * @param int[] $deviceIds
     * @return array<int,array<int,array{up:int,down:int}>> device id => bucket start => counts
     */
    /**
     * Hour by hour for the chart: checks answered / not answered, oldest first. Hours start on the local clock.
     * @param array<int,array{up:int,down:int}> $buckets one device's buckets (bucket start => counts)
     * @return array<int,array{from:int,up:int,down:int}>
     */
    public static function hourly(array $buckets, int $now, int $hours = 168): array
    {
        $end = $now - $now % 3600 + 3600;
        $start = $end - $hours * 3600;
        $out = [];
        for ($t = $start; $t < $end; $t += 3600) {
            $out[$t] = ['from' => $t, 'up' => 0, 'down' => 0];
        }
        foreach ($buckets as $b => $c) {
            $h = $b - $b % 3600;
            if (isset($out[$h])) {
                $out[$h]['up'] += (int)$c['up'];
                $out[$h]['down'] += (int)$c['down'];
            }
        }
        return array_values($out);
    }

    public function buckets(array $deviceIds, int $from): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $deviceIds))));
        if ($ids === []) {
            return [];
        }
        $q = $this->db->prepare('SELECT device_id, bucket, up, down FROM buckets WHERE bucket >= ? AND device_id IN ('
            . implode(',', array_fill(0, count($ids), '?')) . ')');
        $q->execute(array_merge([$from], $ids));
        $out = [];
        foreach ($q as $r) {
            $out[(int)$r['device_id']][(int)$r['bucket']] = ['up' => (int)$r['up'], 'down' => (int)$r['down']];
        }
        return $out;
    }

    /**
     * Time marks under the bars: every $everyHours hours of local time (00:00, 03:00, … or midnights), as a position
     * in percent of the bar from its left edge. The bar runs from the start of the oldest slot to the end of the newest.
     * @return array<int,array{pct:float,label:string}>
     */
    public static function ticks(int $now, int $span, int $slot, int $everyHours, string $format): array
    {
        $first = (intdiv($now, $slot) - intdiv($span, $slot) + 1) * $slot;
        $out = [];
        for ($t = intdiv($first + 3599, 3600) * 3600; $t <= $first + $span; $t += 3600) {
            if ((int)date('G', $t) % $everyHours === 0 && ($everyHours < 24 || (int)date('G', $t) === 0)) {
                $out[] = ['pct' => round(($t - $first) * 100 / $span, 2), 'label' => date($format, $t)];
            }
        }
        return $out;
    }

    /**
     * The bar of one device: $span seconds up to now in slots of $slot seconds, oldest first.
     * State per slot: up (only up checks), down (only down), partial (both), none (no checks).
     * @param array<int,array{up:int,down:int}> $buckets bucket start => counts
     * @return array{slots:array<int,array{from:int,to:int,state:string,up:int,down:int}>,up:int,down:int,lastDown:int,pct:float|null}
     */
    public static function bar(array $buckets, int $now, int $span, int $slot): array
    {
        $count = intdiv($span, $slot);
        $first = (intdiv($now, $slot) - $count + 1) * $slot;
        $slots = [];
        for ($i = 0; $i < $count; $i++) {
            $from = $first + $i * $slot;
            $slots[$i] = ['from' => $from, 'to' => $from + $slot, 'state' => 'none', 'up' => 0, 'down' => 0];
        }
        $totalUp = 0;
        $totalDown = 0;
        $lastDown = 0;
        foreach ($buckets as $start => $c) {
            $i = intdiv($start - $first, $slot);
            if ($start < $first || $i >= $count) {
                continue;
            }
            $slots[$i]['up'] += $c['up'];
            $slots[$i]['down'] += $c['down'];
            $totalUp += $c['up'];
            $totalDown += $c['down'];
            if ($c['down'] > 0) {
                $lastDown = max($lastDown, $start);
            }
        }
        foreach ($slots as &$s) {
            $s['state'] = $s['up'] + $s['down'] === 0 ? 'none'
                : ($s['down'] === 0 ? 'up' : ($s['up'] === 0 ? 'down' : 'partial'));
        }
        unset($s);
        $pct = $totalUp + $totalDown > 0 ? round($totalUp * 100 / ($totalUp + $totalDown), 1) : null;
        return ['slots' => $slots, 'up' => $totalUp, 'down' => $totalDown, 'lastDown' => $lastDown, 'pct' => $pct];
    }
}
