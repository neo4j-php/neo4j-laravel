<?php

namespace Neo4j\Neo4jLaravel;

use Closure;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Stringable;
use InvalidArgumentException;
use Laudis\Neo4j\Contracts\CypherSequence;
use RuntimeException;

/**
 * Query builder with Neo4j-specific clauses such as vector similarity search
 * and graph relationship matching.
 */
final class Neo4jQueryBuilder extends Builder
{
    public ?string $vectorIndex = null;

    /**
     * Similarity function used when vector scores are computed per node
     * (filtered and unlimited searches). Must match the function of the vector
     * index being searched. Null means 'cosine', the createVectorIndex() default.
     *
     * @var 'cosine'|'euclidean'|null
     */
    public ?string $vectorSimilarityFunction = null;

    /**
     * Graph relationships to include in MATCH as first-class Cypher relationships.
     *
     * @var list<array{
     *     type: string,
     *     related: string,
     *     relationship: string,
     *     relatedAlias: string,
     *     direction: 'both'|'out'|'in',
     *     minHops: int|null,
     *     maxHops: int|null,
     *     variableLength: bool,
     *     pathAlias: string|null
     * }>
     */
    public array $graphRelationships = [];

    /**
     * Cypher variable to reuse as the left-hand node in EXISTS / whereHas MATCH patterns.
     *
     * - `null` — normal top-level query (MATCH labels the from() node as `n`)
     * - `'n'` — top-level whereHas/has correlation from the outer from() node
     * - other identifier — nested whereHas correlation from a parent related alias
     *
     * Set by {@see \Neo4j\Neo4jLaravel\Relations\MatchRelationship::getRelationExistenceQuery()}.
     * Do not set on top-level queries — unlabeled correlated MATCH is invalid Cypher outside a subquery.
     */
    public ?string $correlateFromVariable = null;

    /**
     * Per-builder counter for unique exists_rel_N / exists_related_N aliases.
     *
     * Kept on the instance (and synced with the parent query) so nested / sibling
     * whereHas() aliases stay unique within one compile, while separate root
     * queries always restart at exists_rel_1 (deterministic Cypher).
     */
    public int $existenceAliasSequence = 0;

    /**
     * @return array{0: string, 1: string} [relationshipAlias, relatedAlias]
     */
    public function allocateExistenceAliases(): array
    {
        $this->existenceAliasSequence++;
        $i = $this->existenceAliasSequence;

        return ["exists_rel_{$i}", "exists_related_{$i}"];
    }

    /**
     * Restrict vector search to a named Neo4j vector index.
     */
    public function useVectorIndex(string $name): static
    {
        $this->vectorIndex = $name;

        return $this;
    }

    /**
     * Set the similarity function used for per-node scoring in vector searches.
     *
     * Only needed for euclidean indexes; cosine is the default. Filtered and
     * unlimited vector searches score nodes directly with
     * vector.similarity.<function>(), so this must match the index configuration.
     * A plain positive-limit search without other WHERE clauses uses the index,
     * which applies its own similarity function.
     *
     * @param  'cosine'|'euclidean'  $function
     */
    public function useVectorSimilarityFunction(string $function): static
    {
        $function = strtolower($function);

        if ($function !== 'cosine' && $function !== 'euclidean') {
            throw new InvalidArgumentException("Unsupported vector similarity function: {$function}. Use cosine or euclidean.");
        }

        $this->vectorSimilarityFunction = $function;

        return $this;
    }

    /**
     * Match a Neo4j relationship between the from() node and a related label.
     *
     * Additional calls append another pattern that shares the from() node (`n`).
     * Aliases must stay distinct across every pattern on the query.
     *
     * Direction can be encoded on the type string (no marker means undirected):
     *   'Bar2' / ':Bar2'   -> (n)-[r:Bar2]-(related)   undirected
     *   'Bar2>' / '>Bar2'  -> (n)-[r:Bar2]->(related)  outgoing
     *   '<Bar2' / 'Bar2<'  -> (n)<-[r:Bar2]-(related)  incoming
     *   '<Bar2>'           -> (n)-[r:Bar2]-(related)   undirected (explicit)
     *
     * Optional 3rd/4th string args are relationship and related-node aliases.
     * Aliases default from the type/label (lcfirst / lower for SCREAMING_SNAKE)
     * and must be distinct from each other and from `n`.
     *
     * A Closure (as 3rd, 4th, or 5th arg) may only add WHERE constraints on the
     * related node; unqualified columns inside the closure are scoped to the
     * related alias. Filter relationship properties with outer where() using
     * the relationship alias (e.g. where('role.roles', ...)).
     *
     * Default RETURN is `n` (safe for Eloquent). Select relationship / related
     * variables explicitly when you need graph rows, e.g. select('n', 'role', 'film').
     *
     * Variable-length (path) hops can be encoded on the type string:
     *   'KNOWS*1..3>'  -> (n)-[r:KNOWS*1..3]->(related)
     *   'KNOWS*>'      -> (n)-[r:KNOWS*]->(related)
     *   'KNOWS*2>'     -> (n)-[r:KNOWS*2]->(related)
     *
     * Examples:
     *   ->matchRelationship('Bar2', 'Foo')
     *   ->matchRelationship('Baz>', 'Bar', fn ($q) => $q->where('x', 0))
     *   ->matchRelationship('ACTED_IN', 'Movie', 'role', 'film')
     *   ->matchRelationship('KNOWS*1..3>', 'Person', 'knows', 'friend')
     */
    public function matchRelationship(
        string $relationshipType,
        string $relatedNodeLabel,
        Closure|string|null $relationshipAlias = null,
        Closure|string|null $relatedNodeAlias = null,
        ?Closure $constraints = null
    ): static {
        return $this->pushGraphRelationship(
            $relationshipType,
            $relatedNodeLabel,
            $relationshipAlias,
            $relatedNodeAlias,
            $constraints,
            pathAlias: null,
        );
    }

    /**
     * Match a variable-length relationship and bind the whole path to an alias.
     *
     * Compiles to `MATCH pathAlias = (n)-[rel:TYPE*...]->(related)`.
     * Hop bounds come from the type string (same as {@see matchRelationship()}).
     *
     * Selecting the path alias returns a driver Path object; prefer scalars via
     * selectRaw (e.g. `length(p) AS hops`) when you need plain PHP values.
     *
     * Example:
     *   ->matchPath('p', 'KNOWS*1..3>', 'Person', 'knows', 'friend')
     *   ->selectRaw('friend.name AS name, length(p) AS hops')
     *
     * @api
     */
    public function matchPath(
        string $pathAlias,
        string $relationshipType,
        string $relatedNodeLabel,
        Closure|string|null $relationshipAlias = null,
        Closure|string|null $relatedNodeAlias = null,
        ?Closure $constraints = null
    ): static {
        $pathAlias = trim($pathAlias);

        if ($pathAlias === '' || $pathAlias === 'n') {
            throw new InvalidArgumentException(
                'matchPath() path alias must be a non-empty Cypher identifier other than "n".'
            );
        }

        return $this->pushGraphRelationship(
            $relationshipType,
            $relatedNodeLabel,
            $relationshipAlias,
            $relatedNodeAlias,
            $constraints,
            pathAlias: $pathAlias,
        );
    }

    /**
     * Join a related node via a first-class Cypher relationship.
     *
     * Prefer this over property {@see Builder::join()} when the link is a real
     * graph edge. Compiles through {@see matchRelationship()} (not cartesian MATCH + WHERE).
     *
     * @api
     */
    public function joinRelationship(
        string $relationshipType,
        string $relatedNodeLabel,
        Closure|string|null $relationshipAlias = null,
        Closure|string|null $relatedNodeAlias = null,
        ?Closure $constraints = null
    ): static {
        return $this->matchRelationship(
            $relationshipType,
            $relatedNodeLabel,
            $relationshipAlias,
            $relatedNodeAlias,
            $constraints,
        );
    }

    /**
     * Create a directed relationship between two existing nodes.
     *
     * The type must include a direction marker (e.g. `ACTED_IN>` or `<ACTED_IN`).
     * Nodes are matched only by the given property maps — any where()/orderBy()
     * already on this builder is ignored. Optional relationship properties are
     * set on CREATE (not MERGE); calling this twice with the same keys creates
     * duplicate relationships.
     *
     * Example:
     *   DB::table('Person')->insertRelationship(
     *       'ACTED_IN>',
     *       'Movie',
     *       ['id' => 1],
     *       ['id' => 2],
     *       ['roles' => ['Neo']],
     *   );
     *
     * @api
     *
     * @param  array<string, mixed>  $fromKey
     * @param  array<string, mixed>  $toKey
     * @param  array<string, mixed>  $properties
     */
    public function insertRelationship(
        string $relationshipType,
        string $relatedNodeLabel,
        array $fromKey,
        array $toKey,
        array $properties = [],
        ?string $relationshipAlias = null,
        ?string $relatedNodeAlias = null
    ): bool {
        if ($this->graphRelationships !== []) {
            throw new RuntimeException(
                'insertRelationship() cannot be combined with matchRelationship().'
            );
        }

        if ($fromKey === [] || $toKey === []) {
            throw new InvalidArgumentException(
                'insertRelationship() requires non-empty from and to property maps to MATCH nodes.'
            );
        }

        $parsed = $this->parseRelationshipType($relationshipType);

        if ($parsed['direction'] === 'both') {
            throw new InvalidArgumentException(
                'insertRelationship() requires a directed type (e.g. ACTED_IN> or <ACTED_IN).'
            );
        }

        if ($parsed['variableLength']) {
            throw new InvalidArgumentException(
                'insertRelationship() does not support variable-length / path hop quantifiers.'
            );
        }

        $relationshipVariable = $relationshipAlias ?? $this->defaultGraphAlias($parsed['type']);
        $relatedVariable = $relatedNodeAlias ?? $this->defaultGraphAlias($relatedNodeLabel);

        $this->assertDistinctGraphAliases($relationshipVariable, $relatedVariable);

        $relationship = [
            'type' => $parsed['type'],
            'related' => $relatedNodeLabel,
            'relationship' => $relationshipVariable,
            'relatedAlias' => $relatedVariable,
            'direction' => $parsed['direction'],
            'fromColumns' => array_keys($fromKey),
            'toColumns' => array_keys($toKey),
            'propertyColumns' => array_keys($properties),
        ];

        /** @var Neo4jQueryGrammar $grammar */
        $grammar = $this->grammar;
        $sql = $grammar->compileInsertRelationship($this, $relationship);

        $bindings = array_merge(
            array_values($fromKey),
            array_values($toKey),
            array_values($properties)
        );

        return $this->connection->insert($sql, $this->cleanBindings($bindings));
    }

    /**
     * Create many directed relationships in one statement.
     *
     * Bulk version of {@see insertRelationship()}: each row matches a from node
     * (label of this builder) and a related node by property maps and CREATEs
     * a relationship between them. Rows are sent as one `$rows` list parameter,
     * so the Cypher is the same size for any number of rows. Rows whose nodes do
     * not exist are skipped. Running it twice creates duplicate relationships;
     * use {@see upsertRelationships()} to avoid that.
     *
     * Example:
     *   DB::table('Person')->insertRelationships('ACTED_IN>', 'Movie', [
     *       ['from' => ['id' => 1], 'to' => ['id' => 2], 'properties' => ['roles' => ['Neo']]],
     *       ['from' => ['id' => 1], 'to' => ['id' => 3]],
     *   ]);
     *   // UNWIND $rows AS row MATCH (n:Person {id: row.from.id}), (related:Movie {id: row.to.id})
     *   // CREATE (n)-[rel:ACTED_IN {roles: row.properties.roles}]->(related)
     *
     * Every row must use the same from, to and properties keys.
     *
     * @param  list<array{from: array<string, mixed>, to: array<string, mixed>, properties?: array<string, mixed>}>  $rows
     * @return int Relationships created plus properties set.
     */
    public function insertRelationships(string $relationshipType, string $relatedNodeLabel, array $rows): int
    {
        return $this->writeRelationshipRows('insertRelationships', 'create', $relationshipType, $relatedNodeLabel, $rows);
    }

    /**
     * Create or update many directed relationships in one statement.
     *
     * Like {@see insertRelationships()}, but MERGEs the relationship instead of
     * creating it, so running it again does not create duplicates. Properties
     * are set on new and existing relationships alike.
     *
     * Example:
     *   DB::table('Job')->upsertRelationships('USES_CONNECTION>', 'QueueConnection', [
     *       ['from' => ['key' => 'App\Jobs\SendInvoice'], 'to' => ['key' => 'redis'], 'properties' => ['queue' => 'mail']],
     *   ]);
     *   // UNWIND $rows AS row MATCH (n:Job {key: row.from.key}), (related:QueueConnection {key: row.to.key})
     *   // MERGE (n)-[rel:USES_CONNECTION]->(related) SET rel.queue = row.properties.queue
     *
     * @api
     *
     * @param  list<array{from: array<string, mixed>, to: array<string, mixed>, properties?: array<string, mixed>}>  $rows
     * @return int Relationships created plus properties set.
     */
    public function upsertRelationships(string $relationshipType, string $relatedNodeLabel, array $rows): int
    {
        return $this->writeRelationshipRows('upsertRelationships', 'merge', $relationshipType, $relatedNodeLabel, $rows);
    }

    /**
     * Replace the relationships of many nodes in one statement, without deleting any node.
     *
     * For every from node in $rows, relationships of this type to $relatedNodeLabel
     * nodes that are not listed are deleted, and the listed ones are MERGEd (kept
     * when they already exist, so their other properties are not reset). From nodes
     * that are not in $rows are left alone; use {@see deleteRelationships()} to
     * clear a node's relationships completely.
     *
     * Example:
     *   DB::table('Job')->syncRelationships('USES_CONNECTION>', 'QueueConnection', [
     *       ['from' => ['key' => 'App\Jobs\SendInvoice'], 'to' => ['key' => 'sqs']],
     *   ]);
     *   // SendInvoice now uses only sqs; its old redis relationship is deleted.
     *
     * @param  list<array{from: array<string, mixed>, to: array<string, mixed>, properties?: array<string, mixed>}>  $rows
     * @return int Relationships created and deleted plus properties set.
     */
    public function syncRelationships(string $relationshipType, string $relatedNodeLabel, array $rows): int
    {
        return $this->writeRelationshipRows('syncRelationships', 'sync', $relationshipType, $relatedNodeLabel, $rows);
    }

    /**
     * Delete many directed relationships in one statement, keeping the nodes.
     *
     * Rows with a `to` map delete only the relationship to that node; rows with
     * just a `from` map delete all of that node's relationships of this type to
     * $relatedNodeLabel nodes.
     *
     * Example:
     *   DB::table('Person')->deleteRelationships('ACTED_IN>', 'Movie', [
     *       ['from' => ['id' => 1], 'to' => ['id' => 2]],
     *   ]);
     *   DB::table('Person')->deleteRelationships('ACTED_IN>', 'Movie', [['from' => ['id' => 1]]]);
     *
     * @param  list<array{from: array<string, mixed>, to?: array<string, mixed>, properties?: array<string, mixed>}>  $rows
     * @return int Relationships deleted.
     */
    public function deleteRelationships(string $relationshipType, string $relatedNodeLabel, array $rows): int
    {
        return $this->writeRelationshipRows('deleteRelationships', 'delete', $relationshipType, $relatedNodeLabel, $rows);
    }

    /**
     * Insert or update many nodes in one statement.
     *
     * Same contract as Laravel's upsert(): nodes not found by their $uniqueBy
     * properties are created with every column, existing ones only get the
     * $update columns (all columns when null). Rows are sent as one list
     * parameter instead of flattened bindings, so the Cypher is the same size
     * for any number of rows.
     *
     * Example:
     *   DB::table('Person')->upsert($rows, ['email'], ['name', 'age']);
     *   // UNWIND $rows AS row MERGE (n:Person {email: row.email})
     *   // ON CREATE SET n.name = row.name, n.age = row.age
     *   // ON MATCH SET n.name = row.name, n.age = row.age
     *
     * @param  array<int|string, mixed>  $values
     * @param  array<array-key, mixed>|string  $uniqueBy
     * @param  array<int|string, mixed>|null  $update
     */
    #[\Override]
    public function upsert(array $values, $uniqueBy, $update = null)
    {
        if ($values === []) {
            return 0;
        }

        if ($update === []) {
            return (int) $this->insert($values);
        }

        if (! is_array(reset($values))) {
            $values = [$values];
        }

        /** @var list<array<string, mixed>> $values */
        $values = array_values($values);
        $uniqueBy = array_values((array) $uniqueBy);

        if ($uniqueBy === []) {
            throw new InvalidArgumentException('upsert() requires at least one uniqueBy property to MERGE nodes on.');
        }

        $columns = array_keys($values[0]);
        sort($columns);

        foreach ($uniqueBy as $column) {
            if (! in_array($column, $columns, true)) {
                throw new InvalidArgumentException("upsert() uniqueBy property [{$column}] is missing from the rows.");
            }
        }

        $rows = [];
        foreach ($values as $row) {
            $keys = array_keys($row);
            sort($keys);

            if ($keys !== $columns) {
                throw new InvalidArgumentException('upsert() rows must all have the same properties.');
            }

            foreach ($row as $column => $value) {
                if ($value instanceof Expression) {
                    throw new InvalidArgumentException("upsert() row values cannot be raw expressions ([{$column}]).");
                }
            }

            $rows[] = $this->connection instanceof Connection ? $this->connection->prepareBindings($row) : $row;
        }

        $update ??= $columns;

        $this->applyBeforeQueryCallbacks();

        $bindings = ['rows' => $rows];
        $parameter = 0;
        foreach ($update as $key => $value) {
            if (is_string($key) && ! $value instanceof Expression) {
                $bindings['u'.$parameter++] = $value;
            }
        }

        return $this->connection->affectingStatement(
            $this->grammar->compileUpsert($this, $values, $uniqueBy, $update),
            $bindings
        );
    }

    /**
     * Keep whereIn subqueries as builders (same AST shape as whereExists) so the
     * grammar can emit Cypher COLLECT { } without shadowing the outer `n`.
     *
     * Covers the full isQueryable() set: Closure, Query\Builder, Eloquent\Builder,
     * and Relation — not only Closure|Query\Builder.
     *
     * @param  \Illuminate\Contracts\Database\Query\Expression|string|\Closure|self  $column
     * @param  mixed  $values
     * @param  string  $boolean
     * @param  bool  $not
     */
    #[\Override]
    public function whereIn($column, $values, $boolean = 'and', $not = false)
    {
        if ($this->isQueryable($values)) {
            if ($values instanceof Closure) {
                $query = $this->forSubQuery();
                $values($query);
            } else {
                $query = ($values instanceof EloquentBuilder || $values instanceof Relation)
                    ? $values->toBase()
                    : $values;
            }

            $this->wheres[] = [
                'type' => $not ? 'NotInSub' : 'InSub',
                'column' => $column,
                'query' => $query,
                'boolean' => $boolean,
            ];

            $this->addBinding($query->getBindings(), 'where');

            return $this;
        }

        return parent::whereIn($column, $values, $boolean, $not);
    }

    /**
     * Keep select subqueries (used by withCount()) as builders so the grammar can
     * compile them against the outer `n` instead of a standalone `n`.
     *
     * @param  \Closure|self|\Illuminate\Database\Eloquent\Builder|\Illuminate\Database\Eloquent\Relations\Relation|string  $query
     * @param  string  $as
     */
    #[\Override]
    public function selectSub($query, $as)
    {
        if ($query instanceof Closure) {
            $callback = $query;
            $callback($query = $this->forSubQuery());
        } elseif ($query instanceof EloquentBuilder || $query instanceof Relation) {
            $query = $query->toBase();
        }

        if (! $query instanceof Builder) {
            return parent::selectSub($query, $as);
        }

        $this->columns[] = new Neo4jSubquerySelect($query, (string) $as);
        $this->addBinding($query->getBindings(), 'select');

        return $this;
    }

    /**
     * exists() never returns select-list values, so bindings from select subqueries
     * (withCount, selectSub) must not be sent with its Cypher.
     */
    #[\Override]
    public function exists()
    {
        if (! empty($this->bindings['select'])) {
            return $this->cloneWithoutBindings(['select'])->exists();
        }

        return parent::exists();
    }

    /**
     * Filter by similarity against a stored embedding property.
     *
     * Same signature as Laravel's whereVectorSimilarTo(). The vector may be:
     *   - a list of floats (array, Collection, Arrayable, or Neo4j CypherSequence);
     *   - a string, which is embedded via Laravel's Stringable::toEmbeddings macro
     *     (registered by laravel/ai). This package does not depend on laravel/ai.
     *
     * @param  string|array<int, float>|Arrayable<int, float>|CypherSequence  $vector
     */
    public function whereVectorSimilarTo(
        $column,
        $vector,
        $minSimilarity = 0.6,
        $order = true
    ): static {
        $vector = $this->normalizeEmbedding($vector);

        $this->wheres[] = [
            'type' => 'VectorSimilar',
            'column' => $column,
            'boolean' => 'and',
            'order' => (bool) $order,
        ];

        $this->addBinding(new VectorBinding($vector), 'where');
        $this->addBinding((float) $minSimilarity, 'where');

        return $this;
    }

    /**
     * Convert a search input into a validated list of float components.
     *
     * @return list<float>
     */
    private function normalizeEmbedding(mixed $vector): array
    {
        // Collections implement __toString(), so list-like values are checked first.
        if ($this->isListLike($vector)) {
            $vector = $vector->toArray();
        } elseif (is_string($vector) || $vector instanceof \Stringable) {
            $vector = $this->embedText((string) $vector);
        }

        if ($this->isListLike($vector)) {
            $vector = $vector->toArray();
        }

        if (! is_array($vector) || $vector === []) {
            throw new InvalidArgumentException(
                'whereVectorSimilarTo() expects a non-empty embedding, a string to embed, or a list of numbers.'
            );
        }

        foreach ($vector as $component) {
            if (! is_numeric($component) || ! is_finite((float) $component)) {
                throw new InvalidArgumentException('Embedding vectors must contain only finite numeric components.');
            }
        }

        return array_map(
            static fn ($value): float => (float) $value,
            array_values($vector)
        );
    }

    private function isListLike(mixed $value): bool
    {
        return $value instanceof Arrayable || $value instanceof CypherSequence;
    }

    /**
     * Embed raw text through Laravel's Stringable::toEmbeddings macro.
     *
     * The macro is registered by laravel/ai. Without it there is no embedding
     * provider, so this method fails instead of guessing an embedding.
     */
    private function embedText(string $text): mixed
    {
        if (! Stringable::hasMacro('toEmbeddings')) {
            throw new InvalidArgumentException(
                'String vector searches need the Stringable::toEmbeddings macro, which laravel/ai registers. '
                .'Install and configure laravel/ai, or pass an embedding array to whereVectorSimilarTo().'
            );
        }

        /** @psalm-suppress UndefinedMagicMethod */
        return (new Stringable($text))->toEmbeddings(cache: true);
    }

    /**
     * @param  'create'|'merge'|'sync'|'delete'  $mode
     * @param  array<array-key, mixed>  $rows
     */
    private function writeRelationshipRows(
        string $method,
        string $mode,
        string $relationshipType,
        string $relatedNodeLabel,
        array $rows
    ): int {
        if ($rows === []) {
            return 0;
        }

        if ($this->graphRelationships !== []) {
            throw new RuntimeException("{$method}() cannot be combined with matchRelationship().");
        }

        if (! $this->connection instanceof Neo4jConnection) {
            throw new RuntimeException("{$method}() requires a Neo4j connection.");
        }

        $parsed = $this->parseRelationshipType($relationshipType);

        if ($parsed['direction'] === 'both') {
            throw new InvalidArgumentException(
                "{$method}() requires a directed type (e.g. ACTED_IN> or <ACTED_IN)."
            );
        }

        if ($parsed['variableLength']) {
            throw new InvalidArgumentException(
                "{$method}() does not support variable-length / path hop quantifiers."
            );
        }

        $shape = null;
        $prepared = [];

        foreach ($rows as $row) {
            if (! is_array($row) || array_diff(array_keys($row), ['from', 'to', 'properties']) !== []) {
                throw new InvalidArgumentException("{$method}() rows must be arrays with from, to and properties keys only.");
            }

            $rowShape = [];
            $preparedRow = [];

            foreach (['from', 'to', 'properties'] as $part) {
                $map = $row[$part] ?? [];

                if (! is_array($map)) {
                    throw new InvalidArgumentException("{$method}() row {$part} must be a property map.");
                }

                foreach ($map as $property => $value) {
                    if ($value instanceof Expression) {
                        throw new InvalidArgumentException("{$method}() values cannot be raw expressions ({$part}.{$property}).");
                    }
                }

                $keys = array_keys($map);
                sort($keys);
                $rowShape[$part] = $keys;

                if ($map !== []) {
                    $preparedRow[$part] = $this->connection->prepareBindings($map);
                }
            }

            if ($rowShape['from'] === []) {
                throw new InvalidArgumentException("{$method}() rows require a non-empty from property map.");
            }

            if ($mode === 'delete') {
                if ($rowShape['properties'] !== []) {
                    throw new InvalidArgumentException('deleteRelationships() rows do not accept properties.');
                }
            } elseif ($rowShape['to'] === []) {
                throw new InvalidArgumentException("{$method}() rows require a non-empty to property map.");
            }

            $shape ??= $rowShape;

            if ($rowShape !== $shape) {
                throw new InvalidArgumentException("{$method}() rows must all use the same from, to and properties keys.");
            }

            $prepared[] = $preparedRow;
        }

        if ($mode === 'sync') {
            /** @var list<array{from: array<string, mixed>, to: array<string, mixed>, properties?: array<string, mixed>}> $prepared */
            $groups = [];

            foreach ($prepared as $row) {
                $from = $row['from'];
                ksort($from);
                $group = serialize($from);
                $groups[$group] ??= ['from' => $row['from'], 'targets' => []];
                unset($row['from']);
                $groups[$group]['targets'][] = $row;
            }

            $prepared = array_values($groups);
        }

        $this->applyBeforeQueryCallbacks();

        /** @var Neo4jQueryGrammar $grammar */
        $grammar = $this->grammar;
        $cypher = $grammar->compileRelationshipRows($this, [
            'type' => $parsed['type'],
            'related' => $relatedNodeLabel,
            'direction' => $parsed['direction'],
            'fromColumns' => $shape['from'],
            'toColumns' => $shape['to'],
            'propertyColumns' => $shape['properties'],
        ], $mode);

        return $this->connection->affectingRelationshipStatement($cypher, ['rows' => $prepared]);
    }

    /**
     * @return array{0: ?string, 1: ?string, 2: ?Closure}
     */
    private function normalizeMatchRelationshipArgs(
        Closure|string|null $relationshipAlias,
        Closure|string|null $relatedNodeAlias,
        ?Closure $constraints
    ): array {
        if ($relationshipAlias instanceof Closure) {
            if ($relatedNodeAlias !== null || $constraints !== null) {
                throw new InvalidArgumentException(
                    'matchRelationship() closure must be the last argument.'
                );
            }

            return [null, null, $relationshipAlias];
        }

        if ($relatedNodeAlias instanceof Closure) {
            if ($constraints !== null) {
                throw new InvalidArgumentException(
                    'matchRelationship() closure must be the last argument.'
                );
            }

            return [$relationshipAlias, null, $relatedNodeAlias];
        }

        return [$relationshipAlias, $relatedNodeAlias, $constraints];
    }

    private function pushGraphRelationship(
        string $relationshipType,
        string $relatedNodeLabel,
        Closure|string|null $relationshipAlias,
        Closure|string|null $relatedNodeAlias,
        ?Closure $constraints,
        ?string $pathAlias,
    ): static {
        [$relationshipAlias, $relatedNodeAlias, $constraints] = $this->normalizeMatchRelationshipArgs(
            $relationshipAlias,
            $relatedNodeAlias,
            $constraints
        );

        $parsed = $this->parseRelationshipType($relationshipType);

        $relationshipVariable = $relationshipAlias ?? $this->defaultGraphAlias($parsed['type']);
        $relatedVariable = $relatedNodeAlias ?? $this->defaultGraphAlias($relatedNodeLabel);

        $this->assertDistinctGraphAliases($relationshipVariable, $relatedVariable, $pathAlias);

        $this->graphRelationships[] = [
            'type' => $parsed['type'],
            'related' => $relatedNodeLabel,
            'relationship' => $relationshipVariable,
            'relatedAlias' => $relatedVariable,
            'direction' => $parsed['direction'],
            'minHops' => $parsed['minHops'],
            'maxHops' => $parsed['maxHops'],
            'variableLength' => $parsed['variableLength'],
            'pathAlias' => $pathAlias,
        ];

        if ($constraints !== null) {
            $this->applyRelatedConstraints($constraints, $relatedVariable);
        }

        return $this;
    }

    /**
     * @return array{
     *     type: string,
     *     direction: 'both'|'out'|'in',
     *     minHops: int|null,
     *     maxHops: int|null,
     *     variableLength: bool
     * }
     */
    private function parseRelationshipType(string $relationshipType): array
    {
        $normalized = preg_replace('/\s+/', '', trim($relationshipType)) ?? trim($relationshipType);
        $normalized = ltrim($normalized, ':');

        if ($normalized === '' || $normalized === '<' || $normalized === '>' || $normalized === '<>') {
            throw new InvalidArgumentException("Invalid Neo4j relationship type: {$relationshipType}");
        }

        $direction = 'both';
        $name = $normalized;

        if (str_starts_with($normalized, '<') && str_ends_with($normalized, '>')) {
            $name = substr($normalized, 1, -1);
            $direction = 'both';
        } elseif (str_starts_with($normalized, '<')) {
            $name = substr($normalized, 1);
            $direction = 'in';
        } elseif (str_ends_with($normalized, '<')) {
            $name = substr($normalized, 0, -1);
            $direction = 'in';
        } elseif (str_starts_with($normalized, '>')) {
            $name = substr($normalized, 1);
            $direction = 'out';
        } elseif (str_ends_with($normalized, '>')) {
            $name = substr($normalized, 0, -1);
            $direction = 'out';
        }

        $hops = $this->parseRelationshipHops($name, $relationshipType);

        return [
            'type' => $hops['type'],
            'direction' => $direction,
            'minHops' => $hops['minHops'],
            'maxHops' => $hops['maxHops'],
            'variableLength' => $hops['variableLength'],
        ];
    }

    /**
     * @return array{type: string, minHops: int|null, maxHops: int|null, variableLength: bool}
     */
    private function parseRelationshipHops(string $name, string $original): array
    {
        if (! str_contains($name, '*')) {
            return [
                'type' => $name,
                'minHops' => null,
                'maxHops' => null,
                'variableLength' => false,
            ];
        }

        [$type, $quantifier] = explode('*', $name, 2);

        if ($type === '') {
            throw new InvalidArgumentException("Invalid Neo4j relationship type: {$original}");
        }

        if ($quantifier === '') {
            return [
                'type' => $type,
                'minHops' => null,
                'maxHops' => null,
                'variableLength' => true,
            ];
        }

        if (preg_match('/^(\d+)$/', $quantifier, $matches) === 1) {
            $hops = (int) $matches[1];
            $this->assertNonZeroHopQuantifier($hops, null, $original);

            return [
                'type' => $type,
                'minHops' => $hops,
                'maxHops' => $hops,
                'variableLength' => true,
            ];
        }

        if (preg_match('/^(\d*)\.\.(\d*)$/', $quantifier, $matches) !== 1) {
            throw new InvalidArgumentException(
                "Invalid Neo4j relationship hop quantifier in: {$original}"
            );
        }

        $min = $matches[1] === '' ? null : (int) $matches[1];
        $max = $matches[2] === '' ? null : (int) $matches[2];

        if ($min === null && $max === null) {
            throw new InvalidArgumentException(
                "Invalid Neo4j relationship hop quantifier in: {$original}"
            );
        }

        if ($min !== null && $max !== null && $min > $max) {
            throw new InvalidArgumentException(
                "Invalid Neo4j relationship hop range in: {$original}"
            );
        }

        $this->assertNonZeroHopQuantifier($min, $max, $original);

        return [
            'type' => $type,
            'minHops' => $min,
            'maxHops' => $max,
            'variableLength' => true,
        ];
    }

    /**
     * Zero-length paths (*0, *0..n, *..0) are valid Cypher but match the start node
     * with no traversal — refuse them here so hop patterns always mean "walk edges".
     */
    private function assertNonZeroHopQuantifier(?int $min, ?int $max, string $original): void
    {
        if ($min === 0 || $max === 0) {
            throw new InvalidArgumentException(
                "Zero-hop relationship quantifiers are not supported in: {$original}"
            );
        }
    }

    private function assertDistinctGraphAliases(
        string $relationshipAlias,
        string $relatedNodeAlias,
        ?string $pathAlias = null,
    ): void {
        if ($relationshipAlias === 'n' || $relatedNodeAlias === 'n') {
            throw new InvalidArgumentException(
                'matchRelationship()/insertRelationship() aliases cannot be "n" (reserved for the from() node).'
            );
        }

        if ($relationshipAlias === $relatedNodeAlias) {
            throw new InvalidArgumentException(
                "Relationship and related-node aliases collide ({$relationshipAlias}); pass distinct aliases."
            );
        }

        $candidates = [$relationshipAlias, $relatedNodeAlias];

        if ($pathAlias !== null) {
            if ($pathAlias === $relationshipAlias || $pathAlias === $relatedNodeAlias) {
                throw new InvalidArgumentException(
                    "matchPath() path alias \"{$pathAlias}\" collides with a relationship alias; pass distinct aliases."
                );
            }

            $candidates[] = $pathAlias;
        }

        foreach ($this->graphRelationships as $existing) {
            $used = [
                $existing['relationship'],
                $existing['relatedAlias'],
                $existing['pathAlias'] ?? null,
            ];

            foreach ($candidates as $alias) {
                if (in_array($alias, $used, true)) {
                    throw new InvalidArgumentException(
                        "matchRelationship() alias \"{$alias}\" is already used; pass distinct aliases."
                    );
                }
            }
        }
    }

    private function applyRelatedConstraints(Closure $constraints, string $relatedAlias): void
    {
        $query = $this->forSubQuery();
        $constraints($query);

        $this->assertRelatedConstraintsAreWhereOnly($query);

        foreach ($query->wheres ?? [] as $where) {
            $this->wheres[] = $this->qualifyRelatedWhere($where, $relatedAlias);
        }

        $this->addBinding($query->getRawBindings()['where'] ?? [], 'where');
    }

    private function assertRelatedConstraintsAreWhereOnly(Builder $query): void
    {
        $hasGraphRelationships = $query instanceof self && $query->graphRelationships !== [];

        if (
            $hasGraphRelationships
            || ! empty($query->joins)
            || ! empty($query->orders)
            || ! empty($query->groups)
            || ! empty($query->havings)
            || ! empty($query->columns)
            || ! empty($query->unions)
            || $query->aggregate !== null
            || $query->limit !== null
            || $query->offset !== null
        ) {
            throw new InvalidArgumentException(
                'matchRelationship() closure may only add WHERE constraints on the related node.'
            );
        }
    }

    /**
     * @param  array<string, mixed>  $where
     * @return array<string, mixed>
     */
    private function qualifyRelatedWhere(array $where, string $relatedAlias): array
    {
        if (isset($where['column']) && is_string($where['column']) && ! str_contains($where['column'], '.')) {
            $where['column'] = $relatedAlias.'.'.$where['column'];
        }

        if (($where['type'] ?? null) === 'Nested' && isset($where['query']) && $where['query'] instanceof Builder) {
            $nested = $where['query'];
            foreach ($nested->wheres ?? [] as $index => $nestedWhere) {
                $nested->wheres[$index] = $this->qualifyRelatedWhere($nestedWhere, $relatedAlias);
            }
        }

        return $where;
    }

    private function defaultGraphAlias(string $name): string
    {
        if (strtoupper($name) === $name) {
            return strtolower($name);
        }

        return lcfirst($name);
    }
}
