<?php

/*
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

namespace Frootbox\Core\Action;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\DBAL\Exception\InvalidFieldNameException;
use Frootbox\Core\Auth\Actor;
use Frootbox\Core\Revision\Baseline;
use Frootbox\Database\EntityMapper;
use Frootbox\Database\Values;
use LogicException;
use Throwable;

/**
 * The tables action_log (every run of an action) and action_changes
 * (what it changed, to undo it).
 *
 * The log is bookkeeping, not data: it is written directly, not through
 * actions.
 */
final readonly class ActionLog
{
    public const string ENTRIES = 'action_log';

    public const string CHANGES = 'action_changes';

    /** The entry each migration leaves (decision 0174). */
    public const string MIGRATE = 'system.migrate';

    /** Changes shortened by prune() at a time. */
    private const int BATCH = 500;

    /** Columns added later: an update writes without them until it has migrated. */
    private const array LATER = ['token_id', 'device'];

    public function __construct(
        private Connection $connection,
        private Journal $journal,
        private Baseline $baseline,
    ) {}

    /**
     * @param array<string, mixed> $input
     */
    public function start(Descriptor $descriptor, Context $context, array $input, ?int $parentId): int
    {
        return $this->insert(self::ENTRIES, $this->entry($descriptor, $context, $input, $parentId) + [
            'status' => EntryStatus::Running,
        ]);
    }

    public function succeeded(int $id, int $durationMs, bool $undoable): void
    {
        $this->journal->trusted(fn(): int|string => $this->connection->update(
            $this->quote(self::ENTRIES),
            $this->quoteKeys(Values::row(['status' => EntryStatus::Succeeded, 'duration_ms' => $durationMs, 'undoable' => $undoable])),
            [$this->quote('id') => $id],
        ));
    }

    /**
     * Logs an action that was not run: no permission or invalid input.
     *
     * @param array<string, mixed> $input
     */
    public function rejected(Descriptor $descriptor, Context $context, array $input, ?int $parentId, EntryStatus $status, string $error): void
    {
        $this->insert(self::ENTRIES, $this->entry($descriptor, $context, $input, $parentId) + [
            'status' => $status,
            'error' => $error,
        ]);
    }

    /**
     * @param array<string, mixed> $input
     */
    public function failed(Descriptor $descriptor, Context $context, array $input, ?int $parentId, Throwable $error, int $durationMs): void
    {
        $this->insert(self::ENTRIES, $this->entry($descriptor, $context, $input, $parentId) + [
            'status' => EntryStatus::Failed,
            'error' => $error::class . ': ' . $error->getMessage(),
            'duration_ms' => $durationMs,
        ]);
    }

    /**
     * An entry of the system itself, e.g. for a migration that ran or
     * failed, with the rows it changed. Only the first columns of the log
     * are used, since it may run before the later ones exist.
     *
     * @param array<string, mixed>                                                                                   $input
     * @param list<array{table: string, id: int|string, before: array<string, mixed>, after: array<string, mixed>}> $changes
     */
    public function system(string $action, Channel $channel, array $input, ?int $parentId, int $durationMs, array $changes = [], ?Throwable $error = null): int
    {
        $id = $this->insert(self::ENTRIES, [
            'parent_id' => $parentId,
            'action' => $action,
            'channel' => $channel,
            'actor_type' => Actor::system()->type,
            'actor_id' => null,
            'actor_name' => Actor::system()->name,
            'input' => $input,
            'status' => null === $error ? EntryStatus::Succeeded : EntryStatus::Failed,
            'error' => null === $error ? null : $error::class . ': ' . $error->getMessage(),
            'duration_ms' => $durationMs,
            'created_at' => new DateTimeImmutable(),
        ]);

        foreach ($changes as $change) {
            $this->insert(self::CHANGES, [
                'entry_id' => $id,
                'kind' => ChangeKind::Update,
                'target' => $change['table'],
                'row_id' => (string) $change['id'],
                'old_values' => $change['before'],
                'new_values' => $change['after'],
            ]);
        }

        return $id;
    }

    /**
     * Records a change of the running action. It belongs to the outermost
     * action, so undoing that one also undoes the nested ones.
     *
     * @param array<string, mixed>|null $before
     * @param array<string, mixed>|null $after
     */
    public function recordChange(ChangeKind $kind, string $target, int|string|null $rowId, ?array $before, ?array $after): void
    {
        $entryId = $this->journal->rootEntryId() ?? throw new LogicException('Changes can only be recorded while an action runs.');

        $this->insert(self::CHANGES, [
            'entry_id' => $entryId,
            'kind' => $kind,
            'target' => $target,
            'row_id' => null === $rowId ? null : (string) $rowId,
            'old_values' => $before,
            'new_values' => $after,
        ]);
    }

    public function find(int $id): ?LogEntry
    {
        $row = $this->connection->fetchAssociative(
            \sprintf('SELECT * FROM %s WHERE %s = ?', $this->quote(self::ENTRIES), $this->quote('id')),
            [$id],
        );

        return false === $row ? null : EntityMapper::hydrate(LogEntry::class, $row);
    }

    /**
     * @return list<Change> in the order they happened
     */
    public function changes(int $entryId): array
    {
        $rows = $this->connection->fetchAllAssociative(
            \sprintf('SELECT * FROM %s WHERE %s = ? ORDER BY %s', $this->quote(self::CHANGES), $this->quote('entry_id'), $this->quote('id')),
            [$entryId],
        );

        return array_map(static fn(array $row): Change => EntityMapper::hydrate(Change::class, $row), $rows);
    }

    /**
     * The rows of a table the log knows from recorded changes, e.g. a
     * deleted medium whose deletion can still be undone.
     *
     * @return list<string>
     */
    public function rowsOf(string $target): array
    {
        $rows = $this->connection->fetchFirstColumn(
            \sprintf('SELECT DISTINCT %s FROM %s WHERE %s = ? AND %s IS NOT NULL', $this->quote('row_id'), $this->quote(self::CHANGES), $this->quote('target'), $this->quote('row_id')),
            [$target],
        );

        return array_values(array_map(strval(...), array_filter($rows, \is_scalar(...))));
    }

    /**
     * The tables an action changed, nested actions included.
     *
     * @return list<string>
     */
    public function changedTables(int $entryId): array
    {
        $tables = $this->connection->fetchFirstColumn(
            \sprintf('SELECT DISTINCT %s FROM %s WHERE %s = ?', $this->quote('target'), $this->quote(self::CHANGES), $this->quote('entry_id')),
            [$entryId],
        );

        return array_values(array_filter($tables, \is_string(...)));
    }

    /**
     * Succeeded actions after $afterId that changed one of these rows and
     * are not undone, e.g. to name what is in the way of an undo.
     *
     * @param array<string, list<int|string>> $rows row ids by table
     *
     * @return list<LogEntry> newest first
     */
    public function laterChangesOf(array $rows, int $afterId, ?int $exceptId = null): array
    {
        $query = $this->connection->createQueryBuilder()
            ->select('DISTINCT ' . $this->quote('entry_id'))
            ->from($this->quote(self::CHANGES))
            ->where($this->quote('entry_id') . ' > :after')
            ->setParameter('after', $afterId);

        if (null !== $exceptId) {
            $query->andWhere($this->quote('entry_id') . ' <> :except')->setParameter('except', $exceptId);
        }

        $matches = [];

        foreach ($rows as $table => $ids) {
            if ([] === $ids) {
                continue;
            }

            $index = \count($matches);
            $matches[] = \sprintf('(%s = :target%d AND %s IN (:rows%d))', $this->quote('target'), $index, $this->quote('row_id'), $index);
            $query->setParameter('target' . $index, $table);
            $query->setParameter('rows' . $index, array_map(strval(...), $ids), ArrayParameterType::STRING);
        }

        if ([] === $matches) {
            return [];
        }

        $entryIds = $query->andWhere('(' . implode(' OR ', $matches) . ')')->executeQuery()->fetchFirstColumn();

        if ([] === $entryIds) {
            return [];
        }

        $entries = $this->connection->createQueryBuilder()
            ->select('*')
            ->from($this->quote(self::ENTRIES))
            ->where($this->quote('id') . ' IN (:ids)')
            ->andWhere($this->quote('status') . ' = :status')
            ->andWhere($this->quote('undone_by') . ' IS NULL')
            ->orderBy($this->quote('id'), 'DESC')
            ->setParameter('ids', array_map(intval(...), array_filter($entryIds, is_numeric(...))), ArrayParameterType::INTEGER)
            ->setParameter('status', EntryStatus::Succeeded->value);

        return array_map(static fn(array $row): LogEntry => EntityMapper::hydrate(LogEntry::class, $row), $entries->executeQuery()->fetchAllAssociative());
    }

    /**
     * @return list<LogEntry> newest first
     */
    public function recent(int $limit = 20): array
    {
        $query = $this->connection->createQueryBuilder()
            ->select('*')
            ->from($this->quote(self::ENTRIES))
            ->orderBy($this->quote('id'), 'DESC')
            ->setMaxResults($limit);

        return array_map(static fn(array $row): LogEntry => EntityMapper::hydrate(LogEntry::class, $row), $query->executeQuery()->fetchAllAssociative());
    }

    /**
     * Shortens old changes, so the actions can no longer be undone, and
     * deletes old log entries with their changes (decision 0174). Of an
     * update only what changed stays (RowDiff), of a delete the whole row,
     * since it is the lost content, of an insert only table and id. A new
     * draft keeps what it changed from the state it started from, like an
     * update (decision 0330).
     *
     * @return array{shortened: int, entries: int} number of shortened changes and deleted entries
     */
    public function prune(DateTimeImmutable $changesBefore, DateTimeImmutable $entriesBefore): array
    {
        return $this->journal->trusted(function () use ($changesBefore, $entriesBefore): array {
            $entries = $this->quote(self::ENTRIES);
            $createdAt = $this->quote('created_at');
            $before = $entriesBefore->format(Values::DATE_FORMAT);

            $this->connection->executeStatement(
                \sprintf('DELETE FROM %s WHERE %s IN (SELECT %s FROM %s WHERE %s < ?)', $this->quote(self::CHANGES), $this->quote('entry_id'), $this->quote('id'), $entries, $createdAt),
                [$before],
            );
            $deleted = $this->connection->executeStatement(\sprintf('DELETE FROM %s WHERE %s < ?', $entries, $createdAt), [$before]);

            $this->connection->executeStatement(
                \sprintf('UPDATE %s SET %s = 0 WHERE %s = 1 AND %s < ?', $entries, $this->quote('undoable'), $this->quote('undoable'), $createdAt),
                [$changesBefore->format(Values::DATE_FORMAT)],
            );

            return ['shortened' => $this->shorten($changesBefore), 'entries' => (int) $deleted];
        });
    }

    private function shorten(DateTimeImmutable $before): int
    {
        $changes = $this->quote(self::CHANGES);
        $shortened = 0;
        $after = 0;

        do {
            try {
                $rows = $this->connection->fetchAllAssociative(
                    $this->connection->getDatabasePlatform()->modifyLimitQuery(\sprintf(
                        'SELECT c.*, e.%6$s AS entry_created_at FROM %1$s c INNER JOIN %2$s e ON e.%3$s = c.%4$s WHERE c.%5$s = 0 AND c.%3$s > ? AND e.%6$s < ? ORDER BY c.%3$s',
                        $changes,
                        $this->quote(self::ENTRIES),
                        $this->quote('id'),
                        $this->quote('entry_id'),
                        $this->quote('shortened'),
                        $this->quote('created_at'),
                    ), self::BATCH),
                    [$after, $before->format(Values::DATE_FORMAT)],
                );
            } catch (DriverException $error) {
                // Updated, not yet migrated: shortened after the migration.
                // SQLite reports the missing column only as a general error.
                if (!$error instanceof InvalidFieldNameException && !str_contains($error->getMessage(), 'no such column')) {
                    throw $error;
                }

                return 0;
            }

            foreach ($rows as $row) {
                $change = EntityMapper::hydrate(Change::class, $row);
                $after = $change->id;
                $values = match ($change->kind) {
                    ChangeKind::Update => array_combine(['old_values', 'new_values'], RowDiff::of($change->oldValues ?? [], $change->newValues ?? [])),
                    ChangeKind::Insert => $this->shortenInsert($change, \is_string($row['entry_created_at'] ?? null) ? new DateTimeImmutable($row['entry_created_at']) : $before),
                    ChangeKind::Delete, ChangeKind::Action => [],
                };

                $this->connection->update($changes, $this->quoteKeys(Values::row($values + ['shortened' => true])), [$this->quote('id') => $change->id]);
                ++$shortened;
            }
        } while (self::BATCH === \count($rows));

        return $shortened;
    }

    /**
     * Only table and id of an insert, of a new draft what it changed from
     * the state it started from (decision 0330).
     *
     * @return array<string, mixed>
     */
    private function shortenInsert(Change $change, DateTimeImmutable $at): array
    {
        $base = $this->baseline->of($change, $at);

        if (null === $base) {
            return ['new_values' => null];
        }

        return array_combine(['old_values', 'new_values'], RowDiff::of($base, ['data' => $change->newValues['data'] ?? null]));
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array<string, mixed>
     */
    private function entry(Descriptor $descriptor, Context $context, array $input, ?int $parentId): array
    {
        return [
            'parent_id' => $parentId,
            'action' => $descriptor->name,
            'channel' => $context->channel,
            'actor_type' => $context->actor->type,
            'actor_id' => $context->actor->id,
            'actor_name' => $context->actor->name,
            'token_id' => $context->tokenId,
            'device' => $context->device,
            'input' => $input,
            'created_at' => new DateTimeImmutable(),
        ];
    }

    /**
     * @param array<string, mixed> $values
     */
    private function insert(string $table, array $values): int
    {
        return $this->journal->trusted(function () use ($table, $values): int {
            try {
                $this->connection->insert($this->quote($table), $this->quoteKeys(Values::row($values)));
            } catch (InvalidFieldNameException $error) {
                // Updated, not yet migrated: the log keeps working without the later columns.
                $without = array_diff_key($values, array_flip(self::LATER));

                if (self::ENTRIES !== $table || $without === $values) {
                    throw $error;
                }

                $this->connection->insert($this->quote($table), $this->quoteKeys(Values::row($without)));
            }

            return (int) $this->connection->lastInsertId();
        });
    }

    private function quote(string $identifier): string
    {
        return $this->connection->quoteSingleIdentifier($identifier);
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function quoteKeys(array $row): array
    {
        $quoted = [];

        foreach ($row as $column => $value) {
            $quoted[$this->quote($column)] = $value;
        }

        return $quoted;
    }
}
