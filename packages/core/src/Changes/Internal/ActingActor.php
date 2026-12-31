<?php

declare(strict_types=1);

namespace AzGuard\Changes\Internal;

use AzGuard\Authorization\Internal\ModelSubjectResolver;
use AzGuard\Kernel\Identity\ActorRef;
use AzGuard\Panels\Panel;
use AzGuard\Support\ModelKey;
use Closure;
use Fiber;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Model;
use Packman\Attributes\Internal;
use WeakMap;

/**
 * @internal Scoped actor of changes in the current request or job.
 *
 * Order: the innermost explicit `run()` frame — `null` there means "no actor", not a fallback — then the user of an
 * auth guard of the panel's subjects, then `ActorRef::system('console')` in the console, then null. The actor never
 * replaces the target of a change.
 */
#[Internal]
final class ActingActor
{
    /** @var list<array{actor: ?ActorRef, model: ?Model}> */
    private array $stack = [];

    /** @var WeakMap<object, list<array{actor: ?ActorRef, model: ?Model}>> */
    private WeakMap $fibers;

    public function __construct(private readonly Container $container)
    {
        $this->fibers = new WeakMap;
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @param  ?Model  $model  the model `$actor` was taken from, so a panel with its own subject identity names it that way
     * @return T
     */
    public function run(?ActorRef $actor, Closure $work, ?Model $model = null): mixed
    {
        $stack = $this->frames();
        $this->store([...$stack, ['actor' => $actor, 'model' => $model]]);

        try {
            return $work();
        } finally {
            $this->store($stack);
        }
    }

    public function current(Panel $panel): ?ActorRef
    {
        return $this->resolve($panel)[0];
    }

    /** @return array{?ActorRef, ?Model} the actor and, when it came from an auth guard, its model */
    public function resolve(Panel $panel): array
    {
        $frames = $this->frames();

        if ($frames !== []) {
            ['actor' => $actor, 'model' => $model] = $frames[count($frames) - 1];

            return [$model !== null && $panel->accepts($model) ? $this->identity($panel, $model) : $actor, null];
        }

        if ($this->container->bound('auth')) {
            $auth = $this->container->make(AuthFactory::class);
            foreach ($panel->guards() as $guard) {
                $user = $auth->guard($guard)->user();

                if ($user instanceof Model && $panel->accepts($user) && (is_int($user->getKey()) || is_string($user->getKey()))) {
                    return [$this->identity($panel, $user), $user];
                }
            }
        }

        if ($this->container instanceof Application && $this->container->runningInConsole()) {
            return [ActorRef::system('console'), null];
        }

        return [null, null];
    }

    /** The subject identity the panel gives the model: its own resolver decides, as for a check of the same user. */
    private function identity(Panel $panel, Model $model): ActorRef
    {
        if ($panel->subjectResolver() === null) {
            return ActorRef::of($model->getMorphClass(), ModelKey::of($model));
        }
        $subject = $this->container->make(ModelSubjectResolver::class)->resolveSubject($panel, $model);

        return ActorRef::of($subject->type(), $subject->id());
    }

    /** @return list<array{actor: ?ActorRef, model: ?Model}> */
    private function frames(): array
    {
        $fiber = Fiber::getCurrent();

        return $fiber === null ? $this->stack : ($this->fibers[$fiber] ?? []);
    }

    /** @param list<array{actor: ?ActorRef, model: ?Model}> $frames */
    private function store(array $frames): void
    {
        $fiber = Fiber::getCurrent();

        if ($fiber === null) {
            $this->stack = $frames;
        } elseif ($frames === []) {
            unset($this->fibers[$fiber]);
        } else {
            $this->fibers[$fiber] = $frames;
        }
    }
}
