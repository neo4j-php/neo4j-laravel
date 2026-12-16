<?php

namespace Neo4j\Neo4jLaravel\Tests\Integration;

use Illuminate\Support\Facades\DB;
use Neo4j\Neo4jLaravel\Tests\TestCase;

final class Neo4jQueryBuilderOuterJoinTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->wipe();

        $connection = DB::connection('neo4j');
        $connection->table('QbJoinRole')->insert(['id' => 'r1', 'name' => 'Admin']);
        $connection->table('QbJoinRole')->insert(['id' => 'r2', 'name' => 'Guest']);
        $connection->table('QbJoinRoleUser')->insert(['role_id' => 'r1', 'user_id' => 'u1', 'active' => true]);
        // Pivot row whose role does not exist: only a rightJoin keeps it.
        $connection->table('QbJoinRoleUser')->insert(['role_id' => 'r9', 'user_id' => 'u9', 'active' => false]);
        $connection->table('QbJoinUser')->insert(['id' => 'u1', 'name' => 'Ada', 'manager_id' => 'u2']);
        $connection->table('QbJoinUser')->insert(['id' => 'u2', 'name' => 'Grace', 'manager_id' => null]);
    }

    protected function tearDown(): void
    {
        $this->wipe();

        parent::tearDown();
    }

    public function testLeftJoinKeepsUnmatchedFromRowsAsNull(): void
    {
        $rows = DB::connection('neo4j')->table('QbJoinRole')
            ->leftJoin('QbJoinRoleUser', 'QbJoinRole.id', '=', 'QbJoinRoleUser.role_id')
            ->select(['QbJoinRole.name', 'QbJoinRoleUser.user_id as user_id'])
            ->orderBy('QbJoinRole.name')
            ->get();

        self::assertSame([
            ['name' => 'Admin', 'user_id' => 'u1'],
            ['name' => 'Guest', 'user_id' => null],
        ], $this->rows($rows));
    }

    public function testUnaliasedJoinedColumnIsKeyedByQualifiedName(): void
    {
        $rows = DB::connection('neo4j')->table('QbJoinRole')
            ->leftJoin('QbJoinRoleUser', 'QbJoinRole.id', '=', 'QbJoinRoleUser.role_id')
            ->select(['QbJoinRole.name', 'QbJoinRoleUser.user_id'])
            ->orderBy('QbJoinRole.name')
            ->get();

        self::assertSame([
            ['name' => 'Admin', 'QbJoinRoleUser.user_id' => 'u1'],
            ['name' => 'Guest', 'QbJoinRoleUser.user_id' => null],
        ], $this->rows($rows));
    }

    public function testWhereOnOptionalSideIsAPostJoinFilter(): void
    {
        $rows = DB::connection('neo4j')->table('QbJoinRole')
            ->leftJoin('QbJoinRoleUser', 'QbJoinRole.id', '=', 'QbJoinRoleUser.role_id')
            ->where('QbJoinRoleUser.user_id', 'u1')
            ->select(['QbJoinRole.name'])
            ->get();

        self::assertSame([['name' => 'Admin']], $this->rows($rows));
    }

    public function testJoinOnBindingAndQueryWhereBindingTogether(): void
    {
        $rows = DB::connection('neo4j')->table('QbJoinRole')
            ->leftJoin('QbJoinRoleUser', function ($join): void {
                $join->on('QbJoinRole.id', '=', 'QbJoinRoleUser.role_id')
                    ->where('QbJoinRoleUser.user_id', '=', 'u1');
            })
            ->where('QbJoinRole.name', 'Guest')
            ->select(['QbJoinRole.name', 'QbJoinRoleUser.user_id as user_id'])
            ->get();

        self::assertSame([['name' => 'Guest', 'user_id' => null]], $this->rows($rows));
    }

    public function testAntiJoinWithWhereNullReturnsRowsWithoutAMatch(): void
    {
        $rows = DB::connection('neo4j')->table('QbJoinRole')
            ->leftJoin('QbJoinRoleUser', 'QbJoinRole.id', '=', 'QbJoinRoleUser.role_id')
            ->whereNull('QbJoinRoleUser.role_id')
            ->select(['QbJoinRole.name'])
            ->get();

        self::assertSame([['name' => 'Guest']], $this->rows($rows));
    }

    public function testOrWhereAfterLeftJoin(): void
    {
        $rows = DB::connection('neo4j')->table('QbJoinRole')
            ->leftJoin('QbJoinRoleUser', 'QbJoinRole.id', '=', 'QbJoinRoleUser.role_id')
            ->where('QbJoinRole.name', 'Guest')
            ->orWhere('QbJoinRoleUser.user_id', 'u1')
            ->select(['QbJoinRole.name'])
            ->orderBy('QbJoinRole.name')
            ->get();

        self::assertSame([['name' => 'Admin'], ['name' => 'Guest']], $this->rows($rows));
    }

    public function testLeftJoinCountKeepsUnmatchedRows(): void
    {
        $count = DB::connection('neo4j')->table('QbJoinRole')
            ->leftJoin('QbJoinRoleUser', 'QbJoinRole.id', '=', 'QbJoinRoleUser.role_id')
            ->count();

        self::assertSame(2, $count);
    }

    public function testDistinctCountOnLeftJoinIgnoresNulls(): void
    {
        $count = DB::connection('neo4j')->table('QbJoinRole')
            ->leftJoin('QbJoinRoleUser', 'QbJoinRole.id', '=', 'QbJoinRoleUser.role_id')
            ->distinct()
            ->count('QbJoinRoleUser.user_id');

        self::assertSame(1, $count);
    }

    public function testRightJoinKeepsUnmatchedJoinedRows(): void
    {
        $rows = DB::connection('neo4j')->table('QbJoinRole')
            ->rightJoin('QbJoinRoleUser', 'QbJoinRole.id', '=', 'QbJoinRoleUser.role_id')
            ->select(['QbJoinRole.name as name', 'QbJoinRoleUser.user_id as user_id'])
            ->orderBy('QbJoinRoleUser.user_id')
            ->get();

        self::assertSame([
            ['name' => 'Admin', 'user_id' => 'u1'],
            ['name' => null, 'user_id' => 'u9'],
        ], $this->rows($rows));
    }

    public function testRightJoinCountIncludesUnmatchedRows(): void
    {
        $count = DB::connection('neo4j')->table('QbJoinRole')
            ->rightJoin('QbJoinRoleUser', 'QbJoinRole.id', '=', 'QbJoinRoleUser.role_id')
            ->count();

        self::assertSame(2, $count);
    }

    public function testRightJoinExistsSeesUnmatchedJoinedRow(): void
    {
        self::assertTrue(
            DB::connection('neo4j')->table('QbJoinRole')
                ->rightJoin('QbJoinRoleUser', 'QbJoinRole.id', '=', 'QbJoinRoleUser.role_id')
                ->where('QbJoinRoleUser.user_id', 'u9')
                ->exists()
        );
    }

    public function testRightJoinOmitsNullWholeNodeColumnButKeepsScalars(): void
    {
        $rows = $this->rows(
            DB::connection('neo4j')->table('QbJoinRole')
                ->rightJoin('QbJoinRoleUser', 'QbJoinRole.id', '=', 'QbJoinRoleUser.role_id')
                ->where('QbJoinRoleUser.user_id', 'u9')
                ->select(['QbJoinRole.*', 'QbJoinRoleUser.user_id as pivot_user_id'])
                ->get()
        );

        self::assertSame([['pivot_user_id' => 'u9']], $rows);
    }

    public function testSelfLeftJoinWithAliases(): void
    {
        $rows = DB::connection('neo4j')->table('QbJoinUser as u')
            ->leftJoin('QbJoinUser as manager', 'u.manager_id', '=', 'manager.id')
            ->select(['u.name as name', 'manager.name as manager_name'])
            ->orderBy('u.name')
            ->get();

        self::assertSame([
            ['name' => 'Ada', 'manager_name' => 'Grace'],
            ['name' => 'Grace', 'manager_name' => null],
        ], $this->rows($rows));
    }

    public function testSelfLeftJoinWithUnaliasedFromKeepsTheLabelOnTheDrivingNode(): void
    {
        $rows = DB::connection('neo4j')->table('QbJoinUser')
            ->leftJoin('QbJoinUser as manager', 'QbJoinUser.manager_id', '=', 'manager.id')
            ->select(['QbJoinUser.name as name', 'manager.name as manager_name'])
            ->orderBy('QbJoinUser.name')
            ->get();

        self::assertSame([
            ['name' => 'Ada', 'manager_name' => 'Grace'],
            ['name' => 'Grace', 'manager_name' => null],
        ], $this->rows($rows));
    }

    public function testSelfInnerJoinWithUnaliasedFromFiltersOnTheDrivingNode(): void
    {
        $names = DB::connection('neo4j')->table('QbJoinUser')
            ->join('QbJoinUser as manager', 'QbJoinUser.manager_id', '=', 'manager.id')
            ->where('manager.name', 'Grace')
            ->pluck('QbJoinUser.name')
            ->all();

        self::assertSame(['Ada'], $names);
    }

    public function testUnaliasedSelfJoinMovesTheLabelToTheJoinedNode(): void
    {
        $rows = DB::connection('neo4j')->table('QbJoinUser as u')
            ->leftJoin('QbJoinUser', 'u.id', '=', 'QbJoinUser.manager_id')
            ->select(['u.name as name', 'QbJoinUser.name as report_name'])
            ->orderBy('u.name')
            ->get();

        self::assertSame([
            ['name' => 'Ada', 'report_name' => null],
            ['name' => 'Grace', 'report_name' => 'Ada'],
        ], $this->rows($rows));
    }

    public function testLeftJoinFollowedByInnerJoinDropsUnmatchedRows(): void
    {
        $rows = DB::connection('neo4j')->table('QbJoinRole')
            ->leftJoin('QbJoinRoleUser', 'QbJoinRole.id', '=', 'QbJoinRoleUser.role_id')
            ->join('QbJoinUser', 'QbJoinRoleUser.user_id', '=', 'QbJoinUser.id')
            ->select(['QbJoinRole.name as name', 'QbJoinUser.name as user_name'])
            ->get();

        self::assertSame([['name' => 'Admin', 'user_name' => 'Ada']], $this->rows($rows));
    }

    public function testLeftJoinExistsAndMissingRow(): void
    {
        $connection = DB::connection('neo4j');

        self::assertTrue(
            $connection->table('QbJoinRole')
                ->leftJoin('QbJoinRoleUser', 'QbJoinRole.id', '=', 'QbJoinRoleUser.role_id')
                ->where('QbJoinRole.name', 'Guest')
                ->exists()
        );
        self::assertFalse(
            $connection->table('QbJoinRole')
                ->leftJoin('QbJoinRoleUser', 'QbJoinRole.id', '=', 'QbJoinRoleUser.role_id')
                ->where('QbJoinRole.name', 'Nobody')
                ->exists()
        );
    }

    public function testInnerJoinRepeatedIdenticallyStillReturnsTheSameRows(): void
    {
        $rows = DB::connection('neo4j')->table('QbJoinRole')
            ->join('QbJoinRoleUser', 'QbJoinRole.id', '=', 'QbJoinRoleUser.role_id')
            ->join('QbJoinRoleUser', 'QbJoinRole.id', '=', 'QbJoinRoleUser.role_id')
            ->select(['QbJoinRole.name as name', 'QbJoinRoleUser.user_id as user_id'])
            ->get();

        self::assertSame([['name' => 'Admin', 'user_id' => 'u1']], $this->rows($rows));
    }

    public function testInnerJoinOfOneLabelUnderTwoAliasesStillWorks(): void
    {
        $rows = DB::connection('neo4j')->table('QbJoinRole')
            ->join('QbJoinRoleUser as first', 'QbJoinRole.id', '=', 'first.role_id')
            ->join('QbJoinRoleUser as second', 'QbJoinRole.id', '=', 'second.role_id')
            ->select(['QbJoinRole.name as name', 'first.user_id as first_user', 'second.user_id as second_user'])
            ->get();

        self::assertSame(
            [['name' => 'Admin', 'first_user' => 'u1', 'second_user' => 'u1']],
            $this->rows($rows)
        );
    }

    private function wipe(): void
    {
        $connection = DB::connection('neo4j');
        $connection->statement('MATCH (n:QbJoinRole) DETACH DELETE n');
        $connection->statement('MATCH (n:QbJoinRoleUser) DETACH DELETE n');
        $connection->statement('MATCH (n:QbJoinUser) DETACH DELETE n');
    }

    /**
     * @param  iterable<int, mixed>  $rows
     * @return list<array<string, mixed>>
     */
    private function rows(iterable $rows): array
    {
        $out = [];

        foreach ($rows as $row) {
            $out[] = (array) $row;
        }

        return $out;
    }
}
