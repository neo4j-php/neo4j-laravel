<?php

namespace Neo4j\Neo4jLaravel\Tests\Unit\Support;

use Neo4j\Neo4jLaravel\Neo4jModel;
use Neo4j\Neo4jLaravel\Support\Neo4jSchemaNames;
use Neo4j\Neo4jLaravel\Tests\Unit\Support\Fixtures\Article;
use Neo4j\Neo4jLaravel\Tests\Unit\Support\Fixtures\Document;
use PHPUnit\Framework\TestCase;

final class Neo4jSchemaNamesTest extends TestCase
{
    public function testLabelForClassUsesStudlyBasename(): void
    {
        self::assertSame('Article', Neo4jSchemaNames::labelFor(Article::class));
        self::assertSame('Article', Article::schemaLabel());
    }

    public function testLabelForRespectsExplicitTable(): void
    {
        self::assertSame('Document', Neo4jSchemaNames::labelFor(Document::class));
        self::assertSame('Document', Document::schemaLabel());
    }

    public function testConstraintAndIndexNames(): void
    {
        self::assertSame('user_email_unique', Neo4jSchemaNames::constraint('User', ['email'], 'unique'));
        self::assertSame('user_id_primary', Neo4jSchemaNames::constraint('User', ['id'], 'primary'));
        self::assertSame('user_name_index', Neo4jSchemaNames::index('User', ['name']));
        self::assertSame('acted_in_role_index', Neo4jSchemaNames::index('ACTED_IN', ['role']));
    }

    public function testConstraintAndIndexNamesLowercaseProperties(): void
    {
        // Must match the names generated before Neo4jSchemaNames existed, so existing
        // constraints/indexes are not duplicated and dropConstraint() keeps working.
        self::assertSame('person_createdat_unique', Neo4jSchemaNames::constraint('Person', ['createdAt'], 'unique'));
        self::assertSame('person_firstname_lastname_index', Neo4jSchemaNames::index('Person', ['firstName', 'lastName']));
    }

    public function testVectorIndexMatchesWhereVectorSimilarToConvention(): void
    {
        self::assertSame('document_embedding', Neo4jSchemaNames::vectorIndex('Document', 'embedding'));
        self::assertSame('document_embedding', Document::vectorIndexName('embedding'));
        self::assertSame('article_embedding', Article::vectorIndexName());
    }

    public function testNormalizesOwnerSeparators(): void
    {
        self::assertSame('app_user_email_unique', Neo4jSchemaNames::constraint('app:User', ['email']));
        self::assertSame('my_label_embedding', Neo4jSchemaNames::vectorIndex('My-Label', 'embedding'));
    }
}

namespace Neo4j\Neo4jLaravel\Tests\Unit\Support\Fixtures;

use Neo4j\Neo4jLaravel\Neo4jModel;

final class Article extends Neo4jModel
{
}

final class Document extends Neo4jModel
{
    protected $table = 'Document';
}
