<?php

namespace Neo4j\Neo4jLaravel\Tests\Unit;

use Illuminate\Database\Query\Builder;
use Laudis\Neo4j\Types\CypherList;
use Laudis\Neo4j\Types\CypherMap;
use Laudis\Neo4j\Types\Node;
use Neo4j\Neo4jLaravel\Neo4jProcessor;
use PHPUnit\Framework\TestCase;

final class Neo4jProcessorTest extends TestCase
{
    public function testFlattensMatchedNodePropertiesForEloquentHydration(): void
    {
        $node = new Node(
            1,
            new CypherList(['User']),
            new CypherMap(['id' => 'user-1', 'name' => 'Pratiksha']),
            '4:abc:1'
        );

        $results = (new Neo4jProcessor())->processSelect(
            $this->createMock(Builder::class),
            [new CypherMap(['n' => $node])]
        );

        self::assertSame([
            ['id' => 'user-1', 'name' => 'Pratiksha', 'elementId' => '4:abc:1'],
        ], $results);
    }

    public function testFlattensStdClassRowsFromConnectionSelect(): void
    {
        $node = new Node(
            1,
            new CypherList(['User']),
            new CypherMap(['id' => 'user-1', 'name' => 'Pratiksha']),
            '4:abc:1'
        );

        $results = (new Neo4jProcessor())->processSelect(
            $this->createMock(Builder::class),
            [(object) ['n' => $node]]
        );

        self::assertSame([
            ['id' => 'user-1', 'name' => 'Pratiksha', 'elementId' => '4:abc:1'],
        ], $results);
    }

    public function testExistsColumnIsReadableAfterArrayCast(): void
    {
        $row = (object) ['exists' => true];

        self::assertTrue((bool) ((array) $row)['exists']);
    }

    public function testRemovesNodeAliasFromSelectedPropertyNames(): void
    {
        $results = (new Neo4jProcessor())->processSelect(
            $this->createMock(Builder::class),
            [new CypherMap(['n.name' => 'Pratiksha'])]
        );

        self::assertSame([['name' => 'Pratiksha']], $results);
    }

    public function testKeepsVectorScoreAlongsideNodeProperties(): void
    {
        $node = new Node(
            1,
            new CypherList(['Document']),
            new CypherMap(['id' => 'doc-1', 'title' => 'Graph databases']),
            '4:abc:1'
        );

        $results = (new Neo4jProcessor())->processSelect(
            $this->createMock(Builder::class),
            [new CypherMap(['n' => $node, 'score' => 0.92])]
        );

        self::assertSame([
            ['id' => 'doc-1', 'title' => 'Graph databases', 'elementId' => '4:abc:1', 'score' => 0.92],
        ], $results);
    }

    public function testOmitsNullDrivingNodeAndKeepsScalarNulls(): void
    {
        $unmatched = (new Neo4jProcessor())->processSelect(
            $this->createMock(Builder::class),
            [(object) ['n' => null, 'pivot_user_id' => 'user-1']]
        );

        self::assertSame([
            ['pivot_user_id' => 'user-1'],
        ], $unmatched);

        $scalars = (new Neo4jProcessor())->processSelect(
            $this->createMock(Builder::class),
            [(object) ['n.name' => null, 'RoleUser.user_id' => 'user-1']]
        );

        self::assertSame([
            ['name' => null, 'RoleUser.user_id' => 'user-1'],
        ], $scalars);

        $query = $this->createMock(Builder::class);
        $query->from = 'User as u';
        $query->columns = ['u.*', 'manager.*', 'manager.name as manager_name'];
        $query->joins = [(object) ['table' => 'User as manager']];

        $joined = (new Neo4jProcessor())->processSelect(
            $query,
            [(object) ['manager' => null, 'pivot_user_id' => 'user-1']]
        );

        self::assertSame([
            ['pivot_user_id' => 'user-1'],
        ], $joined);
    }

    public function testKeepsNullScalarColumnsAliasedToNodeOrJoinVariableNames(): void
    {
        $query = $this->createMock(Builder::class);
        $query->from = 'Role';
        $query->columns = ['RoleUser.user_id as n', 'manager.name as manager'];
        $query->joins = [(object) ['table' => 'User as manager']];

        $results = (new Neo4jProcessor())->processSelect(
            $query,
            [(object) ['n' => null, 'manager' => null]]
        );

        self::assertSame([
            ['n' => null, 'manager' => null],
        ], $results);
    }

    public function testKeepsNullRawExpressionColumnsAliasedToNodeVariable(): void
    {
        $query = $this->createMock(Builder::class);
        $query->from = 'Role';
        $query->columns = [new \Illuminate\Database\Query\Expression('RoleUser.user_id AS n')];

        $results = (new Neo4jProcessor())->processSelect($query, [(object) ['n' => null]]);

        self::assertSame([['n' => null]], $results);
    }

    public function testStillOmitsNullWholeNodeColumnsWhenOtherColumnsAreAliased(): void
    {
        $query = $this->createMock(Builder::class);
        $query->from = 'User';
        $query->columns = ['User.*', 'manager.*', 'manager.name as manager_name'];
        $query->joins = [(object) ['table' => 'User as manager']];

        $results = (new Neo4jProcessor())->processSelect(
            $query,
            [(object) ['n' => null, 'manager' => null, 'manager_name' => null]]
        );

        self::assertSame([
            ['manager_name' => null],
        ], $results);
    }

    public function testOmitsNullAliasedWholeNodeColumn(): void
    {
        $query = $this->createMock(Builder::class);
        $query->from = 'Role';
        $query->columns = ['Role.* as role', 'RoleUser.user_id as pivot_user_id'];

        $results = (new Neo4jProcessor())->processSelect(
            $query,
            [(object) ['role' => null, 'pivot_user_id' => 'user-1']]
        );

        self::assertSame([['pivot_user_id' => 'user-1']], $results);
    }

    public function testOmitsNullWholeNodeForUnknownLabelStar(): void
    {
        $query = $this->createMock(Builder::class);
        $query->from = 'Role';
        $query->columns = ['Unknown.*'];

        $results = (new Neo4jProcessor())->processSelect($query, [(object) ['n' => null]]);

        self::assertSame([[]], $results);
    }

    public function testUnaliasedSelfJoinLabelResolvesToTheJoin(): void
    {
        $query = $this->createMock(Builder::class);
        $query->from = 'User as u';
        $query->columns = ['u.*', 'User.*'];
        $query->joins = [(object) ['table' => 'User']];

        $results = (new Neo4jProcessor())->processSelect(
            $query,
            [(object) ['User' => null, 'pivot' => 'kept']]
        );

        self::assertSame([['pivot' => 'kept']], $results);
    }

    public function testResolvesBareLabelToTheLastJoinedAlias(): void
    {
        $query = $this->createMock(Builder::class);
        $query->from = 'Role';
        $query->columns = ['User.*'];
        $query->joins = [
            (object) ['table' => 'User as member'],
            (object) ['table' => 'User as owner'],
        ];

        $results = (new Neo4jProcessor())->processSelect(
            $query,
            [(object) ['owner' => null]]
        );

        self::assertSame([[]], $results);
    }

    public function testKeepsPivotAliasesAlongsideRelatedNodeProperties(): void
    {
        $node = new Node(
            1,
            new CypherList(['Role']),
            new CypherMap(['id' => 'role-1', 'name' => 'admin']),
            '4:abc:2'
        );

        $results = (new Neo4jProcessor())->processSelect(
            $this->createMock(Builder::class),
            [(object) [
                'n' => $node,
                'pivot_user_id' => 'user-1',
                'pivot_role_id' => 'role-1',
            ]]
        );

        self::assertSame([
            [
                'id' => 'role-1',
                'name' => 'admin',
                'elementId' => '4:abc:2',
                'pivot_user_id' => 'user-1',
                'pivot_role_id' => 'role-1',
            ],
        ], $results);
    }

    public function testProcessIndexesMarksOnlyPrimaryNamedUniquesAsPrimary(): void
    {
        $indexes = (new Neo4jProcessor())->processIndexes([
            (object) [
                'name' => 'user_id_primary',
                'type' => 'RANGE',
                'properties' => ['id'],
                'unique' => true,
            ],
            (object) [
                'name' => 'user_email_unique',
                'type' => 'RANGE',
                'properties' => ['email'],
                'unique' => true,
            ],
            (object) [
                'name' => 'user_name_index',
                'type' => 'RANGE',
                'properties' => ['name'],
                'unique' => false,
            ],
        ]);

        self::assertTrue($indexes[0]['primary']);
        self::assertTrue($indexes[0]['unique']);
        self::assertFalse($indexes[1]['primary']);
        self::assertTrue($indexes[1]['unique']);
        self::assertFalse($indexes[2]['primary']);
        self::assertFalse($indexes[2]['unique']);
    }
    public function testProcessConstraintsNormalizesOwnersAndProperties(): void
    {
        $constraints = (new Neo4jProcessor())->processConstraints([
            (object) [
                'name' => 'user_email_unique',
                'type' => 'UNIQUENESS',
                'entityType' => 'NODE',
                'labelsOrTypes' => new CypherList(['User']),
                'properties' => new CypherList(['email']),
            ],
        ]);

        self::assertSame([
            [
                'name' => 'user_email_unique',
                'type' => 'uniqueness',
                'entity_type' => 'node',
                'columns' => ['email'],
                'labels_or_types' => ['User'],
            ],
        ], $constraints);
    }

    public function testProcessTablesNormalizesLaravelShape(): void
    {
        $tables = (new Neo4jProcessor())->processTables([
            ['name' => 'User'],
            (object) ['name' => 'Movie'],
        ]);

        self::assertSame([
            [
                'name' => 'User',
                'schema' => null,
                'size' => null,
                'comment' => null,
                'collation' => null,
                'engine' => null,
            ],
            [
                'name' => 'Movie',
                'schema' => null,
                'size' => null,
                'comment' => null,
                'collation' => null,
                'engine' => null,
            ],
        ], $tables);
    }

}
