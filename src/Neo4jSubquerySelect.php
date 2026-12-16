<?php

namespace Neo4j\Neo4jLaravel;

use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Grammar;
use Illuminate\Database\Query\Builder;

/**
 * A subquery in the select list, kept as a builder (like whereIn subqueries)
 * so the grammar can compile it against the outer query's variables instead of
 * receiving it as an already-compiled string.
 *
 * Created by Neo4jQueryBuilder::selectSub(), which Eloquent's withCount() uses.
 *
 * It implements Expression so Laravel's helpers that read the column list
 * (getColumns(), cursor pagination's column lookup) get a string back. The
 * grammar compiles this class itself and never uses getValue() for it.
 */
final class Neo4jSubquerySelect implements Expression
{
    public function __construct(
        public readonly Builder $query,
        public readonly string $alias,
    ) {
    }

    public function getValue(Grammar $grammar)
    {
        return 'subquery as '.$this->alias;
    }
}
