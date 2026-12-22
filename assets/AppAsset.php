<?php

namespace app\assets;

use splynx\assets\HelperAsset;
use yii\bootstrap\BootstrapAsset;
use yii\web\AssetBundle;
use yii\web\View;
use yii\web\YiiAsset;

/**
 * Class AppAsset
 * HelperAsset brings the Splynx look for both themes and theme-sync.js, which reads the theme once on load;
 * theme-bridge.js follows a later switch in the open Splynx page.
 * @package app\assets
 */
class AppAsset extends AssetBundle
{
    public $basePath = '@webroot';
    public $baseUrl = '@web';

    /**
     * @var string[]
     */
    public $css = [
        'css/site.css?v=2',
    ];

    /**
     * @var string[]
     */
    public $js = [
        'js/theme-bridge.js?v=1',
    ];

    /**
     * @var string[]
     */
    public $depends = [
        YiiAsset::class,
        BootstrapAsset::class,
        HelperAsset::class,
    ];

    /**
     * @var array<string, int>
     */
    public $jsOptions = ['position' => View::POS_HEAD];
}
