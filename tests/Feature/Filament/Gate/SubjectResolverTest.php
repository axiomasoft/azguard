<?php

declare(strict_types=1);

use AzGuard\Contracts\Plugins\Plugin;
use AzGuard\Contracts\Subjects\SubjectResolver;
use AzGuard\Facades\AzGuard;
use AzGuard\Filament\Internal\Authorization\FilamentContext;
use AzGuard\Kernel\Identity\SubjectRef;
use AzGuard\Panels\PanelBuilder;
use AzGuard\Plugins\PluginContext;
use AzGuard\Tests\Fixtures\Filament\FilamentFixture;
use AzGuard\Tests\Fixtures\Filament\GateWorld;
use AzGuard\Tests\Fixtures\Filament\Models\User;
use AzGuard\Tests\Fixtures\Filament\Resources\OrderResource;
use Illuminate\Database\Eloquent\Model;

/*
 * A guard panel with its own subject resolver: the Filament package names the user as that panel does, never by the
 * morph alias and the key of the signed-in model.
 */

beforeEach(function (): void {
    GateWorld::prepare();
    FilamentFixture::$adminPlugins = [new class implements Plugin
    {
        public function id(): string
        {
            return 'test/second-user';
        }

        public function register(PanelBuilder $panel, PluginContext $context): void
        {
            $panel->subjectResolver(new class implements SubjectResolver
            {
                public function resolve(mixed $subject): SubjectRef
                {
                    return $subject instanceof SubjectRef ? $subject : SubjectRef::of('user', 2);
                }

                public function model(SubjectRef $ref): ?Model
                {
                    return User::query()->find($ref->id());
                }
            });
        }
    }];
    $this->bootFilament();
    GateWorld::seed();
});

it('decides a resource for the subject the resolver names, not for the signed-in model', function (): void {
    $user = User::query()->findOrFail(1);
    GateWorld::serve($user);
    $panel = AzGuard::panel('admin');
    $panel->for(SubjectRef::of('user', 1))->grantPermission('orders.view_any');

    expect(OrderResource::canViewAny())->toBeFalse();

    $panel->for(SubjectRef::of('user', 2))->grantPermission('orders.view_any');

    expect(OrderResource::canViewAny())->toBeTrue()
        ->and(FilamentContext::actor($panel->definition(), $user)->id)->toBe('2');
});
