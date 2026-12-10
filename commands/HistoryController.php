<?php

namespace app\commands;

use app\components\PingHistory;
use splynx\v2\helpers\ApiHelper;
use Yii;
use yii\console\Controller;
use yii\console\ExitCode;

/**
 * ./yii history/collect — run every minute from cron. Reads every Hardware device with ping on through the Splynx
 * API and records each new Splynx check (up/down) in the add-on's own history (runtime/ping-history.sqlite).
 * Writes nothing to Splynx.
 */
class HistoryController extends Controller
{
    public function actionCollect(): int
    {
        $r = ApiHelper::search('admin/networking/monitoring', ['main_attributes' => ['is_ping' => 1]]);
        if (!$r['result'] || !is_array($r['response'])) {
            fwrite(STDERR, date('c') . " history/collect: Hardware list could not be read from the Splynx API\n");
            return ExitCode::UNAVAILABLE;
        }
        $devices = array_values(array_filter($r['response'], 'is_array'));
        $written = self::open()->record($devices, time());
        $this->stdout(count($devices) . " devices with ping, {$written} new checks recorded\n");
        return ExitCode::OK;
    }

    public static function open(): PingHistory
    {
        return new PingHistory(Yii::getAlias('@runtime') . '/ping-history.sqlite');
    }
}
