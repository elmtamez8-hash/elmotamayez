<?php

declare(strict_types=1);

use App\Models\User;
use App\Modules\Assessments\Actions\SaveQuestion;
use App\Modules\Assessments\Models\Exam;
use App\Modules\Assessments\Models\ExamItem;
use App\Modules\Assessments\Models\Question;
use App\Modules\CMS\Http\Requests\SaveArticleRequest;
use App\Modules\Courses\Http\Requests\StoreLessonRequest;
use App\Modules\Courses\Support\MarkdownRenderer;
use App\Modules\Identity\Models\ParentStudentRelation;
use App\Modules\Identity\Support\IdentityPersonalData;
use App\Modules\Marketplace\Support\TeacherListingRules;
use App\Modules\Notifications\Support\NotificationType;
use App\Shared\Data\DataSubject;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

/*
| Whatever a signed-in account may send has a ceiling. Each of these was open,
| and each costs memory or time that every other visitor shares.
*/

/** A real PNG header with the given sides, and nothing after it that decodes. */
function hollowPng(int $side): UploadedFile
{
    $chunk = 'IHDR'.pack('NN', $side, $side)."\x08\x02\x00\x00\x00";
    $path = (string) tempnam(sys_get_temp_dir(), 'png');
    file_put_contents($path, "\x89PNG\r\n\x1a\n".pack('N', 13).$chunk.pack('N', crc32($chunk)));

    return new UploadedFile($path, 'photo.png', 'image/png', null, true);
}

it('refuses an image by its sides, and keeps no file it could not decode', function (string $url, string $field): void {
    Storage::fake('public');
    [$workspace, $owner] = $this->createWorkspaceWithOwner();
    Sanctum::actingAs($owner);
    $this->setCurrentWorkspace($workspace, $owner);

    $this->postJson($url, [$field => hollowPng(20_000)])->assertStatus(422)->assertJsonValidationErrors($field);
    $this->postJson($url, [$field => hollowPng(300)])->assertStatus(422);

    expect(Storage::disk('public')->allFiles())->toBe([]);
})->with([
    'account photo' => ['/api/v1/me/photo', 'photo'],
    'certificate design' => ['/api/v1/certificate-designs', 'image'],
]);

it('refuses an oversized list before its rules are expanded', function (string $method, string $url, string $field, array $rows): void {
    Sanctum::actingAs(User::factory()->create());

    $response = $this->json($method, str_replace('{uuid}', (string) Str::uuid(), $url), [$field => $rows])->assertStatus(422);

    // The whole list is refused, not its rows one by one.
    expect(array_keys((array) $response->json('errors')))->toBe([$field]);
})->with([
    'answers' => ['POST', '/api/v1/attempts/{uuid}/submit', 'answers', array_fill(0, 201, ['question_id' => 'x'])],
    'options of one answer' => ['POST', '/api/v1/attempts/{uuid}/submit', 'answers', [['question_id' => 'x', 'selected_option_ids' => range(1, 7)]]],
    'draft options' => ['PUT', '/api/v1/attempts/{uuid}/answers', 'answers', [['question_id' => 'x', 'selected_option_ids' => range(1, 7)]]],
    'preferences' => ['PUT', '/api/v1/notifications/preferences', 'preferences', array_fill(0, count(NotificationType::cases()) + 1, ['type' => 'x'])],
]);

it('caps the long texts and the public lists', function (): void {
    $long = str_repeat('a', MarkdownRenderer::MAX_LENGTH + 1);
    $listing = TeacherListingRules::fields();

    foreach ([
        [['v' => (new SaveArticleRequest)->rules()['body']], $long],
        [['v' => (new StoreLessonRequest)->rules()['content']], $long],
        [['v' => $listing['qualifications']], array_fill(0, 11, 'x')],
        [['v' => $listing['teaching_languages'], 'v.*' => $listing['teaching_languages.*']], ['ar', 'ar']],
    ] as [$rules, $value]) {
        expect(Validator::make(['v' => $value], $rules)->fails())->toBeTrue();
    }
});

it('does not nest a long run of emphasis marks', function (): void {
    // Each pair is one level deeper, and the renderer copies the text per level.
    $run = str_repeat('*', 4_000);

    expect(substr_count(MarkdownRenderer::toHtml($run.'a'.$run), '<strong>'))->toBeLessThan(200)
        // And ordinary writing keeps its formatting.
        ->and(substr_count(MarkdownRenderer::toHtml(str_repeat('**مهم** ', 50)), '<strong>'))->toBe(50);
});

it('serves at most fifty bank questions to a page', function (): void {
    [$workspace, $owner] = $this->createWorkspaceWithOwner();
    Sanctum::actingAs($owner);
    $this->setCurrentWorkspace($workspace, $owner);

    $first = bankQuestion($workspace, null, ['content' => 'سؤال 0']);
    foreach (range(1, 50) as $i) {
        $first->replicate(['uuid'])->fill(['content' => 'سؤال '.$i])->save();
    }

    $this->getJson('/api/v1/manage/bank/questions?per_page=100000')->assertOk()
        ->assertJsonPath('meta.total', 51)
        ->assertJsonPath('meta.last_page', 2);
});

it('ends the export for somebody with more links than one page', function (): void {
    $user = User::factory()->create();

    $guardians = User::factory()->count(501)->create()->modelKeys();

    DB::table((new ParentStudentRelation)->getTable())->insert(array_map(fn (int $id): array => [
        'uuid' => (string) Str::uuid(),
        'guardian_user_id' => $id,
        'student_user_id' => $user->getKey(),
        'student_name' => 'ابن',
        'relation_type' => 'guardian',
        'permissions' => '[]',
        'status' => 'active',
        'created_at' => now(),
        'updated_at' => now(),
    ], $guardians));

    $rows = 0;

    foreach (app(IdentityPersonalData::class)->export(new DataSubject($user)) as $category => $page) {
        $rows += $category === 'guardian_link' ? count($page) : 0;

        if ($rows > 1_500) {
            break;
        }
    }

    expect($rows)->toBe(501);
});

it('never builds a paper longer than one a student can hand in', function (): void {
    [$workspace, $owner] = $this->createWorkspaceWithOwner();
    $this->setCurrentWorkspace($workspace, $owner);
    $exam = Exam::factory()->create(['workspace_id' => $workspace->getKey()]);
    $question = bankQuestion($workspace, null, ['content' => 'سؤال']);

    foreach (range(1, ExamItem::MAX_PER_EXAM) as $i) {
        $copy = $question->replicate(['uuid'])->fill(['content' => 'سؤال '.$i]);
        $copy->save();
        app(SaveQuestion::class)->includeInExam($exam, $copy);
    }

    expect(fn () => app(SaveQuestion::class)->includeInExam($exam, $question))->toThrow(DomainException::class)
        ->and(Question::MAX_OPTIONS)->toBe(6);
});
