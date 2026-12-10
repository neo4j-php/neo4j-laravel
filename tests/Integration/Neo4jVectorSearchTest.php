<?php

namespace Neo4j\Neo4jLaravel\Tests\Integration;

use Illuminate\Support\Facades\Schema;
use Neo4j\Neo4jLaravel\Neo4jConnection;
use Neo4j\Neo4jLaravel\Neo4jModel;
use Neo4j\Neo4jLaravel\Tests\TestCase;

final class Neo4jVectorSearchTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        /** @var Neo4jConnection $connection */
        $connection = $this->app->make('db')->connection('neo4j');
        $connection->statement('MATCH (n:Document) DETACH DELETE n');
        $connection->dropVectorIndex('document_embedding');
        $connection->createVectorIndex('document_embedding', 'Document', 'embedding', 3);
        $connection->statement("CALL db.awaitIndex('document_embedding')");
    }

    protected function tearDown(): void
    {
        /** @var Neo4jConnection $connection */
        $connection = $this->app->make('db')->connection('neo4j');
        $connection->statement('MATCH (n:Document) DETACH DELETE n');
        $connection->dropVectorIndex('document_embedding');

        parent::tearDown();
    }

    public function testFindsSimilarDocumentsByEmbedding(): void
    {
        Document::create([
            'title' => 'Graphs',
            'embedding' => [1.0, 0.0, 0.0],
        ]);
        Document::create([
            'title' => 'Cooking',
            'embedding' => [0.0, 1.0, 0.0],
        ]);

        $matches = Document::query()
            ->whereVectorSimilarTo('embedding', [1.0, 0.0, 0.0], minSimilarity: 0.9)
            ->limit(10)
            ->get();

        self::assertCount(1, $matches);
        self::assertSame('Graphs', $matches->first()->title);
        self::assertGreaterThan(0.9, $matches->first()->score);
    }
    public function testSchemaNodeVectorDefaultNameIsUsedByQueriesWithoutUseVectorIndex(): void
    {
        /** @var Neo4jConnection $connection */
        $connection = $this->app->make('db')->connection('neo4j');
        $connection->dropVectorIndex('document_embedding');

        // Migration side: no explicit index name.
        Schema::connection('neo4j')->node('Document', function ($node): void {
            $node->vector('embedding', 3);
        });
        $connection->statement("CALL db.awaitIndex('document_embedding')");

        $indexNames = array_map(
            static fn (object $row): string => (string) $row->name,
            $connection->select('SHOW INDEXES YIELD name RETURN name AS name')
        );
        self::assertContains('document_embedding', $indexNames);
        self::assertNotContains('document_embedding_vector', $indexNames);

        Document::create(['title' => 'Graphs', 'embedding' => [1.0, 0.0, 0.0]]);
        Document::create(['title' => 'Cooking', 'embedding' => [0.0, 1.0, 0.0]]);

        // Query side: no useVectorIndex(); the default name must resolve.
        $matches = Document::query()
            ->whereVectorSimilarTo('embedding', [1.0, 0.0, 0.0], minSimilarity: 0.9)
            ->limit(10)
            ->get();

        self::assertCount(1, $matches);
        self::assertSame('Graphs', $matches->first()->title);
    }
}

final class Document extends Neo4jModel
{
    protected $guarded = [];
}
