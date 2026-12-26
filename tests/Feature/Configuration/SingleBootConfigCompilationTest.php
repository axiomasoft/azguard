<?php

declare(strict_types=1);

use AzGuard\Configuration\AzGuardOptions;
use AzGuard\Configuration\ConfigSections;
use AzGuard\Configuration\Internal\AzGuardConfig;

it('compiles configuration once per boot and shares AzGuardOptions between container bindings', function (): void {
    $validations = 0;

    $sections = new ConfigSections;
    $sections->own('custom_boot_probe', static function (array $section) use (&$validations): void {
        $validations++;
    });

    app()->instance(ConfigSections::class, $sections);
    app()->forgetInstance(AzGuardOptions::class);
    app()->forgetInstance(AzGuardConfig::class);
    config()->set('azguard.custom_boot_probe', ['enabled' => true]);

    $options = app(AzGuardOptions::class);
    $config = app(AzGuardConfig::class);

    expect($config->options())->toBe($options)
        ->and($validations)->toBe(1);
});
