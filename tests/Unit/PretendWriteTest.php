<?php

namespace Neo4j\Neo4jLaravel\Tests\Unit;

use Laudis\Neo4j\Contracts\ClientInterface;
use Laudis\Neo4j\Contracts\UnmanagedTransactionInterface;
use Mockery;
use Neo4j\Neo4jLaravel\Neo4jConnection;
use Neo4j\Neo4jLaravel\Neo4jServiceProvider;
use Neo4j\Neo4jLaravel\Tests\Support\StubsConnectionSession;
use Orchestra\Testbench\TestCase;

final class PretendWriteTest extends TestCase
{
    use StubsConnectionSession;

    protected function getPackageProviders($app): array
    {
        return [Neo4jServiceProvider::class];
    }

    public function test_pretend_write_methods_return_zero_without_hitting_neo4j(): void
    {
        $client = Mockery::mock(ClientInterface::class);
        $session = $this->stubConnectionSession($client, 'neo4j');
        $session->shouldNotReceive('writeTransaction');
        $session->shouldNotReceive('run');
        $session->shouldNotReceive('beginTransaction');

        $connection = new Neo4jConnection($client, 'neo4j', '', ['name' => 'neo4j']);

        $log = $connection->pretend(function (Neo4jConnection $db): void {
            $this->assertSame(0, $db->update('MATCH (n) SET n.x = 1'));
            $this->assertSame(0, $db->delete('MATCH (n) DETACH DELETE n'));
            $this->assertSame(0, $db->affectingStatement('CREATE (n:T)'));
            $this->assertSame(0, $db->affectingRelationshipStatement(
                'MATCH (a), (b) CREATE (a)-[r:KNOWS]->(b)'
            ));
            $this->assertTrue($db->statement('CREATE (n:Person)'));
            $this->assertTrue($db->insert('CREATE (n:Person {name: $name})', ['name' => 'Ada']));
        });

        $this->assertCount(6, $log);
        $this->assertSame('MATCH (n) SET n.x = 1', $log[0]['query']);
        $this->assertSame('CREATE (n:Person {name: $name})', $log[5]['query']);
        $this->assertSame(['name' => 'Ada'], $log[5]['bindings']);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }
}
