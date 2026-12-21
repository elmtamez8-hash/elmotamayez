# Quickstart — validating 043

## Setup (local MySQL, no `migrate:fresh`)

```bash
cd backend
php artisan migrate            # applies the 043 columns and backfills
php artisan serve --port=8001
```

Use the seeded academy, which holds several teacher profiles. Pick two teachers, A and B, an assistant, and a student enrolled with A only.

## Scenarios

1. **Courses (US1)**: sign in as B. `/manage/courses` lists only B's courses. Opening A's course management URL shows «غير موجود». A's public page still opens.
2. **Things under a course (US2)**: as B, open A's session, exam, assignment, grading entry, question, plan and announcement by URL. Each returns 404, and none appears in B's lists.
3. **Students (US3)**: as B, the members list hides A's student and their email. That student's balance, accommodations, reviews and report card return 404. The student writes to A: A, A's assistant and the owner are notified, and B is not.
4. **Shared student**: enrol one student with both A and B. Each teacher sees only their own course's balance, attendance and grades. The student has two separate threads.
5. **Assistant (US4)**: link the assistant to A. They see only A's things and cannot answer B's private requests or host B's room. Move them to B: access flips at once, and their scope rows are gone.
6. **Ownership repair (US5)**: a course created by teacher C that was stamped with the owner's profile now shows C as its teacher. Transfer one of A's courses to B: it is refused while an upcoming session exists, and accepted after it is cancelled.
7. **Owner-only (US6)**: as A, creating an exam with no course is refused. Rewards, the shop and the academy freeze are absent from A's menu and return 404 by URL.
8. **Owner**: sees everything, can filter courses by teacher, filters courses by «بلا مدرس», and lists the course-less exams, assignments and questions.

## Automated

```bash
php vendor/bin/pest tests/Feature/Tenancy/ColleagueTeacherIsolationTest.php tests/Feature/Architecture/PolicyScopeCoverageTest.php tests/Feature/Tenancy/ColleagueListWalkTest.php
php vendor/bin/pest tests/Feature/<module touched>   # once per batch, then GitHub runs the whole suite
cd ../frontend && npx tsc --noEmit && npm test
```

**Proof the guards work**: apply each of the eight mutations in research R11 in turn. Each must turn its named test red. Then revert it.
