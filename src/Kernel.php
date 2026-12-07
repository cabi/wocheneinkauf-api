<?php

declare(strict_types=1);

namespace App;

use App\Config\SettingsFactory;
use App\Privacy\PrivacyNotice;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

final class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    /**
     * A server with invalid settings or a broken privacy notice must not start (plan
     * decision 8): the settings are built and the notice is rendered at boot, as
     * Python does in create_app().
     */
    public function boot(): void
    {
        parent::boot();

        PrivacyNotice::load(SettingsFactory::fromEnvironment());
    }
}
