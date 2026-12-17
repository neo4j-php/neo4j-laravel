# Neo4j Laravel

![Neo4j Laravel](docs/neo4j-laravel.png)

### Use Neo4j as a first-class Laravel database connection.

Run Cypher through Laravel's `DB` facade, query builder, and Eloquent-style models — with transactions, parameterized queries, graph relationships, and optional Debugbar visibility — without hand-wiring the Neo4j PHP client yourself.

[![Latest Version](https://img.shields.io/packagist/v/neo4j-php/neo4j-laravel?style=for-the-badge&logo=packagist&logoColor=white&color=018bff)](https://packagist.org/packages/neo4j-php/neo4j-laravel)
[![PHP](https://img.shields.io/badge/PHP-8.2%2B-777bb4?style=for-the-badge&logo=php&logoColor=white)](https://www.php.net/)
[![Laravel](https://img.shields.io/badge/Laravel-12%20%7C%2013-ff2d20?style=for-the-badge&logo=laravel&logoColor=white)](https://laravel.com/)
[![License](https://img.shields.io/badge/License-MIT-2ea44f?style=for-the-badge)](https://opensource.org/licenses/MIT)

[![Unit Tests](https://img.shields.io/github/actions/workflow/status/neo4j-php/neo4j-laravel/unit-tests.yml?branch=main&label=unit%20tests&style=flat-square&logo=github)](https://github.com/neo4j-php/neo4j-laravel/actions/workflows/unit-tests.yml)
[![Integration Tests](https://img.shields.io/github/actions/workflow/status/neo4j-php/neo4j-laravel/integration-tests.yml?branch=main&label=integration%20tests&style=flat-square&logo=github)](https://github.com/neo4j-php/neo4j-laravel/actions/workflows/integration-tests.yml)

- [Features](#features)
- [Requirements](#requirements)
- [Installation](#installation)
- [Configuration](#configuration)
- [Quick Start](#5-minute-quick-start)
- [Usage](#usage)
- [Schema and migrations](#schema-and-migrations)
- [Logging and debugging](#logging-and-debugging)
- [Troubleshooting](#troubleshooting)
- [Testing](#testing)
- [Contributing](#contributing)

---

## Why neo4j-laravel?

You can always talk to Neo4j with [`laudis/neo4j-php-client`](https://github.com/neo4j-php/neo4j-php-client) alone. This package plugs that client into Laravel's database layer so you get:

- A `neo4j` driver registered with Laravel's connection manager
- Familiar `DB::connection('neo4j')` and query-builder APIs that compile to Cypher
- Eloquent-style models backed by Neo4j nodes (`HasNeo4jConnection` / `Neo4jModel`)
- First-class graph relationships on the query builder and on models
- Container bindings for `ClientInterface`, `DriverInterface`, and `SessionInterface`
- Optional Cypher visibility in Laravel Debugbar's shared Queries tab
- End-of-request query log flushing through Laravel's logger

> [!WARNING]
> **Default connection.** The package currently expects Neo4j to be your `database.default` connection (required when resolving the Neo4j client from the container). Laravel also uses the default connection for sessions, auth, and other core features.
>
> Practical setup:
>
> 1. Set `DB_CONNECTION=neo4j` and configure the `neo4j` connection as shown below.
> 2. Set `SESSION_DRIVER=file` (or another non-database driver) in `.env`.
> 3. Prefer storing auth and other relational app data outside Neo4j unless your models intentionally use the Neo4j Eloquent integration.
>
> Using Neo4j only as a secondary connection while keeping MySQL/SQLite/PostgreSQL as default is **not supported yet** by the service provider's client bootstrap.

---

## Features

### Querying

| Feature | What it gives you |
| --- | --- |
| Raw Cypher | `select()`, `statement()`, `insert()`, `update()`, `delete()` with named parameters |
| Query builder | `DB::connection('neo4j')->table('Person')->where(...)->get()` compiles to Cypher |
| Bulk upsert | `table(...)->upsert(...)` as a single `UNWIND` + `MERGE` statement |
| Vector search | `createVectorIndex()` / `node()->vector()`, `whereVectorSimilarTo()`, optional `useVectorIndex()`; shared names via `Neo4jSchemaNames` |

### Graph relationships

| Feature | What it gives you |
| --- | --- |
| Pattern matching | `matchRelationship()` on the query builder for Cypher relationship patterns |
| Variable-length paths | Hop quantifiers (`KNOWS*1..3>`) and `matchPath()` to bind a path alias |
| Join → relationship | `joinRelationship()` — same Cypher as `matchRelationship()` (graph edge, not property `join()`) |
| Existence (`whereHas`) | Eloquent `whereHas()` / `has()` (≥1) on `matchRelationship()` relations → correlated `EXISTS` (not count/`withCount` yet) |
| Single-edge create | `insertRelationship()` between existing nodes (`CREATE`, not `MERGE`) |
| Bulk edge writes | `insertRelationships()` / `upsertRelationships()` / `syncRelationships()` / `deleteRelationships()` in one statement |

### Laravel integration

| Feature | What it gives you |
| --- | --- |
| Service container | Auto-discovered `Neo4jServiceProvider`; inject `ClientInterface` / `SessionInterface` |
| Eloquent models | `HasNeo4jConnection` or `Neo4jModel` — UUID keys, SoftDeletes, pagination, FK-style relations |
| Graph relations on models | Eloquent `matchRelationship()` with `attach` / `sync` / `detach` / `create` / eager load |
| Migrations | Laravel's `Migrator` + Artisan commands; graph schema via `Schema::node()` / `relationship()` |
| Transactions | `DB::transaction()` and `beginTransaction()` / `commit()` / `rollBack()` cover raw Cypher, the query builder, and Eloquent; retries on transient errors |
| Schema / migrations | Dual API: graph-native `node()` / `relationship()` plus SQL-style `create()` / `hasTable()` / `drop()` (tables → labels); Phase 4 introspection via `getColumns` / `getIndexes` / `getConstraints` / `getRelationshipTypes` / `getSchemaStatus` + Artisan `neo4j:schema`; schema-only `dropSchema()` |

### Developer experience

| Feature | What it gives you |
| --- | --- |
| Query logging | In-memory query log with timing; flush to Laravel logs after each request/command |
| Debugbar (optional) | Cypher appears in the shared **Queries** tab when barryvdh/fruitcake Debugbar is installed |
| Connection options | SSL modes, pool size, connection timeout, auth schemes (`basic`, `kerberos`, `oidc`, `none`) |

---

## Requirements

| Requirement | Supported |
| --- | --- |
| PHP | 8.2+ |
| Laravel (`illuminate/database`, `illuminate/support`) | 12 or 13 |
| Neo4j | Reachable Bolt / Neo4j URI (CI uses Neo4j 5.22) |
| Core dependency | [`laudis/neo4j-php-client`](https://github.com/neo4j-php/neo4j-php-client) `^3.2` |

Optional:

| Package | Purpose |
| --- | --- |
| [`barryvdh/laravel-debugbar`](https://github.com/barryvdh/laravel-debugbar) `^3 \|\| ^4` (v4 = [`fruitcake/laravel-debugbar`](https://github.com/fruitcake/laravel-debugbar)) | Show Cypher in Debugbar's Queries tab |

> CI currently runs unit and integration tests on **PHP 8.2–8.4 with Laravel 12 and 13**.

---

## Installation

### 1. Install the package

```bash
composer require neo4j-php/neo4j-laravel
```

Laravel package auto-discovery registers `Neo4j\Neo4jLaravel\Neo4jServiceProvider`. No manual provider entry is required.

### 2. Add environment variables

```env
DB_CONNECTION=neo4j
SESSION_DRIVER=file

NEO4J_URL=bolt://localhost:7687
NEO4J_USERNAME=neo4j
NEO4J_PASSWORD=your-password
NEO4J_DATABASE=neo4j
```

Use any supported URI scheme your Neo4j deployment expects (`bolt://`, `neo4j://`, `neo4j+s://`, and so on).

### 3. Register the connection in `config/database.php`

```php
'connections' => [
    // ...

    'neo4j' => [
        'driver' => 'neo4j',
        'url' => env('NEO4J_URL', 'bolt://localhost:7687'),
        'username' => env('NEO4J_USERNAME', 'neo4j'),
        'password' => env('NEO4J_PASSWORD', ''),
        'database' => env('NEO4J_DATABASE', 'neo4j'),
        'auth_scheme' => env('NEO4J_AUTH_SCHEME', 'basic'),
        'ssl' => [
            'mode' => env('NEO4J_SSL_MODE', 'from_url'),
            'verify_peer' => env('NEO4J_SSL_VERIFY_PEER', true),
        ],
        'connection' => [
            'timeout' => env('NEO4J_CONNECTION_TIMEOUT', 30),
            'max_pool_size' => env('NEO4J_MAX_POOL_SIZE', 100),
        ],
    ],
],
```

There is no `vendor:publish` step for the connection — add the array above yourself. Package defaults for query-log flushing live in `config/neo4j-laravel.php` and are merged automatically.

### 4. Verify connectivity

```php
use Laudis\Neo4j\Contracts\ClientInterface;

app(ClientInterface::class)->verifyConnectivity(); // true when Bolt is reachable
```

---

## 5-minute Quick Start

With Neo4j running and the connection configured, you can work three ways: raw Cypher, Eloquent models, and joins / relationships.

### 1. Raw Cypher

```php
use Illuminate\Support\Facades\DB;

$connection = DB::connection('neo4j');

$connection->statement(<<<'CYPHER'
    CREATE (m:Movie {
        title: $title,
        released: $released,
        created_at: datetime()
    })
    CYPHER, [
    'title' => 'The Matrix',
    'released' => 1999,
]);

$movies = $connection->select(<<<'CYPHER'
    MATCH (m:Movie {title: $title})
    RETURN m.title AS title, m.released AS released
    CYPHER, ['title' => 'The Matrix']);
// array of stdClass rows — e.g. title = "The Matrix"
```

### 2. Eloquent models

Extend `Neo4jModel` (or use the `HasNeo4jConnection` concern). The class name is the Neo4j label; new rows get a UUID `id`.

```php
namespace App\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;
use Neo4j\Neo4jLaravel\Neo4jModel;
use Neo4j\Neo4jLaravel\Relations\MatchRelationship;

class User extends Neo4jModel
{
    protected $fillable = ['name', 'email'];

    public function posts(): HasMany
    {
        // FK-style join on node properties (user_id → User.id)
        return $this->hasMany(Post::class, 'user_id', 'id');
    }

    public function movies(): MatchRelationship
    {
        // First-class Cypher relationship (:User)-[:ACTED_IN]->(:Movie)
        return $this->matchRelationship(Movie::class, 'ACTED_IN>');
    }
}

class Post extends Neo4jModel
{
    protected $fillable = ['title', 'user_id'];
}

class Movie extends Neo4jModel
{
    protected $fillable = ['title'];
}
```

```php
$user = User::create(['name' => 'Ada', 'email' => 'ada@example.com']);
$user->posts()->create(['title' => 'First graph post']);

$user = User::with('posts')->where('name', 'Ada')->first();
$user->posts->pluck('title'); // ['First graph post']
$user->id;                    // UUID Eloquent key
$user->elementId();           // Neo4j element id when a full node was returned
```

### 3. Joins and relationships

**Property / FK joins** use stock Eloquent relations. Laravel joins compile to multi-node `MATCH` + `WHERE` on node properties (including `belongsToMany` via a pivot **label**):

```php
$post = $user->posts()->create(['title' => 'Hello Neo4j']);

User::with('posts')->where('id', $user->id)->first()->posts->first()->title;
// "Hello Neo4j"
```

**Graph joins** use `matchRelationship()` — real Cypher edges, not foreign keys:

```php
$matrix = Movie::create(['title' => 'The Matrix']);

$user->movies()->attach($matrix->id, ['roles' => ['Neo']]);

User::with('movies')->find($user->id)->movies->pluck('title');
// ['The Matrix']

$user->movies()->where('title', 'The Matrix')->get();
```

On the query builder, the same pattern is `matchRelationship()` (or `joinRelationship()` when migrating from property joins):

```php
use Illuminate\Support\Facades\DB;

DB::connection('neo4j')
    ->table('User')
    ->matchRelationship('ACTED_IN>', 'Movie', 'role', 'film')
    ->where('film.title', 'The Matrix')
    ->select(['n', 'role', 'film'])
    ->get();

// Variable-length paths (friends-of-friends, etc.)
DB::connection('neo4j')
    ->table('Person')
    ->matchPath('p', 'KNOWS*1..3>', 'Person', 'knows', 'friend')
    ->select(['n', 'p', 'friend'])
    ->get();
```

Cleanup when you are done experimenting:

```php
DB::connection('neo4j')->statement(
    'MATCH (n) WHERE n:User OR n:Post OR n:Movie DETACH DELETE n'
);
```

---

## Usage

### Executing Cypher queries

```php
use Illuminate\Support\Facades\DB;

$db = DB::connection('neo4j');

$rows = $db->select('MATCH (n:Person) RETURN n.name AS name LIMIT $limit', [
    'limit' => 10,
]);

$db->statement('CREATE (n:Person {name: $name})', ['name' => 'Trinity']);
```

`select()` returns an array of `stdClass` row objects. Prefer named `$parameters` over string concatenation.

### Query builder

```php
use Illuminate\Support\Facades\DB;

$people = DB::connection('neo4j')
    ->table('Person')
    ->where('name', 'Keanu Reeves')
    ->get();

// Bulk upsert — one UNWIND + MERGE statement
DB::connection('neo4j')->table('Person')->upsert(
    [
        ['email' => 'neo@example.com', 'name' => 'Neo'],
        ['email' => 'trinity@example.com', 'name' => 'Trinity'],
    ],
    ['email'],
    ['name']
);
```

### Relationship patterns

Direction markers on the type: `Type>` / `>Type` (outgoing), `<Type` / `Type<` (incoming), bare `Type` (undirected).

```php
use Illuminate\Support\Facades\DB;

$rows = DB::connection('neo4j')
    ->table('Person')
    ->matchRelationship('ACTED_IN>', 'Movie', 'role', 'film')
    ->where('role.roles', 'Neo')
    ->where('film.title', 'The Matrix')
    ->select(['n', 'role', 'film'])
    ->get();
// MATCH (n:Person)-[role:ACTED_IN]->(film:Movie) WHERE ... RETURN n, role, film
```

Create a directed edge between existing nodes (`CREATE` — repeats create duplicates):

```php
DB::connection('neo4j')
    ->table('Person')
    ->insertRelationship(
        'ACTED_IN>',
        'Movie',
        ['id' => $personId],
        ['id' => $movieId],
        ['roles' => ['Neo']],
    );
```

Bulk relationship writes (one `UNWIND` statement per call; missing nodes are skipped):

```php
$people = DB::connection('neo4j')->table('Person');
$rows = [
    ['from' => ['id' => $keanu], 'to' => ['id' => $matrix], 'properties' => ['roles' => ['Neo']]],
    ['from' => ['id' => $carrie], 'to' => ['id' => $matrix], 'properties' => ['roles' => ['Trinity']]],
];

$people->insertRelationships('ACTED_IN>', 'Movie', $rows); // CREATE
$people->upsertRelationships('ACTED_IN>', 'Movie', $rows); // MERGE + SET
$people->syncRelationships('ACTED_IN>', 'Movie', $rows);   // keep listed edges; nodes stay
$people->deleteRelationships('ACTED_IN>', 'Movie', [['from' => ['id' => $keanu]]]);
```

`syncRelationships()` replaces that type's edges for each listed *from* node without deleting nodes. Rows without a `to` map in `deleteRelationships()` remove all edges of that type from the node.

### Eloquent models

Add `HasNeo4jConnection` to a normal Eloquent model, or extend `Neo4jModel`. The class name becomes the default label (`User` → `:User`). New models get a UUID `id` automatically. See the [Quick Start](#5-minute-quick-start) for a full walkthrough.

```php
$person = Person::create(['name' => 'Pratiksha', 'email' => 'pratiksha@example.com']);
$person = Person::where('name', 'Pratiksha')->first();

$person->id;          // UUID Eloquent key
$person->elementId(); // Neo4j element id when a full node was returned
```

Also supported on Neo4j models:

- Laravel `SoftDeletes` (`deleted_at`; hard delete uses `DETACH DELETE`)
- Pagination (`paginate`, `simplePaginate`, `cursorPaginate`)
- Subquery filters via `whereIn` / `whereExists` (and `not` variants) using Laravel's closure / builder APIs

### Eloquent joins (FK-style relations)

Stock Eloquent relations work against **node properties**. Joins compile to multi-node `MATCH` + equality `WHERE` (not Cypher relationship types):

```php
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Neo4j\Neo4jLaravel\Neo4jModel;

class User extends Neo4jModel
{
    public function profile(): HasOne
    {
        return $this->hasOne(Profile::class, 'user_id', 'id');
    }

    public function posts(): HasMany
    {
        return $this->hasMany(Post::class, 'user_id', 'id');
    }

    public function roles(): BelongsToMany
    {
        // Pivot is a node label (e.g. :RoleUser), not an SQL table
        return $this->belongsToMany(Role::class, 'RoleUser', 'user_id', 'role_id');
    }
}

class Profile extends Neo4jModel
{
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'id');
    }
}

$user = User::create(['name' => 'Ada']);
$user->profile()->create(['bio' => 'Engineer']);
$user->posts()->create(['title' => 'First']);
$user->roles()->attach(Role::create(['name' => 'admin'])->id);

$user = User::with(['profile', 'posts', 'roles'])->where('name', 'Ada')->first();
$user->profile->bio;           // Engineer
$user->posts->pluck('title');  // ['First']
$user->roles->pluck('name');   // ['admin']
```

Also supported: `hasOneThrough` / `hasManyThrough`, and polymorphic `morphOne` / `morphMany` / `morphTo` / `morphToMany` / `morphedByMany` via type + id properties (and a pivot label for morph-to-many).

### Graph relationships on models

For first-class Cypher edges, use `matchRelationship()` (same name as on the query builder):

```php
use Neo4j\Neo4jLaravel\Neo4jModel;
use Neo4j\Neo4jLaravel\Relations\MatchRelationship;

class Person extends Neo4jModel
{
    public function movies(): MatchRelationship
    {
        return $this->matchRelationship(Movie::class, 'ACTED_IN>');
    }
}

$person->movies;                               // lazy
$person->movies()->where('title', '…')->get(); // constrained
Person::with('movies')->get();                 // eager

$person->movies()->attach($movie->id, ['roles' => ['Neo']]);
$person->movies()->sync([$matrix->id]);
$person->movies()->detach($movie->id);
$person->movies()->create(['title' => 'The Matrix'], ['roles' => ['Neo']]);
```

Existence checks work: `whereHas('movies')`, `has('movies')`, `whereDoesntHave('movies')`, nested `whereHas`, and `has('movies.studio')` compile to correlated `EXISTS` / `NOT EXISTS`. Callbacks filter **related-node** properties (e.g. `where('title', …)`), not relationship properties.

Still **not supported** on graph relations: count comparisons (`has('movies', '>=', 2)`), `withCount()`, and filtering on relationship properties inside `whereHas` callbacks. Property access on variable-length relationship aliases or `matchPath()` path aliases (e.g. `where('r.since', …)`) is refused — filter related-node properties or use `whereRaw`/`selectRaw` with list/path functions.

### Transactions

Every query inside a transaction — raw Cypher, the query builder, and Eloquent — runs on one Neo4j transaction, so a failure rolls all of it back:

```php
DB::connection('neo4j')->transaction(function () use ($movie) {
    $person = Person::create(['name' => 'Keanu Reeves']);
    $person->movies()->attach($movie->id, ['roles' => ['Neo']]);

    throw new \RuntimeException('Neither the person nor the edge is persisted.');
});

// Retry up to 3 times on Neo4j transient errors (Neo.TransientError.*, e.g. deadlocks)
DB::connection('neo4j')->transaction(fn () => /* ... */ null, attempts: 3);
```

`transactionLevel()`, `DB::afterCommit()`, `ShouldDispatchAfterCommit`, and the transaction events work as on SQL connections. Nested transactions share the outer Neo4j transaction; Neo4j has no savepoints, so rolling back a nested level rolls back everything, and further queries in the outer level throw a `LogicException` until it is rolled back too.

Manual control:

```php
$db = DB::connection('neo4j');

$db->beginTransaction();
try {
    $db->statement('CREATE (n:Person {name: $name})', ['name' => 'Morpheus']);
    $db->commit();
} catch (\Throwable $e) {
    $db->rollBack();
    throw $e;
}
```

Client-style (also captured for logging / Debugbar when resolved from the container):

```php
use Laudis\Neo4j\Contracts\ClientInterface;
use Laudis\Neo4j\Contracts\TransactionInterface;

app(ClientInterface::class)->writeTransaction(function (TransactionInterface $tx) {
    return $tx->run(
        'CREATE (n:Person {name: $name}) RETURN n',
        ['name' => 'Switch']
    );
});
```

### Dependency injection

```php
use Laudis\Neo4j\Contracts\SessionInterface;

class MovieController
{
    public function index(SessionInterface $session)
    {
        $result = $session->run('MATCH (m:Movie) RETURN m.title AS title LIMIT 25');

        return response()->json($result->toArray());
    }
}
```

Container-resolved `ClientInterface`, `DriverInterface`, and `SessionInterface` are wrapped so Cypher is logged the same way as `DB::connection('neo4j')`. A client you construct yourself (outside the container) bypasses capture.

### Vector search

Requires a Neo4j vector index on the property you query. Prefer creating it via migrations so the name matches `whereVectorSimilarTo()`:

```php
use Illuminate\Support\Facades\Schema;
use App\Models\Document; // extends Neo4jModel
use Neo4j\Neo4jLaravel\Support\Neo4jSchemaNames;

// Migration (up): default index name = document_embedding
Schema::connection('neo4j')->node(Document::schemaLabel(), function ($node) {
    $node->unique('id');
    $node->vector('embedding', 1536); // cosine; pass 'euclidean' as 3rd arg if needed
});

// Same name helpers (optional explicit create):
// DB::connection('neo4j')->createVectorIndex(
//     Neo4jSchemaNames::vectorIndex('Document', 'embedding'), // or Document::vectorIndexName()
//     'Document', 'embedding', 1536
// );

Document::query()
    ->whereVectorSimilarTo('embedding', [1.0, 0.0, 0.0], minSimilarity: 0.9)
    ->limit(10)
    ->get();
```

Index naming convention (shared by migrations and queries): `{label}_{property}` (label lowercased, property name as written) — e.g. `Document` + `embedding` → `document_embedding`. Override with the 4th arg to `vector()` or `useVectorIndex('custom_name')` on the query.

The search vector can be a float array, a Laravel `Collection`, any `Arrayable`, or a Neo4j list. Passing a **string** embeds the text through Laravel's `Stringable::toEmbeddings` macro, which `laravel/ai` registers. Without that macro, string input throws an `InvalidArgumentException`; this package does not depend on `laravel/ai` and does not call an embedding provider itself.

`minSimilarity` is compared with the Neo4j vector score. For cosine indexes that score is `(1 + cosine) / 2`, so orthogonal vectors score `0.5`, identical vectors score `1.0`, and `minSimilarity: 0.6` is the default.

Limits:

- `limit(N)` returns the top N by score. Without other `where` clauses it uses the vector index directly.
- Omitting `limit()` returns every result above the threshold.
- `limit(0)` returns no rows, as in Laravel's SQL builder.

Filters are applied before scoring, so `where('active', true)` never misses matches because the index returned only inactive neighbours. Filtered and unlimited searches score each node with `vector.similarity.cosine()` (exact, but a scan over the label). If your index uses euclidean similarity, call `useVectorSimilarityFunction('euclidean')` so those searches score the same way the index does.

Laravel AI’s `SimilaritySearch::usingModel()`-style flow is the same query steps: scope → soft-delete aware model query → `whereVectorSimilarTo` with a string (via `toEmbeddings`) or embedding array → `limit`. See `tests/Integration/Neo4jVectorSimilaritySearchTest.php`.

---

## Schema and migrations

This package reuses Laravel's original `Migrator` and Artisan commands. Prefer graph-native schema with `Schema::connection('neo4j')->node()` / `relationship()` — **labels and relationship types are not created as data**; only indexes and constraints are. Phase 1 also maps SQL-shaped `Schema::create()` / `hasTable()` / `drop()` onto labels when you need migrate-compatible blueprints.

### How it fits together

Laravel's `Migrator` and Artisan commands stay unchanged. The only Neo4j-specific piece for history is a thin `MigrationRepositoryInterface` adapter:

- **History CRUD** goes through the existing query builder on label `:_LaravelMigration` (`migration`, `batch`, `migrated_at`), with a uniqueness constraint on `migration`.
- **Stock `DatabaseMigrationRepository` is not used for Neo4j** — history uses `Neo4jMigrationRepository`. SQL connections still use Laravel's repository via a connection-aware wrapper.
- **Eloquent models are not used for history** — the Migrator talks to the repository contract, and `HasNeo4jConnection` would auto-assign UUID ids that Laravel's `log()` does not supply.
- **Schema API** supports both graph-native (`node()` / `relationship()`) and SQL-style (`create()` / `hasTable()` / `drop()`) via `Neo4jSchemaBuilder`, plus introspection and schema-only drops. No custom `Neo4jMigrator` and no replacement Artisan commands.

### Create a migration (graph-native)

```bash
php artisan make:migration create_movie_graph_schema
```

```php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('neo4j')->node('Person', function ($node) {
            $node->unique('email');       // person_email_unique
            $node->index('name');         // person_name_index
            // $node->vector('embedding', 1536); // person_embedding (matches whereVectorSimilarTo)
        });

        Schema::connection('neo4j')->node('Movie', function ($node) {
            $node->index('released');
        });

        Schema::connection('neo4j')->relationship('ACTED_IN', function ($relationship) {
            $relationship->index('role'); // acted_in_role_index
        });
    }

    public function down(): void
    {
        Schema::connection('neo4j')->dropConstraint('person_email_unique');
        Schema::connection('neo4j')->dropIndex('person_name_index');
        Schema::connection('neo4j')->dropIndex('movie_released_index');
        Schema::connection('neo4j')->dropIndex('acted_in_role_index');
    }
};
```

Default schema object names (via `Neo4jSchemaNames`):

| Kind | Pattern | Example |
| --- | --- | --- |
| Unique / primary | `{owner}_{properties}_{unique\|primary}` | `person_email_unique` |
| Range / rel index | `{owner}_{properties}_index` | `person_name_index` |
| Vector | `{owner}_{property}` (same as `whereVectorSimilarTo`) | `document_embedding` |

Pass an explicit name argument to `unique()` / `index()` / `vector()` to override.

#### Upgrading: vector index names

Migrations created with the earlier default (`{owner}_{property}_vector`, for example `document_embedding_vector`) produced vector index names that `whereVectorSimilarTo()` does not look for. The default is now `{owner}_{property}` (`document_embedding`).

Existing indexes are not renamed automatically, and Neo4j has no command to rename an index. If you created vector indexes with the old default, do one of the following:

- **Keep the old name** and point queries at it:

  ```php
  Document::query()
      ->useVectorIndex('document_embedding_vector')
      ->whereVectorSimilarTo('embedding', $vector)
      ->limit(10)
      ->get();
  ```

- **Rebuild the index under the new name.** Run this in Neo4j, using the dimensions and similarity function your migration uses:

  ```cypher
  DROP INDEX document_embedding_vector IF EXISTS;
  CREATE VECTOR INDEX document_embedding IF NOT EXISTS FOR (n:Document) ON (n.embedding)
  OPTIONS {indexConfig: {`vector.dimensions`: 1536, `vector.similarity_function`: 'cosine'}};
  ```

Because of the rename, `down()` in a migration that used the old default drops `document_embedding`, not the `_vector` index. Drop the old index manually as shown above. Re-running an old migration with the new default may also fail if an equivalent index already exists under the old name.

### Eloquent + embeddings (conventions)

| Concern | Recommended pattern |
| --- | --- |
| Model label | Class basename Studly (`Document`), or `$table` / `setLabel()` |
| Eloquent PK | UUID `id` (auto on create) + `unique('id')` in schema |
| Natural keys | `unique('email')` etc. |
| FK-style joins | `index('user_id')` on the property used in `whereColumn` joins |
| Embeddings | `vector('embedding', $dimensions)` + store float array on the model |
| Query | `Model::query()->whereVectorSimilarTo('embedding', …)` — index name = `Model::vectorIndexName()` |

Publish optional stubs:

```bash
php artisan vendor:publish --tag=neo4j-laravel-stubs
# → stubs/neo4j-laravel/neo4j-model.stub
# → stubs/neo4j-laravel/neo4j-graph-migration.stub
```

### SQL-style Schema::create (Phase 1)

```php
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

Schema::connection('neo4j')->create('User', function (Blueprint $table) {
    $table->uuid('id')->primary();
    $table->string('email')->unique();
    $table->string('name')->index();
});
```

> [!IMPORTANT]
> **Typed columns are not materialized.** `string()`, `integer()`, `boolean()`, and similar blueprint methods do **not** create properties on nodes. Neo4j is schemaless for properties: `Schema::create()` only emits **constraints and indexes** (primary / unique / index / fulltext). At least one of those is required so `hasTable()` can see the label before any nodes exist.

```php
// Works: uniqueness constraint + range index
Schema::connection('neo4j')->create('User', function (Blueprint $table) {
    $table->uuid('id')->primary();
    $table->string('email')->unique();
});

// Throws: no primary / unique / index / fulltext — label would be invisible to hasTable()
Schema::connection('neo4j')->create('Post', function (Blueprint $table) {
    $table->string('title');
});
```

### Which Schema API to use

| Goal | Prefer |
| --- | --- |
| Graph indexes/constraints in app migrations | `Schema::connection('neo4j')->node()` / `relationship()` |
| Laravel migrate-compatible blueprints (`migrate:install`, SQL muscle memory) | `Schema::create()` / `hasTable()` / `drop()` (Phase 1 — tables map to labels) |
| Inspect what exists (labels, props, indexes, constraints, rel types) | Phase 4 introspection + `php artisan neo4j:schema` |
| Remove indexes/constraints but keep nodes | `dropSchema()` / `dropSchemaIfExists()` (not `drop()`) |

If the Neo4j connection config sets a `prefix`, it is applied to **both** SQL-style table names and graph-native `node()` / `relationship()` owners (e.g. prefix `app_` → label `app_User`, type `app_ACTED_IN`) so `hasTable()` and introspection stay aligned with what DDL created.

### Introspection (Phase 4)

Phase 4 exists so developers can **see and reason about graph schema the same way they do relational schema** — without dropping to raw `SHOW INDEXES` / `CALL db.labels()` Cypher. Laravel tooling and tinker workflows get label/property/index/constraint/relationship-type visibility, clearer Enterprise multi-database errors, and schema-only drops.

```php
$schema = Schema::connection('neo4j');

$schema->getTables();              // labels (nodes + index/constraint targets); case-sensitive
$schema->getColumns('User');       // properties observed on :User nodes (empty until nodes exist)
$schema->getIndexes('User');       // indexes / uniqueness for that label
$schema->getConstraints('User');   // Neo4j constraints (optional label/type filter)
$schema->getRelationshipTypes();  // relationship types (data + relationship indexes)
$schema->getForeignKeys('User');   // always [] — Neo4j has no FKs
$schema->getSchemaStatus();        // labels + rel types + constraints overview
$schema->getSchemaStatus('User');  // same, plus columns + indexes for that label
```

```bash
php artisan neo4j:schema                       # labels, relationship types, constraints
php artisan neo4j:schema User --database=neo4j # plus observed columns + indexes for :User
php artisan neo4j:schema --json                # machine-readable schema dump (tooling / CI)
```

> [!NOTE]
> `getColumns('User')` lists properties **seen on existing `:User` nodes** (`db.schema.nodeTypeProperties`). After `Schema::create()` with only indexes/constraints and no data, columns are empty — use `getIndexes()` / `getConstraints()` / `neo4j:schema User` for DDL visibility before inserts.

### Drop semantics

| API | What it removes |
| --- | --- |
| `dropIndex()` / `dropConstraint()` | Named schema object only — **does not** delete nodes |
| `dropSchema('User')` / `dropSchemaIfExists('User')` | Constraints and indexes for that label — **does not** delete nodes |
| `drop('User')` / `dropIfExists('User')` | Constraints and indexes for that label, then **`DETACH DELETE` all `:User` nodes** (SQL `DROP TABLE` semantics — data goes too) |
| `Schema::table('User', fn ($t) => $t->drop())` / `->dropIfExists()` | Same as `drop()` / `dropIfExists()` above — Blueprint drop commands take the full cleanup path, not a node-only delete |
| `Schema::table('User', fn ($t) => $t->dropColumn('email'))` | Constraints and indexes that reference `email` on that label, then `REMOVE n.email` from existing nodes (nodes themselves are kept) |
| `dropAllTables()` | **All** user constraints/indexes, then **`MATCH (n) DETACH DELETE n`** — wipes the connected database |

```php
// Schema-only: keep :User nodes, remove constraints/indexes for the label
Schema::connection('neo4j')->dropSchema('User');

// Destructive: also DETACH DELETE every :User node
Schema::connection('neo4j')->drop('User');
```

> [!WARNING]
> Prefer `dropSchema()` / `dropIndex()` / `dropConstraint()` when you only want DDL cleanup. Use label-scoped `drop()` / `dropIfExists()` when you intentionally want SQL DROP TABLE behavior. Use `dropAllTables()` only for tests or an intentional migrate:fresh-style wipe. Never call it on a shared or production Neo4j instance.

### Production safety (destructive ops)

Data-deleting Schema APIs are gated so a careless `migrate:fresh` cannot wipe a production graph by default:

| Operation | Deletes graph data? | Gated? |
| --- | --- | --- |
| `dropSchema()` / `dropIndex()` / `dropConstraint()` | No | Never blocked |
| `drop()` / `dropIfExists()` (when label exists) | Yes — `DETACH DELETE` that label | Yes |
| `dropAllTables()` / `migrate:fresh` | Yes — **entire** connected DB | Yes |
| `dropDatabaseIfExists()` | Yes — drops the Neo4j database | Yes |

| `NEO4J_ALLOW_DESTRUCTIVE_SCHEMA` | Behavior |
| --- | --- |
| unset | Allow unless `APP_ENV=production` |
| `true` | Allow (local, CI, intentional fresh) |
| `false` | Always block — throws `DestructiveSchemaOperationException` |

Per-connection override (wins over the package env):

```php
'neo4j' => [
    'driver' => 'neo4j',
    // ...
    'allow_destructive_schema' => true, // or false
],
```

```env
# Explicit allow for staging migrate:fresh (still irreversible — use with care)
NEO4J_ALLOW_DESTRUCTIVE_SCHEMA=true
```

### Create / drop database

`Schema::connection('neo4j')->createDatabase('analytics')` and `dropDatabaseIfExists('analytics')` compile to Neo4j multi-database Cypher. That feature is **Enterprise Edition only**. The driver detects the server edition first (`CALL dbms.components()`) and, on Community, throws a clear `RuntimeException` explaining the Enterprise requirement **before sending any DDL**. If the edition cannot be detected (for example the user may not call `dbms.components()`), the statement is still attempted and a raw `UnsupportedAdministrationCommand` is rewritten into the same message. There is no Community fallback. `dropDatabaseIfExists()` is also gated by the destructive-schema flag above.

```php
$schema = Schema::connection('neo4j');

$schema->getEdition();            // 'community' | 'enterprise' | null (undetectable)
$schema->supportsMultiDatabase(); // false only when Community is positively detected
```

### Run, status, and rollback

Use the stock Laravel commands (with Neo4j as the migration connection):

```bash
php artisan migrate --database=neo4j
php artisan migrate:status --database=neo4j
php artisan migrate:rollback --database=neo4j
php artisan migrate:reset --database=neo4j
```

`migrate:install` creates the uniqueness constraint that backs the history repository when needed; `migrate` also installs it automatically if missing.

#### Rollback contracts

| Migration style | Typical `down()` | Effect on data |
| --- | --- | --- |
| Graph-native | `dropIndex()` / `dropConstraint()` | Schema only — nodes/relationships remain |
| SQL-style | `drop('User')` / `dropIfExists('User')` | Schema **and** all `:User` nodes deleted |
| Schema-only SQL cleanup | `dropSchema('User')` | Indexes/constraints for the label only |

Write `down()` to match how `up()` was defined. Prefer graph-native or `dropSchema()` in production rollbacks unless you intentionally want SQL DROP TABLE semantics.

#### Production patterns

- Keep `NEO4J_ALLOW_DESTRUCTIVE_SCHEMA` unset or `false` in production; use `dropSchema` / named drops in rollbacks.
- Do **not** run concurrent `php artisan migrate` against the same Neo4j database — history uses a uniqueness constraint on `:_LaravelMigration(migration)`, but batch allocation is not distributed-locked.
- History is scoped per Neo4j **database** on the connection (`database` key / `NEO4J_DATABASE`), not per Laravel app name.
- Treat `migrate:fresh` as a wipe operation; it calls `dropAllTables()` and requires the destructive flag when production defaults would block it.

### Known limitations

| Topic | Detail |
| --- | --- |
| Typed blueprint columns | Not materialized as node properties — only constraints/indexes are created |
| `getColumns()` | Reflects properties on existing nodes only — empty right after DDL with no data |
| `hasTable()` | Case-sensitive (Neo4j labels are); `User` ≠ `user` |
| Connection `prefix` | Applied to SQL-style tables **and** `node()` / `relationship()` owners |
| Schema transactions | Neo4j DDL is not wrapped in Bolt transactions by the Migrator (`supportsSchemaTransactions` is false) |
| Graph-native / schema-only rollback | `dropIndex()` / `dropConstraint()` / `dropSchema()` remove DDL only — **do not** delete nodes or relationships |
| SQL-style `drop()` | **Does** `DETACH DELETE` nodes for that label (unlike `dropSchema()`); gated in production by default |
| Destructive ops | Blocked in production unless `NEO4J_ALLOW_DESTRUCTIVE_SCHEMA=true` (or connection override) |
| Concurrent migrate | Not supported against the same Neo4j database; run a single migrator at a time |
| Multi-database | `createDatabase` / `dropDatabaseIfExists` need Enterprise; Community gets a rewritten driver error |
| Labels as data | Defining a node label never creates nodes by itself |
| History label | Fixed internal label `:_LaravelMigration` (isolated per Neo4j connection/database) |
| Supported Neo4j | Index/constraint Cypher targets Neo4j 5.x (CI uses 5.22) |


---

## Configuration

### Connection keys

| Key | Env | Default | Purpose |
| --- | --- | --- | --- |
| `driver` | — | `neo4j` | Must be `neo4j` |
| `url` | `NEO4J_URL` | `bolt://localhost:7687` | Bolt / Neo4j URI (or set `host` + `port` instead) |
| `username` | `NEO4J_USERNAME` | `neo4j` | Auth username |
| `password` | `NEO4J_PASSWORD` | `''` | Auth password |
| `database` | `NEO4J_DATABASE` | `neo4j` | Neo4j database name |
| `auth_scheme` | `NEO4J_AUTH_SCHEME` | `basic` | `basic`, `kerberos`, `oidc`, or `none` |
| `ssl.mode` | `NEO4J_SSL_MODE` | `from_url` | `from_url`, `enable`, `enable_with_self_signed`, `disable` |
| `ssl.verify_peer` | `NEO4J_SSL_VERIFY_PEER` | `true` | TLS peer verification |
| `connection.timeout` | `NEO4J_CONNECTION_TIMEOUT` | `30` | Acquire-connection timeout (seconds) |
| `connection.max_pool_size` | `NEO4J_MAX_POOL_SIZE` | `100` | Driver pool size |

For `kerberos`, provide `ticket` on the connection array. For `oidc`, provide `auth_token` or `token`.

> The service provider maps `url` / `host`+`port`, auth, SSL, and `connection.*` into the Neo4j client. A top-level `transaction.timeout` key is **not** currently forwarded from `config/database.php` into the client factory.

### Package config (`neo4j-laravel`)

Merged from the package; override with env:

| Key | Env | Default | Purpose |
| --- | --- | --- | --- |
| `query_log_channel` | `NEO4J_QUERY_CHANNEL` | `''` | Named Laravel log channel for the end-of-request Cypher flush |
| `allow_destructive_schema` | `NEO4J_ALLOW_DESTRUCTIVE_SCHEMA` | unset → allow unless `production` | Permit `drop()` / `dropAllTables()` / `migrate:fresh` / `dropDatabaseIfExists` |

---

## Logging and debugging

### Query log flush

Each Neo4j connection keeps an in-memory query log (same entries as `getQueryLog()`, timed via the existing `logQuery()` path). After each HTTP request or console command, the buffer is flushed once as `debug` lines, then cleared.

| `NEO4J_QUERY_CHANNEL` | Behavior |
| --- | --- |
| unset / empty | `Log::debug('Neo4j query', $entry)` on the app default log stack |
| non-empty name that exists in `config/logging.php` | `Log::channel(...)->debug(...)` |
| non-empty but missing channel | Falls back to the default logger |

Example dedicated channel in `config/logging.php`:

```php
'neo4j_queries' => [
    'driver' => 'daily',
    'path' => storage_path('logs/neo4j-queries.log'),
    'level' => env('LOG_LEVEL', 'debug'),
    'days' => 14,
],
```

```env
NEO4J_QUERY_CHANNEL=neo4j_queries
```

### Laravel Debugbar (optional)

Install barryvdh or fruitcake Debugbar as a **dev** dependency. No extra Neo4j config is required.

When Debugbar's database (`queries`) collector is enabled, Cypher run through the Laravel connection API **or** container-resolved client/driver/session appears in the shared **Queries** tab via Laravel's `QueryExecuted` event. The connection name identifies Neo4j rows.

Failed Cypher stays listed: the statement keeps the original query and appends `/* Neo4j error: … */`. The in-memory query log keeps the clean Cypher plus `status` / `error_message`.

```php
DB::connection('neo4j')->select('MATCH (n) RETURN n LIMIT $limit', ['limit' => 10]);

// Also captured when SessionInterface comes from the container
$session->run('MATCH (n) RETURN n LIMIT $limit', ['limit' => 10]);
```

In SPA / API apps, ensure `storage/debugbar` is writable and inspect the API request dataset — not only the HTML shell.

---

## Troubleshooting

| Symptom | What to check |
| --- | --- |
| `Cannot connect to any server` / connectivity failures | Neo4j is running; `NEO4J_URL` host/port match your deployment; firewall / Docker network; try `app(ClientInterface::class)->verifyConnectivity()` |
| `Default Neo4j connection '…' is not configured or invalid` | `database.default` must be a connection whose `driver` is `neo4j`, and that connection must exist under `database.connections` |
| `Missing required URL or host/port` | Set `url`, or both `host` and `port`, on the neo4j connection |
| Auth failures | `NEO4J_USERNAME` / `NEO4J_PASSWORD`; for Aura use the console URI (`neo4j+s://…`) and matching SSL settings |
| Session / auth errors with Neo4j as default | Set `SESSION_DRIVER=file` (or redis, etc.); keep Laravel auth on a relational store unless you intentionally model users in Neo4j |
| Cypher missing from Debugbar | Install barryvdh/fruitcake Debugbar; enable the queries collector; resolve client/session from the container (or use `DB::connection('neo4j')`); for AJAX, open the API request in Debugbar |
| `NEO4J_QUERY_CHANNEL` seems ignored | Channel name must exist under `logging.channels`; otherwise the package falls back to the default logger |
| Unsupported PHP / Laravel | PHP 8.2+ and Illuminate 12–13 are required by Composer |
| `Neo4j Schema::create() requires at least one primary, unique, index, or fulltext` | Add a primary/unique/index/fulltext so `hasTable()` can see the label; typed columns alone are not materialized. Or use graph-native `node()` / `relationship()` |
| `Schema::createDatabase() requires Neo4j Enterprise Edition` | Multi-database needs Enterprise; Community has no fallback. Use a single database or upgrade |
| `destructive schema operations are disabled` | `drop()` / `dropAllTables()` / `migrate:fresh` blocked; set `NEO4J_ALLOW_DESTRUCTIVE_SCHEMA=true` only when intentional, or use `dropSchema()` |
| Migration history / constraint errors | Ensure the Neo4j user can create constraints; run `migrate` with `--database=neo4j`; history lives under `:_LaravelMigration` |

Open an issue: [github.com/neo4j-php/neo4j-laravel/issues](https://github.com/neo4j-php/neo4j-laravel/issues).

---

## Testing

From a clone of this repository:

```bash
composer test:unit
composer test:integration   # needs a reachable Neo4j (see docker-compose.yml)
```

Or run the full suite:

```bash
composer test
```

---

## Contributing

Bug reports and pull requests are welcome on [GitHub Issues](https://github.com/neo4j-php/neo4j-laravel/issues) and [Pull Requests](https://github.com/neo4j-php/neo4j-laravel/pulls).

There is no separate `CONTRIBUTING.md` in the repository yet — follow existing code style (`composer cs`, `composer analyze`) and add tests for behavioral changes.

---

## License

This package is open-source software licensed under the [MIT license](https://opensource.org/licenses/MIT).

> Note: the repository does not currently include a root `LICENSE` file; the MIT license is declared in `composer.json` and on Packagist.

---

Proudly maintained by [Nagels Tech](https://nagels.tech/).
