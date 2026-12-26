<?php

declare(strict_types=1);

use AzGuard\Attributes\AsSource;
use AzGuard\Configuration\AzGuardOptions;
use AzGuard\Configuration\Internal\AzGuardConfig;
use AzGuard\Contracts\Sources\Source;
use AzGuard\Exceptions\Configuration\InvalidConfigurationException;
use AzGuard\Exceptions\Definitions\DefinitionException;
use AzGuard\Exceptions\Definitions\UnknownSourceException;
use AzGuard\Panels\Internal\PanelRegistry;
use AzGuard\Sources\SourceManager;
use AzGuard\Tests\Fixtures\Sources\LdapSource;
use AzGuard\Tests\Fixtures\Sources\OtherLdapSource;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Foundation\Application;

beforeEach(function (): void {
    LdapSource::$made = [];
});

it('returns the parameters of a named source and an empty array otherwise', function (): void {
    $config = AzGuardConfig::fromRepository(new Repository(['azguard' => [
        'sources' => ['ldap' => ['group_attribute' => 'memberOf']],
    ]]));

    expect($config->source('ldap'))->toBe(['group_attribute' => 'memberOf'])
        ->and($config->source('missing'))->toBe([]);
});

it('rejects source parameters that are not an array', function (): void {
    expect(fn () => AzGuardConfig::fromRepository(new Repository(['azguard' => ['sources' => ['ldap' => 'memberOf']]])))
        ->toThrow(InvalidConfigurationException::class, 'azguard.sources.ldap');
});

it('rejects source parameters that are a list instead of named values', function (): void {
    expect(fn () => AzGuardConfig::fromRepository(new Repository(['azguard' => ['sources' => ['ldap' => ['memberOf']]]])))
        ->toThrow(InvalidConfigurationException::class, 'azguard.sources.ldap must be keyed by parameter name, got int.');
});

it('builds a new object on every make and reads the source configuration', function (): void {
    $config = app('config');
    $config->set('azguard.sources', ['ldap' => ['group_attribute' => 'memberOf']]);
    app()->forgetInstance(AzGuardOptions::class);
    app()->forgetInstance(AzGuardConfig::class);
    app()->singleton(AzGuardConfig::class, static fn (): AzGuardConfig => AzGuardConfig::fromRepository(app('config')));

    $manager = new SourceManager(app());
    $manager->register(LdapSource::class);

    $admin = $manager->make('ldap', 'admin');
    $cabinet = $manager->make('ldap', 'cabinet');

    expect($admin)->not->toBe($cabinet)
        ->and($admin)->toBeInstanceOf(LdapSource::class)
        ->and($admin->config())->toBe(['group_attribute' => 'memberOf'])
        ->and($manager->getDrivers())->toBe([]);
});

it('ignores a second registration of the same class and rejects another class or extend()', function (): void {
    $manager = new SourceManager(app());
    $manager->register(LdapSource::class);
    $manager->register(LdapSource::class);

    expect(fn () => $manager->register(OtherLdapSource::class))->toThrow(DefinitionException::class, '"ldap"')
        ->and(fn () => $manager->extend('ldap', static fn (Application $app, array $config): LdapSource => new LdapSource($config)))
        ->toThrow(DefinitionException::class, '"ldap"');
});

it('rejects extend() when the name is already extended', function (): void {
    $manager = new SourceManager(app());
    $extension = static fn (Application $app, array $config): LdapSource => new LdapSource($config);
    $manager->extend('ldap', $extension);

    expect(fn () => $manager->extend('ldap', $extension))->toThrow(DefinitionException::class, '"ldap"')
        ->and(fn () => $manager->register(LdapSource::class))->toThrow(DefinitionException::class, '"ldap"');
});

it('has no default source and reports an unknown name', function (): void {
    $manager = app(SourceManager::class);

    expect(fn () => $manager->getDefaultDriver())->toThrow(UnknownSourceException::class, 'no default source')
        ->and(fn () => $manager->make('nope', 'admin'))->toThrow(UnknownSourceException::class, '"nope"');
});

#[AsSource('octane_attr')]
final readonly class OctaneScopedAttributeSource implements Source
{
    /** @param array<string, mixed> $config */
    public function __construct(public OctaneSourceTag $tag, public array $config = []) {}

    public function id(): string
    {
        return 'octane_attr';
    }
}

final readonly class OctaneSourceTag
{
    public function __construct(public string $requestId) {}
}

it('resolves attributed and extended sources from the active Octane request sandbox without cross-request leakage', function (): void {
    $root = app();
    $root->instance(OctaneSourceTag::class, new OctaneSourceTag('boot'));
    $panelRegistry = $root->make(PanelRegistry::class);

    $manager = new SourceManager($root);
    $manager->register(OctaneScopedAttributeSource::class);
    $manager->extend('octane_ext', static function (Application $app, array $config): OctaneScopedAttributeSource {
        return new OctaneScopedAttributeSource($app->make(OctaneSourceTag::class), ['app_id' => spl_object_id($app), ...$config]);
    });

    $sandboxA = clone $root;
    $sandboxA->instance(PanelRegistry::class, $panelRegistry);
    $sandboxA->instance(OctaneSourceTag::class, new OctaneSourceTag('request-a'));

    $sandboxB = clone $root;
    $sandboxB->instance(PanelRegistry::class, $panelRegistry);
    $sandboxB->instance(OctaneSourceTag::class, new OctaneSourceTag('request-b'));

    try {
        Container::setInstance($sandboxA);
        $attrA = $manager->make('octane_attr', 'admin');
        $extA = $manager->make('octane_ext', 'admin');

        expect($attrA)->toBeInstanceOf(OctaneScopedAttributeSource::class)
            ->and($attrA->tag->requestId)->toBe('request-a')
            ->and($extA)->toBeInstanceOf(OctaneScopedAttributeSource::class)
            ->and($extA->tag->requestId)->toBe('request-a')
            ->and($extA->config['app_id'])->toBe(spl_object_id($sandboxA));

        Container::setInstance($sandboxB);
        $attrB = $manager->make('octane_attr', 'admin');
        $extB = $manager->make('octane_ext', 'admin');

        expect($attrB)->toBeInstanceOf(OctaneScopedAttributeSource::class)
            ->and($attrB->tag->requestId)->toBe('request-b')
            ->and($extB)->toBeInstanceOf(OctaneScopedAttributeSource::class)
            ->and($extB->tag->requestId)->toBe('request-b')
            ->and($extB->config['app_id'])->toBe(spl_object_id($sandboxB));
    } finally {
        Container::setInstance($root);
    }

    $rootSource = $manager->make('octane_attr', 'admin');
    expect($rootSource)->toBeInstanceOf(OctaneScopedAttributeSource::class)
        ->and($rootSource->tag->requestId)->toBe('boot');
});
