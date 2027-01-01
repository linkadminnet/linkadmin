<?php

use App\Admin\Providers\AdminServiceProvider;
use App\Api\Providers\ApiServiceProvider;
use App\Common\Providers\CommonServiceProvider;
use App\Providers\AppServiceProvider;
use App\Web\Providers\WebServiceProvider;

return [
    AppServiceProvider::class,
    CommonServiceProvider::class,
    AdminServiceProvider::class,
    ApiServiceProvider::class,
    WebServiceProvider::class,
];
