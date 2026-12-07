<?php

namespace Neo4j\Neo4jLaravel\Tests\Integration;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Neo4j\Neo4jLaravel\Neo4jModel;
use Neo4j\Neo4jLaravel\Tests\TestCase;

final class Neo4jSelfReferentialRelationsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->wipe();
    }

    protected function tearDown(): void
    {
        $this->wipe();

        parent::tearDown();
    }

    public function testBelongsToAndHasManyOnTheSameLabel(): void
    {
        $grace = SelfRefPerson::create(['name' => 'Grace']);
        $ada = SelfRefPerson::create(['name' => 'Ada', 'manager_id' => $grace->id]);
        SelfRefPerson::create(['name' => 'Alan', 'manager_id' => $grace->id]);

        self::assertSame('Grace', $ada->fresh()->manager->name);
        self::assertNull($grace->fresh()->manager);
        self::assertSame(['Ada', 'Alan'], $grace->fresh()->reports->pluck('name')->sort()->values()->all());

        $people = SelfRefPerson::with(['manager', 'reports'])->orderBy('name')->get();

        self::assertSame(['Ada', 'Alan', 'Grace'], $people->pluck('name')->all());
        self::assertSame('Grace', $people[0]->manager->name);
        self::assertNull($people[2]->manager);
        self::assertCount(2, $people[2]->reports);
        self::assertCount(0, $people[0]->reports);
    }

    public function testBelongsToManyOnTheSameLabelThroughAPivot(): void
    {
        $ada = SelfRefPerson::create(['name' => 'Ada']);
        $grace = SelfRefPerson::create(['name' => 'Grace']);
        $alan = SelfRefPerson::create(['name' => 'Alan']);

        $ada->friends()->attach([$grace->id, $alan->id]);
        $grace->friends()->attach($ada->id);

        self::assertSame(['Alan', 'Grace'], $ada->fresh()->friends->pluck('name')->sort()->values()->all());
        self::assertSame(['Ada'], $grace->fresh()->friends->pluck('name')->all());
        self::assertCount(0, $alan->fresh()->friends);

        self::assertSame(2, $ada->friends()->count());
        self::assertSame(['Grace'], $ada->friends()->where('name', 'Grace')->pluck('name')->all());
        self::assertSame($ada->id, $ada->friends()->firstOrFail()->pivot->person_id);

        $people = SelfRefPerson::with('friends')->orderBy('name')->get();

        self::assertSame(['Ada', 'Alan', 'Grace'], $people->pluck('name')->all());
        self::assertCount(2, $people[0]->friends);
        self::assertCount(0, $people[1]->friends);
        self::assertSame(['Ada'], $people[2]->friends->pluck('name')->all());

        $ada->friends()->detach($alan->id);
        self::assertSame(['Grace'], $ada->fresh()->friends->pluck('name')->all());
    }

    public function testWhereHasHasAndDoesntHaveOnBelongsToAndHasManyOfTheSameLabel(): void
    {
        $grace = SelfRefPerson::create(['name' => 'Grace']);
        SelfRefPerson::create(['name' => 'Ada', 'manager_id' => $grace->id]);
        SelfRefPerson::create(['name' => 'Alan', 'manager_id' => $grace->id]);
        SelfRefPerson::create(['name' => 'Linus']);

        self::assertSame(
            ['Ada', 'Alan'],
            SelfRefPerson::whereHas('manager')->orderBy('name')->pluck('name')->all()
        );
        self::assertSame(
            ['Grace', 'Linus'],
            SelfRefPerson::doesntHave('manager')->orderBy('name')->pluck('name')->all()
        );
        self::assertSame(['Grace'], SelfRefPerson::has('reports')->pluck('name')->all());
        self::assertSame(
            ['Grace'],
            SelfRefPerson::whereHas('reports', fn ($query) => $query->where('name', 'Ada'))->pluck('name')->all()
        );
    }

    public function testWithCountOnHasManyOfTheSameLabel(): void
    {
        $grace = SelfRefPerson::create(['name' => 'Grace']);
        SelfRefPerson::create(['name' => 'Ada', 'manager_id' => $grace->id]);
        SelfRefPerson::create(['name' => 'Alan', 'manager_id' => $grace->id]);

        $counts = SelfRefPerson::withCount('reports')
            ->orderBy('name')
            ->get()
            ->mapWithKeys(fn (SelfRefPerson $person) => [$person->name => $person->reports_count])
            ->all();

        self::assertSame(['Ada' => 0, 'Alan' => 0, 'Grace' => 2], $counts);
    }

    public function testWhereHasAndDoesntHaveOnBelongsToManyOfTheSameLabel(): void
    {
        $ada = SelfRefPerson::create(['name' => 'Ada']);
        $grace = SelfRefPerson::create(['name' => 'Grace']);
        $alan = SelfRefPerson::create(['name' => 'Alan']);
        SelfRefPerson::create(['name' => 'Linus']);

        $ada->friends()->attach([$grace->id, $alan->id]);
        $grace->friends()->attach($ada->id);

        self::assertSame(
            ['Ada', 'Grace'],
            SelfRefPerson::whereHas('friends')->orderBy('name')->pluck('name')->all()
        );
        self::assertSame(
            ['Alan', 'Linus'],
            SelfRefPerson::doesntHave('friends')->orderBy('name')->pluck('name')->all()
        );
        self::assertSame(
            ['Ada'],
            SelfRefPerson::whereHas('friends', fn ($query) => $query->where('name', 'Alan'))
                ->pluck('name')
                ->all()
        );
    }

    public function testWithCountOnBelongsToManyOfTheSameLabelThroughAPivot(): void
    {
        $ada = SelfRefPerson::create(['name' => 'Ada']);
        $grace = SelfRefPerson::create(['name' => 'Grace']);
        SelfRefPerson::create(['name' => 'Alan']);

        $ada->friends()->attach([$grace->id]);
        $grace->friends()->attach($ada->id);

        $counts = SelfRefPerson::withCount('friends')
            ->orderBy('name')
            ->get()
            ->mapWithKeys(fn (SelfRefPerson $person) => [$person->name => $person->friends_count])
            ->all();

        self::assertSame(['Ada' => 1, 'Alan' => 0, 'Grace' => 1], $counts);
    }

    private function wipe(): void
    {
        $connection = $this->app->make('db')->connection('neo4j');
        $connection->statement('MATCH (n:SelfRefPerson) DETACH DELETE n');
        $connection->statement('MATCH (n:SelfRefFriendship) DETACH DELETE n');
    }
}

final class SelfRefPerson extends Neo4jModel
{
    protected $table = 'SelfRefPerson';

    protected $guarded = [];

    public function manager(): BelongsTo
    {
        return $this->belongsTo(self::class, 'manager_id');
    }

    public function reports(): HasMany
    {
        return $this->hasMany(self::class, 'manager_id');
    }

    public function friends(): BelongsToMany
    {
        return $this->belongsToMany(self::class, 'SelfRefFriendship', 'person_id', 'friend_id');
    }
}
