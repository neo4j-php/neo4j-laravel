<?php

namespace Neo4j\Neo4jLaravel\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Shared naming conventions for Neo4j labels and schema objects.
 *
 * Keeps migration defaults ({@see \Neo4j\Neo4jLaravel\Schema\Neo4jSchemaBuilder})
 * aligned with query defaults ({@see \Neo4j\Neo4jLaravel\Neo4jQueryGrammar}
 * vector index resolution) and Eloquent label naming
 * ({@see \Neo4j\Neo4jLaravel\Concerns\HasNeo4jConnection::getTable()}).
 *
 * @api
 */
final class Neo4jSchemaNames
{
    /**
     * Eloquent / graph label for a model class (Studly basename unless $table is set).
     *
     * @param  class-string<Model>|Model  $model
     */
    public static function labelFor(Model|string $model): string
    {
        if ($model instanceof Model) {
            return method_exists($model, 'getLabel')
                ? $model->getLabel()
                : $model->getTable();
        }

        if (is_subclass_of($model, Model::class)) {
            return (new $model)->getTable();
        }

        return Str::studly(class_basename($model));
    }

    /**
     * Normalize a label or relationship type for use inside a schema object name.
     */
    public static function normalizeOwner(string $owner): string
    {
        return strtolower(str_replace([':', '-', '.'], '_', $owner));
    }

    /**
     * Uniqueness / primary constraint: `{owner}_{properties}_unique|_primary`.
     *
     * @param  list<string>  $properties
     */
    public static function constraint(string $owner, array $properties, string $type = 'unique'): string
    {
        return self::withSuffix($owner, $properties, $type);
    }

    /**
     * Range / relationship index: `{owner}_{properties}_index`.
     *
     * @param  list<string>  $properties
     */
    public static function index(string $owner, array $properties): string
    {
        return self::withSuffix($owner, $properties, 'index');
    }

    /**
     * Vector index name matching {@see \Neo4j\Neo4jLaravel\Neo4jQueryBuilder::whereVectorSimilarTo()}
     * defaults: `{owner}_{property}` (no `_vector` suffix).
     */
    public static function vectorIndex(string $owner, string $property): string
    {
        return self::normalizeOwner($owner).'_'.$property;
    }

    /**
     * @param  list<string>  $properties
     */
    private static function withSuffix(string $owner, array $properties, string $suffix): string
    {
        $base = self::normalizeOwner($owner);

        if ($properties === []) {
            return $base.'_'.$suffix;
        }

        // Lowercase the whole name (properties included) so default constraint /
        // index names stay identical to the pre-#38 behaviour, e.g. `createdAt`
        // still yields `person_createdat_unique`. Only vector index names keep the
        // property's case, because whereVectorSimilarTo() looks them up verbatim.
        return strtolower($base.'_'.implode('_', array_map('strval', $properties)).'_'.$suffix);
    }
}
