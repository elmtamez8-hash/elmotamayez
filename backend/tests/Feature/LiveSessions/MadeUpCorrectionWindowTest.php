<?php

declare(strict_types=1);

use App\Modules\LiveSessions\Actions\OverrideAttendance;
use App\Modules\LiveSessions\Enums\AttendanceSource;
use App\Modules\LiveSessions\Enums\AttendanceStatus;
use App\Modules\LiveSessions\Models\Attendance;
use App\Modules\Tenancy\Support\Roles;

/*
| 042 · FR-010 — the teacher's word beats a make-up, even one that lands after
| the register closed (owner decision 2026-12-20).
*/

beforeEach(function (): void {
    [$this->workspace, $this->owner] = $this->createWorkspaceWithOwner();
    $this->setCurrentWorkspace($this->workspace, $this->owner);

    $session = billableSession($this->workspace, $this->owner, courseWithRate((int) $this->workspace->getKey()));
    $session->forceFill(['starts_at' => now()->subDays(5)->subHour(), 'ends_at' => now()->subDays(5)])->save();

    $this->row = attendanceRow(
        $this->workspace,
        $session,
        $this->addWorkspaceMember($this->workspace, Roles::STUDENT),
        AttendanceStatus::Absent,
    );
});

/** What the make-up writes, straight to the table: no loaded model hears of it. */
function makeUpBehindTheModel(Attendance $row, int $hoursAgo): void
{
    Attendance::query()->withoutWorkspaceScope()->whereKey($row->getKey())->update([
        'status' => AttendanceStatus::Present->value,
        'source' => AttendanceSource::Recording->value,
        'made_up_at' => now()->subHours($hoursAgo),
    ]);
}

it('puts a fresh make-up back to absent after the session window closed', function (): void {
    makeUpBehindTheModel($this->row, 47);

    app(OverrideAttendance::class)->handle($this->row->refresh(), AttendanceStatus::Absent, $this->owner, 'لم يُعتمد');

    expect($this->row->refresh()->status)->toBe(AttendanceStatus::Absent)
        ->and($this->row->source)->toBe(AttendanceSource::Manual);
});

it('refuses once 48 hours have passed since the make-up', function (): void {
    makeUpBehindTheModel($this->row, 49);

    app(OverrideAttendance::class)->handle($this->row->refresh(), AttendanceStatus::Absent, $this->owner, 'لم يُعتمد');
})->throws(DomainException::class, 'انتهت مهلة');

it('opens no other mark on a made-up row', function (AttendanceStatus $status): void {
    makeUpBehindTheModel($this->row, 1);

    app(OverrideAttendance::class)->handle($this->row->refresh(), $status, $this->owner, 'سبب');
})->with([AttendanceStatus::Present, AttendanceStatus::Late, AttendanceStatus::Excused])
    ->throws(DomainException::class, 'انتهت مهلة');

it('leaves an ordinary late row closed', function (): void {
    app(OverrideAttendance::class)->handle($this->row, AttendanceStatus::Absent, $this->owner, 'سبب');
})->throws(DomainException::class, 'انتهت مهلة');

it('writes absent even when the make-up landed after the row was loaded', function (): void {
    expect($this->row->status)->toBe(AttendanceStatus::Absent);
    makeUpBehindTheModel($this->row, 0);

    app(OverrideAttendance::class)->handle($this->row, AttendanceStatus::Absent, $this->owner, 'سبب', hasElevatedPermission: true);

    expect($this->row->refresh()->status)->toBe(AttendanceStatus::Absent);
});
