<?php

declare(strict_types=1);

namespace App\Web;

/**
 * The route names of the web shell. Two listeners of the HTTP layer match
 * these names: SchemaGateListener leaves every route whose name starts with
 * PREFIX ungated, and SecurityHeadersListener adds the security headers to
 * the responses of SHELL and ASSET. The controller names its routes with
 * these constants, so a renamed route keeps the listeners in step.
 */
final class WebRoutes
{
    public const PREFIX = 'web_';
    public const SHELL = 'web_shell';
    public const ASSET = 'web_asset';
}
