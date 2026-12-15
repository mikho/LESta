<?php

use App\Jobs\RecordQueueHeartbeat;
use App\Models\Membership;
use App\Services\PanelStatus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

test('a tick records the scheduler and has each queue record its worker', function () {
    config(['acme.queue' => 'slow']);

    // The queue is "sync" in tests: the jobs the tick dispatches run at once, as a worker would.
    app(PanelStatus::class)->tick();

    $status = app(PanelStatus::class)->present();

    expect($status['scheduler']['ok'])->toBeTrue()
        ->and(array_column($status['workers'], 'ok', 'queue'))->toBe(['default' => true, 'slow' => true])
        ->and($status['failed_jobs'])->toBe(0);
});

test('a queue nobody works on, and a scheduler that stopped, are reported as not running', function () {
    Queue::fake();

    app(PanelStatus::class)->tick();

    Queue::assertPushedOn('default', RecordQueueHeartbeat::class);

    expect(app(PanelStatus::class)->present()['workers'][0])->toBe(['queue' => 'default', 'at' => null, 'ok' => false]);

    $this->travel(PanelStatus::STALE_SECONDS + 1)->seconds();

    $scheduler = app(PanelStatus::class)->present()['scheduler'];

    expect($scheduler['ok'])->toBeFalse()->and($scheduler['at'])->not->toBeNull();
});

test('failed jobs are counted', function () {
    DB::table('failed_jobs')->insert(['uuid' => fake()->uuid(), 'connection' => 'database', 'queue' => 'default', 'payload' => '{}', 'exception' => 'boom', 'failed_at' => now()]);

    expect(app(PanelStatus::class)->present()['failed_jobs'])->toBe(1);
});

test('the dashboard shows the panel status to a provider admin only', function () {
    $admin = Membership::factory()->providerAdmin()->create()->user;
    $owner = Membership::factory()->owner()->create()->user;

    $this->actingAs($admin)->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page->where('panelStatus.failed_jobs', 0)->has('panelStatus.scheduler')->has('panelStatus.workers', 1));

    $this->actingAs($owner)->get(route('dashboard'))
        ->assertInertia(fn (Assert $page) => $page->where('panelStatus', null));
});

test('the health address answers for the database and the signer socket', function () {
    $this->get('/up')->assertOk();

    config(['provisioning.signer' => ['driver' => 'socket', 'socket' => '/nonexistent/signer.sock']]);

    $this->get('/up')->assertStatus(500);
});
