<?php

namespace App\Services;

use App\Models\CheckResult;
use App\Models\ControlException;
use App\Models\Finding;
use App\Models\MonitoringFinding;
use App\Models\MonitoringRule;
use App\Models\MonitoringRun;
use App\Models\OrganisationUnit;
use App\Models\RacmLine;
use App\Models\SodViolation;
use App\Models\TestInstance;
use App\Models\User;
use App\Notifications\ExceptionDecisionNotification;
use App\Notifications\ExceptionRaisedNotification;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class ExceptionService
{
    /**
     * Guarded lifecycle (FR-5.3). Verified-Closed and Risk Accepted are terminal.
     */
    public const TRANSITIONS = [
        'Open' => ['Assigned', 'In Progress', 'Risk Accepted'],
        'Assigned' => ['In Progress', 'Remediated', 'Risk Accepted'],
        'In Progress' => ['Remediated', 'Risk Accepted'],
        'Remediated' => ['Verified-Closed', 'In Progress'],
        'Verified-Closed' => [],
        'Risk Accepted' => [],
    ];

    /**
     * Auto-raise an exception from a failed check item (FR-3.6), with
     * recurrence detection against prior periods (FR-5.9).
     */
    public function raiseFromCheckResult(TestInstance $instance, CheckResult $failed): ControlException
    {
        $existing = ControlException::withoutGlobalScopes()
            ->where('check_result_id', $failed->id)
            ->first();

        if ($existing) {
            return $existing;
        }

        $control = $instance->control;
        $entity = $instance->controlEntity ?? $control->homeEntity;
        $unitId = $control->unit_id ?? $entity?->organisation_unit_id;

        // A departmental checklist is "owned" by the officer who performs
        // it, so its exception belongs to the business side being tested —
        // never back to the tester, who cannot remediate their own finding.
        $ownerId = $this->resolveOwner(
            $control->is_control_function
                ? [$entity?->owner_id, $this->unitHeadId($unitId), $control->owner_id]
                : [$control->owner_id, $entity?->owner_id, $this->unitHeadId($unitId)],
            $failed->tested_by,
        );

        $prior = ControlException::withoutGlobalScopes()
            ->where('control_id', $control->id)
            ->where('source_type', 'Test')
            ->where('source_id', '!=', $instance->id)
            ->orderByDesc('date_raised')
            ->first();

        return $this->notifyRaised(ControlException::create([
            'tenant_id' => $instance->tenant_id,
            'reference' => ControlException::nextReference('EXC'),
            'source_type' => 'Test',
            'source_id' => $instance->id,
            'control_id' => $control->id,
            'risk_id' => $control->risks()->first()?->id,
            'check_result_id' => $failed->id,
            'title' => 'Failed check: '.str($failed->checkItem->question)->limit(120),
            'description' => $failed->comment,
            'severity' => $failed->checkItem->default_severity_on_fail,
            'owner_id' => $ownerId,
            'unit_id' => $unitId,
            'raised_by' => $failed->tested_by,
            'date_raised' => now()->toDateString(),
            'target_closure_date' => now()->addDays($this->defaultClosureDays($failed->checkItem->default_severity_on_fail))->toDateString(),
            'status' => $ownerId ? 'Assigned' : 'Open',
            'is_recurring' => (bool) $prior,
            'recurrence_of_exception_id' => $prior?->id,
        ]));
    }

    public function raiseFromFinding(Finding $finding): ControlException
    {
        $existing = ControlException::withoutGlobalScopes()
            ->where('source_type', 'Spot Check')
            ->where('source_id', $finding->id)
            ->first();

        if ($existing) {
            return $existing;
        }

        $spotCheck = $finding->spotCheck;
        $control = $finding->control;
        $unitId = $spotCheck->unit_id ?? $control?->unit_id;

        // The party the checker named on the finding owns it first; the
        // control's owner only when it is a business owner, not an officer.
        $ownerId = $this->resolveOwner([
            $finding->responsible_party_id,
            $control?->is_control_function ? null : $control?->owner_id,
            $this->unitHeadId($unitId),
        ], $spotCheck->conducted_by);

        return $this->notifyRaised(ControlException::create([
            'tenant_id' => $spotCheck->tenant_id,
            'reference' => ControlException::nextReference('EXC'),
            'source_type' => 'Spot Check',
            'source_id' => $finding->id,
            'control_id' => $finding->control_id,
            'title' => 'Spot check finding: '.str($finding->observation)->limit(120),
            'description' => $finding->observation,
            'severity' => $finding->severity,
            'owner_id' => $ownerId,
            'responsible_party_id' => $finding->responsible_party_id,
            'unit_id' => $unitId,
            'raised_by' => $spotCheck->conducted_by,
            'date_raised' => now()->toDateString(),
            'target_closure_date' => $finding->target_date?->toDateString()
                ?? now()->addDays($this->defaultClosureDays($finding->severity))->toDateString(),
            'status' => $ownerId ? 'Assigned' : 'Open',
        ]));
    }

    /**
     * A monitoring run that found failures raises ONE exception
     * summarising them (12.4). One per run, not one per row: a rule that
     * finds four thousand duplicate mandates must not create four
     * thousand exceptions and bury the register.
     */
    public function raiseFromMonitoringRun(MonitoringRun $run, MonitoringRule $rule): ControlException
    {
        $existing = ControlException::withoutGlobalScopes()
            ->where('source_type', 'Monitoring')
            ->where(fn ($q) => $q->where('source_id', $run->id)->orWhere('last_monitoring_run_id', $run->id))
            ->whereNotNull('monitoring_rule_id')
            ->first();

        if ($existing) {
            return $existing;
        }

        // The rule keeps failing on the same control: update the exception
        // it already raised rather than opening another every night.
        $open = $this->openMonitoringException($rule);

        if ($open) {
            return $this->recordMonitoringRecurrence($open, $run, $rule);
        }

        $template = (array) ($rule->exception_template ?? []);
        $control = $rule->control;
        $severity = (string) ($template['severity'] ?? $rule->severity);

        return $this->notifyRaised(ControlException::withoutGlobalScopes()->create([
            'tenant_id' => $rule->tenant_id,
            'reference' => ControlException::nextReference('EXC'),
            'source_type' => 'Monitoring',
            'source_id' => $run->id,
            'monitoring_rule_id' => $rule->id,
            'last_monitoring_run_id' => $run->id,
            'last_seen_at' => now(),
            'occurrence_count' => 1,
            'control_id' => $rule->control_id,
            'risk_id' => $control?->risks()->first()?->id,
            ...$this->monitoringRunText($run, $rule),
            'severity' => $severity,
            'owner_id' => $control?->owner_id,
            'responsible_party_id' => $control?->owner_id,
            'unit_id' => $control?->unit_id,
            'raised_by' => $rule->owner_id,
            'date_raised' => now()->toDateString(),
            'target_closure_date' => now()->addDays($this->defaultClosureDays($severity))->toDateString(),
            'status' => $control?->owner_id ? 'Assigned' : 'Open',
        ]));
    }

    /**
     * The open run-level exception this rule raised against its control,
     * if any. The oldest wins, so its reference and due date stay stable.
     */
    public function openMonitoringException(MonitoringRule $rule): ?ControlException
    {
        return ControlException::withoutGlobalScopes()
            ->where('tenant_id', $rule->tenant_id)
            ->where('source_type', 'Monitoring')
            ->where('monitoring_rule_id', $rule->id)
            ->when(
                $rule->control_id,
                fn ($q) => $q->where('control_id', $rule->control_id),
                fn ($q) => $q->whereNull('control_id'),
            )
            ->whereIn('status', ControlException::OPEN_STATUSES)
            ->orderBy('id')
            ->first();
    }

    /**
     * A later run failed the same way: move the open exception on to the
     * latest run and its finding count, without changing who owns it,
     * when it is due, or where it is in its lifecycle.
     */
    private function recordMonitoringRecurrence(ControlException $exception, MonitoringRun $run, MonitoringRule $rule): ControlException
    {
        $exception->update([
            ...$this->monitoringRunText($run, $rule),
            'last_monitoring_run_id' => $run->id,
            'last_seen_at' => now(),
            'occurrence_count' => ((int) $exception->occurrence_count) + 1,
        ]);

        $exception->logActivity('Comment', null, null, sprintf(
            'Monitoring run %s failed again: %d exception(s) in %d record(s). Seen on %d run(s) while open.',
            $run->run_ref, $run->records_failed, $run->records_evaluated, $exception->occurrence_count,
        ));

        return $exception;
    }

    /** @return array{title: string, description: string} */
    private function monitoringRunText(MonitoringRun $run, MonitoringRule $rule): array
    {
        $template = (array) ($rule->exception_template ?? []);

        return [
            'title' => mb_substr(
                (string) ($template['title'] ?? "{$rule->name} — {$run->records_failed} exception(s) detected"),
                0, 255,
            ),
            'description' => (string) ($template['description'] ?? sprintf(
                'Monitoring run %s evaluated %d record(s) against rule %s and found %d exception(s) (%.2f%%).',
                $run->run_ref, $run->records_evaluated, $rule->rule_ref, $run->records_failed,
                $run->exception_rate * 100,
            )),
        ];
    }

    /**
     * A single finding a human has confirmed. Distinct from the run-level
     * exception above: this one exists because a person looked at a row
     * and said it was real.
     */
    public function raiseFromMonitoringFinding(MonitoringFinding $finding): ControlException
    {
        if ($finding->exception_id) {
            return $finding->exception;
        }

        $rule = $finding->run?->rule;
        $control = $rule?->control;

        $exception = ControlException::withoutGlobalScopes()->create([
            'tenant_id' => $finding->tenant_id,
            'reference' => ControlException::nextReference('EXC'),
            'source_type' => 'Monitoring',
            'source_id' => $finding->run_id,
            'control_id' => $rule?->control_id,
            'title' => mb_substr(
                'Confirmed monitoring finding — '.($finding->record_identifier ?: ($rule?->name ?? 'record')),
                0, 255,
            ),
            'description' => (string) $finding->failure_reason,
            'severity' => $finding->severity,
            'owner_id' => $control?->owner_id,
            'responsible_party_id' => $control?->owner_id,
            'unit_id' => $control?->unit_id,
            'raised_by' => $finding->reviewed_by,
            'date_raised' => now()->toDateString(),
            'target_closure_date' => now()->addDays($this->defaultClosureDays($finding->severity))->toDateString(),
            'status' => $control?->owner_id ? 'Assigned' : 'Open',
        ]);

        $finding->update(['exception_id' => $exception->id]);

        return $this->notifyRaised($exception);
    }

    /**
     * An unmitigated toxic combination in a client system (12.3). It is
     * raised against the mitigating control where the matrix names one,
     * so the failure lands on the control that was supposed to catch it.
     */
    public function raiseFromSodViolation(SodViolation $violation): ControlException
    {
        if ($violation->exception_id) {
            return $violation->exception;
        }

        $rule = $violation->rule;

        $exception = ControlException::withoutGlobalScopes()->create([
            'tenant_id' => $violation->tenant_id,
            'reference' => ControlException::nextReference('EXC'),
            'source_type' => 'SoD',
            'source_id' => $violation->id,
            'control_id' => $rule->mitigating_control_id,
            'title' => mb_substr('SoD conflict — '.$rule->name.' ('.$violation->subject_identifier.')', 0, 255),
            'description' => sprintf(
                '%s holds both "%s" and "%s" in %s. Detected by continuous monitoring on %s.',
                $violation->subject_name ?: $violation->subject_identifier,
                $rule->function_a,
                $rule->function_b,
                $rule->system_key ?: 'the source system',
                $violation->detected_at?->toDateString() ?? now()->toDateString(),
            ),
            'severity' => $rule->risk_level,
            'unit_id' => $violation->entity_id,
            'date_raised' => now()->toDateString(),
            'target_closure_date' => now()->addDays($this->defaultClosureDays($rule->risk_level))->toDateString(),
            'status' => 'Open',
        ]);

        $violation->update(['exception_id' => $exception->id]);

        return $this->notifyRaised($exception);
    }

    /**
     * CR-05: a failure on the risk and control matrix that a person has
     * looked at and decided to raise. `external_ref` names the rating or
     * the statement behind it, so one failure is raised once, whichever
     * row it is seen on. Raising never rates anything.
     *
     * @param  array<string, mixed>  $failure  RacmFailureService
     * @param  array{title: string, description: string, severity: string, target_closure_date: ?string, owner_id?: ?int}  $data
     */
    public function raiseFromRacm(RacmLine $line, array $failure, array $data, User $actor): ControlException
    {
        $find = fn () => ControlException::withoutGlobalScopes()
            ->where('tenant_id', $line->tenant_id)
            ->where('external_ref', $failure['external_ref'])
            ->first();

        if ($existing = $find()) {
            return $existing;
        }

        $control = $line->control;
        $ownerId = ($data['owner_id'] ?? null) ?: $this->resolveOwner(
            [$control?->owner_id, $this->unitHeadId($control?->unit_id)], $actor->id,
        );

        try {
            // Nested, so losing a race does not poison an outer transaction.
            $exception = DB::transaction(fn () => ControlException::create([
                'tenant_id' => $line->tenant_id,
                'reference' => ControlException::nextReference('EXC'),
                'source_type' => 'RACM',
                'source_id' => $line->id,
                'external_ref' => $failure['external_ref'],
                'control_id' => $line->control_id,
                'risk_id' => $line->risk_id,
                'title' => $data['title'],
                'description' => $data['description'],
                'severity' => $data['severity'],
                'owner_id' => $ownerId,
                'unit_id' => $control?->unit_id,
                'raised_by' => $actor->id,
                'date_raised' => now()->toDateString(),
                'target_closure_date' => $data['target_closure_date']
                    ?? now()->addDays($this->defaultClosureDays($data['severity']))->toDateString(),
                'status' => $ownerId ? 'Assigned' : 'Open',
            ]));
        } catch (UniqueConstraintViolationException $e) {
            return $find() ?? throw $e;
        }

        $exception->auditAction('racm-exception-raised', null, [
            'origin' => $failure['origin'], 'dimension' => $failure['dimension'], 'value' => $failure['value'],
            'process' => $line->process_ref, 'source' => $failure['external_ref'],
        ]);

        return $this->notifyRaised($exception);
    }

    /**
     * CR2-A (CR2A.4): every raise path tells the co-owner units of a
     * shared control that it failed. Fire-and-log — a notification
     * hiccup never blocks the raise itself.
     */
    public function notifyRaised(ControlException $exception): ControlException
    {
        app(ControlStructureService::class)->notifySharedExceptionRaised($exception);

        $recipients = User::withoutGlobalScopes()
            ->whereIn('id', array_filter([$exception->owner_id, $exception->responsible_party_id]))
            ->where('id', '!=', $exception->raised_by ?? 0)
            ->where('is_active', true)
            ->get();

        try {
            app(NotificationDispatcher::class)->send(
                $recipients, 'exception.raised', new ExceptionRaisedNotification($exception),
            );
        } catch (\Throwable $e) {
            Log::warning('Exception raised notification failed', [
                'exception_id' => $exception->id,
                'error' => $e->getMessage(),
            ]);
        }

        return $exception;
    }

    /** The control function heads who decide and verify — never the person who acted. */
    private function controlFunctionHeads(ControlException $exception, User $actor)
    {
        return User::withoutGlobalScopes()
            ->where('tenant_id', $exception->tenant_id)
            ->role('Control Function Head')
            ->where('id', '!=', $actor->id)
            ->where('is_active', true)
            ->get();
    }

    /** The people answerable for remediating — never the person who acted. */
    private function ownerAndResponsible(ControlException $exception, User $actor)
    {
        return User::withoutGlobalScopes()
            ->whereIn('id', array_filter([$exception->owner_id, $exception->responsible_party_id]))
            ->where('id', '!=', $actor->id)
            ->where('is_active', true)
            ->get();
    }

    /** Fire-and-log, like notifyRaised — a notification hiccup never blocks the decision. */
    private function notifyDecision(iterable $recipients, string $eventKey, ExceptionDecisionNotification $notification): void
    {
        try {
            app(NotificationDispatcher::class)->send($recipients, $eventKey, $notification);
        } catch (\Throwable $e) {
            Log::warning('Exception decision notification failed', [
                'exception_id' => $notification->exception->id,
                'event' => $eventKey,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /** First candidate that is set and is not the person who raised it. */
    private function resolveOwner(array $candidates, ?int $raisedBy): ?int
    {
        foreach ($candidates as $id) {
            if ($id && $id !== $raisedBy) {
                return $id;
            }
        }

        return null;
    }

    private function unitHeadId(?int $unitId): ?int
    {
        return $unitId
            ? OrganisationUnit::withoutGlobalScopes()->whereKey($unitId)->value('head_user_id')
            : null;
    }

    public function assign(ControlException $exception, User $assignee, User $actor): ControlException
    {
        $this->transition($exception, in_array($exception->status, ['Open'], true) ? 'Assigned' : $exception->status, [
            'responsible_party_id' => $assignee->id,
        ]);

        $exception->logActivity('Assignment', null, $assignee->name);

        return $exception;
    }

    public function markInProgress(ControlException $exception, ?string $plan = null, ?array $planDoc = null): ControlException
    {
        $this->transition($exception, 'In Progress', array_filter([
            'remediation_plan' => $plan,
            'remediation_plan_rich' => $planDoc,
        ]));
        $exception->logActivity('Status Change', 'Assigned', 'In Progress');

        return $exception;
    }

    /**
     * The furthest a control owner can take an exception (FR-5.4).
     */
    public function markRemediated(ControlException $exception, User $user, string $note): ControlException
    {
        $from = $exception->status;

        $this->transition($exception, 'Remediated', [
            'remediated_at' => now(),
            'remediated_by' => $user->id,
        ]);

        $exception->logActivity('Status Change', $from, 'Remediated', $note);

        $this->notifyDecision(
            $this->controlFunctionHeads($exception, $user),
            'exception.remediated',
            new ExceptionDecisionNotification($exception, ExceptionDecisionNotification::REMEDIATED, $user->name, $note),
        );

        return $exception;
    }

    /**
     * THE closure rule (FR-5.4, FR-5.5): only the control function verifies
     * and closes, with method + date recorded; SoD is re-checked here even
     * though ExceptionPolicy already gates the route.
     */
    public function verifyAndClose(ControlException $exception, User $verifier, array $verification): ControlException
    {
        if (! $verifier->hasRole('Control Function Head')) {
            throw ValidationException::withMessages([
                'closure' => 'Only the control function may verify and close an exception.',
            ]);
        }

        if ($this->userPerformedSourceTest($exception, $verifier)) {
            throw ValidationException::withMessages([
                'closure' => 'A user cannot close an exception arising from a test they personally performed.',
            ]);
        }

        if ($exception->control && $exception->control->owner_id === $verifier->id) {
            throw ValidationException::withMessages([
                'closure' => 'A control owner cannot close an exception on their own control.',
            ]);
        }

        // DEF-003: the fourth closure rule, previously enforced only in
        // ExceptionPolicy — re-checked here so a non-HTTP caller (console
        // command, listener) cannot silently lose the guard.
        if ($exception->owner_id === $verifier->id) {
            throw ValidationException::withMessages([
                'closure' => 'The owner of an exception cannot verify and close it.',
            ]);
        }

        // CR-01 (R-D): the departmental loop must be closed before the
        // control lapse can be — the error names the open escalations.
        app(ExceptionEscalationService::class)->assertClosable($exception);

        // IC-DM-05: closure is validated by a passing retest. The only way
        // round it is an explicit, reasoned override by a holder of
        // 'override exception-retest', and that reason goes on the record.
        $retestOverride = null;

        if ($blocked = $exception->retestBlockReason()) {
            $overrideReason = trim((string) ($verification['retest_override_reason'] ?? ''));

            if ($overrideReason === '') {
                throw ValidationException::withMessages(['closure' => $blocked]);
            }

            if (! $verifier->can('override exception-retest')) {
                throw ValidationException::withMessages([
                    'retest_override_reason' => 'You do not have permission to close an exception without a passing retest.',
                ]);
            }

            $retestOverride = ['reason' => $overrideReason, 'blocked_by' => $blocked];
        }

        $this->transition($exception, 'Verified-Closed', [
            'verification_method' => $verification['verification_method'],
            'verified_by' => $verifier->id,
            'verified_at' => now(),
            'closure_notes' => $verification['closure_notes'] ?? null,
            'closure_notes_rich' => $verification['closure_notes_rich'] ?? null,
            'is_overdue' => false,
            'closure_type' => 'Remediated',
        ]);

        $exception->logActivity('Verification', 'Remediated', 'Verified-Closed', $verification['verification_method']);

        if ($retestOverride) {
            $exception->logActivity('Verification', null, null, 'Closed without a passing retest (override): '.$retestOverride['reason']);
            $exception->auditAction('retest_override', null, [
                'reason' => $retestOverride['reason'],
                'blocked_by' => $retestOverride['blocked_by'],
                'overridden_by' => $verifier->id,
                'overridden_by_name' => $verifier->name,
            ]);
        }

        // Closure is restricted to the control function, so every closure
        // event is high-value evidence: name the verifier in the record
        // itself, not only in the row diff (CR3).
        $exception->auditAction('closed', null, array_merge($verification, [
            'verified_by' => $verifier->id,
            'verified_by_name' => $verifier->name,
        ]));

        app(IntegrationService::class)->publishException($exception);

        $this->notifyDecision(
            $this->ownerAndResponsible($exception, $verifier),
            'exception.closed',
            new ExceptionDecisionNotification($exception, ExceptionDecisionNotification::CLOSED, $verifier->name, $verification['verification_method']),
        );

        return $exception;
    }

    /**
     * IC-DM-05 / IC-CT-06: raise a retest of the failed control for a
     * Remediated exception. The retest is an ad hoc test instance on the
     * same control and entity, linked to the exception and to the test
     * that originally failed.
     */
    public function requestRetest(ControlException $exception, User $tester, User $actor, ?string $dueDate = null): TestInstance
    {
        if ($exception->status !== 'Remediated') {
            throw ValidationException::withMessages(['retest' => 'A retest can only be requested once the exception is Remediated.']);
        }

        $control = $exception->control;

        if ($control === null) {
            throw ValidationException::withMessages(['retest' => 'This exception is not linked to a control, so there is nothing to retest.']);
        }

        $open = $exception->retests()->withoutGlobalScopes()
            ->whereNotIn('status', ['Reviewed', 'Closed'])
            ->first();

        if ($open) {
            throw ValidationException::withMessages(['retest' => "Retest {$open->reference} is still {$open->status}."]);
        }

        // SoD: whoever fixed the lapse does not test their own fix.
        if (in_array($tester->id, array_filter([$exception->owner_id, $exception->responsible_party_id, $exception->remediated_by]), true)) {
            throw ValidationException::withMessages(['tester_id' => 'The owner or remediator of an exception cannot perform its retest.']);
        }

        $original = $exception->source_type === 'Test'
            ? TestInstance::withoutGlobalScopes()->find($exception->source_id)
            : null;

        $script = $control->testScripts()->where('status', 'Active')->orderByDesc('version_no')->first();
        $attempt = $exception->retests()->withoutGlobalScopes()->count() + 1;

        $retest = TestInstance::create([
            'tenant_id' => $exception->tenant_id,
            'control_id' => $control->id,
            'control_entity_id' => $original?->control_entity_id,
            'test_script_id' => $original?->test_script_id ?? $script?->id,
            'reference' => TestInstance::nextReference('TST'),
            'period_label' => "Retest {$exception->reference} #{$attempt}",
            'period_start' => now()->toDateString(),
            'period_end' => now()->toDateString(),
            'due_date' => $dueDate ?? now()->addDays(14)->toDateString(),
            'assigned_tester_id' => $tester->id,
            'status' => 'Scheduled',
            'is_ad_hoc' => true,
            'retest_of_exception_id' => $exception->id,
            'retest_of_test_instance_id' => $original?->id,
        ]);

        $exception->logActivity('Verification', null, $retest->reference, "Retest {$retest->reference} requested, assigned to {$tester->name}.");
        $exception->auditAction('retest_requested', null, [
            'retest_id' => $retest->id,
            'retest_reference' => $retest->reference,
            'tester_id' => $tester->id,
            'requested_by' => $actor->id,
        ]);

        return $retest;
    }

    /** Failed verification sends the exception back and resumes escalation (FR-8.8). */
    public function failVerification(ControlException $exception, User $verifier, string $reason): ControlException
    {
        $this->transition($exception, 'In Progress');
        $exception->logActivity('Verification', 'Remediated', 'In Progress', 'Verification failed: '.$reason);

        $this->notifyDecision(
            $this->ownerAndResponsible($exception, $verifier),
            'exception.verification_failed',
            new ExceptionDecisionNotification($exception, ExceptionDecisionNotification::VERIFICATION_FAILED, $verifier->name, $reason),
        );

        return $exception;
    }

    public function requestExtension(ControlException $exception, User $owner, string $newDate, string $reason): ControlException
    {
        $exception->logActivity('Extension Request', $exception->target_closure_date?->toDateString(), $newDate, $reason);

        $this->notifyDecision(
            $this->controlFunctionHeads($exception, $owner),
            'exception.extension.requested',
            new ExceptionDecisionNotification($exception, ExceptionDecisionNotification::EXTENSION_REQUESTED, $owner->name, $reason, $newDate),
        );

        return $exception;
    }

    public function decideExtension(ControlException $exception, User $approver, bool $approved, string $newDate, string $reason): ControlException
    {
        if ($approved) {
            $old = $exception->target_closure_date?->toDateString();
            $exception->update([
                'target_closure_date' => $newDate,
                'extension_count' => $exception->extension_count + 1,
                'is_overdue' => now()->startOfDay()->gt($newDate),
            ]);
            $exception->logActivity('Extension Decision', $old, $newDate, 'Approved: '.$reason);
        } else {
            $exception->logActivity('Extension Decision', null, null, 'Declined: '.$reason);
        }

        $this->notifyDecision(
            $this->ownerAndResponsible($exception, $approver),
            'exception.extension.decided',
            new ExceptionDecisionNotification($exception, ExceptionDecisionNotification::EXTENSION_DECIDED, $approver->name, $reason, $newDate ?: null, $approved),
        );

        return $exception;
    }

    /**
     * Formal risk acceptance — senior approval, expiry, re-confirmation (FR-5.8).
     */
    public function acceptRisk(ControlException $exception, User $approver, string $reason, string $expiryDate, ?array $reasonDoc = null): ControlException
    {
        if (! $approver->hasAnyRole(['Control Function Head', 'System Administrator'])) {
            throw ValidationException::withMessages([
                'risk_acceptance' => 'Risk acceptance requires senior approval.',
            ]);
        }

        $from = $exception->status;

        $this->transition($exception, 'Risk Accepted', [
            'risk_acceptance_reason' => $reason,
            'risk_acceptance_reason_rich' => $reasonDoc,
            'risk_accepted_by' => $approver->id,
            'risk_acceptance_expiry' => $expiryDate,
            'is_overdue' => false,
            'closure_type' => 'Risk Accepted',
        ]);

        $exception->logActivity('Status Change', $from, 'Risk Accepted', $reason);

        // CR-01 (CR1.5): risk acceptance ends the departmental loop — every
        // open escalation is withdrawn with the acceptance as the reason.
        app(ExceptionEscalationService::class)->withdrawAllOpen(
            $exception,
            $approver,
            "Risk accepted on {$exception->reference}: {$reason}",
        );

        return $exception;
    }

    /**
     * Daily ageing refresh (FR-5.6): age from date_raised, overdue past
     * target closure date. Expired risk acceptances reopen for re-confirmation.
     */
    public function refreshAgeing(): int
    {
        $count = 0;

        ControlException::withoutGlobalScopes()
            ->whereIn('status', ControlException::OPEN_STATUSES)
            ->chunkById(200, function ($exceptions) use (&$count) {
                foreach ($exceptions as $exception) {
                    // DEF-006: per-row isolation. One anomalous row (e.g. a
                    // future date_raised producing a negative age for the
                    // unsigned column) must not silently disable overdue
                    // detection for every row after it. Clamp, and log
                    // rather than abort.
                    try {
                        $exception->updateQuietly([
                            'age_days' => max(0, (int) $exception->date_raised->diffInDays(now()->startOfDay())),
                            'is_overdue' => $exception->target_closure_date !== null
                                && now()->startOfDay()->gt($exception->target_closure_date),
                        ]);
                        $count++;
                    } catch (\Throwable $e) {
                        Log::warning('Ageing sweep skipped an exception', [
                            'exception_id' => $exception->id,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }
            });

        ControlException::withoutGlobalScopes()
            ->where('status', 'Risk Accepted')
            ->whereDate('risk_acceptance_expiry', '<', now())
            ->each(function (ControlException $exception) {
                $exception->update(['status' => 'In Progress']);
                $exception->logActivity('Status Change', 'Risk Accepted', 'In Progress', 'Risk acceptance expired — re-confirmation required.');
            });

        return $count;
    }

    public function transition(ControlException $exception, string $to, array $extra = []): void
    {
        if ($to === $exception->status) {
            $exception->update($extra);

            return;
        }

        $allowed = self::TRANSITIONS[$exception->status] ?? [];

        if (! in_array($to, $allowed, true)) {
            throw ValidationException::withMessages([
                'status' => "An exception cannot move from {$exception->status} to {$to}.",
            ]);
        }

        $exception->update(['status' => $to, ...$extra]);
    }

    public function userPerformedSourceTest(ControlException $exception, User $user): bool
    {
        if ($exception->source_type !== 'Test') {
            return false;
        }

        $instance = TestInstance::withoutGlobalScopes()->find($exception->source_id);

        return $instance !== null && $instance->assigned_tester_id === $user->id;
    }

    private function defaultClosureDays(string $severity): int
    {
        return match ($severity) {
            'Critical' => 7,
            'High' => 14,
            'Medium' => 30,
            'Low' => 60,
            default => 30,
        };
    }
}
