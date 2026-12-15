<?php

declare(strict_types=1);

namespace AzGuard\Authorization\Internal;

use AzGuard\Authorization\Internal\Cache\PermissionSetCache;
use AzGuard\Authorization\Internal\Pipeline\Trace;
use AzGuard\Catalog\Internal\PanelCatalog;
use AzGuard\Contracts\CacheKeySaltProvider;
use AzGuard\Contracts\NullCacheKeySaltProvider;
use AzGuard\Contracts\Sources\AssignmentScopeSelection;
use AzGuard\Contracts\Sources\DynamicRoleSource;
use AzGuard\Contracts\Sources\FencesReads;
use AzGuard\Contracts\Sources\FiltersQueries;
use AzGuard\Contracts\Sources\ProvidesGrants;
use AzGuard\Contracts\Sources\ProvidesPermissions;
use AzGuard\Contracts\Sources\ProvidesRoleGrants;
use AzGuard\Contracts\Sources\Source;
use AzGuard\Exceptions\Authorization\ConsistencyException;
use AzGuard\Exceptions\Authorization\InvalidSourceContributionException;
use AzGuard\Exceptions\Authorization\VisibilityNotSupportedException;
use AzGuard\Kernel\Decision\AccessRequest;
use AzGuard\Kernel\Decision\CodeStateToken;
use AzGuard\Kernel\Decision\Grant;
use AzGuard\Kernel\Decision\RoleContribution;
use AzGuard\Kernel\Decision\StateToken;
use AzGuard\Kernel\Identity\AccessScope;
use AzGuard\Kernel\Identity\IdentityCodec;
use AzGuard\Panels\StateRefresh;
use AzGuard\Roles\GrantedAutomatically;
use AzGuard\Sources\Database\DatabaseSource;
use AzGuard\Sources\Folder\FolderSource;
use AzGuard\Sources\Internal\PanelSources;
use AzGuard\Storage\Internal\AuthorityTransaction;
use AzGuard\Storage\Internal\StorageReadSession;
use Closure;
use Packman\Attributes\Internal;
use Throwable;

/**
 * @internal One operation's consumed source revisions and pinned handles; never shared or cached.
 *
 * The boundary of a consistent read (audits/2026-10-09-consistency-design.md, step 1): the engine prepares host inputs
 * once, this attempt materializes source data, and the engine evaluates once. Each materialization reads a source at
 * one state (its own bounded retry repeats raw source reads only); it never asks the engine to run the pipeline again,
 * so host hooks, model events and policies run once per operation. A decision reflects the sources at read time.
 *
 * @phpstan-import-type Attached from PanelSources
 *
 * @phpstan-type CachePublication array{key: string, source: ProvidesGrants|ProvidesRoleGrants, items: list<Grant|RoleContribution>, context: EvaluationFrame, salt: array<string, string>}
 */
#[Internal]
final class ReadAttempt
{
    /** @var array<string, StorageReadSession> */
    private array $sessions = [];

    /** @var array<string, StateToken> */
    private array $states = [];

    private ?PanelCatalog $overlay = null;

    private ?AuthorityTransaction $transaction = null;

    /** @var array<string, string> */
    private array $stateKeys = [];

    /** @var array<string, StateToken> */
    private array $fresh = [];

    /** @var array<string, string> memo key of the observed state of the database source, by source id */
    private array $memoKeys = [];

    /** @var array<string, StateToken> the state each fenced source was materialized at, by source id */
    private array $observed = [];

    /** @var array<int|string, CachePublication> */
    private array $pending = [];

    private ?string $currentSource = null;

    public function currentSource(): ?string
    {
        return $this->currentSource;
    }

    /** @param list<Attached> $sources */
    public function __construct(private readonly PanelCatalog $static, private readonly array $sources, private readonly EvaluationFrame $initial, private readonly ?PermissionSetCache $cache = null, private readonly bool $publish = true, private readonly ?ReadSessions $shared = null) {}

    /**
     * One read of a source outside an attempt: the database source reads its own snapshot, any other source is
     * materialized at one fenced state (up to three tries).
     *
     * @return array{list<Grant|RoleContribution>, EvaluationFrame}
     */
    public static function readSource(Source $source, AccessRequest $request, EvaluationFrame $frame, Trace $trace): array
    {
        if (! $source instanceof ProvidesGrants && ! $source instanceof ProvidesRoleGrants) {
            return [[], $frame];
        }

        if ($source instanceof DatabaseSource) {
            $snapshot = $source->readContributions($request->subject(), $frame->sourceScopes(), $frame);
            foreach ([...$snapshot['grants'], ...$snapshot['roles']] as $item) {
                $trace->contribution($item, $source::class);
            }

            return [[...$snapshot['grants'], ...$snapshot['roles']], $frame->withState($snapshot['state'])];
        }
        // Materialize every capability before accepting a fenced source revision.
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $before = $source instanceof FencesReads ? $source->state($frame->panel(), $frame->scope()->tenant) : null;
            $revision = $source instanceof DynamicRoleSource ? (string) $source->catalogRevision($frame) : null;
            $items = [];

            if ($source instanceof ProvidesGrants) {
                foreach (PanelCatalog::untrusted($source->grants($request->subject(), $frame->sourceScopes(), $frame)) as $item) {
                    if (! $item instanceof Grant) {
                        throw new InvalidSourceContributionException('Unexpected direct grant contribution type.');
                    }
                    $trace->contribution($item, $source::class);
                    $items[] = $item;
                }
            }

            if ($source instanceof ProvidesRoleGrants) {
                foreach (PanelCatalog::untrusted($source->roleGrants($request->subject(), $frame->sourceScopes(), $frame)) as $item) {
                    if (! $item instanceof RoleContribution) {
                        throw new InvalidSourceContributionException('Unexpected role contribution type.');
                    }
                    $trace->contribution($item, $source::class);
                    $items[] = $item;
                }
            }

            $stateUnchanged = $before === null || $before->equals($source->state($frame->panel(), $frame->scope()->tenant));
            $revisionUnchanged = $revision === null || $revision === (string) $source->catalogRevision($frame);

            if ($stateUnchanged && $revisionUnchanged) {
                return [$items, $before === null ? $frame : $frame->withState($before)];
            }
        }

        throw new ConsistencyException('Source authority changed during all three read attempts.');
    }

    /** Releases operation-owned PDO pins; consumed state remains available to observer frames. */
    public function close(): void
    {
        $this->sessions = [];
        $this->pending = [];
        $this->batchFrames = [];
    }

    /** @var list<AccessScope>|null */
    private ?array $batchScopes = null;

    /** @var array<string, list<Grant|RoleContribution>> */
    private array $batchAssignments = [];

    /** @var list<EvaluationFrame> */
    private array $batchFrames = [];

    /** @var array<string, array<int, array<string, string>>> salt captured before batch assignment reads, by source and frame */
    private array $batchSalts = [];

    /** @var array<string, list<Grant|RoleContribution>> */
    private array $batchSlices = [];

    /** @var array<string, Throwable> */
    private array $batchFailures = [];

    /** @param list<AccessScope> $scopes */
    public function batch(array $scopes): void
    {
        $unique = [];
        foreach ($scopes as $scope) {
            $unique[IdentityCodec::compose([$scope])] = $scope;
        }
        $this->batchScopes = array_values($unique);
    }

    /** @return list<Grant|RoleContribution> */
    public function databaseContributions(AccessRequest $request, EvaluationFrame $frame): array
    {
        $items = [];
        foreach ($this->sources as ['source' => $source]) {
            if ($source instanceof DatabaseSource) {
                $this->begin($source);
                $items = [...$items, ...$this->databaseItems($source, $request, $frame)];
            }
        }

        return $items;
    }

    /** @return list<Grant|RoleContribution> */
    private function databaseItems(DatabaseSource $source, AccessRequest $request, EvaluationFrame $frame): array
    {
        if ($this->batchScopes === null) {
            [$state, $snapshot] = $source->materializeAssignments($this->sessions[$source->id()], $frame, $request->subject(), $frame->sourceScopes(), $this->unread($source));
            $this->observe($source, $state);

            return [...$snapshot['grants'], ...$snapshot['roles']];
        }

        if (isset($this->batchFailures[$source->id()])) {
            // One failed batch read fails every request of the group; it is not read again per request.
            throw $this->batchFailures[$source->id()];
        }
        $state = $this->keyState($source, $request, $frame);
        $cache = $this->transaction === null ? $this->cache : null;
        $salt = $cache === null ? [] : $this->saltDimensions($frame->withState($state));
        $key = $this->keyAt($state, $source, $request, $frame, $salt);

        if (isset($this->batchSlices[$key])) {
            return $this->batchSlices[$key];
        }
        $items = $cache?->get($key, $frame->panel(), $source->volatility(), true, $frame->now());

        if ($items !== null) {
            if ($state instanceof StateToken) {
                $this->observe($source, $state);
            }

            return $this->batchSlices[$key] = $items;
        }

        if (! array_key_exists($source->id(), $this->batchAssignments)) {
            $scopes = $this->batchScopes;
            $salts = [];

            if ($cache !== null) {
                foreach ($this->batchFrames as $candidate) {
                    $salts[spl_object_id($candidate)] = $candidate === $frame ? $salt : $this->saltDimensions($candidate->withState($state));
                }
                $salts[spl_object_id($frame)] = $salt;
            }

            try {
                [$observed, $snapshot] = $source->materializeAssignments($this->sessions[$source->id()], $frame, $request->subject(), $scopes, $this->unread($source));
            } catch (ConsistencyException $error) {
                throw $this->batchFailures[$source->id()] = $error;
            }
            $this->observe($source, $observed);
            $this->acceptBatch($source, $frame->panel()->id(), $scopes, $snapshot);
            // Host dimensions may depend on the state, so they only qualify this snapshot if it observed the same state.
            $this->batchSalts[$source->id()] = $state instanceof StateToken && $state->equals($observed) ? $salts : [];

            $state = $observed;
        }
        $items = array_values(array_filter($this->batchAssignments[$source->id()], static fn (Grant|RoleContribution $item): bool => $frame->acceptsContributionScope($item->scope)));

        if ($cache !== null && ($this->batchSalts[$source->id()][spl_object_id($frame)] ?? null) === $salt) {
            $entry = $this->publication($source, $request, $frame, $state, $salt, $items);
            $this->pending[$entry['key']] = $entry;
            $this->batchSlices[$entry['key']] = $items;
        }

        return $items;
    }

    /**
     * @param  list<AccessScope>  $scopes
     * @param  array{grants: list<Grant>, roles: list<RoleContribution>}  $snapshot
     */
    private function acceptBatch(DatabaseSource $source, string $panel, array $scopes, array $snapshot): void
    {
        $consumed = array_flip(array_map(static fn (AccessScope $scope): string => IdentityCodec::compose([$scope]), $scopes));
        $items = [];
        foreach ([...$snapshot['grants'], ...$snapshot['roles']] as $item) {
            if (($item instanceof Grant && $item->pattern->panel() !== $panel)
                || ($item->role !== null && $item->role->panel() !== $panel)
                || ! isset($consumed[IdentityCodec::compose([$item->scope])])) {
                throw new InvalidSourceContributionException('Batch contribution differs from the consumed scopes.');
            }
            $items[] = $item;
        }
        $this->batchAssignments[$source->id()] = $items;
    }

    /**
     * One snapshot for a DecisionSet (audits/2026-10-09-consistency-design.md, step 5): the database reads of every
     * batch attempt that shares a physical PDO run in one read-only transaction, retaining each logical store's
     * own table prefix: the observed state of each subject, the cache lookups of its requests and the raw rows of
     * the subjects with a miss. Policies and hooks run outside; rows are hydrated after COMMIT. Each attempt then evaluates from what was read, so all its
     * decisions and those of the other subjects match one database state. A failed read fails the attempts of that
     * snapshot; an attempt inside an authority transaction or a test baseline keeps its own read.
     *
     * @param  list<array{AccessRequest, EvaluationFrame}>  $entries
     */
    public static function readMany(array $entries): void
    {
        $plans = [];
        foreach ($entries as [$request, $frame]) {
            $attempt = $frame->readAttempt;

            if ($attempt === null || $attempt->batchScopes === null) {
                continue;
            }
            $plans[spl_object_id($attempt)]['attempt'] = $attempt;
            $plans[spl_object_id($attempt)]['requests'][] = [$request, $frame];
        }
        $groups = [];
        foreach ($plans as ['attempt' => $attempt, 'requests' => $requests]) {
            $attempt->batchFrames = array_column($requests, 1);
            foreach ($attempt->sources as ['source' => $source]) {
                if (! $source instanceof DatabaseSource) {
                    continue;
                }

                try {
                    $attempt->begin($source);
                    $session = $attempt->sessions[$source->id()];

                    if ($attempt->transaction !== null || ! $session->canSnapshot() || array_key_exists($source->id(), $attempt->batchAssignments)) {
                        continue;
                    }
                    $source->prepareAssignments($session, $attempt->initial);
                    $subject = $requests[0][0]->subject();
                    $attempt->memoKeys[$source->id()] = IdentityCodec::digest([$attempt->stateKeys[$source->id()], $subject]);

                    if ($attempt->servedByMemo($source, $requests)) {
                        continue;
                    }
                } catch (Throwable $error) {
                    $attempt->batchFailures[$source->id()] = $error;

                    continue;
                }
                // A PDO can host only one snapshot at a time, and distinct initializer contexts
                // require sequential snapshots on that handle so transaction-local state never bleeds.
                $groups[$session->handleIdentity()."\0".$session->contextIdentity()][] = [$attempt, $source, $requests[0][0]->subject(), $requests];
            }
        }
        foreach ($groups as $members) {
            $session = $members[0][0]->sessions[$members[0][1]->id()];
            $participants = array_map(static fn (array $member): StorageReadSession => $member[0]->sessions[$member[1]->id()], $members);

            try {
                $read = $session->snapshot(static function () use ($members): array {
                    // One statement per source and subject type for all observed states, not one per subject.
                    [$entries, $sources] = [[], []];
                    foreach ($members as $n => [$attempt, $source, $subject]) {
                        $group = spl_object_id($source)."\0".$attempt->initial->reads()->value;
                        $entries[$group][$n] = [$attempt->initial, $subject];
                        $sources[$group] = $source;
                    }
                    $states = [];
                    foreach ($entries as $id => $byMember) {
                        $n = array_key_first($byMember);
                        $memberSession = $members[$n][0]->sessions[$members[$n][1]->id()];
                        $states += $sources[$id]->readObservedMany($memberSession, $byMember);
                    }
                    [$seen, $missing, $fetched] = [[], [], []];
                    foreach ($members as $n => [$attempt, $source, $subject, $requests]) {
                        $observed = $states[$n];
                        $hits = [];
                        $salts = [];
                        $miss = $attempt->cache === null;

                        if ($attempt->cache !== null) {
                            foreach ($requests as [$request, $frame]) {
                                $salt = $salts[spl_object_id($frame)] = $attempt->saltDimensions($frame->withState($observed));
                                $key = $attempt->keyAt($observed, $source, $request, $frame, $salt);
                                $items = $attempt->cache->get($key, $frame->panel(), $source->volatility(), true, $frame->now());
                                $miss = $miss || $items === null;

                                if ($items !== null) {
                                    $hits[$key] = $items;
                                }
                            }
                        }
                        $seen[$n] = [$observed, $hits, $salts];

                        if ($miss) {
                            // Subjects of one source, panel and scope list share their raw reads.
                            $group = IdentityCodec::digest([spl_object_id($source), $attempt->initial->panel()->id(), $attempt->initial->reads()->value, $attempt->batchScopes ?? []]);
                            $missing[$group][$n] = $subject;
                        }
                    }
                    foreach ($missing as $byMember) {
                        $n = array_key_first($byMember);
                        [$attempt, $source] = $members[$n];
                        $fetched += $source->assignmentRowsMany($attempt->sessions[$source->id()], $attempt->initial, $byMember, $attempt->batchScopes ?? []);
                    }
                    $read = [];
                    foreach ($seen as $n => [$observed, $hits, $salts]) {
                        $read[$n] = [$observed, $hits, $salts, $fetched[$n] ?? null];
                    }

                    return $read;
                }, $participants);
            } catch (Throwable $error) {
                foreach ($members as [$attempt, $source]) {
                    $attempt->batchFailures[$source->id()] = $error;
                }

                continue;
            }
            foreach ($members as $n => [$attempt, $source, $subject]) {
                [$observed, $hits, $salts, $rows] = $read[$n];

                try {
                    if ($rows instanceof Throwable) {
                        throw $rows;
                    }
                    $attempt->observe($source, $observed);
                    $attempt->batchSlices = [...$attempt->batchSlices, ...$hits];

                    if ($rows !== null) {
                        $attempt->acceptBatch($source, $attempt->initial->panel()->id(), $attempt->batchScopes ?? [],
                            $source->hydrateAssignments($attempt->sessions[$source->id()], $attempt->initial, $subject, $rows));
                        $attempt->batchSalts[$source->id()] = $salts;
                    }
                } catch (Throwable $error) {
                    $attempt->batchFailures[$source->id()] = $error;
                }
            }
        }
    }

    /**
     * With `state_refresh = request`, a subject whose observed state this request already read and whose every
     * request hits the cache under it needs no read at all: the relaxed mode of the panel, as for a single check.
     *
     * @param  list<array{AccessRequest, EvaluationFrame}>  $requests
     */
    private function servedByMemo(DatabaseSource $source, array $requests): bool
    {
        $memo = $this->memoized($this->memoKeys[$source->id()] ?? '');

        // A state this attempt already read (the dynamic catalog) is newer than a request memo.
        if ($memo === null || $memo->subjectRevision() === null || $this->cache === null || isset($this->states[$source->id()])) {
            return false;
        }
        $hits = [];
        foreach ($requests as [$request, $frame]) {
            $key = $this->keyAt($memo, $source, $request, $frame, $this->saltDimensions($frame->withState($memo)));
            $items = $this->cache->get($key, $frame->panel(), $source->volatility(), true, $frame->now());

            if ($items === null) {
                return false;
            }
            $hits[$key] = $items;
        }
        $this->states[$source->id()] = $memo;
        $this->batchSlices = [...$this->batchSlices, ...$hits];

        return true;
    }

    public function catalog(): PanelCatalog
    {
        if ($this->overlay !== null) {
            return $this->overlay;
        }
        $definitions = [];
        foreach ($this->sources as ['source' => $source]) {
            if (! $source instanceof ProvidesPermissions || ! $source->isDynamic()) {
                continue;
            }
            $this->begin($source);

            if ($source instanceof DatabaseSource) {
                [$state, $items] = $source->materializePermissions($this->sessions[$source->id()], $this->initial, $this->initial->scope()->tenant, $this->unread($source));
                $this->observe($source, $state);
            } else {
                [$items] = $this->fenced($source, fn (): array => [...PanelCatalog::untrusted($source->permissions($this->initial->panel(), $this->initial->scope()->tenant))]);
            }
            foreach ($items as $item) {
                $definitions[] = $item;
            }
        }

        return $this->overlay = $this->static->withDynamic($definitions);
    }

    /** @return list<array{Source, Grant|RoleContribution}> */
    public function contributions(AccessRequest $request, EvaluationFrame $frame, ?Trace $trace = null): array
    {
        $this->currentSource = null;
        $contributions = [];
        $pending = [];
        // Authority is now consumed: recognize its root before any source can reuse request memo.
        foreach ($this->sources as ['source' => $source]) {
            if ($source instanceof DatabaseSource) {
                $this->currentSource = $source::class;
                $this->begin($source);
            }
        }
        foreach ($this->sources as ['source' => $source]) {
            $this->currentSource = $source::class;

            if (! $source instanceof ProvidesGrants && ! $source instanceof ProvidesRoleGrants) {
                continue;
            }
            $this->begin($source);
            // Automatic role predicates consume live subject/host data on every operation.
            $liveAutomatic = $source instanceof FolderSource && array_filter(array_column($this->static->roles(), 'class'),
                static fn (string $class): bool => is_subclass_of($class, GrantedAutomatically::class)) !== [];
            $cache = $liveAutomatic || $this->transaction !== null ? null : $this->cache;
            $items = $salt = $revision = null;
            $state = $frame->state();
            $batchDatabase = $source instanceof DatabaseSource && $this->batchScopes !== null;

            if ($cache !== null && ! $batchDatabase) {
                $state = $this->keyState($source, $request, $frame);
                $context = $frame->withState($state);
                $salt = $this->saltDimensions($context);
                $lookupRevision = $source instanceof DynamicRoleSource ? (string) $source->catalogRevision($context) : null;
                $key = $this->keyAt($state, $source, $request, $frame, $salt, $lookupRevision);
                $items = $cache->get($key, $frame->panel(), $source->volatility(), $source instanceof FencesReads || $source instanceof DynamicRoleSource, $frame->now());
            }

            if ($items !== null) {
                if ($state instanceof StateToken) {
                    $this->observe($source, $state);
                }

                foreach ($items as $item) {
                    $trace?->contribution($item, $source::class);
                    $contributions[] = [$source, $item];
                }

                continue;
            }

            if ($source instanceof DatabaseSource) {
                $items = $this->databaseItems($source, $request, $frame);
                $observed = $this->states[$source->id()];

                if (! $state instanceof StateToken || ! $state->equals($observed)) {
                    $salt = null;
                }
            } else {
                [[$items, $salt], $revision] = $this->fenced($source, function (EvaluationFrame $context) use ($source, $request, $frame, $trace, $cache): array {
                    $salt = $cache === null ? null : $this->saltDimensions($context);

                    return [$this->external($source, $request, $frame, $trace), $salt];
                }, $frame);
                $state = $this->states[$source->id()] ?? $frame->state();
            }
            foreach ($items as $item) {
                if ($source instanceof DatabaseSource) {
                    $trace?->contribution($item, $source::class);
                }

                if (($item instanceof Grant && $item->pattern->panel() !== $frame->panel()->id())
                    || ($item->role !== null && $item->role->panel() !== $frame->panel()->id()) || ! $frame->acceptsContributionScope($item->scope)) {
                    throw new InvalidSourceContributionException('Contribution panel or scope differs from the request.');
                }
                $contributions[] = [$source, $item];
            }

            if ($salt !== null) {
                $pending[] = $this->publication($source, $request, $frame, $state, $salt, $items, $revision);
            }
        }

        if ($this->batchScopes === null) {
            $this->pending = $pending;
        } else {
            foreach ($pending as $entry) {
                $this->pending[$entry['key']] = $entry;
            }
        }

        $this->currentSource = null;

        return $contributions;
    }

    /** Accepts the attempt and publishes contributions under their captured state and unchanged host dimensions. */
    public function confirm(EvaluationFrame $frame): EvaluationFrame
    {
        $this->transaction?->assertActive();
        foreach ($this->sessions as $session) {
            $session->assertUsable();
        }

        foreach ($this->stateKeys as $id => $key) {
            $key = $this->memoKeys[$id] ?? $key;
            $state = $this->states[$id] ?? null;

            if ($this->publish && $this->transaction === null && $state !== null && (! isset($this->memoKeys[$id]) || $state->subjectRevision() !== null)) {
                $this->cache?->rememberState($key, $state);
            }
        }
        foreach ($this->pending as ['key' => $key, 'source' => $source, 'items' => $items, 'context' => $context, 'salt' => $salt]) {
            if ($this->publish && $this->saltDimensions($context) === $salt) {
                $this->cache?->put($key, $context->panel(), $source->volatility(), $source instanceof FencesReads || $source instanceof DynamicRoleSource, $items, $context->now());
            }
        }
        $this->pending = [];

        return $this->consumedFrame($frame);
    }

    /** @return list<array{Source, Grant|RoleContribution, bool}> each witness with its source and whether it holds in every context */
    public function selections(AccessRequest $request, EvaluationFrame $frame, ?string $type): array
    {
        $result = [];
        $allRefs = [];
        foreach ($this->sources as ['source' => $source]) {
            if (! $source instanceof ProvidesGrants && ! $source instanceof ProvidesRoleGrants) {
                continue;
            }

            if (! $source instanceof FiltersQueries) {
                throw new VisibilityNotSupportedException('source_error', $source::class);
            }
            $this->begin($source);

            if ($source instanceof DatabaseSource) {
                [$state, $selection] = $source->materializeSelection($this->sessions[$source->id()], $request->subject(), $request->permission(), $type ?? 'global', $frame, $this->unread($source));
                $this->observe($source, $state);
                $selections = [$selection];
            } elseif ($source instanceof FolderSource) {
                $selections = $source->exactSelections($request->subject(), $type, $frame);
            } else {
                [$selection] = $this->fenced($source, fn (): ?AssignmentScopeSelection => $source->contextsCovering($request->subject(), $request->permission(), $type ?? 'global', $frame), $frame);
                $selections = [$selection];
            }

            if ($selections === null || in_array(null, $selections, true)) {
                throw new VisibilityNotSupportedException('unsupported_selection', $source::class);
            }
            foreach ($selections as $selection) {
                $refs = [];
                foreach ($selection->refs() as $ref) {
                    // Without a resource mapping, concrete assignments cannot apply (including alias "global").
                    if ($type === null) {
                        continue;
                    }

                    if ($ref->type() !== $type) {
                        throw new InvalidSourceContributionException('Selection reference has a different scope type.');
                    }
                    $refs[$ref->key()] = true;
                    $allRefs[$ref->key()] = true;

                    if (count($allRefs) > 1000) {
                        throw new VisibilityNotSupportedException('selection_budget', $source::class);
                    }
                }

                // A materialized selection never joins host rows with assignment tables.
                if (count($allRefs) > 1000) {
                    throw new VisibilityNotSupportedException('selection_budget', $source::class);
                }
                foreach ($selection->contributions() as $item) {
                    if (count($result) >= 1000) {
                        throw new VisibilityNotSupportedException('selection_budget', $source::class);
                    }

                    $ref = $item->scope->context;

                    if ($type === null && ! $ref->isGlobal()) {
                        continue;
                    }

                    if (! $ref->isGlobal()) {
                        $allRefs[$ref->key()] = true;

                        if (count($allRefs) > 1000) {
                            throw new VisibilityNotSupportedException('selection_budget', $source::class);
                        }
                    }

                    if ($item->source !== $source->id()
                        || ($item instanceof Grant && $item->pattern->panel() !== $frame->panel()->id())
                        || ($item->role !== null && $item->role->panel() !== $frame->panel()->id())
                        || (! $ref->isGlobal() && $ref->type() !== $type)
                        || (! $ref->isGlobal() && ! $selection->isEverywhere() && ! isset($refs[$ref->key()]))
                        || ($ref->isGlobal() && ! $selection->isEverywhere())
                        || (! $item->scope->tenant->equals($frame->scope()->tenant) && ! $item->scope->tenant->isGlobal())) {
                        throw new InvalidSourceContributionException('Selection witness differs from its source, panel or scope.');
                    }
                    $result[] = [$source, $item, $selection->appliesInEveryContext()];
                }
            }
        }

        return $result;
    }

    public function discardedFrame(EvaluationFrame $frame): EvaluationFrame
    {
        return $frame->withState($this->initial->state())->withSourceStates([]);
    }

    public function consumedFrame(EvaluationFrame $frame): EvaluationFrame
    {
        $this->currentSource = null;
        $database = null;
        foreach ($this->sources as ['source' => $source]) {
            $this->currentSource = $source::class;

            if ($source instanceof FencesReads && isset($this->stateKeys[$source->id()]) && ! isset($this->states[$source->id()])) {
                $this->states[$source->id()] = $this->readState($source);
            }

            if ($source instanceof DatabaseSource && isset($this->states[$source->id()])) {
                $database = $this->states[$source->id()];
            }
        }

        $this->currentSource = null;

        return $frame->withSourceStates($this->states, $database)->withAuthorityTransaction($this->transaction);
    }

    private function begin(Source $source): void
    {
        if (! $source instanceof FencesReads || isset($this->stateKeys[$source->id()])) {
            return;
        }

        if ($source instanceof DatabaseSource) {
            $this->sessions[$source->id()] = $this->shared === null ? $source->openReadSession($this->initial)
                : $this->shared->get($source, $this->initial->panel(), $this->initial->reads(), fn (): StorageReadSession => $source->openReadSession($this->initial));
            $this->transaction ??= $this->sessions[$source->id()]->transaction();
        }
        $authority = $source instanceof DatabaseSource
            ? [$this->sessions[$source->id()]->authorityIdentity(), $this->sessions[$source->id()]->handleIdentity()]
            : [$source::class];
        // DB panel_state covers all tenants; a custom state(panel, tenant) may partition its revision.
        $partition = $source instanceof DatabaseSource ? null : $this->initial->scope()->tenant;
        $key = IdentityCodec::digest([$this->initial->panel()->id(), $this->initial->state()->fingerprint(),
            $this->initial->panel()->settings()->cacheGeneration(), $partition, $source::class, $source->id(),
            $this->initial->reads()->value, $authority]);
        $this->stateKeys[$source->id()] = $key;

        if ($source instanceof DatabaseSource) {
            // The observed state of the database source is read with the subject's revision when a key needs it.
            return;
        }
        $memo = $this->memoized($key);

        // Without a cache no lookup needs the state before the read: the materialization reads it.
        if ($memo !== null) {
            $this->states[$source->id()] = $memo;
        } elseif ($this->cache !== null) {
            $this->states[$source->id()] = $this->fresh[$source->id()] = $this->readState($source);
        }
    }

    /** A state read on the source's session by this attempt and not yet used as the start of a read fence. */
    private function unread(Source $source): ?StateToken
    {
        $state = $this->fresh[$source->id()] ?? null;
        unset($this->fresh[$source->id()]);

        return $state;
    }

    private function memoized(string $key): ?StateToken
    {
        return $this->transaction === null && $this->initial->panel()->settings()->stateRefresh() === StateRefresh::Request ? $this->cache?->state($key) : null;
    }

    /**
     * The state for a contribution lookup. The database source observes the panel state and subject revision in
     * one statement, and the decision reports that observed state, also on a cache hit.
     */
    private function keyState(Source $source, AccessRequest $request, EvaluationFrame $frame): StateToken|CodeStateToken
    {
        if ($source instanceof DatabaseSource && ($this->states[$source->id()] ?? null)?->subjectRevision() === null) {
            $this->begin($source);
            $memoKey = $this->memoKeys[$source->id()] = IdentityCodec::digest([$this->stateKeys[$source->id()], $request->subject()]);
            // A state this attempt already read (the dynamic catalog) is newer than a request memo.
            $state = (isset($this->states[$source->id()]) ? null : $this->memoized($memoKey))
                ?? ($this->fresh[$source->id()] = $source->readObserved($this->sessions[$source->id()], $this->initial, $request->subject()));

            if (isset($this->observed[$source->id()])) {
                $this->observe($source, $state);
            } else {
                $this->states[$source->id()] = $state;
            }
        } elseif ($source instanceof FencesReads && ! isset($this->states[$source->id()])) {
            $state = $this->fresh[$source->id()] = $this->readState($source);

            if (isset($this->observed[$source->id()])) {
                $this->observe($source, $state);
            } else {
                $this->states[$source->id()] = $state;
            }
        }

        return $this->states[$source->id()] ?? $frame->state();
    }

    /** @return array<string, string> */
    private function saltDimensions(EvaluationFrame $context): array
    {
        $container = $context->panel()->sourceContainer();
        $saltProvider = $container->bound(CacheKeySaltProvider::class)
            ? $container->make(CacheKeySaltProvider::class)
            : new NullCacheKeySaltProvider;

        $saltDimensions = [];
        foreach ($saltProvider->saltDimensions($context) as $dimension => $value) {
            $saltDimensions['salt:'.$dimension] = $value;
        }
        ksort($saltDimensions, SORT_STRING);

        return $saltDimensions;
    }

    /** @param array<string, string> $salt */
    private function keyAt(StateToken|CodeStateToken $state, Source $source, AccessRequest $request, EvaluationFrame $frame, array $salt, ?string $revision = null): string
    {
        $authority = $source instanceof DatabaseSource ? $this->sessions[$source->id()]->authorityIdentity() : $source::class;

        if ($revision !== null) {
            $salt['source:catalog_revision'] = $revision;
        }

        return PermissionSetCache::key(
            $state,
            $request->subject(),
            $frame->scope()->tenant,
            $frame->sourceScopes(),
            $source::class.':'.$source->id(),
            $frame->reads()->value,
            $authority,
            $frame->panel()->settings()->cacheGeneration(),
            $frame->panel()->sourceContainer()->make('config'),
            $salt,
        );
    }

    /**
     * @param  array<string, string>  $salt
     * @param  list<Grant|RoleContribution>  $items
     * @return CachePublication
     */
    private function publication(ProvidesGrants|ProvidesRoleGrants $source, AccessRequest $request, EvaluationFrame $frame, StateToken|CodeStateToken $state, array $salt, array $items, ?string $revision = null): array
    {
        return ['key' => $this->keyAt($state, $source, $request, $frame, $salt, $revision), 'source' => $source,
            'items' => $items, 'context' => $frame->withState($state), 'salt' => $salt];
    }

    /**
     * Records the state a source was materialized at. Two reads of one source in one attempt (the dynamic catalog,
     * then the contributions) must agree, otherwise the attempt fails with ConsistencyException (a bounded
     * consistency_error, nothing runs again). For the database source they agree when incarnation and epoch are
     * equal: definitions change only with the epoch, and a grant of another subject moves the version alone. Another
     * FencesReads source is opaque, so its states must be equal.
     */
    private function observe(Source $source, StateToken $state): void
    {
        $previous = $this->observed[$source->id()] ?? null;

        if ($previous !== null && ! ($source instanceof DatabaseSource ? self::sameEpoch($previous, $state) : $previous->equals($state))) {
            throw new ConsistencyException('The source changed between two reads of one operation.');
        }
        $this->observed[$source->id()] = $state;
        $this->states[$source->id()] = $state;
    }

    private static function sameEpoch(StateToken $a, StateToken $b): bool
    {
        return $a->storageId() === $b->storageId() && $a->panel() === $b->panel() && $a->incarnation() === $b->incarnation()
            && $a->epoch() === $b->epoch() && $a->generation() === $b->generation() && $a->fingerprint() === $b->fingerprint();
    }

    /**
     * A bounded fence around one read of a source that is not the database source: the state before, the read, the
     * state after; up to three attempts, then ConsistencyException. Only the source read repeats.
     *
     * @template T
     *
     * @param  Closure(EvaluationFrame): T  $read
     * @return array{T, ?string} the materialization and its verified catalog revision
     */
    private function fenced(Source $source, Closure $read, ?EvaluationFrame $frame = null): array
    {
        $contextBase = $frame ?? $this->initial;

        if (! $source instanceof FencesReads && ! $source instanceof DynamicRoleSource) {
            return [$read($contextBase), null];
        }
        $earlier = $source instanceof FencesReads ? $this->unread($source) : null;
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $before = $source instanceof FencesReads
                ? ($attempt === 0 && $earlier !== null ? $earlier : $source->state($this->initial->panel(), $this->initial->scope()->tenant))
                : null;
            $context = $before === null ? $contextBase : $contextBase->withState($before);
            $revision = $source instanceof DynamicRoleSource ? (string) $source->catalogRevision($context) : null;
            $result = $read($context);

            $stateUnchanged = ! ($source instanceof FencesReads)
                || ($before !== null && $before->equals($source->state($this->initial->panel(), $this->initial->scope()->tenant)));
            $revisionUnchanged = ! ($source instanceof DynamicRoleSource) || $revision === (string) $source->catalogRevision($context);

            if ($stateUnchanged && $revisionUnchanged) {
                if ($before !== null) {
                    $this->observe($source, $before);
                }

                return [$result, $revision];
            }
        }

        throw new ConsistencyException('Source authority changed during all three read attempts.');
    }

    /** @return list<Grant|RoleContribution> */
    private function external(Source $source, AccessRequest $request, EvaluationFrame $frame, ?Trace $trace): array
    {
        $items = [];

        if ($source instanceof ProvidesGrants) {
            foreach (PanelCatalog::untrusted($source->grants($request->subject(), $frame->sourceScopes(), $frame)) as $item) {
                if (! $item instanceof Grant) {
                    throw new InvalidSourceContributionException('Unexpected direct grant contribution type.');
                }
                // Capture declared secrets before advancing a potentially throwing lazy iterator.
                $trace?->contribution($item, $source::class);
                $items[] = $item;
            }
        }

        if ($source instanceof ProvidesRoleGrants) {
            foreach (PanelCatalog::untrusted($source->roleGrants($request->subject(), $frame->sourceScopes(), $frame)) as $item) {
                if (! $item instanceof RoleContribution) {
                    throw new InvalidSourceContributionException('Unexpected role contribution type.');
                }
                $trace?->contribution($item, $source::class);
                $items[] = $item;
            }
        }

        return $items;
    }

    private function readState(FencesReads $source): StateToken
    {
        return $source instanceof DatabaseSource ? $source->readState($this->sessions[$source->id()], $this->initial)
            : $source->state($this->initial->panel(), $this->initial->scope()->tenant);
    }
}
