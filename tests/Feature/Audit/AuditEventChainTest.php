<?php

use App\Models\AuditEvent;
use App\Models\Package;
use App\Models\User;
use Illuminate\Database\DeadlockException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

test('each new audit event chains to the previous one', function () {
    $first = AuditEvent::create([
        'auditable_type' => 'test',
        'auditable_id' => 1,
        'action' => 'test.first',
        'correlation_id' => (string) Str::uuid(),
    ]);

    $second = AuditEvent::create([
        'auditable_type' => 'test',
        'auditable_id' => 2,
        'action' => 'test.second',
        'correlation_id' => (string) Str::uuid(),
    ]);

    expect($first->previous_hash)->toBeNull()
        ->and($first->hash)->not->toBeNull()
        ->and($second->previous_hash)->toBe($first->hash)
        ->and($second->hash)->not->toBe($first->hash);
});

test('the chain verifies intact after normal creation', function () {
    AuditEvent::factory()->count(5)->create();

    $this->artisan('audit:verify-chain')
        ->assertExitCode(0)
        ->expectsOutputToContain('verified intact');
});

test('tampering with a row is detected by the chain verification command', function () {
    AuditEvent::factory()->count(3)->create();

    $middleRow = AuditEvent::query()->orderBy('id')->get()->get(1);

    DB::table('audit_events')->where('id', $middleRow->id)->update(['action' => 'tampered.action']);

    $this->artisan('audit:verify-chain')
        ->assertExitCode(1)
        ->expectsOutputToContain((string) $middleRow->id);
});

test('deleting a row is detected by the chain verification command', function () {
    AuditEvent::factory()->count(3)->create();

    $middleRow = AuditEvent::query()->orderBy('id')->get()->get(1);
    $lastRow = AuditEvent::query()->orderBy('id')->get()->last();

    DB::table('audit_events')->where('id', $middleRow->id)->delete();

    $this->artisan('audit:verify-chain')
        ->assertExitCode(1)
        ->expectsOutputToContain((string) $lastRow->id);
});

test('record names the actor, the audited record and the action', function () {
    $actor = User::factory()->create();
    $package = Package::factory()->create();

    $correlationId = (string) Str::uuid();

    $event = AuditEvent::record($package, 'package.updated', $actor, $correlationId, ['field' => 'name']);

    expect($event->actor_type)->toBe($actor->getMorphClass())
        ->and((int) $event->actor_id)->toBe($actor->id)
        ->and($event->auditable_type)->toBe($package->getMorphClass())
        ->and((int) $event->auditable_id)->toBe($package->id)
        ->and($event->action)->toBe('package.updated')
        ->and($event->correlation_id)->toBe($correlationId)
        ->and($event->metadata)->toBe(['field' => 'name']);
});

test('record without an actor or correlation id writes a system event with a fresh correlation id', function () {
    $event = AuditEvent::record(Package::factory()->create(), 'package.created', null);

    expect($event->actor_type)->toBeNull()
        ->and($event->actor_id)->toBeNull()
        ->and(Str::isUuid($event->correlation_id))->toBeTrue()
        ->and($event->metadata)->toBeNull();
});

test('a new event takes the chain head as its parent and becomes the head', function () {
    DB::table('audit_chain_head')->where('id', 1)->update(['hash' => str_repeat('a', 64)]);

    $event = AuditEvent::record(User::factory()->create(), 'user.tested', null);

    expect($event->previous_hash)->toBe(str_repeat('a', 64))
        ->and(DB::table('audit_chain_head')->where('id', 1)->value('hash'))->toBe($event->hash);
});

test('cutting events off the end of the log is detected', function () {
    $user = User::factory()->create();
    AuditEvent::record($user, 'user.first', null);
    $last = AuditEvent::record($user, 'user.second', null);

    DB::table('audit_events')->where('id', $last->id)->delete();

    $this->artisan('audit:verify-chain')->assertFailed();
});

test('retention removes old events and the rest still verifies', function () {
    $user = User::factory()->create();
    $this->travelTo(now()->subDays(731));
    $old = AuditEvent::record($user, 'user.old', null);
    $this->travelBack();
    $kept = AuditEvent::record($user, 'user.kept', null);

    $this->artisan('audit:prune')->assertSuccessful();

    expect(AuditEvent::query()->orderBy('id')->pluck('action')->all())->toBe(['user.kept', AuditEvent::PRUNED_ACTION])
        ->and(AuditEvent::query()->orderBy('id')->first()->id)->toBe($kept->id)
        ->and(DB::table('audit_chain_head')->where('id', 1)->value('anchor_hash'))->toBe($old->hash);

    $this->artisan('audit:verify-chain')->assertSuccessful();
});

test('an event from a web request carries the source address and browser, in the hash', function () {
    $user = User::factory()->create();

    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
        ->withHeader('User-Agent', 'TestBrowser/1.0')
        ->post(route('login.store'), ['email' => $user->email, 'password' => 'password']);

    $event = AuditEvent::query()->where('action', 'auth.login')->sole();

    expect($event->ip_address)->toBe('203.0.113.9')
        ->and($event->user_agent)->toBe('TestBrowser/1.0');

    DB::table('audit_events')->where('id', $event->id)->update(['ip_address' => '198.51.100.1']);

    $this->artisan('audit:verify-chain')->assertFailed();
});

test('an event written outside a request has no source address', function () {
    expect(AuditEvent::record(User::factory()->create(), 'user.tested', null)->ip_address)->toBeNull();
});

test('a second writer waits for the chain head while another holds it', function () {
    // A second, real connection holds the head row as a writer in the middle of its insert does.
    config(['database.connections.second_writer' => config('database.connections.'.config('database.default'))]);
    $other = DB::connection('second_writer');
    $other->beginTransaction();
    $other->table('audit_chain_head')->where('id', 1)->lockForUpdate()->value('hash');

    DB::statement('SET SESSION innodb_lock_wait_timeout = 1');

    try {
        expect(fn () => AuditEvent::create([
            'auditable_type' => 'test',
            'auditable_id' => 1,
            'action' => 'test.concurrent',
            'correlation_id' => (string) Str::uuid(),
        ]))->toThrow(DeadlockException::class, 'for update');
    } finally {
        $other->rollBack();
        DB::purge('second_writer');
        DB::statement('SET SESSION innodb_lock_wait_timeout = DEFAULT');
    }

    expect(AuditEvent::where('action', 'test.concurrent')->exists())->toBeFalse();
})->skip(fn (): bool => ! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true), 'Needs row locks between two connections.');

test('a database credential alone cannot rewrite, date back or cut off keyed events', function () {
    $user = User::factory()->create();
    $first = AuditEvent::record($user, 'user.first', null);
    $second = AuditEvent::record($user, 'user.second', null);
    AuditEvent::record($user, 'user.third', null);

    expect($first->chain_version)->toBe(AuditEvent::KEYED_CHAIN);

    // Rewritten and rehashed the way an unkeyed chain allowed: without the key it does not verify,
    // and turning it back into an unkeyed row after keyed ones is refused too.
    $forged = $second->replicate();
    $forged->action = 'user.forged';
    DB::table('audit_events')->where('id', $second->id)->update(['action' => 'user.forged', 'hash' => $forged->chainHash($first->hash, 'not-the-key')]);
    $this->artisan('audit:verify-chain')->assertFailed();
    $forged->chain_version = null;
    DB::table('audit_events')->where('id', $second->id)->update(['chain_version' => null, 'hash' => $forged->chainHash($first->hash)]);
    $this->artisan('audit:verify-chain')->assertFailed();
    DB::table('audit_events')->where('id', $second->id)->update(['action' => 'user.second', 'chain_version' => AuditEvent::KEYED_CHAIN, 'hash' => $second->hash]);
    $this->artisan('audit:verify-chain')->assertSuccessful();

    // Dated back past retention: the prune refuses instead of erasing it.
    DB::table('audit_events')->where('id', $second->id)->update(['created_at' => now()->subDays(731)]);
    $this->artisan('audit:prune')->assertFailed();
    expect(AuditEvent::query()->count())->toBe(3);
    DB::table('audit_events')->where('id', $second->id)->update(['created_at' => $second->created_at]);

    // The oldest removed and the anchor moved by hand: no prune named that anchor.
    DB::table('audit_events')->where('id', $first->id)->delete();
    DB::table('audit_chain_head')->where('id', 1)->update(['anchor_hash' => $first->hash]);
    $this->artisan('audit:verify-chain')->assertFailed();
});
