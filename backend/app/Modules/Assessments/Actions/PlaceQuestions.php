<?php

declare(strict_types=1);

namespace App\Modules\Assessments\Actions;

use App\Models\User;
use App\Modules\Assessments\Models\Question;
use App\Modules\Assessments\Support\QuestionPlacement;
use App\Shared\Actions\Action;
use App\Shared\Support\StaffScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/** All of them or none: one question out of reach refuses the whole set. */
class PlaceQuestions extends Action
{
    /** @param list<string> $uuids */
    public function handle(User $actor, array $uuids, ?string $course, ?string $lesson): int
    {
        $placement = QuestionPlacement::resolve($actor, $course, $lesson);
        $questions = Question::query()->whereIn('uuid', $uuids)->get();

        StaffScope::abortUnlessReachable(
            $questions->count() === count(array_unique($uuids))
            && $questions->every(fn (Question $question): bool => Gate::forUser($actor)->allows('update', $question)),
        );

        // Saved one by one: the search index follows the model, not a bulk UPDATE.
        DB::transaction(fn () => $questions->each(fn (Question $question) => $question->update($placement)));

        return $questions->count();
    }
}
