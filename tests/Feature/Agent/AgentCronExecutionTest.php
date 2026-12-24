<?php

use App\Http\Controllers\Agent\AgentCronExecutionController;
use App\Models\AccountNodeIdentity;
use App\Models\CronJob;
use App\Models\CronJobExecution;
use App\Models\Node;

function cronExecutionsPayload(array $executions): array
{
    return ['executions' => $executions];
}

function executionEntry(CronJob $cronJob, array $overrides = []): array
{
    return array_merge([
        'resource_id' => $cronJob->uuid,
        'started_at' => now()->subMinute()->toIso8601String(),
        'finished_at' => now()->toIso8601String(),
        'exit_code' => 0,
        'output' => 'hello world',
    ], $overrides);
}

test('a batch of cron executions is accepted and creates rows', function () {
    $node = Node::factory()->create();
    $credential = $node->completeEnrollment('1', '1.0.0');
    $cronJob = CronJob::factory()->for($node)->create();

    $entry = executionEntry($cronJob);

    $response = $this->withHeader('Authorization', 'Bearer '.$credential)
        ->postJson('/agent/v1/cron-executions', cronExecutionsPayload([$entry]));

    $response->assertOk()->assertJson(['accepted' => 1]);

    expect(CronJobExecution::query()->where('cron_job_id', $cronJob->id)->count())->toBe(1);

    $execution = CronJobExecution::query()->where('cron_job_id', $cronJob->id)->first();
    expect($execution->exit_code)->toBe(0)
        ->and($execution->output)->toBe('hello world');
});

test('resending the identical batch creates no duplicates', function () {
    $node = Node::factory()->create();
    $credential = $node->completeEnrollment('1', '1.0.0');
    $cronJob = CronJob::factory()->for($node)->create();

    $entry = executionEntry($cronJob);

    $this->withHeader('Authorization', 'Bearer '.$credential)
        ->postJson('/agent/v1/cron-executions', cronExecutionsPayload([$entry]))
        ->assertOk();

    $this->withHeader('Authorization', 'Bearer '.$credential)
        ->postJson('/agent/v1/cron-executions', cronExecutionsPayload([$entry]))
        ->assertOk();

    expect(CronJobExecution::query()->where('cron_job_id', $cronJob->id)->count())->toBe(1);
});

test('a node reporting in its own timezone is stored as the same instant and resends stay idempotent', function () {
    $node = Node::factory()->create();
    $credential = $node->completeEnrollment('1', '1.0.0');
    $cronJob = CronJob::factory()->for($node)->create();

    // 12:00:00 at +02:00 is 10:00:00 UTC.
    $entry = executionEntry($cronJob, [
        'started_at' => '2026-10-08T12:00:00+02:00',
        'finished_at' => '2026-10-08T12:00:05+02:00',
    ]);

    foreach ([1, 2] as $attempt) {
        $this->withHeader('Authorization', 'Bearer '.$credential)
            ->postJson('/agent/v1/cron-executions', cronExecutionsPayload([$entry]))
            ->assertOk();
    }

    $stored = CronJobExecution::query()->where('cron_job_id', $cronJob->id)->get();

    expect($stored)->toHaveCount(1)
        ->and($stored->first()->started_at->utc()->format('Y-m-d H:i:s'))->toBe('2026-10-08 10:00:00')
        ->and($stored->first()->finished_at->utc()->format('Y-m-d H:i:s'))->toBe('2026-10-08 10:00:05');
});

test('an execution claiming a resource_id belonging to a different node is silently skipped', function () {
    $node = Node::factory()->create();
    $otherNode = Node::factory()->create();
    $credential = $node->completeEnrollment('1', '1.0.0');
    $cronJobOnOtherNode = CronJob::factory()->for($otherNode)->create();

    $entry = executionEntry($cronJobOnOtherNode);

    $response = $this->withHeader('Authorization', 'Bearer '.$credential)
        ->postJson('/agent/v1/cron-executions', cronExecutionsPayload([$entry]));

    $response->assertOk()->assertJson(['accepted' => 0]);

    expect(CronJobExecution::query()->count())->toBe(0);
});

test('an unauthenticated cron-executions request is rejected', function () {
    $response = $this->postJson('/agent/v1/cron-executions', cronExecutionsPayload([]));

    $response->assertStatus(401);
});

test('an execution with long or empty output is stored without failing the batch', function () {
    $node = Node::factory()->create();
    $credential = $node->completeEnrollment('1', '1.0.0');
    $cronJob = CronJob::factory()->for($node)->create();

    // 65,553 bytes: the old agent's capped output plus its note, over a TEXT column.
    $long = executionEntry($cronJob, ['output' => str_repeat('é', 40000)."\n... [truncated]"]);
    $silent = executionEntry($cronJob, ['started_at' => now()->subMinutes(2)->toIso8601String(), 'output' => '']);

    $this->withHeader('Authorization', 'Bearer '.$credential)
        ->postJson('/agent/v1/cron-executions', cronExecutionsPayload([$long, $silent]))
        ->assertOk()
        ->assertJson(['accepted' => 2]);

    $outputs = CronJobExecution::query()->where('cron_job_id', $cronJob->id)->orderBy('started_at')->pluck('output');

    expect($outputs[0])->toBe('')
        ->and(strlen($outputs[1]))->toBeLessThanOrEqual(65536)
        ->and(mb_check_encoding($outputs[1], 'UTF-8'))->toBeTrue()
        ->and($outputs[1])->toEndWith("\n... [truncated]");
});

test('an execution from another account\'s folder is skipped', function () {
    $node = Node::factory()->create();
    $credential = $node->completeEnrollment('1', '1.0.0');
    $cronJob = CronJob::factory()->for($node)->create();
    AccountNodeIdentity::factory()->for($cronJob->account)->for($node)->create(['system_username' => 'lesta-t'.$cronJob->account_id]);

    $forged = executionEntry($cronJob, ['run_as' => 'lesta-t999999', 'output' => 'forged']);
    $genuine = executionEntry($cronJob, ['started_at' => now()->subMinutes(2)->toIso8601String(), 'run_as' => 'lesta-t'.$cronJob->account_id]);

    $this->withHeader('Authorization', 'Bearer '.$credential)
        ->postJson('/agent/v1/cron-executions', cronExecutionsPayload([$forged, $genuine]))
        ->assertOk()
        ->assertJson(['accepted' => 1]);

    expect(CronJobExecution::query()->where('cron_job_id', $cronJob->id)->pluck('output')->all())->toBe(['hello world']);
});

test('an invalid entry is skipped and the rest of the batch is stored', function (array $overrides) {
    $node = Node::factory()->create();
    $credential = $node->completeEnrollment('1', '1.0.0');
    $cronJob = CronJob::factory()->for($node)->create();

    $bad = array_merge(executionEntry($cronJob, ['output' => 'bad']), $overrides);
    $genuine = executionEntry($cronJob, ['started_at' => now()->subMinutes(2)->toIso8601String()]);

    $this->withHeader('Authorization', 'Bearer '.$credential)
        ->postJson('/agent/v1/cron-executions', cronExecutionsPayload([$bad, $genuine]))
        ->assertOk()
        ->assertJson(['accepted' => 1]);

    expect(CronJobExecution::query()->where('cron_job_id', $cronJob->id)->pluck('output')->all())->toBe(['hello world']);
})->with([
    'a file name that is not a uuid' => [['resource_id' => 'x']],
    'no start time' => [['started_at' => '']],
    'a start time that is no date' => [['started_at' => 'yesterday-ish']],
    'a start time past the column range' => [['started_at' => '2100-01-01T00:00:00Z']],
    'an exit code past the column range' => [['exit_code' => 2147483648]],
    'an output that is no string' => [['output' => ['nested']]],
]);

test('an entry that is not an object is skipped', function () {
    $node = Node::factory()->create();
    $credential = $node->completeEnrollment('1', '1.0.0');
    $cronJob = CronJob::factory()->for($node)->create();

    $this->withHeader('Authorization', 'Bearer '.$credential)
        ->postJson('/agent/v1/cron-executions', cronExecutionsPayload(['junk', executionEntry($cronJob)]))
        ->assertOk()
        ->assertJson(['accepted' => 1]);
});

test('a job keeps only its newest runs, and a run said to start in the future is skipped', function () {
    $node = Node::factory()->create();
    $credential = $node->completeEnrollment('1', '1.0.0');
    $cronJob = CronJob::factory()->for($node)->create();

    $entries = collect(range(1, AgentCronExecutionController::MAX_STORED_EXECUTIONS_PER_JOB + 50))
        ->map(fn (int $minutesAgo) => executionEntry($cronJob, ['started_at' => now()->subMinutes($minutesAgo)->toIso8601String()]))
        ->push(executionEntry($cronJob, ['started_at' => now()->addHour()->toIso8601String()]))
        ->all();

    $this->withToken($credential)->postJson('/agent/v1/cron-executions', cronExecutionsPayload($entries))->assertOk();

    $stored = CronJobExecution::query()->where('cron_job_id', $cronJob->id);

    expect($stored->count())->toBe(AgentCronExecutionController::MAX_STORED_EXECUTIONS_PER_JOB)
        ->and($stored->max('started_at'))->toBeLessThan(now()->toDateTimeString())
        ->and(CronJobExecution::query()->where('cron_job_id', $cronJob->id)->min('started_at'))->toBeGreaterThan(now()->subMinutes(AgentCronExecutionController::MAX_STORED_EXECUTIONS_PER_JOB + 1)->toDateTimeString());
});
