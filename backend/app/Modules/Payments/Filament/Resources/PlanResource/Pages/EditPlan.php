<?php

declare(strict_types=1);

namespace App\Modules\Payments\Filament\Resources\PlanResource\Pages;

use App\Models\User;
use App\Modules\Payments\Actions\SetPlanPrice;
use App\Modules\Payments\Exceptions\PlanTermsChanged;
use App\Modules\Payments\Filament\Resources\PlanResource;
use App\Modules\Payments\Models\Plan;
use App\Shared\Support\MinorUnits;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;

/**
 * 036 . T072 -- THE DECISION: THIS SCREEN PRICES A PLAN AND EDITS NOTHING ELSE.
 *
 * The teacher's own fields stay `Placeholder`s on {@see PlanResource::form()} --
 * shown so the officer can see WHAT they are putting a number on, never edited
 * here -- and that is deliberate rather than unfinished. 036 asked whether the
 * new shape fields belong on this page; they do not, and the reason is what this
 * page already is.
 *
 * ⛔ AND A FIELD ADDED HERE WOULD BE IGNORED IN SILENCE, WHICH IS WHY THE
 * QUESTION HAD TO BE ANSWERED RATHER THAN LEFT. This page declares no `form()`
 * of its own, and `handleRecordUpdate()` below passes the price ALONE to the
 * Action: any other key in `$data` is dropped on the floor, the toast says «تم
 * الحفظ», and the column never moves. An officer who switched a plan to «حصص»
 * here would be told it worked.
 *
 * The shape is the TEACHER's to write (FR-025), from their own screen or from
 * the create-on-their-behalf door, both of which go through `SavePlan` where the
 * one-shape rule lives. Two write paths for one column is how they disagree.
 */
class EditPlan extends EditRecord
{
    protected static string $resource = PlanResource::class;

    /**
     * What the plan sold when this officer opened it.
     *
     * ⛔ KEPT ON THE PAGE BECAUSE THE RECORD IS NOT. Livewire re-reads the row on
     * every request, so at save time `$record` already carries whatever the
     * teacher wrote since — comparing against it compares the row with itself.
     *
     * @var array<string, mixed>
     */
    #[Locked]
    public array $termsSeen = [];

    public function mount(int|string $record): void
    {
        parent::mount($record);

        $this->rememberTerms();
    }

    private function rememberTerms(): void
    {
        $plan = $this->getRecord();

        $this->termsSeen = $plan instanceof Plan ? $plan->pricedTerms() : [];
    }

    /**
     * ⚠️ THE SAVE GOES THROUGH THE ACTION, AND WITHOUT THIS OVERRIDE IT WOULD
     * SILENTLY DO NOTHING AT ALL.
     *
     * Filament's default `handleRecordUpdate()` is `$record->update($data)` —
     * mass assignment — and `price_minor` is deliberately NOT `$fillable` (nor
     * is `price`, the model's major-unit attribute over it that the form binds),
     * because it is the platform's half of a row two actors write and a
     * mass-assignable price is one extra key in a request body away from a
     * teacher setting it. Mass assignment DISCARDS a non-fillable key in
     * silence: no exception, no log, a green «تم الحفظ» toast and a column that
     * never moved. Three of those shipped on `student_profiles` in spec 013 and
     * every assertion about them passed, because the response echoes what was
     * submitted rather than what was stored.
     *
     * Routing it through `SetPlanPrice` also gets the activity-log entry, so
     * «who put this number on this teacher's plan» has an answer.
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var Plan $record */
        $officer = Auth::user();

        if (! $officer instanceof User) {
            throw new AuthorizationException;
        }

        try {
            return app(SetPlanPrice::class)->handle(
                $officer,
                $record,
                // The form binds the model's major-unit `price`; the Action takes
                // MINOR units, converted by the helper that attribute is built on.
                MinorUnits::fromMajorOrFail($data['price'] ?? null),
                $this->termsSeen,
            );
        } catch (PlanTermsChanged $e) {
            // The new terms are put on the screen and become the ones seen, so
            // the next save is a decision about them.
            $record->refresh();
            $this->rememberTerms();
            $this->fillForm();

            Notification::make()->danger()->title($e->getMessage())->persistent()->send();

            throw new Halt;
        }
    }

    /**
     * No DeleteAction: `subscriptions.plan_id` points at this row, and a
     * student's own subscription must keep naming what they bought.
     *
     * @return array<int, Action>
     */
    protected function getHeaderActions(): array
    {
        return [];
    }
}
