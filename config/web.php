<?php

use splynx\v2\models\administration\BaseAdministrator;

return function ($params, $baseDir) {
    return [
        'components' => [
            'request' => [
                'baseUrl' => '/customer-network',
                'enableCookieValidation' => false,
                // Own CSRF cookie, scoped to the add-on path, so Splynx's own _csrf cookie is never touched.
                'csrfParam' => '_csrf_cn',
                'csrfCookie' => ['httpOnly' => true, 'path' => '/customer-network'],
            ],
            'errorHandler' => [
                'errorAction' => 'network/error',
            ],
            'user' => [
                'identityClass' => BaseAdministrator::class,
                'idParam' => 'splynx_admin_id',
                'loginUrl' => '/admin/login/?return=%2Fcustomer-network%2F',
                'enableAutoLogin' => false,
            ],
        ],
    ];
};
