<?php

namespace Neo4j\Neo4jLaravel\Schema;

use Closure;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;
use InvalidArgumentException;
use Laudis\Neo4j\Contracts\CypherSequence;
use Laudis\Neo4j\Exception\Neo4jException;
use Neo4j\Neo4jLaravel\Exceptions\DestructiveSchemaOperationException;
use Neo4j\Neo4jLaravel\Neo4jConnection;
use Neo4j\Neo4jLaravel\Neo4jProcessor;
use Neo4j\Neo4jLaravel\Neo4jSchemaGrammar;
use Neo4j\Neo4jLaravel\Support\Neo4jSchemaNames;
use RuntimeException;
use Throwable;

/**
 * Schema builder for Neo4j connections.
 *
 * Supports graph-native {@see node()} / {@see relationship()} and SQL-style
 * {@see create()} / {@see hasTable()} / {@see drop()} (tables map to labels).
 *
 * Neo4j is schemaless for properties: {@see create()} materializes **constraints
 * and indexes only**. Typed blueprint columns (`string()`, `integer()`, …) are
 * ignored for DDL — they do not create properties on nodes. A label is
 * considered to "exist" when nodes use it or when any index/constraint targets it
 * (so migrate:install works before any migration rows are inserted).
 *
 * {@see create()} requires at least one primary, unique, index, or fulltext so the
 * label is visible to {@see hasTable()} without inserting nodes.
 *
 * Destructive ops: {@see drop()} / {@see dropIfExists()} also `DETACH DELETE` all
 * nodes for that label (SQL DROP TABLE semantics). {@see dropAllTables()} wipes
 * **every** user constraint/index and **all** nodes in the connected database —
 * never call it on a shared Neo4j instance outside tests / migrate:fresh.
 * Prefer {@see dropSchema()} / {@see dropSchemaIfExists()} to remove indexes and
 * constraints for a label without deleting nodes.
 *
 * Blueprint `drop()` / `dropIfExists()` inside {@see table()} take the same full
 * cleanup path as {@see drop()}. `dropColumn` drops constraints/indexes that
 * reference the property before REMOVEing it from nodes.
 *
 * Phase 4 DX: {@see getTables()} / {@see getColumns()} / {@see getIndexes()} /
 * {@see getConstraints()} / {@see getRelationshipTypes()} and
 * {@see getSchemaStatus()} make graph schema inspectable like SQL Schema APIs
 * (plus Artisan `neo4j:schema`). Connection {@see Neo4jConnection::getTablePrefix()}
 * is applied to SQL-style table names and to graph-native {@see node()} /
 * {@see relationship()} owners so tooling stays consistent.
 *
 * Data-deleting operations are gated by `neo4j-laravel.allow_destructive_schema`
 * (or per-connection `allow_destructive_schema`). When unset, they are blocked in
 * the `production` environment.
 *
 * @property Neo4jConnection $connection
 * @property Neo4jSchemaGrammar $grammar
 *
 * @api
 */
class Neo4jSchemaBuilder extends Builder
{
    /**
     * Define indexes / constraints for a node label without creating nodes.
     *
     * @param  Closure(Neo4jNodeBlueprint): void  $callback
     */
    public function node(string $label, Closure $callback): void
    {
        $blueprint = new Neo4jNodeBlueprint($label);
        $callback($blueprint);
        $this->buildNode($blueprint);
    }

    /**
     * Define indexes for a relationship type without creating relationships.
     *
     * @param  Closure(Neo4jRelationshipBlueprint): void  $callback
     */
    public function relationship(string $type, Closure $callback): void
    {
        $blueprint = new Neo4jRelationshipBlueprint($type);
        $callback($blueprint);
        $this->buildRelationship($blueprint);
    }

    /**
     * Drop a named range / vector index if it exists.
     */
    public function dropIndex(string $name): void
    {
        $this->connection->statement($this->grammar()->compileDropIndex($name));
    }

    /**
     * Drop a named constraint if it exists.
     */
    public function dropConstraint(string $name): void
    {
        $this->connection->statement($this->grammar()->compileDropConstraint($name));
    }

    /**
     * Create a label's constraints/indexes from a Laravel blueprint.
     *
     * Typed columns are not materialized. Only primary / unique / index /
     * fulltext (and auto-increment → uniqueness) emit Neo4j DDL.
     *
     * @param  string  $table
     *
     * @throws InvalidArgumentException when the blueprint defines no schema objects
     */
    #[\Override]
    public function create($table, Closure $callback): void
    {
        $blueprint = $this->createBlueprint($table);

        $blueprint->create();
        $callback($blueprint);

        $this->assertBlueprintDefinesSchema($blueprint);

        $this->build($blueprint);
    }

    /**
     * Determine if the given label exists (nodes or schema objects).
     *
     * Comparison is case-sensitive: Neo4j labels are case-sensitive, so
     * {@see hasTable('user')} is false when only `:User` exists.
     *
     * @param  string  $table
     */
    #[\Override]
    public function hasTable($table): bool
    {
        $label = $this->connection->getTablePrefix().$table;

        foreach ($this->getTables() as $value) {
            if ($label === (string) $value['name']) {
                return true;
            }
        }

        return false;
    }

    /**
     * Labels present as nodes, plus labels referenced by indexes/constraints.
     *
     * @param  string|null  $schema  Unused; accepted for Laravel 13 Builder compatibility.
     * @return list<array{name: string, schema: null, size: null, comment: null, collation: null, engine: null}>
     */
    #[\Override]
    public function getTables($schema = null)
    {
        $grammar = $this->grammar();
        $names = [];

        foreach ($this->connection->selectFromWriteConnection($grammar->compileTables($schema)) as $row) {
            $name = is_object($row) ? ($row->name ?? null) : ($row['name'] ?? null);

            if (is_string($name) && $name !== '') {
                $names[$name] = true;
            }
        }

        foreach ([
            $grammar->compileConstraintLabels(),
            $grammar->compileIndexLabels(),
        ] as $cypher) {
            foreach ($this->connection->selectFromWriteConnection($cypher) as $row) {
                $labels = is_object($row) ? ($row->labelsOrTypes ?? null) : ($row['labelsOrTypes'] ?? null);

                foreach ($this->normalizeLabelList($labels) as $name) {
                    $names[$name] = true;
                }
            }
        }

        ksort($names);

        $rows = array_map(
            static fn (string $name): array => ['name' => $name],
            array_keys($names)
        );

        return $this->connection->getPostProcessor()->processTables($rows);
    }

    /**
     * Properties observed on nodes for the label (not blueprint/typed columns).
     *
     * Empty until at least one node with that label exists — Neo4j has no
     * materialized column catalog; this uses `db.schema.nodeTypeProperties()`.
     * Use {@see getIndexes()} / {@see getConstraints()} to inspect schema
     * objects created by migrations before any data is written.
     *
     * @param  string  $table
     * @return list<array<string, mixed>>
     */
    #[\Override]
    public function getColumns($table)
    {
        $table = $this->connection->getTablePrefix().$table;
        $grammar = $this->grammar();

        return $this->connection->getPostProcessor()->processColumns(
            $this->connection->selectFromWriteConnection($grammar->compileColumns($table))
        );
    }

    /**
     * @param  string  $table
     * @return list<array<string, mixed>>
     */
    #[\Override]
    public function getIndexes($table)
    {
        $table = $this->connection->getTablePrefix().$table;
        $grammar = $this->grammar();

        return $this->connection->getPostProcessor()->processIndexes(
            $this->connection->selectFromWriteConnection($grammar->compileIndexes($table))
        );
    }

    /**
     * Relationship types present as edges, plus types referenced by relationship indexes.
     *
     * @return list<array{name: string}>
     */
    public function getRelationshipTypes(): array
    {
        $grammar = $this->grammar();
        $names = [];

        foreach ($this->connection->selectFromWriteConnection($grammar->compileRelationshipTypes()) as $row) {
            $name = is_object($row) ? ($row->name ?? null) : ($row['name'] ?? null);

            if (is_string($name) && $name !== '') {
                $names[$name] = true;
            }
        }

        foreach ($this->connection->selectFromWriteConnection($grammar->compileRelationshipIndexTypes()) as $row) {
            $types = is_object($row) ? ($row->labelsOrTypes ?? null) : ($row['labelsOrTypes'] ?? null);

            foreach ($this->normalizeLabelList($types) as $name) {
                $names[$name] = true;
            }
        }

        ksort($names);

        return array_map(
            static fn (string $name): array => ['name' => $name],
            array_keys($names)
        );
    }

    /**
     * List Neo4j constraints, optionally scoped to a label or relationship type.
     *
     * @param  string|null  $owner  Node label or relationship type (connection table prefix applied)
     * @return list<array{name: string, type: string, entity_type: string, columns: list<string>, labels_or_types: list<string>}>
     */
    public function getConstraints(?string $owner = null): array
    {
        $grammar = $this->grammar();
        $scoped = $owner === null || $owner === ''
            ? null
            : $this->connection->getTablePrefix().$owner;

        $processor = $this->connection->getPostProcessor();

        if (! $processor instanceof Neo4jProcessor) {
            throw new RuntimeException('Neo4jSchemaBuilder::getConstraints() requires Neo4jProcessor.');
        }

        return $processor->processConstraints(
            $this->connection->selectFromWriteConnection($grammar->compileConstraints($scoped))
        );
    }

    /**
     * Neo4j has no foreign keys; return an empty list for Laravel compatibility.
     *
     * @param  string  $table
     * @return list<array<string, mixed>>
     */
    #[\Override]
    public function getForeignKeys($table)
    {
        return [];
    }

    /**
     * Structured schema snapshot for tinker, Artisan `neo4j:schema`, and IDE-friendly tooling.
     *
     * Gives the same “what exists in this database?” overview developers expect from
     * SQL Schema introspection, mapped to Neo4j: labels, relationship types,
     * constraints, and (when a label is given) observed properties + indexes.
     *
     * @param  string|null  $table  Optional label (prefix applied); scopes constraints/columns/indexes
     * @return array{
     *     labels: list<string>,
     *     relationship_types: list<string>,
     *     constraints: list<array<string, mixed>>,
     *     label: string|null,
     *     columns: list<array<string, mixed>>,
     *     indexes: list<array<string, mixed>>
     * }
     */
    public function getSchemaStatus(?string $table = null): array
    {
        $labels = array_column($this->getTables(), 'name');
        $relationshipTypes = array_column($this->getRelationshipTypes(), 'name');
        $constraints = $this->getConstraints(
            $table === null || $table === '' ? null : $table
        );

        $status = [
            'labels' => $labels,
            'relationship_types' => $relationshipTypes,
            'constraints' => $constraints,
            'label' => null,
            'columns' => [],
            'indexes' => [],
        ];

        if ($table !== null && $table !== '') {
            $status['label'] = $this->connection->getTablePrefix().$table;
            $status['columns'] = $this->getColumns($table);
            $status['indexes'] = $this->getIndexes($table);
        }

        return $status;
    }

    /**
     * Drop a label: remove its constraints/indexes, then DETACH DELETE its nodes.
     *
     * Matches SQL DROP TABLE: schema objects **and** data for that label are
     * removed. For schema-only cleanup use {@see dropSchema()} /
     * {@see dropSchemaIfExists()}, or named {@see dropIndex()} /
     * {@see dropConstraint()}.
     *
     * @param  string  $table
     */
    #[\Override]
    public function drop($table): void
    {
        $this->assertDestructiveSchemaAllowed('drop');
        $this->dropLabel($table, ifExists: false, deleteNodes: true);
    }

    /**
     * Drop a label if it exists (constraints/indexes + DETACH DELETE nodes).
     *
     * No-op when {@see hasTable()} is false. Same data-destructive semantics as
     * {@see drop()}.
     *
     * @param  string  $table
     */
    #[\Override]
    public function dropIfExists($table): void
    {
        // No-op when missing — do not require the destructive flag for a no-op.
        if (! $this->hasTable($table)) {
            return;
        }

        $this->assertDestructiveSchemaAllowed('dropIfExists');
        $this->dropLabel($table, ifExists: false, deleteNodes: true);
    }

    /**
     * Drop constraints and indexes for a label without deleting nodes.
     *
     * Unlike {@see drop()}, this never runs `DETACH DELETE`.
     */
    public function dropSchema(string $table): void
    {
        $this->dropLabel($table, ifExists: false, deleteNodes: false);
    }

    /**
     * Drop constraints and indexes for a label if it exists, without deleting nodes.
     *
     * No-op when {@see hasTable()} is false.
     */
    public function dropSchemaIfExists(string $table): void
    {
        $this->dropLabel($table, ifExists: true, deleteNodes: false);
    }

    /**
     * Drop every user constraint/index and delete **all** nodes in the database.
     *
     * Equivalent to migrate:fresh on SQL. This runs `MATCH (n) DETACH DELETE n`
     * after dropping droppable indexes/constraints — it is irreversible and unsafe
     * on any shared or production Neo4j instance. Prefer label-scoped
     * {@see drop()} / {@see dropIfExists()} outside tests.
     *
     * @warning Wipes the entire connected Neo4j database contents.
     */
    #[\Override]
    public function dropAllTables(): void
    {
        $this->assertDestructiveSchemaAllowed('dropAllTables');

        $grammar = $this->grammar();

        foreach ($this->connection->selectFromWriteConnection($grammar->compileListConstraintNames()) as $row) {
            $name = is_object($row) ? ($row->name ?? null) : ($row['name'] ?? null);
            if (is_string($name) && $name !== '') {
                $this->connection->statement($grammar->compileDropConstraint($name));
            }
        }

        foreach ($this->connection->selectFromWriteConnection($grammar->compileListDroppableIndexNames()) as $row) {
            $name = is_object($row) ? ($row->name ?? null) : ($row['name'] ?? null);
            if (is_string($name) && $name !== '') {
                $this->connection->statement($grammar->compileDropNamedIndex($name));
            }
        }

        $this->connection->statement($grammar->compileDropAllNodes());
    }

    /**
     * Create a Neo4j database (multi-database / `CREATE DATABASE`).
     *
     * Neo4j **Enterprise Edition only**. On Community, throws a clear
     * {@see RuntimeException} instead of a raw server administration error.
     *
     * @param  string  $name
     *
     * @throws RuntimeException when the server does not support multi-database
     */
    #[\Override]
    public function createDatabase($name): bool
    {
        $this->assertMultiDatabaseSupported('createDatabase');

        try {
            return $this->connection->statement(
                $this->grammar()->compileCreateDatabase($name, $this->connection)
            );
        } catch (Throwable $e) {
            throw $this->rewriteMultiDatabaseException($e, 'createDatabase');
        }
    }

    /**
     * Neo4j server edition (`community` or `enterprise`), lowercased.
     *
     * Returns null when the edition cannot be determined (for example the user
     * lacks permission to call `dbms.components()`); callers should then fall
     * back to the server's own error.
     */
    public function getEdition(): ?string
    {
        try {
            $rows = $this->connection->selectFromWriteConnection($this->grammar()->compileEdition());
        } catch (Throwable) {
            return null;
        }

        foreach ($rows as $row) {
            $edition = is_object($row) ? ($row->edition ?? null) : ($row['edition'] ?? null);

            if (is_string($edition) && $edition !== '') {
                return strtolower($edition);
            }
        }

        return null;
    }

    /**
     * Whether `CREATE DATABASE` / `DROP DATABASE` can work on this server.
     *
     * False only when the edition is positively detected as Community. An
     * unknown edition is treated as supported so the server can decide.
     */
    public function supportsMultiDatabase(): bool
    {
        return $this->getEdition() !== 'community';
    }

    /**
     * Drop a Neo4j database if it exists (`DROP DATABASE`).
     *
     * Neo4j **Enterprise Edition only**. On Community, throws a clear
     * {@see RuntimeException} instead of a raw server administration error.
     *
     * @param  string  $name
     *
     * @throws RuntimeException when the server does not support multi-database
     */
    #[\Override]
    public function dropDatabaseIfExists($name): bool
    {
        $this->assertDestructiveSchemaAllowed('dropDatabaseIfExists');
        $this->assertMultiDatabaseSupported('dropDatabaseIfExists');

        try {
            return $this->connection->statement(
                $this->grammar()->compileDropDatabaseIfExists($name)
            );
        } catch (Throwable $e) {
            throw $this->rewriteMultiDatabaseException($e, 'dropDatabaseIfExists');
        }
    }

    /**
     * @param  string  $table  Logical table name (prefix applied once inside)
     */

    /**
     * Run blueprint SQL after handling Neo4j-specific drop semantics.
     *
     * Blueprint drop / dropIfExists would otherwise compile to an incomplete
     * node-only DELETE; route them through {@see dropLabel()} instead.
     * dropColumn removes intersecting constraints/indexes first so REMOVEing
     * the property cannot leave orphaned schema objects.
     */
    #[\Override]
    protected function build(Blueprint $blueprint): void
    {
        foreach ($blueprint->getCommands() as $command) {
            $name = (string) ($command->name ?? '');

            if (in_array($name, ['drop', 'dropIfExists', 'dropColumn'], true)) {
                $this->assertDestructiveSchemaAllowed($name);
            }

            if ($name === 'drop' || $name === 'dropIfExists') {
                $this->dropLabel(
                    $blueprint->getTable(),
                    ifExists: $name === 'dropIfExists',
                    deleteNodes: true,
                );
                $command->shouldBeSkipped = true;
            }
        }

        $this->dropSchemaObjectsForDroppedColumns($blueprint);

        parent::build($blueprint);
    }

    private function dropLabel(string $table, bool $ifExists, bool $deleteNodes): void
    {
        if ($ifExists && ! $this->hasTable($table)) {
            return;
        }

        $label = $this->connection->getTablePrefix().$table;
        $grammar = $this->grammar();

        foreach ($this->connection->selectFromWriteConnection($grammar->compileListConstraintNamesForLabel($label)) as $row) {
            $name = is_object($row) ? ($row->name ?? null) : ($row['name'] ?? null);
            if (is_string($name) && $name !== '') {
                $this->connection->statement($grammar->compileDropConstraint($name));
            }
        }

        foreach ($this->connection->selectFromWriteConnection($grammar->compileListDroppableIndexNamesForLabel($label)) as $row) {
            $name = is_object($row) ? ($row->name ?? null) : ($row['name'] ?? null);
            if (is_string($name) && $name !== '') {
                $this->connection->statement($grammar->compileDropNamedIndex($name));
            }
        }

        if ($deleteNodes) {
            $this->connection->statement($grammar->compileDeleteNodes($label));
        }
    }

    /**
     * Fail fast (before sending DDL) when the server is positively Community.
     *
     * @throws RuntimeException
     */
    private function assertMultiDatabaseSupported(string $method): void
    {
        if ($this->getEdition() === 'community') {
            throw $this->enterpriseRequiredException($method);
        }
    }

    private function enterpriseRequiredException(string $method, ?Throwable $previous = null): RuntimeException
    {
        return new RuntimeException(
            "Schema::{$method}() requires Neo4j Enterprise Edition (multi-database). "
            .'Community Edition does not support CREATE DATABASE / DROP DATABASE. '
            .'There is no Community fallback in this driver.',
            previous: $previous
        );
    }

    /**
     * @throws DestructiveSchemaOperationException
     */
    private function assertDestructiveSchemaAllowed(string $operation): void
    {
        if ($this->destructiveSchemaAllowed()) {
            return;
        }

        throw new DestructiveSchemaOperationException(
            "Schema::{$operation}() is blocked: Neo4j destructive schema operations are disabled. "
            .'Set NEO4J_ALLOW_DESTRUCTIVE_SCHEMA=true (or connection allow_destructive_schema=true) '
            .'to permit drop()/dropColumn()/dropAllTables()/migrate:fresh/dropDatabaseIfExists — these delete graph data. '
            .'Prefer dropSchema()/dropIndex()/dropConstraint() for schema-only cleanup.'
        );
    }

    private function destructiveSchemaAllowed(): bool
    {
        $connectionValue = $this->connection->getConfig('allow_destructive_schema');

        if ($connectionValue !== null) {
            return filter_var($connectionValue, FILTER_VALIDATE_BOOLEAN);
        }

        $packageValue = config('neo4j-laravel.allow_destructive_schema');

        if ($packageValue !== null && $packageValue !== '') {
            return filter_var($packageValue, FILTER_VALIDATE_BOOLEAN);
        }

        try {
            return ! app()->environment('production');
        } catch (Throwable) {
            return true;
        }
    }

    /**
     * @throws RuntimeException|Throwable
     */
    private function rewriteMultiDatabaseException(Throwable $e, string $method): never
    {
        if ($this->isMultiDatabaseUnsupported($e)) {
            throw $this->enterpriseRequiredException($method, $e);
        }

        throw $e;
    }

    private function isMultiDatabaseUnsupported(Throwable $e): bool
    {
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            $haystack = strtolower($current->getMessage());

            if ($current instanceof Neo4jException) {
                $haystack .= ' '.strtolower($current->getTitle().' '.$current->getNeo4jMessage());
            }

            if (
                str_contains($haystack, 'unsupportedadministrationcommand')
                || str_contains($haystack, 'unsupported administration command')
                || (str_contains($haystack, 'create database') && str_contains($haystack, 'not supported'))
                || (str_contains($haystack, 'drop database') && str_contains($haystack, 'not supported'))
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Drop constraints/indexes that reference columns about to be REMOVEd.
     */
    private function dropSchemaObjectsForDroppedColumns(Blueprint $blueprint): void
    {
        $properties = [];

        foreach ($blueprint->getCommands() as $command) {
            if (($command->name ?? null) !== 'dropColumn') {
                continue;
            }

            foreach ((array) ($command->columns ?? []) as $column) {
                if (is_string($column) && $column !== '') {
                    $properties[$column] = true;
                }
            }
        }

        if ($properties === []) {
            return;
        }

        $label = $this->connection->getTablePrefix().$blueprint->getTable();
        $propertyList = array_keys($properties);
        $grammar = $this->grammar();

        foreach ($this->connection->selectFromWriteConnection(
            $grammar->compileListConstraintNamesForLabelProperties($label, $propertyList)
        ) as $row) {
            $name = is_object($row) ? ($row->name ?? null) : ($row['name'] ?? null);
            if (is_string($name) && $name !== '') {
                $this->connection->statement($grammar->compileDropConstraint($name));
            }
        }

        foreach ($this->connection->selectFromWriteConnection(
            $grammar->compileListDroppableIndexNamesForLabelProperties($label, $propertyList)
        ) as $row) {
            $name = is_object($row) ? ($row->name ?? null) : ($row['name'] ?? null);
            if (is_string($name) && $name !== '') {
                $this->connection->statement($grammar->compileDropNamedIndex($name));
            }
        }
    }

    private function assertBlueprintDefinesSchema(Blueprint $blueprint): void
    {
        // Fluent indexes (e.g. ->unique()) are still on the column here; Blueprint
        // promotes them to commands only later in toSql()/addImpliedCommands().
        foreach ($blueprint->getAddedColumns() as $column) {
            if (
                $column->autoIncrement
                || $column->primary
                || $column->unique
                || $column->index
                || $column->fulltext
                || $column->fullText
            ) {
                return;
            }
        }

        foreach ($blueprint->getCommands() as $command) {
            if (in_array($command->name, ['primary', 'unique', 'index', 'fulltext', 'fullText'], true)) {
                return;
            }
        }

        throw new InvalidArgumentException(
            'Neo4j Schema::create() requires at least one primary, unique, index, or fulltext definition '
            .'so the label is visible to hasTable() without inserting nodes.'
        );
    }

    /**
     * @return list<string>
     */
    private function normalizeLabelList(mixed $labels): array
    {
        if ($labels instanceof CypherSequence) {
            $labels = $labels->toArray();
        }

        if (! is_array($labels)) {
            return is_string($labels) && $labels !== '' ? [$labels] : [];
        }

        $normalized = [];

        foreach ($labels as $label) {
            if (is_string($label) && $label !== '') {
                $normalized[] = $label;
            }
        }

        return $normalized;
    }

    private function buildNode(Neo4jNodeBlueprint $blueprint): void
    {
        $grammar = $this->grammar();
        $label = $this->connection->getTablePrefix().$blueprint->getLabel();

        foreach ($blueprint->getCommands() as $command) {
            $properties = $command['properties'];
            $name = $command['name'] ?? $this->defaultSchemaName($label, $properties, $command['type']);

            $cypher = match ($command['type']) {
                'unique' => $grammar->compileCreateNodeUniqueConstraint($name, $label, $properties),
                'index' => $grammar->compileCreateNodeIndex($name, $label, $properties),
                'vector' => $grammar->compileCreateVectorIndex(
                    $name,
                    $label,
                    $properties[0],
                    $command['dimensions'] ?? 1,
                    $command['similarity'] ?? 'cosine'
                ),
                default => throw new RuntimeException('Unsupported node schema command: '.$command['type']),
            };

            $this->connection->statement($cypher);
        }
    }

    private function buildRelationship(Neo4jRelationshipBlueprint $blueprint): void
    {
        $grammar = $this->grammar();
        $type = $this->connection->getTablePrefix().$blueprint->getType();

        foreach ($blueprint->getCommands() as $command) {
            $properties = $command['properties'];
            $name = $command['name'] ?? $this->defaultSchemaName($type, $properties, $command['type']);

            $cypher = match ($command['type']) {
                'index' => $grammar->compileCreateRelationshipIndex($name, $type, $properties),
                default => throw new RuntimeException('Unsupported relationship schema command: '.$command['type']),
            };

            $this->connection->statement($cypher);
        }
    }

    /**
     * @param  list<string>  $properties
     */
    private function defaultSchemaName(string $owner, array $properties, string $kind): string
    {
        return match ($kind) {
            'unique' => Neo4jSchemaNames::constraint($owner, $properties, 'unique'),
            // Align with whereVectorSimilarTo() — `{label}_{property}`, not `*_vector`.
            'vector' => Neo4jSchemaNames::vectorIndex($owner, $properties[0] ?? 'embedding'),
            default => Neo4jSchemaNames::index($owner, $properties),
        };
    }

    private function grammar(): Neo4jSchemaGrammar
    {
        $grammar = $this->grammar;

        if (! $grammar instanceof Neo4jSchemaGrammar) {
            throw new RuntimeException('Neo4jSchemaBuilder requires Neo4jSchemaGrammar.');
        }

        return $grammar;
    }
}
