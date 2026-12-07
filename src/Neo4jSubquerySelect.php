<?php

namespace Neo4j\Neo4jLaravel;

use Illuminate\Database\Query\Builder;

/**
 * A subquery in the select list, kept as a builder (like whereIn subqueries)
 * so the grammar can compile it against the outer query's variables instead of
 * receiving it as an already-compiled string.
 *
 * Created by Neo4jQueryBuilder::selectSub(), which Eloquent's withCount() uses.
 */
final class Neo4jSubquerySelect
{
    public function __construct(
        public readonly Builder $query,
        public readonly string $alias,
    ) {
    }
}
