<?php

namespace Neo4j\Neo4jLaravel\Tests\Unit\Schema;

use Illuminate\Database\Schema\Blueprint;
use InvalidArgumentException;
use Laudis\Neo4j\Contracts\ClientInterface;
use Laudis\Neo4j\Contracts\TransactionInterface;
use Laudis\Neo4j\Databags\DatabaseInfo;
use Laudis\Neo4j\Databags\ResultSummary;
use Laudis\Neo4j\Databags\ServerInfo;
use Laudis\Neo4j\Databags\Statement;
use Laudis\Neo4j\Databags\SummarizedResult;
use Laudis\Neo4j\Databags\SummaryCounters;
use Laudis\Neo4j\Enum\ConnectionProtocol;
use Laudis\Neo4j\Enum\QueryTypeEnum;
use Laudis\Neo4j\Types\CypherList;
use Laudis\Neo4j\Types\CypherMap;
use Neo4j\Neo4jLaravel\Exceptions\DestructiveSchemaOperationException;
use Neo4j\Neo4jLaravel\Neo4jConnection;
use Neo4j\Neo4jLaravel\Schema\Neo4jSchemaBuilder;
use Neo4j\Neo4jLaravel\Tests\TestCase;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Http\Message\UriInterface;
use RuntimeException;
use Throwable;

final class Neo4jSchemaBuilderTest extends TestCase
{
    /** @var list<string> */
    private array $statements = [];

    /** @var list<string> */
    private array $reads = [];

    public function testNodeBuildsUniqueAndIndexStatements(): void
    {
        $builder = $this->connection()->getSchemaBuilder();
        self::assertInstanceOf(Neo4jSchemaBuilder::class, $builder);

        $builder->node('Person', function ($node): void {
            $node->unique('email');
            $node->index('name');
        });

        self::assertSame([
            'CREATE CONSTRAINT person_email_unique IF NOT EXISTS FOR (n:Person) REQUIRE n.email IS UNIQUE',
            'CREATE INDEX person_name_index IF NOT EXISTS FOR (n:Person) ON (n.name)',
        ], $this->statements);
    }

    public function testRelationshipBuildsIndexStatement(): void
    {
        $this->connection()->getSchemaBuilder()->relationship('ACTED_IN', function ($relationship): void {
            $relationship->index('role');
        });

        self::assertSame([
            'CREATE INDEX acted_in_role_index IF NOT EXISTS FOR ()-[r:ACTED_IN]-() ON (r.role)',
        ], $this->statements);
    }

    public function testNodeVectorIndexNameMatchesWhereVectorSimilarToConvention(): void
    {
        $this->connection()->getSchemaBuilder()->node('Document', function ($node): void {
            $node->vector('embedding', 1536);
        });

        self::assertCount(1, $this->statements);
        self::assertStringContainsString('CREATE VECTOR INDEX document_embedding IF NOT EXISTS', $this->statements[0]);
        self::assertStringContainsString('FOR (n:Document)', $this->statements[0]);
        self::assertStringContainsString('n.embedding', $this->statements[0]);
        self::assertStringNotContainsString('document_embedding_vector', $this->statements[0]);
    }

    public function testCreateWithoutSchemaObjectsIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('requires at least one primary, unique, index, or fulltext');

        $this->connection()->getSchemaBuilder()->create('people', function (): void {
        });
    }

    public function testCreateWithOnlyTypedColumnsIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('requires at least one primary, unique, index, or fulltext');

        $this->connection()->getSchemaBuilder()->create('Post', function (Blueprint $table): void {
            $table->string('title');
        });
    }

    public function testCreateEmitsPrimaryUniqueAndIndexStatements(): void
    {
        $this->connection()->getSchemaBuilder()->create('User', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('email')->unique();
            $table->string('name')->index();
        });

        self::assertNotEmpty($this->statements);
        self::assertTrue(
            (bool) array_filter(
                $this->statements,
                static fn (string $cypher): bool => str_contains($cypher, 'REQUIRE n.id IS UNIQUE')
            )
        );
        self::assertTrue(
            (bool) array_filter(
                $this->statements,
                static fn (string $cypher): bool => str_contains($cypher, 'REQUIRE n.email IS UNIQUE')
            )
        );
        self::assertTrue(
            (bool) array_filter(
                $this->statements,
                static fn (string $cypher): bool => str_contains($cypher, 'CREATE RANGE INDEX')
                    && str_contains($cypher, 'n.name')
            )
        );
    }

    public function testHasTableIsTrueWhenConstraintTargetsLabel(): void
    {
        $builder = $this->connection(
            readHandler: function (string $cypher): SummarizedResult {
                if (str_contains($cypher, 'SHOW CONSTRAINTS')) {
                    return $this->summarizedResult([
                        new CypherMap(['labelsOrTypes' => new CypherList(['User'])]),
                    ]);
                }

                return $this->summarizedResult([]);
            }
        )->getSchemaBuilder();

        self::assertTrue($builder->hasTable('User'));
        // Neo4j labels are case-sensitive — do not treat User and user as the same.
        self::assertFalse($builder->hasTable('user'));
        self::assertFalse($builder->hasTable('Movie'));
    }

    public function testDropIfExistsIsNoOpWhenLabelIsMissing(): void
    {
        $builder = $this->connection(
            readHandler: fn (): SummarizedResult => $this->summarizedResult([])
        )->getSchemaBuilder();

        $builder->dropIfExists('DoesNotExist');

        self::assertSame([], $this->statements);
    }

    public function testGetRelationshipTypesMergesDataAndIndexTypes(): void
    {
        $builder = $this->connection(
            readHandler: function (string $cypher): SummarizedResult {
                if (str_contains($cypher, 'db.relationshipTypes')) {
                    return $this->summarizedResult([
                        new CypherMap(['name' => 'ACTED_IN']),
                    ]);
                }

                if (str_contains($cypher, 'entityType = \'RELATIONSHIP\'')) {
                    return $this->summarizedResult([
                        new CypherMap(['labelsOrTypes' => new CypherList(['DIRECTED'])]),
                    ]);
                }

                return $this->summarizedResult([]);
            }
        )->getSchemaBuilder();

        self::assertSame([
            ['name' => 'ACTED_IN'],
            ['name' => 'DIRECTED'],
        ], $builder->getRelationshipTypes());
    }

    public function testGetConstraintsDelegatesToProcessor(): void
    {
        $builder = $this->connection(
            readHandler: function (string $cypher): SummarizedResult {
                self::assertStringContainsString('SHOW CONSTRAINTS', $cypher);
                self::assertStringContainsString("'User' IN labelsOrTypes", $cypher);

                return $this->summarizedResult([
                    new CypherMap([
                        'name' => 'user_email_unique',
                        'type' => 'UNIQUENESS',
                        'entityType' => 'NODE',
                        'labelsOrTypes' => new CypherList(['User']),
                        'properties' => new CypherList(['email']),
                    ]),
                ]);
            }
        )->getSchemaBuilder();

        self::assertSame([
            [
                'name' => 'user_email_unique',
                'type' => 'uniqueness',
                'entity_type' => 'node',
                'columns' => ['email'],
                'labels_or_types' => ['User'],
            ],
        ], $builder->getConstraints('User'));
    }

    public function testDropSchemaRemovesConstraintsAndIndexesButNotNodes(): void
    {
        $builder = $this->connection(
            readHandler: function (string $cypher): SummarizedResult {
                if (str_contains($cypher, 'SHOW CONSTRAINTS') && str_contains($cypher, 'RETURN name')) {
                    return $this->summarizedResult([
                        new CypherMap(['name' => 'user_email_unique']),
                    ]);
                }

                if (str_contains($cypher, 'SHOW INDEXES') && str_contains($cypher, 'RETURN name')) {
                    return $this->summarizedResult([
                        new CypherMap(['name' => 'user_name_index']),
                    ]);
                }

                return $this->summarizedResult([]);
            }
        )->getSchemaBuilder();

        $builder->dropSchema('User');

        self::assertContains('DROP CONSTRAINT user_email_unique IF EXISTS', $this->statements);
        self::assertContains('DROP INDEX user_name_index IF EXISTS', $this->statements);
        self::assertFalse(
            (bool) array_filter(
                $this->statements,
                static fn (string $cypher): bool => str_contains($cypher, 'DETACH DELETE')
            )
        );
    }

    public function testCreateDatabaseRewritesCommunityEditionErrors(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('requires Neo4j Enterprise Edition');

        $builder = $this->connection(
            writeException: new RuntimeException('UnsupportedAdministrationCommand: CREATE DATABASE is not supported')
        )->getSchemaBuilder();

        $builder->createDatabase('analytics');
    }

    public function testDropDatabaseIfExistsRewritesCommunityEditionErrors(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('requires Neo4j Enterprise Edition');

        $builder = $this->connection(
            writeException: new RuntimeException('DROP DATABASE is not supported on this edition')
        )->getSchemaBuilder();

        $builder->dropDatabaseIfExists('analytics');
    }

    public function testDropSchemaIfExistsIsNoOpWhenLabelIsMissing(): void
    {
        $builder = $this->connection(
            readHandler: fn (): SummarizedResult => $this->summarizedResult([])
        )->getSchemaBuilder();

        $builder->dropSchemaIfExists('DoesNotExist');

        self::assertSame([], $this->statements);
    }

    public function testNodeAppliesTablePrefixConsistently(): void
    {
        $builder = $this->connection(tablePrefix: 'app_')->getSchemaBuilder();
        self::assertInstanceOf(Neo4jSchemaBuilder::class, $builder);

        $builder->node('Person', function ($node): void {
            $node->unique('email');
            $node->index('name');
        });

        self::assertSame([
            'CREATE CONSTRAINT app_person_email_unique IF NOT EXISTS FOR (n:app_Person) REQUIRE n.email IS UNIQUE',
            'CREATE INDEX app_person_name_index IF NOT EXISTS FOR (n:app_Person) ON (n.name)',
        ], $this->statements);
    }

    public function testRelationshipAppliesTablePrefixConsistently(): void
    {
        $this->connection(tablePrefix: 'app_')->getSchemaBuilder()->relationship('ACTED_IN', function ($relationship): void {
            $relationship->index('role');
        });

        self::assertSame([
            'CREATE INDEX app_acted_in_role_index IF NOT EXISTS FOR ()-[r:app_ACTED_IN]-() ON (r.role)',
        ], $this->statements);
    }

    public function testCreateDatabaseDoesNotRewriteUnrelatedErrors(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Permission denied on Enterprise Edition multi-database cluster');

        $builder = $this->connection(
            writeException: new RuntimeException('Permission denied on Enterprise Edition multi-database cluster')
        )->getSchemaBuilder();

        $builder->createDatabase('analytics');
    }

    public function testGetEditionReadsServerEdition(): void
    {
        $builder = $this->editionBuilder('Community');

        self::assertSame('community', $builder->getEdition());
        self::assertFalse($builder->supportsMultiDatabase());
    }

    public function testGetEditionIsNullWhenUndetectable(): void
    {
        $builder = $this->connection(
            readHandler: fn (): SummarizedResult => $this->summarizedResult([])
        )->getSchemaBuilder();

        self::assertNull($builder->getEdition());
        // Unknown edition: let the server decide.
        self::assertTrue($builder->supportsMultiDatabase());
    }

    public function testCreateDatabaseFailsFastOnDetectedCommunityEdition(): void
    {
        $builder = $this->editionBuilder('community');

        try {
            $builder->createDatabase('analytics');
            self::fail('Expected RuntimeException');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('requires Neo4j Enterprise Edition', $e->getMessage());
        }

        self::assertSame([], $this->statements, 'No CREATE DATABASE should be sent on Community.');
    }

    public function testDropDatabaseIfExistsFailsFastOnDetectedCommunityEdition(): void
    {
        $builder = $this->editionBuilder('community');

        try {
            $builder->dropDatabaseIfExists('analytics');
            self::fail('Expected RuntimeException');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('requires Neo4j Enterprise Edition', $e->getMessage());
        }

        self::assertSame([], $this->statements);
    }

    public function testCreateDatabaseRunsOnEnterpriseEdition(): void
    {
        $this->editionBuilder('enterprise')->createDatabase('analytics');

        self::assertSame(['CREATE DATABASE analytics IF NOT EXISTS'], $this->statements);
    }

    public function testGetForeignKeysReturnsEmptyList(): void
    {
        self::assertSame([], $this->connection()->getSchemaBuilder()->getForeignKeys('User'));
    }

    public function testGetSchemaStatusReturnsGraphOverview(): void
    {
        $builder = $this->connection(
            readHandler: function (string $cypher): SummarizedResult {
                if (str_contains($cypher, 'db.labels()')) {
                    return $this->summarizedResult([
                        new CypherMap(['name' => 'User']),
                    ]);
                }

                if (str_contains($cypher, 'db.relationshipTypes')) {
                    return $this->summarizedResult([
                        new CypherMap(['name' => 'ACTED_IN']),
                    ]);
                }

                if (str_contains($cypher, 'SHOW CONSTRAINTS') && str_contains($cypher, 'RETURN name, type')) {
                    return $this->summarizedResult([
                        new CypherMap([
                            'name' => 'user_email_unique',
                            'type' => 'UNIQUENESS',
                            'entityType' => 'NODE',
                            'labelsOrTypes' => new CypherList(['User']),
                            'properties' => new CypherList(['email']),
                        ]),
                    ]);
                }

                return $this->summarizedResult([]);
            }
        )->getSchemaBuilder();

        $status = $builder->getSchemaStatus();

        self::assertSame(['User'], $status['labels']);
        self::assertSame(['ACTED_IN'], $status['relationship_types']);
        self::assertSame('user_email_unique', $status['constraints'][0]['name']);
        self::assertNull($status['label']);
        self::assertSame([], $status['columns']);
        self::assertSame([], $status['indexes']);
    }

    public function testGetSchemaStatusScopesLabelDetail(): void
    {
        $builder = $this->connection(
            readHandler: function (string $cypher): SummarizedResult {
                if (str_contains($cypher, 'db.schema.nodeTypeProperties')) {
                    return $this->summarizedResult([
                        new CypherMap([
                            'name' => 'email',
                            'type' => new CypherList(['String']),
                            'nullable' => true,
                            'default' => null,
                            'comment' => null,
                        ]),
                    ]);
                }

                if (str_contains($cypher, 'SHOW INDEXES') && str_contains($cypher, 'RETURN name, type, properties')) {
                    return $this->summarizedResult([
                        new CypherMap([
                            'name' => 'user_email_unique',
                            'type' => 'RANGE',
                            'properties' => new CypherList(['email']),
                            'unique' => true,
                        ]),
                    ]);
                }

                if (str_contains($cypher, 'SHOW CONSTRAINTS') && str_contains($cypher, "'User' IN labelsOrTypes")) {
                    return $this->summarizedResult([
                        new CypherMap([
                            'name' => 'user_email_unique',
                            'type' => 'UNIQUENESS',
                            'entityType' => 'NODE',
                            'labelsOrTypes' => new CypherList(['User']),
                            'properties' => new CypherList(['email']),
                        ]),
                    ]);
                }

                return $this->summarizedResult([]);
            }
        )->getSchemaBuilder();

        $status = $builder->getSchemaStatus('User');

        self::assertSame('User', $status['label']);
        self::assertSame('email', $status['columns'][0]['name']);
        self::assertSame('user_email_unique', $status['indexes'][0]['name']);
        self::assertTrue($status['indexes'][0]['unique']);
    }

    private function editionBuilder(string $edition): Neo4jSchemaBuilder
    {
        return $this->connection(
            readHandler: function (string $cypher) use ($edition): SummarizedResult {
                if (str_contains($cypher, 'dbms.components')) {
                    return $this->summarizedResult([new CypherMap(['edition' => $edition])]);
                }

                return $this->summarizedResult([]);
            }
        )->getSchemaBuilder();
    }


    public function testDropAllTablesIsBlockedWhenDestructiveSchemaDisabled(): void
    {
        $this->app['config']->set('neo4j-laravel.allow_destructive_schema', false);

        $this->expectException(DestructiveSchemaOperationException::class);
        $this->expectExceptionMessage('destructive schema operations are disabled');

        $this->connection()->getSchemaBuilder()->dropAllTables();
    }

    public function testDropIsBlockedWhenDestructiveSchemaDisabled(): void
    {
        $this->app['config']->set('neo4j-laravel.allow_destructive_schema', false);

        $this->expectException(DestructiveSchemaOperationException::class);

        $this->connection()->getSchemaBuilder()->drop('User');
    }

    public function testDropSchemaRemainsAllowedWhenDestructiveSchemaDisabled(): void
    {
        $this->app['config']->set('neo4j-laravel.allow_destructive_schema', false);

        $builder = $this->connection(
            readHandler: function (string $cypher): SummarizedResult {
                if (str_contains($cypher, 'SHOW CONSTRAINTS') && str_contains($cypher, 'RETURN name')) {
                    return $this->summarizedResult([
                        new CypherMap(['name' => 'user_email_unique']),
                    ]);
                }

                return $this->summarizedResult([]);
            }
        )->getSchemaBuilder();

        $builder->dropSchema('User');

        self::assertContains('DROP CONSTRAINT user_email_unique IF EXISTS', $this->statements);
        self::assertSame([], array_filter(
            $this->statements,
            static fn (string $cypher): bool => str_contains($cypher, 'DETACH DELETE')
        ));
    }

    public function testDropIfExistsNoOpWhenMissingDoesNotRequireDestructiveFlag(): void
    {
        $this->app['config']->set('neo4j-laravel.allow_destructive_schema', false);

        $builder = $this->connection(
            readHandler: fn (): SummarizedResult => $this->summarizedResult([])
        )->getSchemaBuilder();

        $builder->dropIfExists('DoesNotExist');

        self::assertSame([], $this->statements);
    }

    public function testConnectionAllowDestructiveSchemaOverridesPackageConfig(): void
    {
        $this->app['config']->set('neo4j-laravel.allow_destructive_schema', false);

        $builder = $this->connection(
            config: ['allow_destructive_schema' => true],
            readHandler: fn (): SummarizedResult => $this->summarizedResult([])
        )->getSchemaBuilder();

        $builder->dropAllTables();

        self::assertContains('MATCH (n) DETACH DELETE n', $this->statements);
    }

    public function testDropDatabaseIfExistsIsBlockedWhenDestructiveSchemaDisabled(): void
    {
        $this->app['config']->set('neo4j-laravel.allow_destructive_schema', false);

        $this->expectException(DestructiveSchemaOperationException::class);

        $this->connection()->getSchemaBuilder()->dropDatabaseIfExists('analytics');
    }

    public function testBlueprintDropIsBlockedWhenDestructiveSchemaDisabled(): void
    {
        $this->app['config']->set('neo4j-laravel.allow_destructive_schema', false);

        $this->expectException(DestructiveSchemaOperationException::class);

        $this->connection()->getSchemaBuilder()->table('User', function (Blueprint $table): void {
            $table->drop();
        });
    }

    public function testBlueprintDropIfExistsIsBlockedWhenDestructiveSchemaDisabled(): void
    {
        $this->app['config']->set('neo4j-laravel.allow_destructive_schema', false);

        $this->expectException(DestructiveSchemaOperationException::class);

        $this->connection()->getSchemaBuilder()->table('User', function (Blueprint $table): void {
            $table->dropIfExists();
        });
    }

    public function testBlueprintDropColumnIsBlockedWhenDestructiveSchemaDisabled(): void
    {
        $this->app['config']->set('neo4j-laravel.allow_destructive_schema', false);

        $this->expectException(DestructiveSchemaOperationException::class);

        $this->connection()->getSchemaBuilder()->table('User', function (Blueprint $table): void {
            $table->dropColumn('legacy_code');
        });
    }

    public function testBlueprintDropColumnIsAllowedWhenDestructiveSchemaEnabled(): void
    {
        $this->app['config']->set('neo4j-laravel.allow_destructive_schema', true);

        $this->connection()->getSchemaBuilder()->table('User', function (Blueprint $table): void {
            $table->dropColumn('legacy_code');
        });

        self::assertContains(
            'MATCH (n:User) WHERE n.legacy_code IS NOT NULL REMOVE n.legacy_code',
            $this->statements
        );
    }

    public function testBlueprintDropRunsFullCleanupInsteadOfNodeOnlyDelete(): void
    {
        $builder = $this->connection(
            readHandler: function (string $cypher): SummarizedResult {
                if (str_contains($cypher, 'SHOW CONSTRAINTS')) {
                    return $this->summarizedResult([new CypherMap(['name' => 'movie_title_unique'])]);
                }

                if (str_contains($cypher, 'SHOW INDEXES')) {
                    return $this->summarizedResult([new CypherMap(['name' => 'movie_year_index'])]);
                }

                return $this->summarizedResult([]);
            }
        )->getSchemaBuilder();

        $builder->table('Movie', function (Blueprint $table): void {
            $table->drop();
        });

        self::assertSame([
            'DROP CONSTRAINT movie_title_unique IF EXISTS',
            'DROP INDEX movie_year_index IF EXISTS',
            'MATCH (n:Movie) DETACH DELETE n',
        ], $this->statements);
    }

    public function testBlueprintDropIfExistsIsNoOpWhenLabelIsMissing(): void
    {
        $builder = $this->connection(
            readHandler: fn (): SummarizedResult => $this->summarizedResult([])
        )->getSchemaBuilder();

        $builder->table('DoesNotExist', function (Blueprint $table): void {
            $table->dropIfExists();
        });

        self::assertSame([], $this->statements);
    }

    public function testDropColumnDropsConstraintsAndIndexesBeforeRemovingProperty(): void
    {
        $builder = $this->connection(
            readHandler: function (string $cypher): SummarizedResult {
                if (str_contains($cypher, 'SHOW CONSTRAINTS')) {
                    return $this->summarizedResult([new CypherMap(['name' => 'user_email_unique'])]);
                }

                if (str_contains($cypher, 'SHOW INDEXES')) {
                    return $this->summarizedResult([new CypherMap(['name' => 'user_email_fulltext'])]);
                }

                return $this->summarizedResult([]);
            }
        )->getSchemaBuilder();

        $builder->table('User', function (Blueprint $table): void {
            $table->dropColumn('email');
        });

        self::assertSame([
            'DROP CONSTRAINT user_email_unique IF EXISTS',
            'DROP INDEX user_email_fulltext IF EXISTS',
            'MATCH (n:User) WHERE n.email IS NOT NULL REMOVE n.email',
        ], $this->statements);

        $lookups = implode("\n", $this->reads);
        self::assertStringContainsString("'User' IN labelsOrTypes", $lookups);
        self::assertStringContainsString("p IN ['email']", $lookups);
    }

    public function testDropColumnWithoutSchemaObjectsOnlyRemovesProperty(): void
    {
        $builder = $this->connection(
            readHandler: fn (): SummarizedResult => $this->summarizedResult([])
        )->getSchemaBuilder();

        $builder->table('User', function (Blueprint $table): void {
            $table->dropColumn(['nickname']);
        });

        self::assertSame([
            'MATCH (n:User) WHERE n.nickname IS NOT NULL REMOVE n.nickname',
        ], $this->statements);
    }

    /**
     * @param  (callable(string): SummarizedResult)|null  $readHandler
     * @param  array<string, mixed>  $config
     */
    private function connection(
        ?callable $readHandler = null,
        ?Throwable $writeException = null,
        string $tablePrefix = '',
        array $config = [],
    ): Neo4jConnection {

        $this->statements = [];
        $this->reads = [];

        /** @var TransactionInterface&MockObject $tx */
        $tx = $this->createMock(TransactionInterface::class);
        $tx->method('run')->willReturnCallback(function (string $cypher) use ($readHandler): SummarizedResult {
            if ($readHandler !== null) {
                $this->reads[] = $cypher;

                return $readHandler($cypher);
            }

            $this->statements[] = $cypher;

            return $this->summarizedResult([]);
        });

        /** @var ClientInterface&MockObject $client */
        $client = $this->createMock(ClientInterface::class);
        $client->method('writeTransaction')->willReturnCallback(
            function (callable $handler) use ($tx, $readHandler, $writeException): mixed {
                if ($writeException !== null) {
                    throw $writeException;
                }

                if ($readHandler !== null) {
                    // drop()/create() write path while hasTable may already have read
                    $writeTx = $this->createMock(TransactionInterface::class);
                    $writeTx->method('run')->willReturnCallback(function (string $cypher): SummarizedResult {
                        $this->statements[] = $cypher;

                        return $this->summarizedResult([]);
                    });

                    return $handler($writeTx);
                }

                return $handler($tx);
            }
        );
        $client->method('readTransaction')->willReturnCallback(
            static fn (callable $handler): mixed => $handler($tx)
        );

        $connection = new Neo4jConnection($client, 'neo4j', $tablePrefix, array_merge([
            'name' => 'neo4j',
            'driver' => 'neo4j',
        ], $config));
        $connection->setEventDispatcher($this->app['events']);

        return $connection;
    }

    /**
     * @param  list<CypherMap>  $rows
     */
    private function summarizedResult(array $rows = []): SummarizedResult
    {
        $counters = new SummaryCounters();
        $summary = new ResultSummary(
            $counters,
            new DatabaseInfo('neo4j'),
            new CypherList(),
            null,
            null,
            new Statement('RETURN 1', []),
            QueryTypeEnum::fromCounters($counters),
            0,
            0,
            new ServerInfo($this->createMock(UriInterface::class), ConnectionProtocol::BOLT_V5(), 'test'),
        );

        return new SummarizedResult($summary, $rows);
    }
}
