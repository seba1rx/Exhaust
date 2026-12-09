<?php

declare(strict_types=1);

namespace Exhaust\Tenancy;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\Grammar;
use Illuminate\Database\Query\Processors\Processor;

/**
 * Statement on a pivot table, tied to one owning model: whatever the caller adds (an OR,
 * or nothing at all), it only reaches that owner's rows, and only writes rows for it.
 */
final class PivotQueryBuilder extends Builder
{
    /** @var array<string, int|string> column => value every row of this statement has */
    private array $owner = [];

    /** @var int|null number of wheres when the owner conditions were last added */
    private ?int $tiedAt = null;

    /**
     * @param ConnectionInterface $connection
     * @param Grammar $grammar
     * @param Processor $processor
     * @param string $table
     * @param array<string, int|string> $owner column => value: owner key, morph type, tenant
     */
    public function __construct(ConnectionInterface $connection, Grammar $grammar, Processor $processor, string $table = '', array $owner = [])
    {
        parent::__construct($connection, $grammar, $processor);
        $this->owner = $owner;
        if ($table !== '') {
            $this->from($table);
        }
    }

    /**
     * Nested wheres and subqueries are not statements of their own.
     *
     * @return Builder
     */
    public function newQuery()
    {
        return new Builder($this->connection, $this->grammar, $this->processor);
    }

    /**
     * {@inheritDoc}
     */
    public function applyBeforeQueryCallbacks()
    {
        parent::applyBeforeQueryCallbacks();
        $this->tieToOwner();
    }

    /**
     * Also called when this builder is embedded in another one.
     *
     * {@inheritDoc}
     */
    public function getBindings()
    {
        $this->tieToOwner();
        return parent::getBindings();
    }

    /**
     * {@inheritDoc}
     */
    public function insert(array $values)
    {
        return parent::insert($this->ownRows($values));
    }

    /**
     * {@inheritDoc}
     */
    public function insertOrIgnore(array $values)
    {
        return parent::insertOrIgnore($this->ownRows($values));
    }

    /**
     * {@inheritDoc}
     */
    public function insertGetId(array $values, $sequence = null)
    {
        return parent::insertGetId($this->ownRows($values), $sequence);
    }

    /**
     * {@inheritDoc}
     */
    public function update(array $values)
    {
        $this->refuseOwnerColumns($values);
        $this->applyBeforeQueryCallbacks();
        return parent::update($values);
    }

    /**
     * {@inheritDoc}
     */
    public function updateFrom(array $values)
    {
        $this->refuseOwnerColumns($values);
        $this->applyBeforeQueryCallbacks();
        return parent::updateFrom($values);
    }

    /**
     * {@inheritDoc}
     */
    public function delete($id = null)
    {
        $this->applyBeforeQueryCallbacks();
        return parent::delete($id);
    }

    /**
     * {@inheritDoc}
     */
    public function upsert(array $values, array|string $uniqueBy, ?array $update = null)
    {
        throw new \RuntimeException('upsert is not allowed on a pivot statement');
    }

    /**
     * {@inheritDoc}
     */
    public function insertUsing(array $columns, $query)
    {
        throw new \RuntimeException('INSERT ... SELECT is not allowed on a pivot statement');
    }

    /**
     * {@inheritDoc}
     */
    public function insertOrIgnoreUsing(array $columns, $query)
    {
        throw new \RuntimeException('INSERT ... SELECT is not allowed on a pivot statement');
    }

    /**
     * {@inheritDoc}
     */
    public function truncate()
    {
        throw new \RuntimeException('truncate is not allowed on a pivot statement');
    }

    /**
     * The caller's conditions are never trusted to carry the owner ("not", or an OR inside
     * whereRaw()): they are grouped and the owner ones added after them.
     *
     * @return void
     */
    private function tieToOwner(): void
    {
        if ($this->tiedAt === count($this->wheres)) {
            return;
        }
        if ($this->wheres !== []) {
            $earlier = $this->forNestedWhere();
            $earlier->wheres = $this->wheres;
            $earlier->bindings['where'] = $this->bindings['where'];
            $this->wheres = [];
            $this->bindings['where'] = [];
            $this->addNestedWhereQuery($earlier, 'and');
        }
        foreach ($this->owner as $name => $value) {
            $this->where($this->from . '.' . $name, '=', $value);
        }
        $this->tiedAt = count($this->wheres);
    }
    /**
     * @param array<mixed> $values one row or a list of rows
     * @return array<mixed> the rows, with the owner columns filled
     * @throws \RuntimeException when a row names another owner or tenant
     */
    private function ownRows(array $values): array
    {
        if ($values === []) {
            return [];
        }
        $isList = array_is_list($values) && is_array($values[0]);
        $rows = $isList ? $values : [$values];
        foreach ($rows as $i => $row) {
            foreach ($this->owner as $name => $value) {
                if (!isset($row[$name])) {
                    $row[$name] = $value;
                } elseif (!Tenant::same($row[$name], $value)) {
                    throw new \RuntimeException("Pivot write: a row does not belong to the owning model ({$name})");
                }
            }
            $rows[$i] = $row;
        }
        return $isList ? $rows : $rows[0];
    }

    /**
     * @param array<mixed> $values columns of an update
     * @return void
     * @throws \RuntimeException when the update would move rows to another owner
     */
    private function refuseOwnerColumns(array $values): void
    {
        foreach (array_keys($values) as $column) {
            $parts = explode('.', strtolower(str_replace(['`', '"'], '', (string) $column)));
            if (in_array(end($parts), array_map('strtolower', array_keys($this->owner)), true)) {
                throw new \RuntimeException("Pivot write: {$column} can not be changed by an update");
            }
        }
    }
}
