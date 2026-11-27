<?php

namespace Neo4j\Neo4jLaravel\Tests\Integration;

use Illuminate\Database\Migrations\DatabaseMigrationRepository;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Neo4j\Neo4jLaravel\Tests\TestCase;

final class Neo4jSchemaMigrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $schema = Schema::connection('neo4j');
        $schema->dropConstraint('person_email_unique');
        $schema->dropIndex('person_name_index');
        $schema->dropIndex('acted_in_role_index');
        $schema->dropAllTables();
    }

    protected function tearDown(): void
    {
        $schema = Schema::connection('neo4j');
        $schema->dropConstraint('person_email_unique');
        $schema->dropIndex('person_name_index');
        $schema->dropIndex('acted_in_role_index');
        $schema->dropAllTables();

        parent::tearDown();
    }

    public function testNodeAndRelationshipSchemaCreateIndexesWithoutCreatingData(): void
    {
        Schema::connection('neo4j')->node('Person', function ($node): void {
            $node->unique('email');
            $node->index('name');
        });

        Schema::connection('neo4j')->relationship('ACTED_IN', function ($relationship): void {
            $relationship->index('role');
        });

        $names = array_map(
            static fn (object $row): string => (string) $row->name,
            Schema::connection('neo4j')->getConnection()->select(
                'SHOW CONSTRAINTS YIELD name RETURN name AS name'
            )
        );
        self::assertContains('person_email_unique', $names);

        $indexNames = array_map(
            static fn (object $row): string => (string) $row->name,
            Schema::connection('neo4j')->getConnection()->select(
                'SHOW INDEXES YIELD name RETURN name AS name'
            )
        );
        self::assertContains('person_name_index', $indexNames);
        self::assertContains('acted_in_role_index', $indexNames);

        // Schema definitions must not create application nodes.
        $count = Schema::connection('neo4j')->getConnection()
            ->select('MATCH (n:Person) RETURN count(n) AS c')[0]->c;
        self::assertSame(0, $count);
    }

    public function testDropRemovesSchemaObjectsOnly(): void
    {
        $connection = Schema::connection('neo4j')->getConnection();
        $connection->statement('CREATE (n:Person {email: $email, name: $name})', [
            'email' => 'ada@example.com',
            'name' => 'Ada',
        ]);

        Schema::connection('neo4j')->node('Person', function ($node): void {
            $node->unique('email');
            $node->index('name');
        });

        Schema::connection('neo4j')->dropConstraint('person_email_unique');
        Schema::connection('neo4j')->dropIndex('person_name_index');

        $count = $connection->select('MATCH (n:Person {email: $email}) RETURN count(n) AS c', [
            'email' => 'ada@example.com',
        ])[0]->c;
        self::assertSame(1, $count);

        $connection->statement('MATCH (n:Person {email: $email}) DETACH DELETE n', [
            'email' => 'ada@example.com',
        ]);
    }

    public function testCreateEmitsConstraintsAndHasTableWithoutNodes(): void
    {
        Schema::connection('neo4j')->create('User', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('email')->unique();
            $table->string('name')->index();
        });

        self::assertTrue(Schema::connection('neo4j')->hasTable('User'));

        $indexes = Schema::connection('neo4j')->getIndexes('User');
        $indexNames = array_column($indexes, 'name');
        $byName = array_column($indexes, null, 'name');

        self::assertContains('user_id_primary', $indexNames);
        self::assertContains('user_email_unique', $indexNames);
        self::assertContains('user_name_index', $indexNames);
        self::assertTrue($byName['user_id_primary']['primary']);
        self::assertTrue($byName['user_id_primary']['unique']);
        self::assertFalse($byName['user_email_unique']['primary']);
        self::assertTrue($byName['user_email_unique']['unique']);
    }

    public function testCreateWithoutIndexesIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('requires at least one primary, unique, index, or fulltext');

        Schema::connection('neo4j')->create('Post', function (Blueprint $table): void {
            $table->string('title');
        });
    }

    public function testDropIfExistsWithMissingLabelIsANoOp(): void
    {
        Schema::connection('neo4j')->dropIfExists('DoesNotExist');

        self::assertFalse(Schema::connection('neo4j')->hasTable('DoesNotExist'));
    }

    public function testDropRemovesNodesAndSchemaObjects(): void
    {
        $connection = $this->app->make('db')->connection('neo4j');

        Schema::connection('neo4j')->create('Movie', function (Blueprint $table): void {
            $table->string('title')->unique();
        });

        $connection->table('Movie')->insert(['title' => 'The Matrix']);
        self::assertTrue(Schema::connection('neo4j')->hasTable('Movie'));

        Schema::connection('neo4j')->drop('Movie');

        self::assertFalse(Schema::connection('neo4j')->hasTable('Movie'));
        self::assertSame([], $connection->table('Movie')->get()->all());
    }

    public function testGetRelationshipTypesAndConstraints(): void
    {
        $connection = Schema::connection('neo4j')->getConnection();
        $schema = Schema::connection('neo4j');

        $schema->node('Person', function ($node): void {
            $node->unique('email');
        });
        $schema->relationship('ACTED_IN', function ($relationship): void {
            $relationship->index('role');
        });

        $connection->statement(
            'CREATE (a:Person {email: $email})-[:ACTED_IN {role: $role}]->(m:Movie {title: $title})',
            [
                'email' => 'ada@example.com',
                'role' => 'lead',
                'title' => 'The Matrix',
            ]
        );

        $types = array_column($schema->getRelationshipTypes(), 'name');
        self::assertContains('ACTED_IN', $types);

        $constraints = $schema->getConstraints('Person');
        $names = array_column($constraints, 'name');
        self::assertContains('person_email_unique', $names);
        self::assertSame([], $schema->getForeignKeys('Person'));

        $connection->statement('MATCH (n) DETACH DELETE n');
    }

    public function testDropSchemaRemovesIndexesWithoutDeletingNodes(): void
    {
        $connection = Schema::connection('neo4j')->getConnection();
        $schema = Schema::connection('neo4j');

        $schema->create('User', function (Blueprint $table): void {
            $table->string('email')->unique();
            $table->string('name')->index();
        });

        $connection->statement('CREATE (n:User {email: $email, name: $name})', [
            'email' => 'ada@example.com',
            'name' => 'Ada',
        ]);

        $schema->dropSchema('User');

        $count = $connection->select('MATCH (n:User {email: $email}) RETURN count(n) AS c', [
            'email' => 'ada@example.com',
        ])[0]->c;
        self::assertSame(1, $count);

        $indexNames = array_map(
            static fn (object $row): string => (string) $row->name,
            $connection->select('SHOW INDEXES YIELD name RETURN name AS name')
        );
        self::assertNotContains('user_email_unique', $indexNames);
        self::assertNotContains('user_name_index', $indexNames);

        $connection->statement('MATCH (n:User {email: $email}) DETACH DELETE n', [
            'email' => 'ada@example.com',
        ]);
    }

    public function testGetSchemaStatusReflectsCreatedSchema(): void
    {
        $schema = Schema::connection('neo4j');

        $schema->create('User', function (Blueprint $table): void {
            $table->string('email')->unique();
            $table->string('name')->index();
        });

        $status = $schema->getSchemaStatus('User');

        self::assertContains('User', $status['labels']);
        self::assertSame('User', $status['label']);
        self::assertContains('user_email_unique', array_column($status['constraints'], 'name'));
        self::assertContains('user_email_unique', array_column($status['indexes'], 'name'));
        self::assertContains('user_name_index', array_column($status['indexes'], 'name'));
        // No nodes yet, so no observed properties.
        self::assertSame([], $status['columns']);
    }

    public function testGetEditionDetectsServerEdition(): void
    {
        $schema = Schema::connection('neo4j');

        self::assertContains($schema->getEdition(), ['community', 'enterprise']);
        self::assertSame($schema->getEdition() !== 'community', $schema->supportsMultiDatabase());
    }

    public function testCreateDatabaseReportsEnterpriseRequirementOnCommunity(): void
    {
        try {
            Schema::connection('neo4j')->createDatabase('neo4j_laravel_phase4_unused');
            self::markTestSkipped('CREATE DATABASE succeeded (Neo4j Enterprise).');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('requires Neo4j Enterprise Edition', $e->getMessage());
        }
    }

    public function testBlueprintDropRemovesNodesConstraintsAndIndexes(): void
    {
        $schema = Schema::connection('neo4j');
        $connection = $this->app->make('db')->connection('neo4j');

        $schema->create('Film', function (Blueprint $table): void {
            $table->string('title')->unique();
            $table->integer('year')->index();
        });
        $connection->table('Film')->insert(['title' => 'Alien', 'year' => 1979]);

        $schema->table('Film', function (Blueprint $table): void {
            $table->drop();
        });

        self::assertFalse($schema->hasTable('Film'));
        self::assertSame([], $connection->table('Film')->get()->all());
        self::assertSame([], $this->schemaNamesForLabel('Film'));
    }

    public function testDropColumnRemovesConstraintsAndIndexesOnThatProperty(): void
    {
        $schema = Schema::connection('neo4j');
        $connection = $this->app->make('db')->connection('neo4j');

        $schema->create('Customer', function (Blueprint $table): void {
            $table->string('email')->unique();
            $table->string('name')->index();
        });
        $connection->table('Customer')->insert(['email' => 'a@example.com', 'name' => 'Ada']);

        $schema->table('Customer', function (Blueprint $table): void {
            $table->dropColumn('email');
        });

        $remaining = $this->schemaNamesForLabel('Customer');
        self::assertNotContains('customer_email_unique', $remaining);
        self::assertContains('customer_name_index', $remaining);

        $row = (array) $connection->table('Customer')->first();
        self::assertSame('Ada', $row['name']);
        self::assertArrayNotHasKey('email', $row);
    }

    public function testDestructiveDropAllTablesCanBeBlockedByConfig(): void
    {
        $this->app['config']->set('neo4j-laravel.allow_destructive_schema', false);

        try {
            $this->expectException(\Neo4j\Neo4jLaravel\Exceptions\DestructiveSchemaOperationException::class);
            Schema::connection('neo4j')->dropAllTables();
        } finally {
            $this->app['config']->set('neo4j-laravel.allow_destructive_schema', true);
        }
    }

    public function testMigrationRepositoryInstallAndLog(): void
    {
        $repository = new DatabaseMigrationRepository(
            $this->app->make('db'),
            'migrations'
        );
        $repository->setSource('neo4j');

        self::assertFalse($repository->repositoryExists());

        $repository->createRepository();

        self::assertTrue($repository->repositoryExists());
        self::assertTrue(Schema::connection('neo4j')->hasTable('migrations'));

        $repository->log('2026_01_01_000000_create_users', 1);

        self::assertSame(['2026_01_01_000000_create_users'], $repository->getRan());
        self::assertSame(1, $repository->getLastBatchNumber());
    }

    /**
     * Names of user constraints/indexes that target the given label.
     *
     * @return list<string>
     */
    private function schemaNamesForLabel(string $label): array
    {
        $connection = Schema::connection('neo4j')->getConnection();
        $names = [];

        // SHOW ... cannot take bindings, so the (test-controlled) label is embedded.
        foreach ([
            "SHOW CONSTRAINTS YIELD name, labelsOrTypes WHERE '{$label}' IN labelsOrTypes RETURN name AS name",
            "SHOW INDEXES YIELD name, type, labelsOrTypes WHERE type <> 'LOOKUP' AND '{$label}' IN labelsOrTypes RETURN name AS name",
        ] as $cypher) {
            foreach ($connection->select($cypher) as $row) {
                $names[] = (string) $row->name;
            }
        }

        sort($names);

        return $names;
    }
}
