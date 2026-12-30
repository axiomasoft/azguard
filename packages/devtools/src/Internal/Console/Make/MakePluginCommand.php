<?php

declare(strict_types=1);

namespace AzGuard\DevTools\Internal\Console\Make;

use AzGuard\Contracts\Plugins\Plugin;
use AzGuard\DevTools\Internal\Scaffold\Layout;
use AzGuard\DevTools\Internal\Scaffold\StubStore;
use AzGuard\Panels\PanelBuilder;
use AzGuard\Plugins\PluginContext;
use Illuminate\Support\Str;
use Override;
use Packman\Attributes\Internal;

/**
 * A plugin in `{Panel}/Plugins/` or `Shared/Plugins/`: its own typed named factory, no options array.
 */
#[Internal]
final class MakePluginCommand extends MakeCommand
{
    /** @var string */
    #[Override]
    protected $signature = 'azguard:make:plugin
        {name : The plugin, such as AuditTrail}
        {--panel= : Put it in this panel}
        {--shared : Put it where panels share things}
        {--force : Overwrite the file when it exists}';

    /** @var string */
    #[Override]
    protected $description = 'Create a plugin of an AzGuard panel';

    protected function plan(Layout $layout, StubStore $stubs): array
    {
        $place = $this->panelOrShared($layout, 'Plugins', $this->stringOption('panel'), (bool) $this->input->getOption('shared'));
        $class = $layout->className($this->stringArgument('name'), 'Plugin');

        return [$this->generated($layout, $place->file($class), $stubs->render('plugin', [
            'namespace' => $place->namespace,
            'imports' => StubStore::imports([Plugin::class, PanelBuilder::class, PluginContext::class]),
            'class' => $class,
            'id' => 'app/'.Str::kebab(substr($class, 0, -6)),
        ]))];
    }
}
