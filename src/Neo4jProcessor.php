<?php

namespace Neo4j\Neo4jLaravel;

use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Processors\Processor;
use Laudis\Neo4j\Contracts\CypherSequence;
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
     * @param  array  $results
     * @return list<array{name: string, schema: null, size: null, comment: null, collation: null, engine: null}>
     */
    #[\Override]
    public function processTables($results)
    {
        return array_map(function ($result) {
            $result = (object) $result;

            return [
                'name' => (string) $result->name,
                'schema' => null,
                'size' => null,
                'comment' => null,
                'collation' => null,
                'engine' => null,
            ];
        }, $results);
    }

    /**
     * @param  array  $results
     * @return list<array{name: string, type: string|null, type_name: string|null, nullable: bool, default: mixed, auto_increment: bool, comment: string|null, generation: null}>
     */
    #[\Override]
    public function processColumns($results)
    {
        return array_map(function ($result) {
            $result = (object) $result;
            $types = $result->type ?? null;
            $typeName = null;

            if ($types instanceof CypherSequence) {
                $types = $types->toArray();
            }

            if (is_array($types) && $types !== []) {
                $typeName = implode('|', array_map('strval', $types));
            } elseif (is_string($types)) {
                $typeName = $types;
            }

            return [
                'name' => (string) $result->name,
                'type' => $typeName,
                'type_name' => $typeName,
                'nullable' => (bool) ($result->nullable ?? true),
                'default' => $result->default ?? null,
                'auto_increment' => false,
                'comment' => $result->comment ?? null,
                'generation' => null,
            ];
        }, $results);
    }

    /**
     * @param  array  $results
     * @return list<array{name: string, columns: list<string>, type: string, unique: bool, primary: bool}>
     */
    #[\Override]
    public function processIndexes($results)
    {
        return array_map(function ($result) {
            $result = (object) $result;
            $properties = $result->properties ?? [];

            if ($properties instanceof CypherSequence) {
                $properties = $properties->toArray();
            }

            if (! is_array($properties)) {
                $properties = $properties === null ? [] : [$properties];
            }

            $type = strtolower((string) ($result->type ?? 'range'));
            $unique = (bool) ($result->unique ?? false);
            $name = (string) $result->name;

            return [
                'name' => $name,
                'columns' => array_values(array_map('strval', $properties)),
                'type' => $type,
                'unique' => $unique,
                // Neo4j has no distinct PRIMARY KEY index kind. Phase 1 maps Laravel
                // ->primary() to a uniqueness constraint named *_primary; treat only
                // that naming convention as primary (custom uniques ending in
                // "_primary" would also match — prefer grammar default names).
                'primary' => $unique && str_ends_with(strtolower($name), '_primary'),
            ];
        }, $results);
    }

    /**
     * @param  array  $results
     * @return list<array{name: string, type: string, entity_type: string, columns: list<string>, labels_or_types: list<string>}>
     */
    public function processConstraints($results): array
    {
        return array_map(function ($result) {
            $result = (object) $result;
            $properties = $result->properties ?? [];
            $owners = $result->labelsOrTypes ?? [];

            if ($properties instanceof CypherSequence) {
                $properties = $properties->toArray();
            }

            if ($owners instanceof CypherSequence) {
                $owners = $owners->toArray();
            }

            if (! is_array($properties)) {
                $properties = $properties === null ? [] : [$properties];
            }

            if (! is_array($owners)) {
                $owners = $owners === null ? [] : [$owners];
            }

            return [
                'name' => (string) $result->name,
                'type' => strtolower((string) ($result->type ?? '')),
                'entity_type' => strtolower((string) ($result->entityType ?? '')),
                'columns' => array_values(array_map('strval', $properties)),
                'labels_or_types' => array_values(array_map('strval', $owners)),
            ];
        }, $results);
    }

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
