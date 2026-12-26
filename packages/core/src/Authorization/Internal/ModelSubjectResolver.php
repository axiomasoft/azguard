<?php

declare(strict_types=1);

namespace AzGuard\Authorization\Internal;

use AzGuard\Contracts\Subjects\SubjectResolver;
use AzGuard\Exceptions\Definitions\DefinitionException;
use AzGuard\Exceptions\Definitions\SubjectNotAcceptedException;
use AzGuard\Kernel\Decision\AccessRequest;
use AzGuard\Kernel\Identity\SubjectRef;
use AzGuard\Panels\Panel;
use AzGuard\Support\ModelKey;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Packman\Attributes\Internal;

#[Internal]
final class ModelSubjectResolver
{
    public function __construct(private readonly ?Container $container = null) {}

    /**
     * Resolves a subject value to its reference using the panel's custom SubjectResolver when configured,
     * falling back to default Eloquent / SubjectRef conversion.
     */
    public function resolveSubject(Panel $panel, mixed $subject): SubjectRef
    {
        $custom = $this->custom($panel);

        if ($custom !== null) {
            return $custom->resolve($subject);
        }

        if ($subject instanceof SubjectRef) {
            return $subject;
        }

        if ($subject instanceof Model) {
            return SubjectRef::of($subject->getMorphClass(), ModelKey::of($subject));
        }

        throw new SubjectNotAcceptedException(get_debug_type($subject).' is not a subject of panel "'.$panel->id().'".');
    }

    /** The model the caller passed with the request, or a fresh read for a bare reference. */
    public function forRequest(Panel $panel, AccessRequest $request): ?Model
    {
        return self::given($panel, $request->subjectModel(), $request->subject()) ?? $this->resolve($panel, $request->subject());
    }

    /**
     * The stored model whose key is exactly the id of the reference. When the panel declares a custom SubjectResolver,
     * hydration delegates to it; otherwise default Eloquent lookup runs without coercing non-integer keys.
     */
    public function resolve(Panel $panel, SubjectRef $subject): ?Model
    {
        $custom = $this->custom($panel);

        if ($custom !== null) {
            return $custom->model($subject);
        }

        foreach ($panel->subjectModels() as $class) {
            $model = new $class;

            if ($model->getMorphClass() === $subject->type()) {
                return ModelKey::find($model->newQuery(), $subject->id());
            }
        }

        return null;
    }

    public function custom(Panel $panel): ?SubjectResolver
    {
        $declared = $panel->subjectResolver();

        if ($declared === null) {
            return null;
        }

        if ($declared instanceof SubjectResolver) {
            return $declared;
        }

        $container = $this->container ?? $panel->sourceContainer();
        $resolved = $container->make($declared);

        if (! $resolved instanceof SubjectResolver) {
            throw new DefinitionException('Subject resolver '.$declared.' must implement '.SubjectResolver::class.'.');
        }

        return $resolved;
    }

    /**
     * The given model when it is a stored instance of the very class a read would return for the reference (a subclass
     * or another model with the same morph alias is read again), otherwise null.
     */
    public static function given(Panel $panel, mixed $model, SubjectRef $subject): ?Model
    {
        if (! $model instanceof Model || ! $model->exists || $model->getMorphClass() !== $subject->type()) {
            return null;
        }

        if (! ModelKey::matches($model, $subject->id())) {
            return null;
        }
        foreach ($panel->subjectModels() as $class) {
            if ((new $class)->getMorphClass() === $subject->type()) {
                return $model::class === $class ? $model : null;
            }
        }

        return null;
    }
}
