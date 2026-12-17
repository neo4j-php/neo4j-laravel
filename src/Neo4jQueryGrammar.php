<?php

namespace Neo4j\Neo4jLaravel;

use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\Grammar;
use InvalidArgumentException;
use Neo4j\Neo4jLaravel\Support\Neo4jSchemaNames;
use RuntimeException;
use WikibaseSolutions\CypherDSL\Expressions\Operators\In;
use WikibaseSolutions\CypherDSL\Expressions\Parameter;
use WikibaseSolutions\CypherDSL\Expressions\Property;
use WikibaseSolutions\CypherDSL\Patterns\Node;
use WikibaseSolutions\CypherDSL\Query;
use WikibaseSolutions\CypherDSL\Types\PropertyTypes\BooleanType;

/**
 * Neo4j Cypher query grammar backed by php-cypher-dsl.
 *
 * Supported today (select path):
 *   - from() / table() -> MATCH (n:Label)
 *   - join()           -> MATCH (n:Label), (join:JoinLabel) + equality WHERE
 *                        (cartesian-product style for inner/cross)
 *   - leftJoin()       -> MATCH (n) OPTIONAL MATCH (join) WHERE <ON>
 *   - rightJoin()      -> MATCH (join) OPTIONAL MATCH (n) WHERE <ON>
 *                        (a rightJoin cannot be combined with other joins; only one per query)
 *                        count(*) on a right join stays count(*) so null n rows count
 *                        Join variables must be unique and must not be "n". A self-join
 *                        needs an alias on at least one side, as in SQL: the bare label
 *                        names whichever side is unaliased. With an outer join the same label
 *                        cannot be joined twice under different aliases; inner-only
 *                        queries keep allowing that, and skip an identical repeated join
 *   - matchRelationship(type, relatedLabel) -> MATCH (n:Label)-[rel:Type]-(related:Related)
 *     (direction markers Type> / <Type; optional WHERE-only related-node closure;
 *      further calls add patterns that share n;
 *      hop quantifiers Type*1..3 / Type* / Type*2 for variable-length paths)
 *   - matchPath(alias, type, relatedLabel) -> MATCH alias = (n)-[rel:Type*...]->(related)
 *   - joinRelationship(...) -> same Cypher as matchRelationship (graph edge, not property join)
 *     Default RETURN is n (select rel/related/path explicitly for graph rows)
 *     With a relationship MATCH, count(*) -> count(n) counts paths (not distinct nodes)
 *   - insertRelationship() -> MATCH nodes by property maps + CREATE directed relationship
 *     (CREATE not MERGE; builder where() is ignored)
 *   - select(columns)  -> RETURN n.col, ... (including `as` aliases / table.*)
 *   - where (Basic, Null, NotNull, In, NotIn, Between/NotBetween, Nested,
 *            Column, raw, Date, Time, Day, Month, Year)
 *   - whereVectorSimilarTo -> CALL db.index.vector.queryNodes when there are no other WHERE
 *     clauses and a limit is set (k = limit + offset is exact). Otherwise MATCH + WHERE with
 *     vector.similarity.cosine|euclidean() scoring (exact; cost is a label scan). The same
 *     boolean chain is kept, and limit(0) returns no rows while an omitted limit is unlimited.
 *   - aggregates, exists()
 *   - groupBy / having (basic; not combined with joins / relationships yet)
 *   - orderBy -> ORDER BY
 *   - limit   -> LIMIT
 *   - offset  -> SKIP
 *   - union / unionAll
 *   - whereIn / whereNotIn with subquery -> IN COLLECT { ... }
 *   - whereExists / whereNotExists -> EXISTS { ... } / NOT EXISTS { ... }
 *                        (the subquery may contain inner joins, e.g. belongsToMany pivots)
 *   - selectSub(count(*)) -> COUNT { ... } AS alias (Eloquent withCount)
 *   - insert   -> CREATE
 *   - update   -> MATCH / SET (including increment/decrement expressions)
 *   - delete   -> MATCH / DETACH DELETE
 *
 * @psalm-suppress PropertyNotSetInConstructor
 */
final class Neo4jQueryGrammar extends Grammar
{
    private int $parameterIndex = 0;

    private int $subqueryIndex = 0;

    public function __construct()
    {
        // Connection may be injected via setConnection() on Laravel 12+.
    }

    /**
     * Whether this grammar supports Laravel vector-distance query methods.
     */
    public function supportsVectorDistance(): bool
    {
        return true;
    }

    /**
     * Compile a cosine-distance expression for the given embedding property.
     *
     * Laravel 13 uses this for pgvector; Neo4j vector search compiles the
     * full query via compileSelect() instead of embedding this in MATCH.
     */
    public function compileVectorDistanceExpression($column): string
    {
        $property = $this->compileColumn((string) $column)->toQuery();

        return "(1.0 - vector.similarity.cosine({$property}, \$queryVector))";
    }

    /**
     * Wrap a column so increment/decrement and columnize emit Cypher properties.
     *
     * @param  \Illuminate\Contracts\Database\Query\Expression|string  $value
     */
    #[\Override]
    public function wrap($value)
    {
        if ($this->isExpression($value)) {
            return $this->getValue($value);
        }

        if (! is_string($value) || $value === '') {
            return parent::wrap($value);
        }

        if ($value === '*') {
            return '*';
        }

        return $this->compileColumn($value)->toQuery();
    }

    #[\Override]
    protected function wrapValue($value)
    {
        if ($value === '*') {
            return $value;
        }

        $this->assertIdentifier($value);

        return $value;
    }

    #[\Override]
    public function compileSelect(Builder $query): string
    {
        $this->parameterIndex = 0;
        $this->subqueryIndex = 0;

        return $this->compileSelectBody($query);
    }

    /**
     * Compile a select without resetting the shared parameter counter (unions).
     */
    private function compileSelectBody(Builder $query): string
    {
        if ($query instanceof Neo4jQueryBuilder && $query->correlateFromVariable !== null) {
            throw new RuntimeException(
                'correlateFromVariable is only valid inside EXISTS / whereHas subqueries; do not set it on top-level queries.'
            );
        }

        if ($this->hasVectorSimilarity($query)) {
            if ($this->graphRelationships($query) !== []) {
                throw new RuntimeException('matchRelationship() cannot be combined with whereVectorSimilarTo().');
            }

            if ($this->hasSubquerySelect($query)) {
                throw new RuntimeException('withCount()/selectSub() cannot be combined with whereVectorSimilarTo() on Neo4j Query Builder yet.');
            }

            if (! empty($query->unions) || ! empty($query->groups) || ! empty($query->havings) || $query->aggregate !== null) {
                throw new RuntimeException('Vector similarity queries cannot be combined with union, groupBy, having, or aggregates.');
            }

            return $this->compileVectorSelect($query);
        }

        $sql = $this->compileMatchSelect($query);

        if (! empty($query->unions)) {
            foreach ($query->unions as $union) {
                $conjunction = ! empty($union['all']) ? ' UNION ALL ' : ' UNION ';
                $sql .= $conjunction.$this->compileMatchSelect($union['query']);
            }

            if (! empty($query->unionOrders)) {
                $orders = $this->compileOrders($query, $query->unionOrders);
                if ($orders !== '') {
                    $sql .= ' '.$orders;
                }
            }

            if (isset($query->unionOffset)) {
                $sql .= ' SKIP '.(int) $query->unionOffset;
            }

            if (isset($query->unionLimit)) {
                $sql .= ' LIMIT '.(int) $query->unionLimit;
            }
        }

        return $sql;
    }

    private function compileMatchSelect(Builder $query): string
    {
        if (! empty($query->joins) && $this->hasVectorSimilarity($query)) {
            throw new RuntimeException('Joins cannot be combined with whereVectorSimilarTo().');
        }

        $this->assertNoPropertyAccessOnListOrPathAliases($query);

        if (! empty($query->joins) && $this->graphRelationships($query) !== []) {
            throw new RuntimeException('matchRelationship() cannot be combined with join() on Neo4j Query Builder.');
        }

        $variables = $this->compileVariableMap($query);

        $plainSelect = $query->aggregate === null && empty($query->groups) && empty($query->havings);

        if (! $plainSelect && $this->hasSubquerySelect($query)) {
            throw new RuntimeException('withCount()/selectSub() cannot be combined with aggregates, groupBy or having on Neo4j Query Builder yet.');
        }

        // Laravel numbers bindings select-first, so compile the select list before
        // the MATCH/WHERE: parameters inside select subqueries then keep that order.
        $returnClause = $plainSelect ? $this->compileReturnClause($query, $variables) : null;

        if ($this->hasOuterJoins($query)) {
            $prefix = $this->compileOuterJoinMatchPrefix($query, $variables);
        } else {
            $prefix = $this->compileMatchPrefix($query);
            $where = $this->compileWhereExpression($this->mergeJoinWheres($query), $variables);

            if ($where !== null) {
                $prefix .= ' '.Query::new()->where($where)->build();
            }
        }

        if ($query->aggregate !== null) {
            return $this->compileAggregateSelect($query, $prefix, $variables);
        }

        if (! empty($query->groups) || ! empty($query->havings)) {
            if (! empty($query->joins) || $this->graphRelationships($query) !== []) {
                throw new RuntimeException('groupBy/having with joins or matchRelationship() is not supported on Neo4j Query Builder yet.');
            }

            return $this->compileGroupedSelect($query, $prefix, $variables);
        }

        $cypher = $prefix.' RETURN '.($returnClause ?? $this->compileReturnClause($query, $variables));

        $orders = $this->compileOrders($query, $query->orders ?? []);
        if ($orders !== '') {
            $cypher .= ' '.$orders;
        }

        if ($query->offset !== null) {
            $cypher .= ' SKIP '.(int) $query->offset;
        }

        if ($query->limit !== null) {
            $cypher .= ' LIMIT '.(int) $query->limit;
        }

        return $cypher;
    }

    /**
     * @return list<array{
     *     type: string,
     *     related: string,
     *     relationship: string,
     *     relatedAlias: string,
     *     direction: 'both'|'out'|'in'
     * }>
     */
    private function graphRelationships(Builder $query): array
    {
        return $query instanceof Neo4jQueryBuilder ? $query->graphRelationships : [];
    }

    /**
     * Map table / alias names to Cypher variables.
     *
     * The primary from() label is always bound to "n". Joined labels use their
     * table name (or explicit alias) as the variable, enabling cartesian joins:
     * MATCH (n:Role), (RoleUser:RoleUser) WHERE n.id = RoleUser.role_id
     *
     * matchRelationship() aliases map both the type/label and the Cypher
     * variable so where('bar2.status') and where('Bar2.status') both work.
     *
     * Primary from()/alias mappings are never overwritten when the related
     * label matches the from label — use the related alias for the other node.
     * Joins that reuse a Cypher variable for a different label, alias the join
     * as "n", or join the from() label with neither side aliased throw instead of
     * compiling. A self-join follows SQL naming: the from() alias always maps to
     * "n", and the bare label maps to whichever side is unaliased.
     *
     * Queries with only inner/cross joins keep the lenient behaviour they always
     * had: repeating an identical join (same variable and label) is a no-op, and
     * one label may be joined under several aliases (the bare label then maps to
     * the last one). Queries with a leftJoin()/rightJoin() are strict about both,
     * because OPTIONAL MATCH needs one unambiguous variable per join.
     *
     * @return array<string, string>
     */
    private function compileVariableMap(Builder $query): array
    {
        $from = $this->parseTableName($query->from);
        $relationships = $this->graphRelationships($query);
        $correlateFrom = $query instanceof Neo4jQueryBuilder ? $query->correlateFromVariable : null;

        // whereHas / EXISTS correlation: from() is the related label; left node is the parent variable.
        if ($correlateFrom !== null && $relationships !== []) {
            $this->assertIdentifier($correlateFrom);
            $relatedAlias = $relationships[array_key_last($relationships)]['relatedAlias'];
            $map = [
                '' => $relatedAlias,
                $from['name'] => $relatedAlias,
                $correlateFrom => $correlateFrom,
            ];

            // Root outer node stays addressable as `n` even when correlating from a nested alias.
            if ($correlateFrom !== 'n') {
                $map['n'] = 'n';
            }

            if ($from['alias'] !== null) {
                $map[$from['alias']] = $relatedAlias;
            }

            foreach ($relationships as $relationship) {
                $this->assertIdentifier($relationship['relationship']);
                $this->assertIdentifier($relationship['relatedAlias']);
                $this->assertIdentifier($relationship['type']);
                $this->assertLabel($relationship['related']);

                $map[$relationship['type']] = $relationship['relationship'];
                $map[$relationship['relationship']] = $relationship['relationship'];
                $map[$relationship['related']] = $relationship['relatedAlias'];
                $map[$relationship['relatedAlias']] = $relationship['relatedAlias'];

                $pathAlias = $relationship['pathAlias'] ?? null;
                if (is_string($pathAlias) && $pathAlias !== '') {
                    $this->assertIdentifier($pathAlias);
                    $map[$pathAlias] = $pathAlias;
                }
            }

            return $map;
        }

        $map = [
            '' => 'n',
            $from['name'] => 'n',
        ];

        $strict = $this->hasOuterJoins($query);
        $usedVariables = ['n' => true];
        $joinLabels = [];

        if ($from['alias'] !== null) {
            $map[$from['alias']] = 'n';
            $usedVariables[$from['alias']] = true;
        }

        foreach ($this->joinEntries($query) as $entry) {
            $table = $entry['table'];
            $variable = $entry['variable'];
            $this->assertIdentifier($variable);

            if (! $strict && ($joinLabels[$variable] ?? null) === $table['name']) {
                // compileMatchPrefix() emits this pattern once and keeps every ON condition.
                continue;
            }

            $this->assertJoinVariable($variable, $usedVariables, $map, $table, $from['alias'] !== null, $strict);
            $usedVariables[$variable] = true;
            $joinLabels[$variable] = $table['name'];

            // As in SQL, the bare label names the unaliased join (or the unaliased
            // from()) and an aliased join of the same label never takes it over.
            $labelOwner = $map[$table['name']] ?? null;
            if ($variable === $table['name'] || ($labelOwner !== 'n' && $labelOwner !== $table['name'])) {
                $map[$table['name']] = $variable;
            }

            if ($table['alias'] !== null && ($map[$table['alias']] ?? null) !== 'n') {
                $map[$table['alias']] = $variable;
            }
        }

        foreach ($relationships as $relationship) {
            $this->assertIdentifier($relationship['relationship']);
            $this->assertIdentifier($relationship['relatedAlias']);
            $this->assertIdentifier($relationship['type']);
            $this->assertLabel($relationship['related']);

            if (! array_key_exists($relationship['type'], $map)) {
                $map[$relationship['type']] = $relationship['relationship'];
            }
            $map[$relationship['relationship']] = $relationship['relationship'];

            if (! array_key_exists($relationship['related'], $map)) {
                $map[$relationship['related']] = $relationship['relatedAlias'];
            }
            $map[$relationship['relatedAlias']] = $relationship['relatedAlias'];

            $pathAlias = $relationship['pathAlias'] ?? null;
            if (is_string($pathAlias) && $pathAlias !== '') {
                $this->assertIdentifier($pathAlias);
                $map[$pathAlias] = $pathAlias;
            }
        }

        return $map;
    }

    /**
     * @return array{name: string, alias: string|null}
     */
    private function parseTableName(mixed $table): array
    {
        if (! is_string($table) || $table === '') {
            throw new InvalidArgumentException('Neo4j Query Builder requires a node label via from()/table().');
        }

        if (preg_match('/^(.+?)\s+as\s+(.+)$/i', $table, $matches) === 1) {
            $name = trim($matches[1]);
            $alias = trim($matches[2]);
            $this->assertLabel($name);
            $this->assertIdentifier($alias);

            return ['name' => $name, 'alias' => $alias];
        }

        $this->assertLabel($table);

        return ['name' => $table, 'alias' => null];
    }

    private function compileMatchPrefix(Builder $query): string
    {
        $from = $this->parseTableName($query->from);
        $relationships = $this->graphRelationships($query);

        if ($relationships !== [] && ! empty($query->joins)) {
            throw new RuntimeException('matchRelationship() cannot be combined with join() on Neo4j Query Builder.');
        }

        if ($relationships !== []) {
            $patterns = [];
            $correlateFrom = $query instanceof Neo4jQueryBuilder ? $query->correlateFromVariable : null;
            $labelFromNode = $correlateFrom === null;
            $fromVariable = $correlateFrom ?? 'n';

            foreach ($relationships as $index => $relationship) {
                $patterns[] = $this->compileRelationshipPattern(
                    $from['name'],
                    $relationship,
                    $labelFromNode && $index === 0,
                    $fromVariable,
                );
            }

            return 'MATCH '.implode(', ', $patterns);
        }

        $patterns = ['(n:'.$from['name'].')'];
        $seen = ['n' => true];

        foreach ($this->joinEntries($query) as $entry) {
            $variable = $entry['variable'];

            // An identical join repeated on an inner-only query is emitted once;
            // compileVariableMap() has already rejected every other collision.
            if (isset($seen[$variable])) {
                continue;
            }

            $seen[$variable] = true;
            $patterns[] = "({$variable}:{$entry['table']['name']})";
        }

        return 'MATCH '.implode(', ', $patterns);
    }

    /**
     * @param  array{
     *     type: string,
     *     related: string,
     *     relationship: string,
     *     relatedAlias: string,
     *     direction?: 'both'|'out'|'in',
     *     minHops?: int|null,
     *     maxHops?: int|null,
     *     variableLength?: bool,
     *     pathAlias?: string|null
     * }  $relationship
     */
    private function compileRelationshipPattern(
        string $fromLabel,
        array $relationship,
        bool $labelFromNode,
        string $fromVariable = 'n',
    ): string {
        $this->assertIdentifier($relationship['type']);
        $this->assertIdentifier($relationship['relationship']);
        $this->assertIdentifier($relationship['relatedAlias']);
        $this->assertIdentifier($fromVariable);
        $this->assertLabel($relationship['related']);

        $left = $labelFromNode ? "({$fromVariable}:{$fromLabel})" : "({$fromVariable})";
        $length = $this->compileRelationshipLength($relationship);
        $rel = "[{$relationship['relationship']}:{$relationship['type']}{$length}]";
        $related = "({$relationship['relatedAlias']}:{$relationship['related']})";
        $direction = $relationship['direction'] ?? 'both';

        $pattern = match ($direction) {
            'out' => "{$left}-{$rel}->{$related}",
            'in' => "{$left}<-{$rel}-{$related}",
            default => "{$left}-{$rel}-{$related}",
        };

        $pathAlias = $relationship['pathAlias'] ?? null;
        if (is_string($pathAlias) && $pathAlias !== '') {
            $this->assertIdentifier($pathAlias);

            return "{$pathAlias} = {$pattern}";
        }

        return $pattern;
    }

    /**
     * @param  array{
     *     minHops?: int|null,
     *     maxHops?: int|null,
     *     variableLength?: bool
     * }  $relationship
     */
    private function compileRelationshipLength(array $relationship): string
    {
        if (! ($relationship['variableLength'] ?? false)) {
            return '';
        }

        $min = $relationship['minHops'] ?? null;
        $max = $relationship['maxHops'] ?? null;

        if ($min === null && $max === null) {
            return '*';
        }

        if ($min !== null && $max !== null && $min === $max) {
            return '*'.$min;
        }

        return '*'.($min ?? '').'..'.($max ?? '');
    }

    /**
     * Whether the query uses left/right (outer) joins that need OPTIONAL MATCH.
     */
    private function hasOuterJoins(Builder $query): bool
    {
        foreach ($this->joinEntries($query) as $entry) {
            if ($entry['type'] === 'left' || $entry['type'] === 'right') {
                return true;
            }
        }

        return false;
    }

    /**
     * Normalize Laravel join type strings to inner|cross|left|right.
     *
     * Any other type (full outer joins included) throws.
     */
    private function normalizeJoinType(string $type): string
    {
        $normalized = strtolower(trim($type));

        return match ($normalized) {
            'left', 'left outer' => 'left',
            'right', 'right outer' => 'right',
            'inner', 'cross' => $normalized,
            'outer', 'full', 'full outer' => throw new RuntimeException(
                "Unsupported join type for Neo4j Query Builder: {$normalized} (use leftJoin/rightJoin)."
            ),
            default => throw new RuntimeException("Unsupported join type for Neo4j Query Builder: {$type}"),
        };
    }

    /**
     * Compile left/right joins as sequential MATCH / OPTIONAL MATCH clauses.
     *
     * Join ON predicates stay with their OPTIONAL MATCH. Query WHERE clauses
     * are applied after WITH so they follow SQL post-join filter semantics.
     *
     * @param  array<string, string>  $variables
     */
    private function compileOuterJoinMatchPrefix(Builder $query, array $variables): string
    {
        $entries = $this->joinEntries($query);
        $rightJoins = array_values(array_filter(
            $entries,
            static fn (array $entry): bool => $entry['type'] === 'right',
        ));

        if (count($rightJoins) > 1) {
            throw new RuntimeException('Multiple right joins are not supported on Neo4j Query Builder yet.');
        }

        if ($rightJoins !== [] && count($entries) > 1) {
            throw new RuntimeException(
                'rightJoin cannot be combined with other joins on Neo4j Query Builder yet.'
            );
        }

        $cypher = $rightJoins !== []
            ? $this->compileRightJoinMatchClauses($query, $rightJoins[0], $variables)
            : $this->compileLeftJoinMatchClauses($query, $entries, $variables);

        $queryWheres = $query->wheres ?? [];
        if ($queryWheres === []) {
            return $cypher;
        }

        // compileVariableMap() has already rejected duplicate join variables and
        // the reserved "n", so every join adds exactly one new variable.
        $cypher .= ' WITH '.implode(', ', ['n', ...array_column($entries, 'variable')]);
        $where = $this->compileWhereExpression($queryWheres, $variables);

        if ($where !== null) {
            $cypher .= ' '.Query::new()->where($where)->build();
        }

        return $cypher;
    }

    /**
     * from() required, left/inner joins as OPTIONAL MATCH / MATCH.
     *
     * @param  list<array{type: string, join: \Illuminate\Database\Query\JoinClause, table: array{name: string, alias: string|null}, variable: string}>  $entries
     * @param  array<string, string>  $variables
     */
    private function compileLeftJoinMatchClauses(Builder $query, array $entries, array $variables): string
    {
        $from = $this->parseTableName($query->from);
        $parts = ['MATCH (n:'.$from['name'].')'];
        $boundVariables = ['n'];
        $afterOptionalMatch = false;

        foreach ($entries as $entry) {
            $variable = $entry['variable'];
            $type = $entry['type'];
            $pattern = "({$variable}:{$entry['table']['name']})";

            if ($type !== 'left' && $afterOptionalMatch) {
                $parts[] = 'WITH '.implode(', ', $boundVariables);
                $afterOptionalMatch = false;
            }

            $clause = $type === 'left'
                ? 'OPTIONAL MATCH '.$pattern
                : 'MATCH '.$pattern;

            $onWhere = $this->compileWhereExpression($entry['join']->wheres ?? [], $variables);
            if ($onWhere !== null) {
                $clause .= ' '.Query::new()->where($onWhere)->build();
            }

            $parts[] = $clause;
            $boundVariables[] = $variable;

            if ($type === 'left') {
                $afterOptionalMatch = true;
            }
        }

        return implode(' ', $parts);
    }

    /**
     * Single rightJoin only; from() is required (preserved as OPTIONAL MATCH n).
     *
     * @param  array{type: string, join: \Illuminate\Database\Query\JoinClause, table: array{name: string, alias: string|null}, variable: string}  $rightJoin
     * @param  array<string, string>  $variables
     */
    private function compileRightJoinMatchClauses(Builder $query, array $rightJoin, array $variables): string
    {
        $from = $this->parseTableName($query->from);
        $parts = ['MATCH ('.$rightJoin['variable'].':'.$rightJoin['table']['name'].')'];

        $clause = 'OPTIONAL MATCH (n:'.$from['name'].')';
        $onWhere = $this->compileWhereExpression($rightJoin['join']->wheres ?? [], $variables);
        if ($onWhere !== null) {
            $clause .= ' '.Query::new()->where($onWhere)->build();
        }

        $parts[] = $clause;

        return implode(' ', $parts);
    }

    /**
     * Each join validated and parsed once, in declaration order.
     *
     * The single place that checks join types and rejects subquery joins, shared
     * by every join compile step so their rules and variable names cannot drift.
     *
     * @return list<array{type: string, join: \Illuminate\Database\Query\JoinClause, table: array{name: string, alias: string|null}, variable: string}>
     */
    private function joinEntries(Builder $query): array
    {
        $entries = [];

        foreach ($query->joins ?? [] as $join) {
            $type = $this->normalizeJoinType((string) $join->type);

            if (! is_string($join->table)) {
                throw new RuntimeException('Subquery and expression joins are not supported on Neo4j Query Builder.');
            }

            $table = $this->parseTableName($join->table);
            $entries[] = [
                'type' => $type,
                'join' => $join,
                'table' => $table,
                'variable' => $table['alias'] ?? $table['name'],
            ];
        }

        return $entries;
    }

    /**
     * Join ON conditions are column equalities; fold them into MATCH WHERE.
     *
     * @return list<array<string, mixed>>
     */
    private function mergeJoinWheres(Builder $query): array
    {
        $wheres = [];

        foreach ($query->joins ?? [] as $join) {
            foreach ($join->wheres ?? [] as $where) {
                $wheres[] = $where;
            }
        }

        foreach ($query->wheres ?? [] as $where) {
            $wheres[] = $where;
        }

        return $wheres;
    }

    private function assertLabel(string $label): void
    {
        if (! preg_match('/^[A-Za-z_][A-Za-z0-9_]*(?::[A-Za-z_][A-Za-z0-9_]*)*$/', $label)) {
            throw new InvalidArgumentException("Invalid Neo4j label: {$label}");
        }
    }

    /**
     * @param  array{function: string, columns: array<int, mixed>}  $aggregate
     * @param  array<string, string>  $variables
     */
    private function compileAggregateSelect(Builder $query, string $prefix, array $variables): string
    {
        $aggregate = $query->aggregate;
        $function = strtolower((string) $aggregate['function']);
        $this->assertIdentifier($function);

        $argument = $this->compileAggregateArgument(
            $function,
            $aggregate['columns'],
            (bool) $query->distinct,
            $variables,
            $this->drivingNodeCanBeNull($query),
        );
        $aggregateReturn = "{$function}({$argument}) AS aggregate";

        if (! empty($query->groups) || ! empty($query->havings)) {
            $withParts = $this->compileGroupExpressions($query, $variables);
            $withParts[] = $aggregateReturn;
            $cypher = $prefix.' WITH '.implode(', ', $withParts);

            if (! empty($query->havings)) {
                $cypher .= ' WHERE '.$this->compileNeo4jHavings($query);
            }

            $returnParts = [];
            foreach ($query->groups ?? [] as $group) {
                $returnParts[] = $this->groupAlias($group);
            }
            $returnParts[] = 'aggregate';

            return $cypher.' RETURN '.implode(', ', $returnParts);
        }

        return $prefix.' RETURN '.$aggregateReturn;
    }

    /**
     * @param  array<int, mixed>  $columns
     * @param  array<string, string>  $variables
     */
    private function compileAggregateArgument(
        string $function,
        array $columns,
        bool $distinct,
        array $variables = [],
        bool $drivingNodeCanBeNull = false,
    ): string {
        $column = $columns[0] ?? '*';

        if ($this->isExpression($column)) {
            $argument = $this->getValue($column);
        } elseif ($column === '*' || $column === 'n.*') {
            if ($function !== 'count') {
                throw new RuntimeException("Aggregate {$function}() requires a column on Neo4j Query Builder.");
            }

            // count(n) skips rows where the driving node is null. rightJoin
            // preserves the other side, so unmatched rows must use count(*).
            $argument = $drivingNodeCanBeNull ? '*' : 'n';
        } else {
            $argument = $this->compileColumn((string) $column, $variables)->toQuery();
        }

        if ($distinct && $argument !== 'n' && $argument !== '*') {
            return 'DISTINCT '.$argument;
        }

        return $argument;
    }

    /**
     * rightJoin binds from() with OPTIONAL MATCH, so n is null on unmatched rows.
     */
    private function drivingNodeCanBeNull(Builder $query): bool
    {
        foreach ($this->joinEntries($query) as $entry) {
            if ($entry['type'] === 'right') {
                return true;
            }
        }

        return false;
    }

    /**
     * Reject join variables Neo4j would reject or that would hide the driving node.
     *
     * A self-join needs an alias on at least one side, as in SQL. With an
     * unaliased from() the bare label stays on n; with an unaliased join it moves
     * to the join. Joining one label under two aliases throws when $strict (the
     * query has an outer join); inner-only queries allow it.
     *
     * @param  array<string, true>  $usedVariables
     * @param  array<string, string>  $map
     * @param  array{name: string, alias: string|null}  $table
     */
    private function assertJoinVariable(
        string $variable,
        array $usedVariables,
        array $map,
        array $table,
        bool $fromHasAlias,
        bool $strict,
    ): void {
        if ($variable === 'n') {
            throw new RuntimeException(
                'Join alias "n" collides with the driving node variable. Choose a different alias.'
            );
        }

        if (isset($usedVariables[$variable])) {
            throw new RuntimeException(
                "Join variable \"{$variable}\" is already used. Alias each join to a distinct Cypher variable."
            );
        }

        $alias = $table['alias'];
        if ($alias !== null && $alias !== $table['name'] && ($map[$alias] ?? null) === 'n') {
            throw new RuntimeException(
                "Join alias \"{$alias}\" collides with the from() label. Choose a different alias."
            );
        }

        if (($map[$table['name']] ?? null) === 'n') {
            $joinTakesLabel = $alias === null || $alias === $table['name'];

            if ($joinTakesLabel && ! $fromHasAlias) {
                throw new RuntimeException(
                    "Joining \"{$table['name']}\" to itself needs an alias on one side, "
                    ."for example from('{$table['name']} as u') or join('{$table['name']} as other', ...)."
                );
            }

            return;
        }

        $existing = $map[$table['name']] ?? null;
        $labelOwnedByUnaliasedJoin = $existing === $table['name'] || $variable === $table['name'];
        if ($strict && is_string($existing) && $existing !== $variable && ! $labelOwnedByUnaliasedJoin) {
            throw new RuntimeException(
                "Label \"{$table['name']}\" is already joined as \"{$existing}\". A label can only map to one Cypher variable."
            );
        }
    }

    /**
     * @param  array<string, string>  $variables
     */
    private function compileGroupedSelect(Builder $query, string $prefix, array $variables): string
    {
        $withParts = $this->compileGroupExpressions($query, $variables);

        foreach ($query->columns ?? [] as $column) {
            if (! is_string($column) || $column === '*') {
                continue;
            }

            $alias = $this->propertyName($column);
            $alreadyGrouped = false;
            foreach ($query->groups ?? [] as $group) {
                if (! $this->isExpression($group) && $this->propertyName((string) $group) === $alias) {
                    $alreadyGrouped = true;
                    break;
                }
            }

            if (! $alreadyGrouped) {
                $withParts[] = $this->compileColumn($column, $variables)->toQuery().' AS '.$alias;
            }
        }

        if ($withParts === []) {
            throw new RuntimeException('groupBy() requires at least one grouping column on Neo4j Query Builder.');
        }

        // Without an aggregate, DISTINCT is required so Cypher collapses rows like SQL GROUP BY.
        $cypher = $prefix.' WITH DISTINCT '.implode(', ', $withParts);

        if (! empty($query->havings)) {
            $cypher .= ' WHERE '.$this->compileNeo4jHavings($query);
        }

        $returnParts = [];
        foreach ($query->groups ?? [] as $group) {
            $returnParts[] = $this->groupAlias($group);
        }

        foreach ($query->columns ?? [] as $column) {
            if (! is_string($column) || $column === '*') {
                continue;
            }
            $alias = $this->propertyName($column);
            if (! in_array($alias, $returnParts, true)) {
                $returnParts[] = $alias;
            }
        }

        if ($returnParts === []) {
            $returnParts = array_map(fn ($group) => $this->groupAlias($group), $query->groups ?? []);
        }

        $cypher .= ' RETURN '.implode(', ', $returnParts);

        $orders = $this->compileOrders($query, $query->orders ?? []);
        if ($orders !== '') {
            $cypher .= ' '.$orders;
        }

        if ($query->offset !== null) {
            $cypher .= ' SKIP '.(int) $query->offset;
        }

        if ($query->limit !== null) {
            $cypher .= ' LIMIT '.(int) $query->limit;
        }

        return $cypher;
    }

    /**
     * @param  array<string, string>  $variables
     * @return list<string>
     */
    private function compileGroupExpressions(Builder $query, array $variables): array
    {
        $parts = [];

        foreach ($query->groups ?? [] as $group) {
            if ($this->isExpression($group)) {
                $parts[] = $this->getValue($group);

                continue;
            }

            $property = $this->compileColumn((string) $group, $variables)->toQuery();
            $parts[] = $property.' AS '.$this->propertyName((string) $group);
        }

        return $parts;
    }

    private function groupAlias(mixed $group): string
    {
        if ($this->isExpression($group)) {
            $value = trim($this->getValue($group));
            if (preg_match('/\s+AS\s+([A-Za-z_][A-Za-z0-9_]*)$/i', $value, $matches) === 1) {
                return $matches[1];
            }

            throw new RuntimeException('Raw groupBy expressions must end with AS alias for Neo4j Query Builder.');
        }

        return $this->propertyName((string) $group);
    }

    private function compileNeo4jHavings(Builder $query): string
    {
        $parts = [];

        foreach ($query->havings ?? [] as $having) {
            $boolean = strtolower((string) ($having['boolean'] ?? 'and'));
            $compiled = $this->compileHaving($having);
            $parts[] = ($parts === [] ? '' : strtoupper($boolean).' ').$compiled;
        }

        return implode(' ', $parts);
    }

    /**
     * @param  array<string, mixed>  $having
     */
    #[\Override]
    protected function compileHaving(array $having): string
    {
        return match ($having['type'] ?? null) {
            'Raw' => (string) $having['sql'],
            'Null' => $this->havingColumnName($having).' IS NULL',
            'NotNull' => $this->havingColumnName($having).' IS NOT NULL',
            'between' => $this->compileNeo4jHavingBetween($having),
            'Nested' => '('.$this->compileNeo4jHavings($having['query']).')',
            'Expression' => $this->getValue($having['column']),
            default => $this->compileNeo4jBasicHaving($having),
        };
    }

    /**
     * @param  array<string, mixed>  $having
     */
    private function compileNeo4jBasicHaving(array $having): string
    {
        $column = $this->havingColumnName($having);
        $operator = $this->normalizeComparisonOperator((string) $having['operator']);
        $parameter = '$'.$this->nextParameterName();

        return "{$column} {$operator} {$parameter}";
    }

    /**
     * @param  array<string, mixed>  $having
     */
    private function compileNeo4jHavingBetween(array $having): string
    {
        $column = $this->havingColumnName($having);
        $low = '$'.$this->nextParameterName();
        $high = '$'.$this->nextParameterName();
        $clause = "{$column} >= {$low} AND {$column} <= {$high}";

        return ! empty($having['not']) ? "NOT ({$clause})" : $clause;
    }

    /**
     * @param  array<string, mixed>  $having
     */
    private function havingColumnName(array $having): string
    {
        $column = $having['column'] ?? null;

        if ($this->isExpression($column)) {
            return $this->getValue($column);
        }

        $name = (string) $column;

        if (str_contains($name, '.')) {
            return $this->propertyName($name);
        }

        $this->assertIdentifier($name);

        return $name;
    }

    /**
     * @param  array<string, string>  $variables
     */
    private function compileReturnClause(Builder $query, array $variables): string
    {
        $columns = $query->columns ?? null;
        $distinct = $query->distinct ? 'DISTINCT ' : '';

        if ($columns === null || $columns === [] || $columns === ['*']) {
            return $distinct.$this->compileDefaultReturn($query);
        }

        $parts = [];
        foreach ($columns as $column) {
            if ($column instanceof Neo4jSubquerySelect) {
                $parts[] = $this->compileSubquerySelect($column, $variables);

                continue;
            }

            if ($this->isExpression($column)) {
                $parts[] = $this->getValue($column);

                continue;
            }

            if (! is_string($column)) {
                return $distinct.$this->compileDefaultReturn($query);
            }

            if ($column === '*') {
                $parts[] = $this->compileDefaultReturn($query);

                continue;
            }

            $parts[] = $this->compileReturnColumn($column, $variables);
        }

        return $distinct.implode(', ', $parts);
    }

    private function compileDefaultReturn(Builder $query): string
    {
        return 'n';
    }

    /**
     * @param  array<string, string>  $variables
     */
    private function compileReturnColumn(string $column, array $variables): string
    {
        $alias = null;

        if (preg_match('/^(.+?)\s+as\s+(.+)$/i', $column, $matches) === 1) {
            $column = trim($matches[1]);
            $alias = trim($matches[2]);
            $this->assertIdentifier($alias);
        }

        if ($column === '*') {
            $expression = 'n';
        } elseif (preg_match('/^([A-Za-z_][A-Za-z0-9_]*)\.\*$/', $column, $matches) === 1) {
            $expression = $variables[$matches[1]] ?? 'n';
        } elseif (! str_contains($column, '.') && (isset($variables[$column]) || in_array($column, $variables, true))) {
            // Whole node / relationship variable (e.g. select bar2, foo).
            $expression = $variables[$column] ?? $column;
        } else {
            $expression = $this->compileColumn($column, $variables)->toQuery();
        }

        return $alias === null ? $expression : "{$expression} AS {$alias}";
    }

    /**
     * @param  array<int, array<string, mixed>>  $orders
     */
    #[\Override]
    public function compileOrders(Builder $query, $orders): string
    {
        if (empty($orders)) {
            return '';
        }

        $variables = $this->compileVariableMap($query);
        $parts = [];
        foreach ($orders as $order) {
            if ($this->isExpression($order['column'] ?? null)) {
                $column = $this->getValue($order['column']);
            } else {
                $columnName = (string) $order['column'];
                $selectAlias = empty($query->groups) ? $this->selectListAlias($query, $columnName) : null;

                if ($selectAlias !== null) {
                    // A name returned by this query (withCount alias or `... as alias`)
                    // is not a node property, so order by the returned alias.
                    $column = $selectAlias;
                } else {
                    // After WITH aliases (groupBy), order by the alias when present.
                    $column = ! empty($query->groups) && ! str_contains($columnName, '.')
                        ? $this->propertyName($columnName)
                        : $this->compileColumn($columnName, $variables)->toQuery();
                }
            }
            $direction = strtolower((string) ($order['direction'] ?? 'asc')) === 'desc' ? 'DESC' : 'ASC';
            $parts[] = "{$column} {$direction}";
        }

        return 'ORDER BY '.implode(', ', $parts);
    }

    #[\Override]
    public function compileWheres(Builder $query): string
    {
        $this->parameterIndex = 0;
        $this->subqueryIndex = 0;

        $wheres = $this->mergeJoinWheres($query);

        if ($wheres === []) {
            return '';
        }

        $expression = $this->compileWhereExpression($wheres, $this->compileVariableMap($query));

        return $expression === null ? '' : Query::new()->where($expression)->build();
    }

    #[\Override]
    public function compileExists(Builder $query): string
    {
        $this->parameterIndex = 0;
        $this->subqueryIndex = 0;

        if ($this->hasVectorSimilarity($query)) {
            throw new RuntimeException('exists() is not supported with whereVectorSimilarTo().');
        }

        if (! empty($query->joins) && $this->graphRelationships($query) !== []) {
            throw new RuntimeException('matchRelationship() cannot be combined with join() on Neo4j Query Builder.');
        }

        $variables = $this->compileVariableMap($query);

        if ($this->hasOuterJoins($query)) {
            $cypher = $this->compileOuterJoinMatchPrefix($query, $variables);
        } else {
            $cypher = $this->compileMatchPrefix($query);
            $where = $this->compileWhereExpression($this->mergeJoinWheres($query), $variables);

            if ($where !== null) {
                $cypher .= ' '.Query::new()->where($where)->build();
            }
        }

        return $cypher.' RETURN true AS exists LIMIT 1';
    }

    /**
     * @param  array<int, array<string, mixed>>  $wheres
     * @param  array<string, string>  $variables
     */
    private function compileWhereExpression(array $wheres, array $variables): ?BooleanType
    {
        $expression = null;

        foreach ($wheres as $where) {
            $clause = $this->compileWhereClause($where, $variables);

            if ($expression === null) {
                $expression = $clause;

                continue;
            }

            $expression = strtolower((string) ($where['boolean'] ?? 'and')) === 'or'
                ? $expression->or($clause)
                : $expression->and($clause);
        }

        return $expression;
    }

    /**
     * @param  array<string, mixed>  $where
     * @param  array<string, string>  $variables
     */
    private function compileWhereClause(array $where, array $variables): BooleanType
    {
        $type = $where['type'] ?? null;

        return match ($type) {
            'Basic' => $this->compileBasicWhere($where, $variables),
            'Null' => $this->compileColumn((string) $where['column'], $variables)->isNull(),
            'NotNull' => $this->compileColumn((string) $where['column'], $variables)->isNotNull(),
            'In' => $this->compileInWhere($where, $variables, false),
            'NotIn' => $this->compileInWhere($where, $variables, true),
            'InSub' => $this->compileInSubWhere($where, $variables, false),
            'NotInSub' => $this->compileInSubWhere($where, $variables, true),
            'Exists' => $this->compileExistsWhere($where, $variables, false),
            'NotExists' => $this->compileExistsWhere($where, $variables, true),
            'between' => $this->compileBetweenWhere($where, $variables),
            'Nested' => $this->compileNestedWhere($where, $variables),
            'Column' => $this->compileColumnWhere($where, $variables),
            'raw', 'Raw' => $this->compileRawWhere($where),
            'Date' => $this->compileDateWhere($where, $variables, 'date'),
            'Time' => $this->compileDateWhere($where, $variables, 'time'),
            'Day' => $this->compileDatePartWhere($where, $variables, 'day'),
            'Month' => $this->compileDatePartWhere($where, $variables, 'month'),
            'Year' => $this->compileDatePartWhere($where, $variables, 'year'),
            'VectorSimilar' => throw new RuntimeException('whereVectorSimilarTo() cannot be nested inside MATCH WHERE; it replaces the scan with a vector index query.'),
            default => throw new RuntimeException("Unsupported where type for Neo4j Query Builder: {$type}"),
        };
    }

    /**
     * @param  array<string, mixed>  $where
     * @param  array<string, string>  $variables
     */
    private function compileBasicWhere(array $where, array $variables): BooleanType
    {
        $column = $this->compileColumn((string) $where['column'], $variables);
        $operator = $this->normalizeOperator((string) $where['operator']);
        $param = $this->nextParameter();

        return match ($operator) {
            '=' => $column->equals($param),
            '<>' => $column->notEquals($param),
            '<' => $column->lt($param),
            '<=' => $column->lte($param),
            '>' => $column->gt($param),
            '>=' => $column->gte($param),
            'CONTAINS' => $column->contains($param),
            'STARTS WITH' => $column->startsWith($param),
            'ENDS WITH' => $column->endsWith($param),
            '=~' => $column->regex($param),
        };
    }

    /**
     * @param  array<string, mixed>  $where
     * @param  array<string, string>  $variables
     */
    private function compileColumnWhere(array $where, array $variables): BooleanType
    {
        $first = $this->compileColumn((string) $where['first'], $variables)->toQuery();
        $second = $this->compileColumn((string) $where['second'], $variables)->toQuery();
        $operator = $this->normalizeComparisonOperator((string) $where['operator']);

        return Query::rawExpression("{$first} {$operator} {$second}");
    }

    /**
     * @param  array<string, mixed>  $where
     */
    private function compileRawWhere(array $where): BooleanType
    {
        $sql = (string) $where['sql'];
        $sql = preg_replace_callback('/\?/', function (): string {
            return '$'.$this->nextParameterName();
        }, $sql) ?? $sql;

        return Query::rawExpression($sql);
    }

    /**
     * @param  array<string, mixed>  $where
     * @param  array<string, string>  $variables
     */
    private function compileDateWhere(array $where, array $variables, string $function): BooleanType
    {
        $column = $this->compileColumn((string) $where['column'], $variables)->toQuery();
        $operator = $this->normalizeComparisonOperator((string) $where['operator']);
        $parameter = '$'.$this->nextParameterName();
        $temporal = $this->temporalExpression($column);

        if ($function === 'date') {
            return Query::rawExpression("date({$temporal}) {$operator} date({$parameter})");
        }

        return Query::rawExpression("time({$temporal}) {$operator} time({$parameter})");
    }

    /**
     * @param  array<string, mixed>  $where
     * @param  array<string, string>  $variables
     */
    private function compileDatePartWhere(array $where, array $variables, string $part): BooleanType
    {
        $column = $this->compileColumn((string) $where['column'], $variables)->toQuery();
        $operator = $this->normalizeComparisonOperator((string) $where['operator']);
        $parameter = '$'.$this->nextParameterName();
        $temporal = $this->temporalExpression($column);

        return Query::rawExpression("{$temporal}.{$part} {$operator} toInteger({$parameter})");
    }

    private function temporalExpression(string $column): string
    {
        // Accept Neo4j temporal values or Laravel-style "Y-m-d H:i:s" strings.
        return "datetime(replace(toString({$column}), ' ', 'T'))";
    }

    /**
     * @param  array<string, mixed>  $where
     * @param  array<string, string>  $variables
     */
    private function compileInWhere(array $where, array $variables, bool $negate): BooleanType
    {
        $column = $this->compileColumn((string) $where['column'], $variables);
        $values = $where['values'] ?? [];

        if (count($values) === 1 && $this->isExpression($values[0])) {
            throw new RuntimeException(
                'Compiled whereIn subquery expressions are not supported on Neo4j Query Builder; '
                .'use the connection query builder so subqueries stay as builders (InSub).'
            );
        }

        $params = [];
        foreach ($values as $ignored) {
            $params[] = $this->nextParameter();
        }

        if ($params === []) {
            return Query::rawExpression($negate ? 'true' : 'false');
        }

        $clause = new In($column, Query::list($params));

        return $negate ? $clause->not() : $clause;
    }

    /**
     * @param  array<string, mixed>  $where
     * @param  array<string, string>  $variables
     */
    private function compileInSubWhere(array $where, array $variables, bool $negate): BooleanType
    {
        $sub = $where['query'] ?? null;
        if (! $sub instanceof Builder) {
            throw new RuntimeException('Invalid whereIn subquery for Neo4j Query Builder.');
        }

        $column = $this->compileColumn((string) $where['column'], $variables)->toQuery();
        $subquery = $this->compileCollectSubquery($sub, $variables);
        $clause = $column.' IN COLLECT { '.$subquery.' }';

        return Query::rawExpression($negate ? 'NOT ('.$clause.')' : $clause);
    }

    /**
     * @param  array<string, mixed>  $where
     * @param  array<string, string>  $variables
     */
    private function compileExistsWhere(array $where, array $variables, bool $negate): BooleanType
    {
        $sub = $where['query'] ?? null;
        if (! $sub instanceof Builder) {
            throw new RuntimeException('Invalid whereExists subquery for Neo4j Query Builder.');
        }

        $body = $this->compileExistsSubqueryBody($sub, $variables);
        $clause = ($negate ? 'NOT EXISTS' : 'EXISTS').' { '.$body.' }';

        return Query::rawExpression($clause);
    }

    /**
     * @param  array<string, string>  $outerVariables
     */
    private function compileCollectSubquery(Builder $query, array $outerVariables): string
    {
        [$match, $subVariables] = $this->compileSubqueryMatch($query, $outerVariables);
        $cypher = $match;
        $where = $this->compileWhereExpression($this->mergeJoinWheres($query), $subVariables);

        if ($where !== null) {
            $cypher .= ' '.Query::new()->where($where)->build();
        }

        $columns = $query->columns ?? null;
        if (! is_array($columns) || count($columns) !== 1) {
            throw new RuntimeException('whereIn subquery must select exactly one column on Neo4j Query Builder.');
        }

        $column = $columns[0];
        $return = $this->isExpression($column)
            ? (string) $this->getValue($column)
            : $this->compileColumn((string) $column, $subVariables)->toQuery();

        return $cypher.' RETURN '.$return;
    }

    /**
     * @param  array<string, string>  $outerVariables
     */
    private function compileExistsSubqueryBody(Builder $query, array $outerVariables): string
    {
        [$match, $subVariables] = $this->compileSubqueryMatch($query, $outerVariables);
        $where = $this->compileWhereExpression($this->mergeJoinWheres($query), $subVariables);

        if ($where === null) {
            return $match;
        }

        return $match.' '.Query::new()->where($where)->build();
    }

    /**
     * Compile a select-list subquery (withCount) as a Cypher COUNT { } subquery
     * that can see the outer `n`.
     *
     * Only count(*) is supported; other aggregates (withSum, withMax, ...) would
     * need a different Cypher shape and throw instead of compiling wrongly.
     *
     * @param  array<string, string>  $outerVariables
     */
    private function compileSubquerySelect(Neo4jSubquerySelect $select, array $outerVariables): string
    {
        $this->assertIdentifier($select->alias);

        $columns = $select->query->columns ?? null;
        $isCount = is_array($columns)
            && count($columns) === 1
            && $this->isExpression($columns[0])
            && preg_match('/^count\(\s*\*\s*\)$/i', trim((string) $this->getValue($columns[0]))) === 1;

        if (! $isCount) {
            throw new RuntimeException(
                'Only count(*) select subqueries (withCount) are supported on Neo4j Query Builder yet; '
                .'withSum/withAvg/withMin/withMax/withExists are not.'
            );
        }

        if (! empty($select->query->groups) || ! empty($select->query->havings) || ! empty($select->query->unions)
            || $select->query->limit !== null || $select->query->offset !== null) {
            throw new RuntimeException('withCount() subqueries cannot use groupBy, having, union, limit or offset on Neo4j Query Builder.');
        }

        return 'COUNT { '.$this->compileExistsSubqueryBody($select->query, $outerVariables).' } AS '.$select->alias;
    }

    /**
     * The alias a select-list entry returns under, when $name is one of them.
     */
    private function selectListAlias(Builder $query, string $name): ?string
    {
        foreach ($query->columns ?? [] as $column) {
            if ($column instanceof Neo4jSubquerySelect && $column->alias === $name) {
                return $name;
            }

            if (is_string($column) && preg_match('/^(.+?)\s+as\s+(.+)$/i', $column, $matches) === 1
                && trim($matches[2]) === $name) {
                return $name;
            }
        }

        return null;
    }

    private function hasSubquerySelect(Builder $query): bool
    {
        foreach ($query->columns ?? [] as $column) {
            if ($column instanceof Neo4jSubquerySelect) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, string>  $outerVariables
     * @return array{0: string, 1: array<string, string>}
     */
    private function compileSubqueryMatch(Builder $query, array $outerVariables): array
    {
        $relationships = $this->graphRelationships($query);

        if ($relationships !== [] && ! empty($query->joins)) {
            throw new RuntimeException('matchRelationship() cannot be combined with join() on Neo4j Query Builder.');
        }

        // Graph existence / whereHas: correlate from the parent node via matchRelationship().
        if ($relationships !== [] && $query instanceof Neo4jQueryBuilder && $query->correlateFromVariable !== null) {
            $this->assertNoPropertyAccessOnListOrPathAliases($query);

            $from = $this->parseTableName($query->from);
            $fromVariable = $query->correlateFromVariable;
            $patterns = [];

            foreach ($relationships as $relationship) {
                $patterns[] = $this->compileRelationshipPattern(
                    $from['name'],
                    $relationship,
                    false,
                    $fromVariable,
                );
            }

            // Later keys win: related alias must own '' / related label, not outer `n`.
            $subVariables = array_merge($outerVariables, $this->compileVariableMap($query));
            $subVariables['n'] = 'n';

            return ['MATCH '.implode(', ', $patterns), $subVariables];
        }

        if ($relationships !== []) {
            throw new RuntimeException(
                'matchRelationship() inside subqueries requires correlateFromVariable (e.g. whereHas).'
            );
        }

        $from = $this->parseTableName($query->from);
        $variable = $from['alias'] ?? $from['name'];
        $this->assertIdentifier($variable);

        // Outer queries bind the primary label to `n`; avoid shadowing it or any
        // already-bound join/subquery variable (sq0, sq1, …).
        if ($variable === 'n' || in_array($variable, $outerVariables, true)) {
            $variable = $this->allocateSubqueryVariable($outerVariables);
        }

        $subVariables = $outerVariables;
        $subVariables[''] = $variable;

        if ($from['alias'] !== null) {
            $subVariables[$from['alias']] = $variable;

            // An aliased subquery table shadows its bare label, as in SQL. Laravel
            // aliases a self-relation (laravel_reserved_N) and then refers to the
            // outer table by its bare name, which must stay bound to the outer node.
            if (! isset($outerVariables[$from['name']])) {
                $subVariables[$from['name']] = $variable;
            }
        } else {
            $subVariables[$from['name']] = $variable;
        }

        $patterns = ['('.$variable.':'.$from['name'].')'];
        $taken = array_values($outerVariables);
        $taken[] = 'n';
        $taken[] = $variable;

        // Inner/cross joins (belongsToMany pivots, hasManyThrough) become extra
        // patterns in the same MATCH; their ON conditions are merged into the WHERE.
        foreach ($this->joinEntries($query) as $entry) {
            if ($entry['type'] !== 'inner' && $entry['type'] !== 'cross') {
                throw new RuntimeException('leftJoin()/rightJoin() inside subqueries is not supported on Neo4j Query Builder yet.');
            }

            $joinVariable = $entry['variable'];
            $this->assertIdentifier($joinVariable);

            if (in_array($joinVariable, $taken, true)) {
                $joinVariable = $this->allocateSubqueryVariable($taken);
            }

            $taken[] = $joinVariable;
            $patterns[] = '('.$joinVariable.':'.$entry['table']['name'].')';

            if ($entry['table']['alias'] !== null) {
                $subVariables[$entry['table']['alias']] = $joinVariable;

                if (! isset($subVariables[$entry['table']['name']])) {
                    $subVariables[$entry['table']['name']] = $joinVariable;
                }
            } else {
                $subVariables[$entry['table']['name']] = $joinVariable;
            }
        }

        return ['MATCH '.implode(', ', $patterns), $subVariables];
    }

    /**
     * @param  array<array-key, string>  $outerVariables
     */
    private function allocateSubqueryVariable(array $outerVariables): string
    {
        do {
            $candidate = 'sq'.$this->subqueryIndex;
            $this->subqueryIndex++;
        } while ($candidate === 'n' || in_array($candidate, $outerVariables, true));

        return $candidate;
    }

    /**
     * @param  array<string, mixed>  $where
     * @param  array<string, string>  $variables
     */
    private function compileBetweenWhere(array $where, array $variables): BooleanType
    {
        $column = $this->compileColumn((string) $where['column'], $variables);
        $low = $this->nextParameter();
        $high = $this->nextParameter();

        $clause = $column->gte($low)->and($column->lte($high));

        return ! empty($where['not']) ? $clause->not() : $clause;
    }

    /**
     * @param  array<string, mixed>  $where
     * @param  array<string, string>  $variables
     */
    private function compileNestedWhere(array $where, array $variables): BooleanType
    {
        $nested = $where['query'] ?? null;
        if (! $nested instanceof Builder) {
            throw new RuntimeException('Invalid nested where clause for Neo4j Query Builder.');
        }

        $expression = $this->compileWhereExpression($nested->wheres ?? [], $variables);

        if ($expression === null) {
            throw new RuntimeException('Nested where clause for Neo4j Query Builder cannot be empty.');
        }

        return $expression;
    }

    /**
     * @param  array<int, array<string, mixed>>  $wheres
     */
    private function hasVectorSimilarity(Builder $query): bool
    {
        foreach ($query->wheres ?? [] as $where) {
            if (($where['type'] ?? null) === 'VectorSimilar') {
                return true;
            }
        }

        return false;
    }

    /**
     * Compile whereVectorSimilarTo() into one of two shapes.
     *
     * Index path: a plain vector search with a limit and no other WHERE clauses.
     * db.index.vector.queryNodes() returns the top k neighbours and k = limit + offset
     * is exact, because nothing is filtered after the index.
     *
     * Scan path: filtered or unlimited searches. Nodes are filtered first, then scored
     * with vector.similarity.<function>(). Neo4j's index cannot apply WHERE clauses
     * before it picks its k candidates, so this path is exact at the cost of a label scan.
     */
    private function compileVectorSelect(Builder $query): string
    {
        if (! empty($query->joins)) {
            throw new RuntimeException('Joins cannot be combined with whereVectorSimilarTo().');
        }

        $variables = $this->compileVariableMap($query);
        $vectorWhere = null;
        $vectorParameter = null;
        $minSimilarityParameter = null;
        $entries = [];

        // Compile wheres in their original order so $pN names match getBindings().
        foreach ($query->wheres ?? [] as $where) {
            if (($where['type'] ?? null) === 'VectorSimilar') {
                if ($vectorWhere !== null) {
                    throw new RuntimeException('Only one whereVectorSimilarTo() clause is supported per query.');
                }

                $vectorWhere = $where;
                $vectorParameter = $this->nextParameterName();
                $minSimilarityParameter = $this->nextParameterName();
                $entries[] = ['where' => $where, 'clause' => null];

                continue;
            }

            $entries[] = ['where' => $where, 'clause' => $this->compileWhereClause($where, $variables)];
        }

        if ($vectorWhere === null || $vectorParameter === null || $minSimilarityParameter === null) {
            throw new RuntimeException('Vector similarity query is missing a whereVectorSimilarTo() clause.');
        }

        $limit = $query->limit;
        $offset = (int) ($query->offset ?? 0);
        $orderByScore = ! empty($vectorWhere['order']);
        $otherEntries = array_values(array_filter(
            $entries,
            static fn (array $entry): bool => ($entry['where']['type'] ?? null) !== 'VectorSimilar',
        ));

        if ($otherEntries === [] && $limit !== null) {
            return $this->compileVectorIndexSelect(
                $query,
                $vectorWhere,
                $vectorParameter,
                $minSimilarityParameter,
                (int) $limit,
                $offset,
                $orderByScore,
            );
        }

        return $this->compileVectorScanSelect(
            $query,
            $entries,
            $vectorWhere,
            $vectorParameter,
            $minSimilarityParameter,
            $offset,
            $orderByScore,
        );
    }

    /**
     * @param  array<string, mixed>  $vectorWhere
     */
    private function compileVectorIndexSelect(
        Builder $query,
        array $vectorWhere,
        string $vectorParameter,
        string $minSimilarityParameter,
        int $limit,
        int $offset,
        bool $orderByScore,
    ): string {
        $variables = $this->compileVariableMap($query);
        $column = $this->propertyName((string) $vectorWhere['column']);
        $index = $this->vectorIndexName($query, $column);
        // Index search requires k >= 1. limit(0) still returns no rows through LIMIT 0.
        $k = max(1, $limit + $offset);

        $cypher = sprintf(
            'CALL db.index.vector.queryNodes(\'%s\', %d, $%s) YIELD node AS n, score WHERE score >= $%s RETURN %s',
            $index,
            $k,
            $vectorParameter,
            $minSimilarityParameter,
            $this->compileVectorReturn($query, $variables)
        );

        return $cypher.$this->compileVectorTail($query, $orderByScore ? 'score DESC' : null, $offset, $limit);
    }

    /**
     * @param  array<int, array{where: array<string, mixed>, clause: BooleanType|null}>  $entries
     * @param  array<string, mixed>  $vectorWhere
     */
    private function compileVectorScanSelect(
        Builder $query,
        array $entries,
        array $vectorWhere,
        string $vectorParameter,
        string $minSimilarityParameter,
        int $offset,
        bool $orderByScore,
    ): string {
        $variables = $this->compileVariableMap($query);
        $function = $this->vectorSimilarityFunction($query);
        $property = $this->compileColumn((string) $vectorWhere['column'], $variables)->toQuery();
        // Guard like the index does: only float lists of the query's dimension are scored.
        // Anything else is null instead of failing the whole query (Neo4j raises an error
        // for a dimension mismatch, while the index silently skips those nodes).
        $score = sprintf(
            'CASE WHEN %1$s IS :: LIST<FLOAT NOT NULL> THEN CASE WHEN size(%1$s) = size($%2$s) '
                .'THEN vector.similarity.%3$s(%1$s, $%2$s) END END',
            $property,
            $vectorParameter,
            $function,
        );
        $limit = $query->limit;

        // A where chain that is only AND can filter before scoring. Once an OR is
        // present, scores must stay in one WHERE chain so OR branches keep their meaning.
        $hasOr = false;
        foreach (array_slice($entries, 1) as $entry) {
            if (strtolower((string) ($entry['where']['boolean'] ?? 'and')) === 'or') {
                $hasOr = true;

                break;
            }
        }

        $scoreCondition = Query::rawExpression("score >= \${$minSimilarityParameter}");
        $vectorEntry = ['where' => $vectorWhere, 'clause' => $scoreCondition];

        if ($hasOr) {
            $preFilter = null;
            // The entries always include the vector clause, so the fallback is never used.
            $postFilter = $this->foldWhereEntries(array_map(
                static fn (array $entry): array => ($entry['where']['type'] ?? null) === 'VectorSimilar'
                    ? $vectorEntry
                    : $entry,
                $entries,
            )) ?? $scoreCondition;
        } else {
            $preFilter = $this->foldWhereEntries(array_values(array_filter(
                $entries,
                static fn (array $entry): bool => ($entry['where']['type'] ?? null) !== 'VectorSimilar',
            )));
            $postFilter = $scoreCondition;
        }

        $cypher = $this->compileMatchPrefix($query);

        if ($preFilter !== null) {
            $cypher .= ' '.Query::new()->where($preFilter)->build();
        }

        $cypher .= " WITH n, {$score} AS score";
        $cypher .= ' '.Query::new()->where($postFilter)->build();

        $cypher .= ' RETURN '.$this->compileVectorReturn($query, $variables);

        // Nodes with a missing embedding can match an OR branch with a null score.
        // coalesce keeps them after every scored node in descending order.
        return $cypher.$this->compileVectorTail(
            $query,
            $orderByScore ? 'coalesce(score, -1.0) DESC' : null,
            $offset,
            $limit,
        );
    }

    /**
     * ORDER BY, SKIP and LIMIT shared by both vector shapes.
     *
     * A null $limit means unlimited and emits no LIMIT clause.
     */
    private function compileVectorTail(Builder $query, ?string $scoreOrder, int $offset, ?int $limit): string
    {
        $cypher = '';

        if ($scoreOrder !== null) {
            $cypher .= ' ORDER BY '.$scoreOrder;
        } else {
            $orders = $this->compileOrders($query, $query->orders ?? []);
            if ($orders !== '') {
                $cypher .= ' '.$orders;
            }
        }

        if ($offset > 0) {
            $cypher .= ' SKIP '.$offset;
        }

        if ($limit !== null) {
            $cypher .= ' LIMIT '.$limit;
        }

        return $cypher;
    }

    /**
     * Fold ordered where entries into one boolean expression, using each entry's
     * boolean the same way compileWhereExpression() does.
     *
     * @param  array<int, array{where: array<string, mixed>, clause: BooleanType|null}>  $entries
     */
    private function foldWhereEntries(array $entries): ?BooleanType
    {
        $expression = null;

        foreach ($entries as $entry) {
            $clause = $entry['clause'];

            if ($clause === null) {
                throw new RuntimeException('Internal error: where clause was not compiled.');
            }

            if ($expression === null) {
                $expression = $clause;

                continue;
            }

            $expression = strtolower((string) ($entry['where']['boolean'] ?? 'and')) === 'or'
                ? $expression->or($clause)
                : $expression->and($clause);
        }

        return $expression;
    }

    private function vectorSimilarityFunction(Builder $query): string
    {
        $function = $query instanceof Neo4jQueryBuilder ? $query->vectorSimilarityFunction : null;

        return $function === 'euclidean' ? 'euclidean' : 'cosine';
    }

    /**
     * RETURN list for vector queries: the normal select list plus the similarity score.
     *
     * @param  array<string, string>  $variables
     */
    private function compileVectorReturn(Builder $query, array $variables): string
    {
        return $this->compileReturnClause($query, $variables).', score';
    }

    private function vectorIndexName(Builder $query, string $column): string
    {
        $explicit = $query instanceof Neo4jQueryBuilder ? $query->vectorIndex : null;
        if (is_string($explicit) && $explicit !== '') {
            $this->assertIdentifier($explicit);

            return $explicit;
        }

        $hint = $query->indexHint ?? null;
        if (is_object($hint) && isset($hint->index) && is_string($hint->index) && $hint->index !== '') {
            $this->assertIdentifier($hint->index);

            return $hint->index;
        }

        // from() may carry an alias ("Document as d"); the index belongs to the label.
        // Same convention as Schema::node()->vector() / Neo4jSchemaNames::vectorIndex().
        $label = $this->parseTableName($query->from)['name'];
        $name = Neo4jSchemaNames::vectorIndex($label, $column);
        $this->assertIdentifier($name);

        return $name;
    }

    private function nextParameter(): Parameter
    {
        return Query::parameter($this->nextParameterName());
    }

    private function normalizeOperator(string $operator): string
    {
        $normalized = strtoupper(trim($operator));

        if ($normalized === '!=') {
            $normalized = '<>';
        }

        $allowed = [
            '=', '<>', '<', '<=', '>', '>=',
            'CONTAINS', 'STARTS WITH', 'ENDS WITH', '=~',
        ];

        if (! in_array($normalized, $allowed, true)) {
            throw new InvalidArgumentException("Unsupported operator for Neo4j Query Builder: {$operator}");
        }

        return $normalized;
    }

    private function normalizeComparisonOperator(string $operator): string
    {
        $normalized = trim($operator);

        if ($normalized === '!=') {
            $normalized = '<>';
        }

        $allowed = ['=', '<>', '<', '<=', '>', '>='];

        if (! in_array($normalized, $allowed, true)) {
            throw new InvalidArgumentException("Unsupported comparison operator for Neo4j Query Builder: {$operator}");
        }

        return $normalized;
    }

    private function compileNode(mixed $from): Node
    {
        $table = $this->parseTableName($from);

        return Query::node()
            ->withLabels(explode(':', $table['name']))
            ->withVariable('n');
    }

    /**
     * @param  array<string, string>  $variables
     */
    private function compileColumn(mixed $column, array $variables = []): Property
    {
        if (! is_string($column) || $column === '') {
            throw new InvalidArgumentException('Invalid column reference for Neo4j Query Builder.');
        }

        if (str_contains($column, '.')) {
            [$alias, $property] = explode('.', $column, 2);
            $this->assertIdentifier($alias);
            $this->assertIdentifier($property);

            // Eloquent qualifies keys with the model table/label (for example,
            // User.id). The primary from() label is bound to "n"; joined labels
            // keep their own Cypher variable from the variable map.
            $variable = $variables[$alias] ?? 'n';

            return Query::variable($variable)->property($property);
        }

        $this->assertIdentifier($column);

        return Query::variable($variables[''] ?? 'n')->property($column);
    }

    /**
     * Variable-length relationship aliases are lists and path aliases are paths —
     * property access like `r.since` / `p.foo` is invalid Cypher. Refuse at compile time.
     */
    private function assertNoPropertyAccessOnListOrPathAliases(Builder $query): void
    {
        if (! $query instanceof Neo4jQueryBuilder) {
            return;
        }

        /** @var array<string, string> $forbidden alias => kind */
        $forbidden = [];

        foreach ($query->graphRelationships as $relationship) {
            if ($relationship['variableLength'] ?? false) {
                $forbidden[$relationship['relationship']] = 'variable-length relationship';
            }

            $pathAlias = $relationship['pathAlias'] ?? null;
            if (is_string($pathAlias) && $pathAlias !== '') {
                $forbidden[$pathAlias] = 'path';
            }
        }

        if ($forbidden === []) {
            return;
        }

        $this->scanColumnsForForbiddenAliases($query->columns ?? null, $forbidden);
        $this->scanWheresForForbiddenAliases($query->wheres ?? [], $forbidden);

        if (is_array($query->aggregate) && isset($query->aggregate['columns']) && is_array($query->aggregate['columns'])) {
            $this->scanColumnsForForbiddenAliases($query->aggregate['columns'], $forbidden);
        }

        $this->scanColumnsForForbiddenAliases(
            array_values(array_filter($query->groups ?? [], 'is_string')),
            $forbidden
        );
        $this->scanWheresForForbiddenAliases($query->havings ?? [], $forbidden);

        foreach ($query->orders ?? [] as $order) {
            if (isset($order['column'])) {
                $this->assertColumnNotForbiddenAliasProperty((string) $order['column'], $forbidden);
            }
        }
    }

    /**
     * @param  array<string, string>  $forbidden
     * @param  list<mixed>|null  $columns
     */
    private function scanColumnsForForbiddenAliases(?array $columns, array $forbidden): void
    {
        if ($columns === null) {
            return;
        }

        foreach ($columns as $column) {
            if (is_string($column)) {
                $this->assertColumnNotForbiddenAliasProperty($column, $forbidden);
            }
        }
    }

    /**
     * @param  list<array<string, mixed>>  $wheres
     * @param  array<string, string>  $forbidden
     */
    private function scanWheresForForbiddenAliases(array $wheres, array $forbidden): void
    {
        foreach ($wheres as $where) {
            foreach (['column', 'first', 'second'] as $key) {
                if (isset($where[$key]) && is_string($where[$key])) {
                    $this->assertColumnNotForbiddenAliasProperty($where[$key], $forbidden);
                }
            }

            if (($where['type'] ?? null) === 'Nested' && isset($where['query']) && $where['query'] instanceof Builder) {
                $this->scanWheresForForbiddenAliases($where['query']->wheres ?? [], $forbidden);
            }
        }
    }

    /**
     * @param  array<string, string>  $forbidden
     */
    private function assertColumnNotForbiddenAliasProperty(string $column, array $forbidden): void
    {
        if (! str_contains($column, '.')) {
            return;
        }

        $alias = explode('.', $column, 2)[0];

        if (! isset($forbidden[$alias])) {
            return;
        }

        $kind = $forbidden[$alias];

        throw new RuntimeException(
            "Property access on {$kind} alias \"{$alias}\" is not supported "
            .'(Cypher binds variable-length relationships as lists and paths as path values). '
            .'Filter related-node properties, or use selectRaw()/whereRaw() with list/path functions '
            .'(e.g. ALL(x IN r WHERE ...) or length(p)).'
        );
    }

    private function assertIdentifier(string $identifier): void
    {
        if (! preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $identifier)) {
            throw new InvalidArgumentException("Invalid Neo4j identifier: {$identifier}");
        }
    }

    /**
     * @return list<string>
     */
    #[\Override]
    public function getOperators(): array
    {
        return [
            '=', '<', '>', '<=', '>=', '<>', '!=',
            'contains', 'starts with', 'ends with', '=~',
        ];
    }

    /**
     * @param  array<int|string, mixed>  $values
     * @return string
     */
    #[\Override]
    public function compileInsert(Builder $query, array $values)
    {
        $this->parameterIndex = 0;
        $label = $this->compileLabel($query->from);
        $nodes = [];

        foreach (array_values($values) as $index => $record) {
            $nodes[] = sprintf(
                '(n%d:%s %s)',
                $index,
                $label,
                $this->compilePropertyMap(array_keys($record))
            );
        }

        return 'CREATE '.implode(', ', $nodes);
    }

    /**
     * Compile a bulk upsert as a single UNWIND + MERGE statement.
     *
     * Rows travel as one `$rows` list parameter (see {@see Neo4jQueryBuilder::upsert()}),
     * so the Cypher does not grow with the number of rows. New nodes get every column;
     * nodes matched on $uniqueBy only get the $update columns. String-keyed $update
     * entries assign a raw expression or a bound value (`$u0`, `$u1`, …).
     *
     * @param  list<array<string, mixed>>  $values
     * @param  list<string>  $uniqueBy
     * @param  array<int|string, mixed>  $update
     */
    #[\Override]
    public function compileUpsert(Builder $query, array $values, array $uniqueBy, array $update)
    {
        $label = $this->compileLabel($query->from);
        $columns = array_keys($values[0] ?? []);

        $merge = [];
        foreach ($uniqueBy as $column) {
            $this->assertIdentifier($column);
            $merge[] = "{$column}: row.{$column}";
        }

        $onCreate = [];
        foreach (array_diff($columns, $uniqueBy) as $column) {
            $this->assertIdentifier($column);
            $onCreate[] = "n.{$column} = row.{$column}";
        }

        $onMatch = [];
        $parameter = 0;
        foreach ($update as $key => $value) {
            if (is_int($key)) {
                $column = (string) $value;
                $this->assertIdentifier($column);
                if (! in_array($column, $uniqueBy, true)) {
                    $onMatch[] = "n.{$column} = row.{$column}";
                }

                continue;
            }

            $this->assertIdentifier($key);
            $onMatch[] = "n.{$key} = ".($this->isExpression($value) ? $this->getValue($value) : '$u'.$parameter++);
        }

        $cypher = 'UNWIND $rows AS row MERGE (n:'.$label.' {'.implode(', ', $merge).'})';

        if ($onCreate !== []) {
            $cypher .= ' ON CREATE SET '.implode(', ', $onCreate);
        }

        if ($onMatch !== []) {
            $cypher .= ' ON MATCH SET '.implode(', ', $onMatch);
        }

        return $cypher;
    }

    /**
     * Compile MATCH + CREATE for a directed relationship between two existing nodes.
     *
     * @param  array{
     *     type: string,
     *     related: string,
     *     relationship: string,
     *     relatedAlias: string,
     *     direction: 'out'|'in',
     *     fromColumns: list<string>,
     *     toColumns: list<string>,
     *     propertyColumns: list<string>
     * }  $relationship
     */
    public function compileInsertRelationship(Builder $query, array $relationship): string
    {
        $this->parameterIndex = 0;

        $from = $this->parseTableName($query->from);
        $this->assertIdentifier($relationship['type']);
        $this->assertIdentifier($relationship['relationship']);
        $this->assertIdentifier($relationship['relatedAlias']);
        $this->assertLabel($relationship['related']);

        $fromNode = "(n:{$from['name']} ".$this->compilePropertyMap($relationship['fromColumns']).')';
        $relatedNode = "({$relationship['relatedAlias']}:{$relationship['related']} "
            .$this->compilePropertyMap($relationship['toColumns']).')';
        $relProps = $relationship['propertyColumns'] === []
            ? ''
            : ' '.$this->compilePropertyMap($relationship['propertyColumns']);
        $rel = "[{$relationship['relationship']}:{$relationship['type']}{$relProps}]";

        $create = match ($relationship['direction']) {
            'out' => "(n)-{$rel}->({$relationship['relatedAlias']})",
            'in' => "(n)<-{$rel}-({$relationship['relatedAlias']})",
            default => throw new InvalidArgumentException(
                'insertRelationship() requires a directed relationship type.'
            ),
        };

        return "MATCH {$fromNode}, {$relatedNode} CREATE {$create}";
    }

    /**
     * Compile a bulk relationship write as a single UNWIND statement over `$rows`.
     *
     * - create: MATCH both nodes, CREATE the relationship with its properties.
     * - merge:  MATCH both nodes, MERGE the relationship, SET its properties.
     * - sync:   rows are grouped per from node (`{from, targets: [{to, properties}]}`);
     *           relationships to unlisted nodes are deleted, listed ones are MERGEd.
     * - delete: DELETE the matched relationships (to every related node when
     *           there are no to columns); nodes are never deleted.
     *
     * @param  array{
     *     type: string,
     *     related: string,
     *     direction: 'out'|'in',
     *     fromColumns: list<string>,
     *     toColumns: list<string>,
     *     propertyColumns: list<string>
     * }  $relationship
     * @param  'create'|'merge'|'sync'|'delete'  $mode
     */
    public function compileRelationshipRows(Builder $query, array $relationship, string $mode): string
    {
        $from = $this->compileLabel($query->from);
        $type = $relationship['type'];
        $related = $relationship['related'];
        $this->assertIdentifier($type);
        $this->assertLabel($related);

        $edge = static fn (string $variable, string $target, string $properties = ''): string => $relationship['direction'] === 'out'
            ? "(n)-[{$variable}:{$type}{$properties}]->({$target})"
            : "(n)<-[{$variable}:{$type}{$properties}]-({$target})";

        $source = $mode === 'sync' ? 'target' : 'row';
        $relatedNode = $relationship['toColumns'] === []
            ? "related:{$related}"
            : "related:{$related} ".$this->compileRowPropertyMap($relationship['toColumns'], "{$source}.to");
        $properties = [];
        foreach ($relationship['propertyColumns'] as $column) {
            $this->assertIdentifier($column);
            $properties[$column] = "{$source}.properties.{$column}";
        }
        $set = $properties === []
            ? ''
            : ' SET '.implode(', ', array_map(static fn (string $column, string $value): string => "rel.{$column} = {$value}", array_keys($properties), $properties));

        $cypher = "UNWIND \$rows AS row MATCH (n:{$from} ".$this->compileRowPropertyMap($relationship['fromColumns'], 'row.from').')';

        return match ($mode) {
            'create' => $cypher." MATCH ({$relatedNode}) CREATE ".$edge(
                'rel',
                'related',
                $properties === [] ? '' : ' '.$this->compileRowPropertyMap($relationship['propertyColumns'], 'row.properties')
            ),
            'merge' => $cypher." MATCH ({$relatedNode}) MERGE ".$edge('rel', 'related').$set,
            'sync' => $cypher.' OPTIONAL MATCH '.$edge('stale', "other:{$related}")
                .' WHERE NOT any(target IN row.targets WHERE '
                .implode(' AND ', array_map(static fn (string $column): string => "other.{$column} = target.to.{$column}", $relationship['toColumns']))
                .') DELETE stale WITH DISTINCT n, row UNWIND row.targets AS target'
                ." MATCH ({$relatedNode}) MERGE ".$edge('rel', 'related').$set,
            'delete' => $cypher.' MATCH '.$edge('rel', $relatedNode).' DELETE rel',
        };
    }

    /**
     * @param  list<string>  $columns
     */
    private function compileRowPropertyMap(array $columns, string $source): string
    {
        $pairs = [];
        foreach ($columns as $column) {
            $this->assertIdentifier($column);
            $pairs[] = "{$column}: {$source}.{$column}";
        }

        return '{'.implode(', ', $pairs).'}';
    }

    /**
     * @param  array<string, mixed>  $values
     * @return string
     */
    #[\Override]
    public function compileUpdate(Builder $query, array $values)
    {
        $this->parameterIndex = 0;
        $this->subqueryIndex = 0;

        if (! empty($query->joins)) {
            throw new RuntimeException('Updates with joins are not supported on Neo4j Query Builder.');
        }

        if ($this->graphRelationships($query) !== []) {
            throw new RuntimeException('Updates with matchRelationship() are not supported on Neo4j Query Builder.');
        }

        $variables = $this->compileVariableMap($query);
        $node = $this->compileNode($query->from);
        $assignments = [];

        foreach ($values as $column => $value) {
            $property = $this->compileColumn((string) $column, $variables)->toQuery();

            if ($this->isExpression($value)) {
                $assignments[] = $property.' = '.$this->getValue($value);
            } else {
                $assignments[] = $property.' = $'.$this->nextParameterName();
            }
        }

        $cypher = Query::new()->match($node);
        $where = $this->compileWhereExpression($query->wheres ?? [], $variables);
        $prefix = $cypher->build();

        if ($where !== null) {
            $prefix .= ' '.Query::new()->where($where)->build();
        }

        return $prefix.' SET '.implode(', ', $assignments);
    }

    /**
     * @return string
     */
    #[\Override]
    public function compileDelete(Builder $query)
    {
        $this->parameterIndex = 0;
        $this->subqueryIndex = 0;

        if (! empty($query->joins)) {
            throw new RuntimeException('Deletes with joins are not supported on Neo4j Query Builder.');
        }

        if ($this->graphRelationships($query) !== []) {
            throw new RuntimeException('Deletes with matchRelationship() are not supported on Neo4j Query Builder.');
        }

        $variables = $this->compileVariableMap($query);
        $node = $this->compileNode($query->from);
        $cypher = Query::new()->match($node);
        $where = $this->compileWhereExpression($query->wheres ?? [], $variables);
        $prefix = $cypher->build();

        if ($where !== null) {
            $prefix .= ' '.Query::new()->where($where)->build();
        }

        return $prefix.' DETACH DELETE n';
    }

    /**
     * @param  list<string>  $columns
     */
    private function compilePropertyMap(array $columns): string
    {
        $properties = [];

        foreach ($columns as $column) {
            $properties[] = $this->propertyName($column).': $'.$this->nextParameterName();
        }

        return '{'.implode(', ', $properties).'}';
    }

    private function compileLabel(mixed $from): string
    {
        return $this->parseTableName($from)['name'];
    }

    private function nextParameterName(): string
    {
        return 'p'.$this->parameterIndex++;
    }

    private function propertyName(string $column): string
    {
        if (str_contains($column, '.')) {
            [, $property] = explode('.', $column, 2);
            $this->assertIdentifier($property);

            return $property;
        }

        $this->assertIdentifier($column);

        return $column;
    }
}
