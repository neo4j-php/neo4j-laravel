<?php

namespace Neo4j\Neo4jLaravel\Tests\Unit\Console;

use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Artisan;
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
use Neo4j\Neo4jLaravel\Neo4jConnection;
use Neo4j\Neo4jLaravel\Tests\TestCase;
use Psr\Http\Message\UriInterface;

final class ShowNeo4jSchemaCommandTest extends TestCase
{
    public function testCommandIsRegistered(): void
    {
        self::assertArrayHasKey('neo4j:schema', $this->app->make('Illuminate\Contracts\Console\Kernel')->all());
    }

    public function testJsonOutputContainsSchemaSnapshot(): void
    {
        $this->fakeConnection();

        self::assertSame(0, Artisan::call('neo4j:schema', ['--json' => true]));

        $decoded = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame(['User'], $decoded['labels']);
        self::assertSame(['ACTED_IN'], $decoded['relationship_types']);
        self::assertSame('user_email_unique', $decoded['constraints'][0]['name']);
    }

    public function testTableOutputListsLabelsAndConstraints(): void
    {
        $this->fakeConnection();

        self::assertSame(0, Artisan::call('neo4j:schema'));

        $output = Artisan::output();
        self::assertStringContainsString('Labels', $output);
        self::assertStringContainsString('User', $output);
        self::assertStringContainsString('ACTED_IN', $output);
        self::assertStringContainsString('user_email_unique', $output);
    }

    public function testFailsForNonNeo4jConnection(): void
    {
        $this->app['config']->set('database.connections.sqlite_test', [
            'driver' => 'sqlite',
            'database' => ':memory:',
        ]);

        $this->artisan('neo4j:schema', ['--database' => 'sqlite_test'])
            ->expectsOutputToContain('is not a Neo4j connection')
            ->assertFailed();
    }

    private function fakeConnection(): void
    {
        $tx = $this->createMock(TransactionInterface::class);
        $tx->method('run')->willReturnCallback(function (string $cypher): SummarizedResult {
            if (str_contains($cypher, 'db.labels()')) {
                return $this->summarizedResult([new CypherMap(['name' => 'User'])]);
            }

            if (str_contains($cypher, 'db.relationshipTypes')) {
                return $this->summarizedResult([new CypherMap(['name' => 'ACTED_IN'])]);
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
        });

        $client = $this->createMock(ClientInterface::class);
        $client->method('readTransaction')->willReturnCallback(static fn (callable $h): mixed => $h($tx));
        $client->method('writeTransaction')->willReturnCallback(static fn (callable $h): mixed => $h($tx));

        $connection = new Neo4jConnection($client, 'neo4j', '', ['name' => 'neo4j', 'driver' => 'neo4j']);
        $connection->useDefaultSchemaGrammar();

        $manager = $this->createMock(DatabaseManager::class);
        $manager->method('connection')->willReturn($connection);
        $this->app->instance('db', $manager);
        $this->app->instance(DatabaseManager::class, $manager);
    }

    /**
     * @param  list<CypherMap>  $rows
     */
    private function summarizedResult(array $rows): SummarizedResult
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
