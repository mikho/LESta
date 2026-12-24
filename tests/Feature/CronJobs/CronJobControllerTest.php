<?php

use App\Models\Account;
use App\Models\CronJob;
use App\Models\Membership;
use App\Models\Node;
use App\Models\NodeCapability;
use App\Models\Package;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

function actingAsOwnerWithCronCapableAccount(): array
{
    $package = Package::factory()->withLimit('cron_jobs', 5)->create();
    $account = Account::factory()->for($package)->create();
    $owner = Membership::factory()->for($account)->owner()->create()->user;
    $node = Node::factory()->create();
    NodeCapability::factory()->for($node)->create(['capability' => 'scheduler.account-cron.v1']);

    return [$account, $owner, $node];
}

test('the index page lists the account cron jobs', function () {
    [$account, $owner] = actingAsOwnerWithCronCapableAccount();
    CronJob::factory()->for($account)->create(['command' => 'echo hello']);

    $this->actingAs($owner)
        ->get(route('cron-jobs.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('cron-jobs/index')
            ->has('cronJobs.data', 1)
        );
});

test('a guest is redirected to login', function () {
    $this->get(route('cron-jobs.index'))->assertRedirect(route('login'));
});

test('a user with no account membership sees the index with no data instead of a 404', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('cron-jobs.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('cron-jobs/index')
            ->where('cronJobs', null)
        );
});

test('a user with no account membership is redirected away from the create page, not 404d', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get(route('cron-jobs.create'))
        ->assertRedirect(route('cron-jobs.index'));
});

test('storing a cron job redirects to the index with a flash message', function () {
    [$account, $owner] = actingAsOwnerWithCronCapableAccount();

    $response = $this->actingAs($owner)
        ->post(route('cron-jobs.store'), ['command' => 'echo hello']);

    $cronJob = CronJob::where('account_id', $account->id)->where('command', 'echo hello')->firstOrFail();

    $response->assertRedirect(route('cron-jobs.index'));
    expect($cronJob)->not->toBeNull();
});

test('storing a cron job over quota returns a validation error instead of a 500', function () {
    $package = Package::factory()->create();
    $account = Account::factory()->for($package)->create();
    $owner = Membership::factory()->for($account)->owner()->create()->user;
    $node = Node::factory()->create();
    NodeCapability::factory()->for($node)->create(['capability' => 'scheduler.account-cron.v1']);

    $this->actingAs($owner)
        ->post(route('cron-jobs.store'), ['command' => 'echo hello'])
        ->assertSessionHasErrors('command');
});

test('storing a cron job with no capable node available returns a validation error instead of a 500', function () {
    $package = Package::factory()->withLimit('cron_jobs', 5)->create();
    $account = Account::factory()->for($package)->create();
    $owner = Membership::factory()->for($account)->owner()->create()->user;

    $this->actingAs($owner)
        ->post(route('cron-jobs.store'), ['command' => 'echo hello'])
        ->assertSessionHasErrors('command');
});

test('a non-owner member is forbidden from the create page', function () {
    $package = Package::factory()->withLimit('cron_jobs', 5)->create();
    $account = Account::factory()->for($package)->create();
    $member = Membership::factory()->for($account)->member()->create()->user;

    $this->actingAs($member)->get(route('cron-jobs.create'))->assertForbidden();
});

test('updating a cron job redirects back to the edit page', function () {
    [$account, $owner, $node] = actingAsOwnerWithCronCapableAccount();
    $cronJob = CronJob::factory()->for($account)->for($node)->create();

    $this->actingAs($owner)
        ->put(route('cron-jobs.update', $cronJob), ['command' => 'echo updated'])
        ->assertRedirect(route('cron-jobs.edit', $cronJob));

    expect($cronJob->refresh()->command)->toBe('echo updated');
});

test('suspending a cron job redirects back', function () {
    [$account, $owner, $node] = actingAsOwnerWithCronCapableAccount();
    $cronJob = CronJob::factory()->for($account)->for($node)->create();

    $this->actingAs($owner)
        ->from(route('cron-jobs.index'))
        ->post(route('cron-jobs.suspend', $cronJob))
        ->assertRedirect(route('cron-jobs.index'));

    expect($cronJob->refresh()->isSuspended())->toBeTrue();
});

test('unsuspending a cron job redirects back', function () {
    [$account, $owner, $node] = actingAsOwnerWithCronCapableAccount();
    $cronJob = CronJob::factory()->for($account)->for($node)->suspended()->create();

    $this->actingAs($owner)
        ->from(route('cron-jobs.index'))
        ->post(route('cron-jobs.unsuspend', $cronJob))
        ->assertRedirect(route('cron-jobs.index'));

    expect($cronJob->refresh()->isSuspended())->toBeFalse();
});

test('destroying a cron job redirects to the index', function () {
    [$account, $owner, $node] = actingAsOwnerWithCronCapableAccount();
    $cronJob = CronJob::factory()->for($account)->for($node)->create();

    $this->actingAs($owner)
        ->delete(route('cron-jobs.destroy', $cronJob))
        ->assertRedirect(route('cron-jobs.index'));

    expect(CronJob::find($cronJob->id))->toBeNull();
});

test('an outsider and a plain member can change nothing about a cron job', function (string $who) {
    [$account] = actingAsOwnerWithCronCapableAccount();
    $cronJob = CronJob::factory()->for($account)->create(['command' => 'echo original']);
    $user = $who === 'member'
        ? Membership::factory()->for($account)->member()->create()->user
        : Membership::factory()->owner()->create()->user;

    $this->actingAs($user)->get(route('cron-jobs.edit', $cronJob))->assertForbidden();
    $this->actingAs($user)->put(route('cron-jobs.update', $cronJob), ['command' => 'echo taken-over'])->assertForbidden();
    $this->actingAs($user)->post(route('cron-jobs.suspend', $cronJob))->assertForbidden();
    $this->actingAs($user)->delete(route('cron-jobs.destroy', $cronJob))->assertForbidden();

    expect($cronJob->refresh()->command)->toBe('echo original')
        ->and($cronJob->suspended_at)->toBeNull();
})->with(['member', 'outsider']);

test('tenant text cannot open an HTML comment inside the page data', function () {
    [$account, $owner] = actingAsOwnerWithCronCapableAccount();
    CronJob::factory()->for($account)->create(['command' => 'echo "<!--<script>" && true']);

    $this->actingAs($owner)
        ->get(route('cron-jobs.index'))
        ->assertOk()
        ->assertDontSee('<!--<script>', false)
        ->assertInertia(fn (Assert $page) => $page->where('cronJobs.data.0.command', 'echo "<!--<script>" && true'));
});

test('staff who see every customer\'s cron jobs see each command as its program alone (scan F13)', function () {
    CronJob::factory()->create(['command' => 'curl -s https://api.example.com/hook?token=s3cret-token']);
    $staff = Membership::factory()->providerAdmin()->create()->user;

    $response = $this->actingAs($staff)->get(route('cron-jobs.index'))->assertOk();

    expect($response->getContent())->not->toContain('s3cret-token');
    $response->assertInertia(fn (Assert $page) => $page
        ->where('customers.groups.0.rows.0.item.command', 'curl … (arguments hidden)')
        ->etc());
});
