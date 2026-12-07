<?php

namespace Neo4j\Neo4jLaravel;

use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Processors\Processor;
use Laudis\Neo4j\Contracts\HasPropertiesInterface;
use Laudis\Neo4j\Types\DateTime;
use Laudis\Neo4j\Types\DateTimeZoneId;
use Laudis\Neo4j\Types\Node;

/**
 * Convert Neo4j result records into rows Laravel's Query Builder and Eloquent
 * can consume.
 */
final class Neo4jProcessor extends Processor
{
    /**
     * @param  iterable<int, mixed>  $results
     */
    #[\Override]
    public function processSelect(Builder $query, $results): array
    {
        $processed = [];
        $wholeNodeKeys = $this->wholeNodeKeys($query);

        foreach ($results as $row) {
            $attributes = [];

            // Connection::select() returns stdClass (PDO::FETCH_OBJ shape);
            // unit tests and older call sites may still pass CypherMap rows.
            foreach ($row as $key => $value) {
                if ($value === null && in_array((string) $key, $wholeNodeKeys, true)) {
                    continue;
                }

                if ($value instanceof HasPropertiesInterface) {
                    $prefix = $key === 'n' ? '' : $key.'.';

                    foreach ($value->getProperties() as $property => $propertyValue) {
                        $attributes[$prefix.$property] = $this->normalizeValue($propertyValue);
                    }

                    // Neo4j element id is not a node property; surface it for
                    // Eloquent models (see HasNeo4jConnection::elementId()).
                    if ($value instanceof Node && $value->getElementId() !== null) {
                        $attributes[$prefix.'elementId'] = $value->getElementId();
                    }

                    continue;
                }

                $attribute = str_starts_with((string) $key, 'n.')
                    ? substr((string) $key, 2)
                    : (string) $key;
                $attributes[$attribute] = $this->normalizeValue($value);
            }

            $processed[] = $attributes;
        }

        return $processed;
    }

    /**
     * Result keys that hold a whole node (or a null where an outer join missed).
     *
     * A whole-node column is null when an outer join finds no match, and is then
     * left out of the row. Every other column, including scalar columns aliased
     * to "n" or to a join variable, keeps its null.
     *
     * The keys come from the select list, mirroring how Neo4jQueryGrammar compiles
     * RETURN: no columns or "*" return n, "Label.*" returns that label's variable
     * (n when the label is unknown), a bare variable returns itself, and an alias
     * renames the key. Raw expressions are always scalars.
     *
     * @return list<string>
     */
    private function wholeNodeKeys(Builder $query): array
    {
        $columns = $query->columns ?? null;

        if (! is_array($columns) || $columns === []) {
            return ['n'];
        }

        $keys = [];

        foreach ($columns as $column) {
            // Raw expressions are scalars, never whole nodes.
            if (! is_string($column)) {
                continue;
            }

            $alias = null;

            if (preg_match('/^(.+?)\s+as\s+(.+)$/i', $column, $matches) === 1) {
                $column = trim($matches[1]);
                $alias = trim($matches[2]);
            }

            $variable = null;

            if ($column === '*') {
                $variable = 'n';
            } elseif (preg_match('/^([A-Za-z_][A-Za-z0-9_]*)\.\*$/', $column, $matches) === 1) {
                $variable = $this->variableFor($matches[1], $query) ?? 'n';
            } elseif (! str_contains($column, '.')) {
                $variable = $this->variableFor($column, $query);
            }

            if ($variable !== null) {
                $keys[] = $alias ?? $variable;
            }
        }

        return $keys;
    }

    /**
     * Cypher variable a table name, alias or variable resolves to, or null.
     *
     * Mirrors Neo4jQueryGrammar::compileVariableMap(): a join's variable (its
     * alias, or its label when unaliased) names that join; otherwise the from()
     * label and alias map to "n"; otherwise a label joined under an alias maps to
     * the last such join.
     */
    private function variableFor(string $name, Builder $query): ?string
    {
        if ($name === 'n') {
            return 'n';
        }

        $joins = [];

        foreach ($query->joins ?? [] as $join) {
            $table = $this->parseTable($join->table ?? null);

            if ($table === null) {
                continue;
            }

            $joinVariable = $table['alias'] ?? $table['name'];

            if ($name === $joinVariable) {
                return $joinVariable;
            }

            $joins[] = $table;
        }

        $from = $this->parseTable($query->from ?? null);

        if ($from !== null && ($name === $from['name'] || $name === $from['alias'])) {
            return 'n';
        }

        $variable = null;

        foreach ($joins as $table) {
            if ($name === $table['name']) {
                $variable = $table['alias'] ?? $table['name'];
            }
        }

        return $variable;
    }

    /**
     * @return array{name: string, alias: string|null}|null
     */
    private function parseTable(mixed $table): ?array
    {
        if (! is_string($table) || $table === '') {
            return null;
        }

        if (preg_match('/^(.+?)\s+as\s+(.+)$/i', $table, $matches) === 1) {
            return ['name' => trim($matches[1]), 'alias' => trim($matches[2])];
        }

        return ['name' => $table, 'alias' => null];
    }

    private function normalizeValue(mixed $value): mixed
    {
        if ($value instanceof DateTime || $value instanceof DateTimeZoneId) {
            return $value->toDateTime();
        }

        return $value;
    }
}
