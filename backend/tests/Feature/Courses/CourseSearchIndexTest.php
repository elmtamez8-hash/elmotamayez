<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Assessments\Support\BankSearch;
use App\Modules\Courses\Models\Course;
use App\Modules\Marketplace\Models\TeacherProfile;
use App\Modules\Tenancy\Models\Workspace;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Laravel\Scout\Builder;
use Laravel\Scout\EngineManager;
use Laravel\Scout\Engines\NullEngine;

/*
| The suite runs `SCOUT_DRIVER=null`, whose `update()` never calls
| `toSearchableArray()` and whose `search()` never reads the builder — so a
| recording engine stands in for Meilisearch here, and both halves are read
| off what the engine was handed.
*/

function recordingSearchEngine(): NullEngine
{
    $engine = new class extends NullEngine
    {
        /** @var array<int, array<string, mixed>> */
        public array $documents = [];

        /** @var list<Builder<*>> */
        public array $builders = [];

        public function update($models): void
        {
            foreach ($models as $model) {
                $this->documents[(int) $model->getKey()] = $model->toSearchableArray();
            }
        }

        public function search(Builder $builder): mixed
        {
            $this->builders[] = $builder;

            return parent::search($builder);
        }

        public function paginate(Builder $builder, $perPage, $page): mixed
        {
            $this->builders[] = $builder;

            return parent::paginate($builder, $perPage, $page);
        }
    };

    $manager = app(EngineManager::class);
    $manager->forgetDrivers();
    $manager->extend('recording', fn () => $engine);
    config(['scout.driver' => 'recording', 'scout.queue' => false]);

    return $engine;
}

/**
 * @return array{0: Workspace, 1: User}
 */
function listedTeacherWorkspace(array $pair): array
{
    [$workspace, $owner] = $pair;
    $workspace->forceFill(['participates_in_marketplace' => true])->save();

    TeacherProfile::query()->withoutWorkspaceScope()->create(
        TeacherProfile::factory()->published()->raw([
            'workspace_id' => $workspace->getKey(),
            'user_id' => $owner->getKey(),
        ]),
    );

    return [$workspace, $owner];
}

it('indexes a batch of courses in a constant number of queries, and still reads the teacher across workspaces', function (): void {
    [$workspace, $owner] = listedTeacherWorkspace($this->createWorkspaceWithOwner());
    [$elsewhere, $other] = $this->createWorkspaceWithOwner();

    Course::factory()->published()->count(8)->create([
        'workspace_id' => $workspace->getKey(),
        'created_by' => $owner->getKey(),
        'visibility' => 'public',
    ]);

    // A queued reindex runs under whatever workspace the worker last handled.
    $this->setCurrentWorkspace($elsewhere, $other);

    $engine = recordingSearchEngine();

    $indexed = function (int $take) use ($engine, $workspace): int {
        /** @var EloquentCollection<int, Course> $courses */
        $courses = Course::query()->withoutWorkspaceScope()
            ->where('workspace_id', $workspace->getKey())
            ->orderBy('id')->take($take)->get();

        $engine->documents = [];
        $count = 0;
        DB::listen(function () use (&$count): void {
            $count++;
        });

        $courses->searchable();

        return $count;
    };

    $few = $indexed(2);
    $many = $indexed(8);

    expect($engine->documents)->toHaveCount(8)
        ->and($many)->toBe($few)
        // The creator's profile lives in ANOTHER workspace than the worker's:
        // a scoped load would index every one of these as unlisted.
        ->and(collect($engine->documents)->pluck('is_publicly_listed')->unique()->all())->toBe([true]);
});

it('asks the search engine for the id alone on both search builders', function (): void {
    [$workspace, $owner] = $this->createWorkspaceWithOwner();
    $this->setCurrentWorkspace($workspace, $owner);

    // Scout hydrates from the database by the key, so any other attribute the
    // engine returns is bytes on the wire that nothing reads.
    expect(app(BankSearch::class)->scout('نيوتن')->options)
        ->toBe(['attributesToRetrieve' => ['id']]);

    $engine = recordingSearchEngine();
    Sanctum::actingAs($owner);

    $this->getJson('/api/v1/courses?search=نيوتن')->assertOk();

    expect($engine->builders)->toHaveCount(1)
        ->and($engine->builders[0]->options)->toBe(['attributesToRetrieve' => ['id']]);
});
