<?php

declare(strict_types=1);

/*
| Spec 043, T025 — every policy method that takes a ROW asks the staff scope.
|
| A door that asks the permission alone lets a colleague teacher through, because
| the teacher role holds the permission for their own courses. «Asks» is a call
| to the scope directory (or a calendar/whole-academy check) in the method, or in
| ONE `$this->helper()` it calls — the house pattern (`withinAssistantScope()`).
|
| ⚠️ COMMENTS ARE STRIPPED FIRST (testing gotchas): a rule written beside the
| code must not satisfy the grep that enforces it.
|
| The allowlist is the batch-B worklist (doors that do not ask yet, or rows with
| no course or student to ask about). Its COUNT is pinned: closing a door means
| deleting its line; adding a door without a scope check fails here.
*/

const SCOPE_CALLS = '/AssistantScopeDirectory|->assistants->|->scope->|mayActOn|whoMayActOn|actsForCalendar|actsForWholeAcademy|scopedCourseIdsFor|scopedStudentIdsFor|isAssistantIn|within(Assistant|Session|Staff)Scope/';

/** @return array<string, string> `Class::method` => body, comments stripped */
function policyRowMethods(): array
{
    $methods = [];

    foreach (glob(base_path('app/Modules/*/Policies/*.php')) ?: [] as $file) {
        $code = '';

        foreach (PhpToken::tokenize((string) file_get_contents($file)) as $token) {
            $code .= $token->is([T_COMMENT, T_DOC_COMMENT]) ? '' : $token->text;
        }

        $class = basename($file, '.php');
        $bodies = [];

        preg_match_all('/(public|private|protected) function (\w+)\(([^)]*)\)[^{]*\{/', $code, $found, PREG_OFFSET_CAPTURE);

        foreach ($found[0] as $i => $match) {
            $start = $match[1] + strlen($match[0]);
            $depth = 1;
            $pos = $start;

            while ($depth > 0 && $pos < strlen($code)) {
                $depth += match ($code[$pos]) {
                    '{' => 1, '}' => -1, default => 0
                };
                $pos++;
            }

            $bodies[$found[2][$i][0]] = [
                'visibility' => $found[1][$i][0],
                'params' => $found[3][$i][0],
                'body' => substr($code, $start, $pos - $start),
            ];
        }

        foreach ($bodies as $name => $method) {
            // A row-taking ability: public, a User, then a model (not a class name, not a scalar).
            if ($method['visibility'] !== 'public'
                || ! preg_match('/User \$\w+\s*,\s*\??([A-Z]\w+) \$/', $method['params'], $type)
                || in_array($type[1], ['User', 'Workspace'], true)) {
                continue;
            }

            $body = $method['body'];

            // One `$this->helper()` hop.
            preg_match_all('/\$this->(\w+)\(/', $body, $calls);
            foreach (array_unique($calls[1]) as $helper) {
                $body .= $bodies[$helper]['body'] ?? '';
            }

            $methods["{$class}::{$name}"] = $body;
        }
    }

    return $methods;
}

/** Doors that do not ask the staff scope yet — batch B closes them, one line at a time. */
const POLICY_SCOPE_ALLOWLIST = [
    // Pinned 2026-12-21 at batch A. Platform-owned rows (articles, data requests,
    // certificate designs, …) ask platform permissions instead; the rest is the
    // batch B–D worklist (questions, concepts, messages, report cards, …).
    'ArticlePolicy::delete',
    'ArticlePolicy::update',
    'ArticlePolicy::view',
    'AssistantAssignmentPolicy::delete',
    'AssistantAssignmentPolicy::update',
    'AssistantAssignmentPolicy::view',
    'AttemptPolicy::submit',
    'AttendancePolicy::view',
    'AuthSessionPolicy::delete',
    'AuthSessionPolicy::view',
    'BoardPolicy::export',
    'BoardPolicy::takeLock',
    'CataloguePolicy::delete',
    'CataloguePolicy::update',
    'CataloguePolicy::view',
    'CertificateDesignPolicy::delete',
    'CertificateDesignPolicy::update',
    'ClassSessionPolicy::readDetails',
    'CohortTransferRequestPolicy::withdraw',
    'ConceptPolicy::update',
    'ConceptPolicy::view',
    'CouponPolicy::delete',
    'CouponPolicy::update',
    'CouponPolicy::view',
    'CoursePolicy::changePricing',
    'CoursePolicy::changeVisibility',
    'CreditBalancePolicy::adjust',
    'CreditBalancePolicy::manageLimit',
    'CreditBalancePolicy::view',
    'CreditPackagePolicy::delete',
    'CreditPackagePolicy::update',
    'CreditPurchasePolicy::view',
    'CreditTransactionPolicy::view',
    'DataRequestPolicy::download',
    'DataRequestPolicy::execute',
    'DataRequestPolicy::view',
    'EnrollmentPolicy::completeLessons',
    'EnrollmentPolicy::resetProgress',
    'EnrollmentPolicy::view',
    'ExamModeWindowPolicy::delete',
    'ExamModeWindowPolicy::update',
    'ExamModeWindowPolicy::view',
    'FeatureFlagPolicy::delete',
    'FeatureFlagPolicy::update',
    'FeatureFlagPolicy::view',
    'FreezePeriodPolicy::view',
    'LegalHoldPolicy::delete',
    'MessagePolicy::hide',
    'MessagePolicy::markHelpful',
    'NotificationPolicy::update',
    'NotificationPolicy::view',
    'OrderPolicy::approve',
    'OrderPolicy::pay',
    'OrderPolicy::reject',
    'OrderPolicy::reverse',
    'OrderPolicy::uploadReceipt',
    'OrderPolicy::view',
    'ParentStudentRelationPolicy::accept',
    'ParentStudentRelationPolicy::delete',
    'ParentStudentRelationPolicy::update',
    'PaymentTransactionPolicy::view',
    'PlanPolicy::delete',
    'PlanPolicy::price',
    'PlatformStaffPolicy::delete',
    'PlatformStaffPolicy::update',
    'PlatformStaffPolicy::view',
    'PrivateSessionRequestPolicy::withdraw',
    'QuestionPolicy::disable',
    'QuestionPolicy::include',
    'QuestionPolicy::update',
    'QuestionPolicy::view',
    'RateChangeRequestPolicy::decide',
    'RateChangeRequestPolicy::view',
    'RedemptionPolicy::decide',
    'ReportCardPolicy::view',
    'ReviewPolicy::create',
    'RewardPolicy::delete',
    'RewardPolicy::update',
    'RolePolicy::delete',
    'RolePolicy::update',
    'RolePolicy::view',
    'SchoolBookPolicy::view',
    'SchoolPolicy::delete',
    'SchoolPolicy::forceDelete',
    'SchoolYearTrackPolicy::delete',
    'SchoolYearTrackPolicy::forceDelete',
    'SchoolYearTrackPolicy::restore',
    'SchoolYearTrackPolicy::update',
    'SchoolYearTrackPolicy::view',
    'SchoolsCataloguePolicy::delete',
    'SchoolsCataloguePolicy::forceDelete',
    'SchoolsCataloguePolicy::restore',
    'SchoolsCataloguePolicy::update',
    'SchoolsCataloguePolicy::view',
    'SettlementPeriodPolicy::close',
    'SettlementPeriodPolicy::pay',
    'SettlementPeriodPolicy::view',
    'ShipmentPolicy::delete',
    'ShipmentPolicy::update',
    'ShipmentPolicy::view',
    'StoreItemPolicy::delete',
    'StudentCreditAccountPolicy::view',
    'SubscriptionPolicy::cancel',
    'SubscriptionPolicy::view',
    'TaxonomyPolicy::delete',
    'TaxonomyPolicy::update',
    'TaxonomyPolicy::view',
    'TeacherOffboardingPolicy::view',
    'TeacherProfilePolicy::update',
    'TeacherProfilePolicy::view',
    'TeachingUnitPolicy::reverse',
    'TeachingUnitPolicy::view',
    'TermsConsentPolicy::view',
];

it('makes every row-taking policy method ask the staff scope', function (): void {
    $missing = [];

    foreach (policyRowMethods() as $method => $body) {
        if (! preg_match(SCOPE_CALLS, $body) && ! in_array($method, POLICY_SCOPE_ALLOWLIST, true)) {
            $missing[] = $method;
        }
    }

    expect($missing)->toBe([], 'These policy methods take a row and never ask the staff scope: '.implode(', ', $missing));
});

it('pins the allowlist so it only shrinks', function (): void {
    $stale = array_diff(POLICY_SCOPE_ALLOWLIST, array_keys(policyRowMethods()));

    expect($stale)->toBe([])
        ->and(count(POLICY_SCOPE_ALLOWLIST))->toBe(113);
});
