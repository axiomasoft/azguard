<?php

declare(strict_types=1);

namespace AzGuard\Authorization\Internal;

use AzGuard\Exceptions\Authorization\InvalidSourceContributionException;
use AzGuard\Kernel\Decision\AccessRequest;
use AzGuard\Kernel\Decision\Grant;
use AzGuard\Kernel\Decision\RoleContribution;
use AzGuard\Kernel\Identity\AccessScope;
use AzGuard\Kernel\Identity\IdentityCodec;
use AzGuard\Kernel\Identity\SubjectRef;
use AzGuard\Sources\Database\DatabaseSource;
use AzGuard\Storage\Internal\StorageReadSession;
use Packman\Attributes\Internal;
use Throwable;

/**
 * @internal Coordinates batched database reads for DecisionSets: groups attempts by physical PDO handle and
 * initializer context, short-circuits request-memo hits, executes shared snapshots, and stores per-request slices.
 */
#[Internal]
final class BatchReadCoordinator
{
    /** @var list<AccessScope>|null */
    private ?array $scopes = null;

    /** @var array<string, list<Grant|RoleContribution>> */
    private array $assignments = [];

    /** @var list<EvaluationFrame> */
    private array $frames = [];

    /** @var array<string, array<int, array<string, string>>> salt captured before batch assignment reads, by source and frame */
    private array $salts = [];

    /** @var array<string, list<Grant|RoleContribution>> */
    private array $slices = [];

    /** @var array<string, Throwable> */
    private array $failures = [];

    /** @param list<AccessScope> $scopes */
    public function configure(array $scopes): void
    {
        $unique = [];
        foreach ($scopes as $scope) {
            $unique[IdentityCodec::compose([$scope])] = $scope;
        }
        $this->scopes = array_values($unique);
    }

    public function isActive(): bool
    {
        return $this->scopes !== null;
    }

    /** @return list<AccessScope>|null */
    public function scopes(): ?array
    {
        return $this->scopes;
    }

    public function clearFrames(): void
    {
        $this->frames = [];
    }

    /** @param list<EvaluationFrame> $frames */
    public function setFrames(array $frames): void
    {
        $this->frames = $frames;
    }

    /** @return list<EvaluationFrame> */
    public function frames(): array
    {
        return $this->frames;
    }

    public function failure(string $sourceId): ?Throwable
    {
        return $this->failures[$sourceId] ?? null;
    }

    public function fail(string $sourceId, Throwable $error): void
    {
        $this->failures[$sourceId] = $error;
    }

    /** @return list<Grant|RoleContribution>|null */
    public function slice(string $key): ?array
    {
        return $this->slices[$key] ?? null;
    }

    /**
     * @param  list<Grant|RoleContribution>  $items
     * @return list<Grant|RoleContribution>
     */
    public function rememberSlice(string $key, array $items): array
    {
        return $this->slices[$key] = $items;
    }

    /** @param array<string, list<Grant|RoleContribution>> $slices */
    public function rememberSlices(array $slices): void
    {
        $this->slices = [...$this->slices, ...$slices];
    }

    public function hasAssignments(string $sourceId): bool
    {
        return array_key_exists($sourceId, $this->assignments);
    }

    /** @return list<Grant|RoleContribution> */
    public function assignmentsFor(string $sourceId, EvaluationFrame $frame): array
    {
        return array_values(array_filter(
            $this->assignments[$sourceId],
            static fn (Grant|RoleContribution $item): bool => $frame->acceptsContributionScope($item->scope),
        ));
    }

    /**
     * @param  list<AccessScope>  $scopes
     * @param  array{grants: list<Grant>, roles: list<RoleContribution>}  $snapshot
     */
    public function accept(string $sourceId, string $panel, array $scopes, array $snapshot): void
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
        $this->assignments[$sourceId] = $items;
    }

    /** @param array<int, array<string, string>> $salts */
    public function recordSalts(string $sourceId, array $salts): void
    {
        $this->salts[$sourceId] = $salts;
    }

    /** @param array<string, string> $salt */
    public function saltMatches(string $sourceId, EvaluationFrame $frame, array $salt): bool
    {
        return ($this->salts[$sourceId][spl_object_id($frame)] ?? null) === $salt;
    }

    /**
     * One snapshot for a DecisionSet: the database reads of every batch attempt that shares a physical PDO run in
     * one read-only transaction, retaining each logical store's own table prefix: the observed state of each subject,
     * the cache lookups of its requests and the raw rows of the subjects with a miss. Policies and hooks run outside;
     * rows are hydrated after COMMIT. Each attempt then evaluates from what was read, so all its decisions and those
     * of the other subjects match one database state. A failed read fails the attempts of that snapshot; an attempt
     * inside an authority transaction or a test baseline keeps its own read.
     *
     * @param  list<array{AccessRequest, EvaluationFrame}>  $entries
     */
    public static function readMany(array $entries): void
    {
        $plans = [];
        foreach ($entries as [$request, $frame]) {
            $attempt = $frame->readAttempt;

            if ($attempt === null || ! $attempt->batchCoordinator()->isActive()) {
                continue;
            }
            $plans[spl_object_id($attempt)]['attempt'] = $attempt;
            $plans[spl_object_id($attempt)]['requests'][] = [$request, $frame];
        }

        $groups = [];
        foreach ($plans as ['attempt' => $attempt, 'requests' => $requests]) {
            $coordinator = $attempt->batchCoordinator();
            $coordinator->setFrames(array_column($requests, 1));

            foreach ($attempt->databaseSources() as $source) {
                try {
                    $session = $attempt->prepareBatchDatabase($source, $requests[0][0]->subject());

                    if ($session === null || self::servedByMemo($attempt, $source, $requests)) {
                        continue;
                    }
                } catch (Throwable $error) {
                    $coordinator->fail($source->id(), $error);

                    continue;
                }
                // A PDO can host only one snapshot at a time, and distinct initializer contexts
                // require sequential snapshots on that handle so transaction-local state never bleeds.
                $groups[$session->handleIdentity()."\0".$session->contextIdentity()][] = [$attempt, $source, $requests[0][0]->subject(), $requests];
            }
        }

        foreach ($groups as $members) {
            self::readSnapshotGroup($members);
        }
    }

    /**
     * Executes one read-only snapshot transaction across all batch members sharing a PDO handle and context,
     * then hydrates raw rows after commit.
     *
     * @param  non-empty-list<array{ReadAttempt, DatabaseSource, SubjectRef, non-empty-list<array{AccessRequest, EvaluationFrame}>}>  $members
     */
    private static function readSnapshotGroup(array $members): void
    {
        $session = $members[0][0]->sessionFor($members[0][1]);
        $participants = array_map(static fn (array $member): StorageReadSession => $member[0]->sessionFor($member[1]), $members);

        try {
            $read = $session->snapshot(static function () use ($members): array {
                // One statement per source and subject type for all observed states, not one per subject.
                [$entries, $sources] = [[], []];
                foreach ($members as $n => [$attempt, $source, $subject]) {
                    $initial = $attempt->initialFrame();
                    $group = spl_object_id($source)."\0".$initial->reads()->value;
                    $entries[$group][$n] = [$initial, $subject];
                    $sources[$group] = $source;
                }
                $states = [];
                foreach ($entries as $id => $byMember) {
                    $n = array_key_first($byMember);
                    $memberSession = $members[$n][0]->sessionFor($members[$n][1]);
                    $states += $sources[$id]->readObservedMany($memberSession, $byMember);
                }

                [$seen, $missing, $fetched] = [[], [], []];
                foreach ($members as $n => [$attempt, $source, $subject, $requests]) {
                    $observed = $states[$n];
                    $hits = [];
                    $salts = [];
                    $cacheBuffer = $attempt->cacheBuffer();
                    $cache = $cacheBuffer->cache();
                    $miss = $cache === null;
                    $authority = $attempt->sessionFor($source)->authorityIdentity();

                    if ($cache !== null) {
                        foreach ($requests as [$request, $frame]) {
                            $salt = $salts[spl_object_id($frame)] = $cacheBuffer->saltDimensions($frame->withState($observed));
                            $key = $cacheBuffer->keyAt($observed, $source, $authority, $request, $frame, $salt);
                            $items = $cache->get($key, $frame->panel(), $source->volatility(), true, $frame->now());
                            $miss = $miss || $items === null;

                            if ($items !== null) {
                                $hits[$key] = $items;
                            }
                        }
                    }
                    $seen[$n] = [$observed, $hits, $salts];

                    if ($miss) {
                        $initial = $attempt->initialFrame();
                        // Subjects of one source, panel and scope list share their raw reads.
                        $group = IdentityCodec::digest([spl_object_id($source), $initial->panel()->id(), $initial->reads()->value, $attempt->batchCoordinator()->scopes() ?? []]);
                        $missing[$group][$n] = $subject;
                    }
                }

                foreach ($missing as $byMember) {
                    $n = array_key_first($byMember);
                    [$attempt, $source] = $members[$n];
                    $fetched += $source->assignmentRowsMany($attempt->sessionFor($source), $attempt->initialFrame(), $byMember, $attempt->batchCoordinator()->scopes() ?? []);
                }

                $read = [];
                foreach ($seen as $n => [$observed, $hits, $salts]) {
                    $read[$n] = [$observed, $hits, $salts, $fetched[$n] ?? null];
                }

                return $read;
            }, $participants);
        } catch (Throwable $error) {
            foreach ($members as [$attempt, $source]) {
                $attempt->batchCoordinator()->fail($source->id(), $error);
            }

            return;
        }

        foreach ($members as $n => [$attempt, $source, $subject]) {
            [$observed, $hits, $salts, $rows] = $read[$n];
            $coordinator = $attempt->batchCoordinator();

            try {
                if ($rows instanceof Throwable) {
                    throw $rows;
                }
                $attempt->observeBatch($source, $observed);
                $coordinator->rememberSlices($hits);

                if ($rows !== null) {
                    $initial = $attempt->initialFrame();
                    $coordinator->accept(
                        $source->id(),
                        $initial->panel()->id(),
                        $coordinator->scopes() ?? [],
                        $source->hydrateAssignments($attempt->sessionFor($source), $initial, $subject, $rows),
                    );
                    $coordinator->recordSalts($source->id(), $salts);
                }
            } catch (Throwable $error) {
                $coordinator->fail($source->id(), $error);
            }
        }
    }

    /**
     * With `state_refresh = request`, a subject whose observed state this request already read and whose every
     * request hits the cache under it needs no read at all: the relaxed mode of the panel, as for a single check.
     *
     * @param  list<array{AccessRequest, EvaluationFrame}>  $requests
     */
    private static function servedByMemo(ReadAttempt $attempt, DatabaseSource $source, array $requests): bool
    {
        $memo = $attempt->batchMemo($source);
        $cacheBuffer = $attempt->cacheBuffer();
        $cache = $cacheBuffer->cache();

        if ($memo === null || $cache === null) {
            return false;
        }
        $authority = $attempt->sessionFor($source)->authorityIdentity();
        $hits = [];
        foreach ($requests as [$request, $frame]) {
            $key = $cacheBuffer->keyAt($memo, $source, $authority, $request, $frame, $cacheBuffer->saltDimensions($frame->withState($memo)));
            $items = $cache->get($key, $frame->panel(), $source->volatility(), true, $frame->now());

            if ($items === null) {
                return false;
            }
            $hits[$key] = $items;
        }
        $attempt->acceptBatchMemo($source, $memo, $hits);

        return true;
    }
}
