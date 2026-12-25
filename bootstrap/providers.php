<?php

use App\Access\AccessServiceProvider;
use App\Activity\ActivityServiceProvider;
use App\Ai\AiServiceProvider;
use App\AiApps\AiAppsServiceProvider;
use App\Api\ApiServiceProvider;
use App\Files\FilesServiceProvider;
use App\Hooks\HooksServiceProvider;
use App\Modules\ModulesServiceProvider;
use App\Providers\AppServiceProvider;
use App\Providers\BuilderServiceProvider;
use App\Providers\DistributionServiceProvider;
use App\Providers\EntriesServiceProvider;
use App\Providers\FortifyServiceProvider;
use App\Providers\ImportServiceProvider;
use App\PublicAccess\PublicAccessServiceProvider;
use App\Schema\SchemaServiceProvider;
use App\StarDust\StarDustServiceProvider;
use App\Webhooks\WebhooksServiceProvider;

return [
    AppServiceProvider::class,
    AccessServiceProvider::class,
    ActivityServiceProvider::class,
    FortifyServiceProvider::class,
    StarDustServiceProvider::class,
    SchemaServiceProvider::class,
    HooksServiceProvider::class,
    ModulesServiceProvider::class,
    FilesServiceProvider::class,
    DistributionServiceProvider::class,
    BuilderServiceProvider::class,
    EntriesServiceProvider::class,
    AiAppsServiceProvider::class,
    PublicAccessServiceProvider::class,
    AiServiceProvider::class,
    ApiServiceProvider::class,
    ImportServiceProvider::class,
    WebhooksServiceProvider::class,
];
