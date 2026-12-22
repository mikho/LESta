<?php

use App\Actions\Provisioning\SignsOperationsForNode;
use App\Enums\NodeEnrollmentStatus;
use App\Models\Account;
use App\Models\AccountNodeIdentity;
use App\Models\Membership;
use App\Models\Node;
use App\Models\NodeAdminGrant;
use App\Models\NodeCapability;
use App\Models\User;
use App\Models\WebDomain;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia as Assert;

function actingAsProviderAdmin(): User
{
    return Membership::factory()->providerAdmin()->create()->user;
}

test('a guest is redirected to login', function () {
    $this->get(route('nodes.index'))->assertRedirect(route('login'));
});

test('a regular tenant-account user is denied on every node route', function () {
    $account = Account::factory()->create();
    $owner = Membership::factory()->for($account)->owner()->create()->user;
    $node = Node::factory()->create();

    $this->actingAs($owner)->get(route('nodes.index'))->assertForbidden();
    $this->actingAs($owner)->get(route('nodes.create'))->assertForbidden();
    $this->actingAs($owner)->post(route('nodes.store'), ['name' => 'n', 'hostname' => 'h'])->assertForbidden();
    $this->actingAs($owner)->get(route('nodes.edit', $node))->assertForbidden();
    $this->actingAs($owner)->put(route('nodes.update', $node), ['name' => 'n', 'hostname' => 'h'])->assertForbidden();
    $this->actingAs($owner)->post(route('nodes.suspend', $node))->assertForbidden();
    $this->actingAs($owner)->post(route('nodes.unsuspend', $node))->assertForbidden();
    $this->actingAs($owner)->post(route('nodes.enable-scheduled-backups', $node))->assertForbidden();
    $this->actingAs($owner)->post(route('nodes.disable-scheduled-backups', $node))->assertForbidden();
    $this->actingAs($owner)->post(route('nodes.enrollment-token', $node))->assertForbidden();
    $this->actingAs($owner)->post(route('nodes.capabilities.store', $node), ['capability' => 'web.nginx.v1'])->assertForbidden();
    $this->actingAs($owner)->delete(route('nodes.destroy', $node))->assertForbidden();
});

test('a provider admin can list nodes', function () {
    $admin = actingAsProviderAdmin();
    Node::factory()->create(['name' => 'node-a']);

    $this->actingAs($admin)
        ->get(route('nodes.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('nodes/index')
            ->has('nodes.data', 1)
        );
});

test('a provider admin can create a node', function () {
    $admin = actingAsProviderAdmin();

    $this->actingAs($admin)
        ->post(route('nodes.store'), ['name' => 'node-a', 'hostname' => 'node-a.example.net'])
        ->assertRedirect();

    expect(Node::where('name', 'node-a')->where('hostname', 'node-a.example.net')->exists())->toBeTrue();
});

test('a provider admin can edit a node', function () {
    $admin = actingAsProviderAdmin();
    $node = Node::factory()->create();

    $this->actingAs($admin)
        ->put(route('nodes.update', $node), ['name' => 'renamed', 'hostname' => $node->hostname])
        ->assertRedirect(route('nodes.edit', $node->fresh()));

    expect($node->refresh()->name)->toBe('renamed');
});

test('a provider admin can set and clear a node\'s mail hostname', function () {
    $admin = actingAsProviderAdmin();
    $node = Node::factory()->create();

    $this->actingAs($admin)
        ->put(route('nodes.update', $node), ['name' => $node->name, 'hostname' => $node->hostname, 'mail_hostname' => 'mail.example.net'])
        ->assertRedirect(route('nodes.edit', $node));

    expect($node->refresh()->mail_hostname)->toBe('mail.example.net');

    $this->actingAs($admin)
        ->get(route('nodes.edit', $node))
        ->assertInertia(fn (Assert $page) => $page->where('node.mail_hostname', 'mail.example.net'));

    $this->actingAs($admin)
        ->put(route('nodes.update', $node), ['name' => $node->name, 'hostname' => $node->hostname, 'mail_hostname' => ''])
        ->assertRedirect(route('nodes.edit', $node));

    expect($node->refresh()->mail_hostname)->toBeNull();
});

test('a node\'s mail hostname must be a valid hostname', function () {
    $admin = actingAsProviderAdmin();
    $node = Node::factory()->create();

    $this->actingAs($admin)
        ->put(route('nodes.update', $node), ['name' => $node->name, 'hostname' => $node->hostname, 'mail_hostname' => 'not a hostname'])
        ->assertSessionHasErrors('mail_hostname');

    expect($node->refresh()->mail_hostname)->toBeNull();
});

test('a provider admin can grant and revoke node admin access from the edit page', function () {
    $admin = actingAsProviderAdmin();
    $node = Node::factory()->create();
    $grantee = User::factory()->create();

    $this->actingAs($admin)
        ->from(route('nodes.edit', $node))
        ->post(route('nodes.admin-grants.store', $node), ['email' => $grantee->email])
        ->assertRedirect(route('nodes.edit', $node));

    $grant = NodeAdminGrant::where('user_id', $grantee->id)->where('node_id', $node->id)->firstOrFail();

    $this->actingAs($admin)
        ->get(route('nodes.edit', $node))
        ->assertInertia(fn (Assert $page) => $page
            ->component('nodes/edit')
            ->where('canManageAdminGrants', true)
            ->has('node.admin_grants', 1)
            ->where('node.admin_grants.0.user_email', $grantee->email)
        );

    $this->actingAs($admin)
        ->from(route('nodes.edit', $node))
        ->delete(route('nodes.admin-grants.destroy', [$node, $grant]))
        ->assertRedirect(route('nodes.edit', $node));

    expect(NodeAdminGrant::find($grant->id))->toBeNull();
});

test('a delegated node admin can reach the edit page for their own node, but cannot manage grants there', function () {
    $node = Node::factory()->create();
    $delegatedAdmin = User::factory()->create();
    NodeAdminGrant::factory()->for($delegatedAdmin)->for($node)->create();
    $delegatedAdmin->refresh(); // the grant started the two-factor grace period
    $otherDelegate = NodeAdminGrant::factory()->for($node)->create()->user;
    AccountNodeIdentity::factory()->for(Account::factory()->create(['name' => 'Private Customer AB']))->for($node)->create();

    $response = $this->actingAs($delegatedAdmin)
        ->get(route('nodes.edit', $node))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('nodes/edit')
            ->where('canManageAdminGrants', false)
            ->where('node.admin_grants', [])
            ->has('node.orphaned_identities', 1)
            ->where('node.orphaned_identities.0.account_name', null)
        );

    expect($response->getContent())->not->toContain($otherDelegate->email)->not->toContain('Private Customer AB');
});

test('a delegated node admin sees only their own granted node on the index, never the full fleet', function () {
    $node = Node::factory()->create(['name' => 'own-node']);
    Node::factory()->create(['name' => 'other-node']);
    $delegatedAdmin = User::factory()->create();
    NodeAdminGrant::factory()->for($delegatedAdmin)->for($node)->create();
    $delegatedAdmin->refresh(); // the grant started the two-factor grace period

    $this->actingAs($delegatedAdmin)
        ->get(route('nodes.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('nodes/index')
            ->has('nodes.data', 1)
            ->where('nodes.data.0.name', 'own-node')
        );
});

test('a delegated node admin searching the index still sees only their own node', function () {
    $node = Node::factory()->create(['name' => 'own-node']);
    Node::factory()->create(['name' => 'other-node', 'hostname' => 'node-two.example.com']);
    $delegatedAdmin = User::factory()->create();
    NodeAdminGrant::factory()->for($delegatedAdmin)->for($node)->create();
    $delegatedAdmin->refresh(); // the grant started the two-factor grace period

    $this->actingAs($delegatedAdmin)
        ->get(route('nodes.index', ['search' => 'node']))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->has('nodes.data', 1)
            ->where('nodes.data.0.name', 'own-node')
        );
});

test('a provider admin can suspend and unsuspend a node', function () {
    $admin = actingAsProviderAdmin();
    $node = Node::factory()->create();

    $this->actingAs($admin)
        ->from(route('nodes.edit', $node))
        ->post(route('nodes.suspend', $node))
        ->assertRedirect(route('nodes.edit', $node));

    expect($node->refresh()->isSuspended())->toBeTrue();

    $this->actingAs($admin)
        ->from(route('nodes.edit', $node))
        ->post(route('nodes.unsuspend', $node))
        ->assertRedirect(route('nodes.edit', $node));

    expect($node->refresh()->isSuspended())->toBeFalse();
});

test('a provider admin can enable and disable scheduled backups for a node', function () {
    $admin = actingAsProviderAdmin();
    $node = Node::factory()->create();

    expect($node->refresh()->backups_scheduled)->toBeFalse();

    $this->actingAs($admin)
        ->from(route('nodes.edit', $node))
        ->post(route('nodes.enable-scheduled-backups', $node))
        ->assertRedirect(route('nodes.edit', $node));

    expect($node->refresh()->backups_scheduled)->toBeTrue();

    $this->actingAs($admin)
        ->from(route('nodes.edit', $node))
        ->post(route('nodes.disable-scheduled-backups', $node))
        ->assertRedirect(route('nodes.edit', $node));

    expect($node->refresh()->backups_scheduled)->toBeFalse();
});

test('issuing an enrollment token returns a token once and the node becomes pending with a fresh hash', function () {
    $admin = actingAsProviderAdmin();
    $node = Node::factory()->create();

    $this->actingAs($admin)
        ->post(route('nodes.enrollment-token', $node))
        ->assertRedirect();

    expect($node->refresh()->enrollment_status)->toBe(NodeEnrollmentStatus::Pending)
        ->and($node->enrollment_token_hash)->not->toBeNull();

    $firstHash = $node->enrollment_token_hash;

    $this->actingAs($admin)->post(route('nodes.enrollment-token', $node));

    expect($node->refresh()->enrollment_token_hash)->not->toBe($firstHash);
});

test('adding a capability creates a node capability row', function () {
    $admin = actingAsProviderAdmin();
    $node = Node::factory()->create();

    $this->actingAs($admin)
        ->post(route('nodes.capabilities.store', $node), ['capability' => 'web.nginx.v1'])
        ->assertRedirect(route('nodes.edit', $node));

    expect(NodeCapability::where('node_id', $node->id)->where('capability', 'web.nginx.v1')->exists())->toBeTrue();
});

test('posting a duplicate capability is rejected with a validation error, not a 500', function () {
    $admin = actingAsProviderAdmin();
    $node = Node::factory()->create();
    NodeCapability::factory()->for($node)->create(['capability' => 'web.nginx.v1']);

    $this->actingAs($admin)
        ->post(route('nodes.capabilities.store', $node), ['capability' => 'web.nginx.v1'])
        ->assertSessionHasErrors('capability');

    expect(NodeCapability::where('node_id', $node->id)->where('capability', 'web.nginx.v1')->count())->toBe(1);
});

test('posting an unrecognized capability is rejected with a validation error', function () {
    $admin = actingAsProviderAdmin();
    $node = Node::factory()->create();

    $this->actingAs($admin)
        ->post(route('nodes.capabilities.store', $node), ['capability' => 'not.a.real.capability'])
        ->assertSessionHasErrors('capability');
});

test('a provider admin can suspend and unsuspend a node capability', function () {
    $admin = actingAsProviderAdmin();
    $node = Node::factory()->create();
    $capability = NodeCapability::factory()->for($node)->create();

    $this->actingAs($admin)
        ->post(route('nodes.capabilities.suspend', [$node, $capability]))
        ->assertRedirect(route('nodes.edit', $node));

    expect($capability->refresh()->isSuspended())->toBeTrue();

    $this->actingAs($admin)
        ->post(route('nodes.capabilities.unsuspend', [$node, $capability]))
        ->assertRedirect(route('nodes.edit', $node));

    expect($capability->refresh()->isSuspended())->toBeFalse();
});

test('a reachable node reports its real capability statuses, not unknown', function () {
    $admin = actingAsProviderAdmin();
    $node = Node::factory()->create(['last_seen_at' => now()]);
    $running = NodeCapability::factory()->for($node)->running()->create(['capability' => 'web.nginx.v1']);
    $notInstalled = NodeCapability::factory()->for($node)->create(['capability' => 'dns.bind9.v1']);
    $suspended = NodeCapability::factory()->for($node)->running()->suspended()->create(['capability' => 'web.apache.v1']);
    $metrics = NodeCapability::factory()->for($node)->create(['capability' => 'metrics.usage.v1']);

    $props = $this->actingAs($admin)->get(route('nodes.edit', $node))->viewData('page')['props'];
    $capabilities = collect($props['node']['capabilities'])->keyBy('id');

    expect($props['node']['agent_reachable'])->toBeTrue()
        ->and($capabilities[$running->id]['status'])->toBe('running')
        ->and($capabilities[$running->id]['display_status'])->toBe('running')
        ->and($capabilities[$notInstalled->id]['display_status'])->toBe('not_installed')
        ->and($capabilities[$suspended->id]['display_status'])->toBe('suspended')
        ->and($capabilities[$metrics->id]['supports_status_tracking'])->toBeFalse();
});

test('an unreachable node collapses every non-suspended capability status to unknown', function () {
    $admin = actingAsProviderAdmin();
    $node = Node::factory()->create(['last_seen_at' => now()->subMinutes(10)]);
    $running = NodeCapability::factory()->for($node)->running()->create(['capability' => 'web.nginx.v1']);
    $suspended = NodeCapability::factory()->for($node)->running()->suspended()->create(['capability' => 'web.apache.v1']);

    $props = $this->actingAs($admin)->get(route('nodes.edit', $node))->viewData('page')['props'];
    $capabilities = collect($props['node']['capabilities'])->keyBy('id');

    expect($props['node']['agent_reachable'])->toBeFalse()
        ->and($capabilities[$running->id]['display_status'])->toBe('unknown')
        ->and($capabilities[$suspended->id]['display_status'])->toBe('suspended');
});

test('a node that has never checked in is not agent-reachable', function () {
    $admin = actingAsProviderAdmin();
    $node = Node::factory()->create(['last_seen_at' => null]);

    $this->actingAs($admin)
        ->get(route('nodes.edit', $node))
        ->assertInertia(fn (Assert $page) => $page
            ->component('nodes/edit')
            ->where('node.agent_reachable', false)
        );
});

test('deleting a node with a dependent web domain fails validation and leaves the node intact', function () {
    $admin = actingAsProviderAdmin();
    $node = Node::factory()->create();
    WebDomain::factory()->for($node)->create();

    $this->actingAs($admin)
        ->delete(route('nodes.destroy', $node))
        ->assertSessionHasErrors('node');

    expect(Node::find($node->id))->not->toBeNull();
});

test('deleting a node with zero dependents succeeds and its node capabilities are gone too', function () {
    $admin = actingAsProviderAdmin();
    $node = Node::factory()->create();
    NodeCapability::factory()->for($node)->create();
    $id = $node->id;

    $this->actingAs($admin)
        ->delete(route('nodes.destroy', $node))
        ->assertRedirect(route('nodes.index'));

    expect(Node::find($id))->toBeNull()
        ->and(NodeCapability::where('node_id', $id)->count())->toBe(0);
});

test('the edit page shows the disks and packages the node last reported', function () {
    $node = Node::factory()->create([
        'filesystems' => [['mount_point' => '/', 'total_bytes' => 1000, 'free_bytes' => 50, 'available_bytes' => 0]],
        'packages' => [['name' => 'nginx', 'version' => '1.24.0-2ubuntu7']],
        'inventory_reported_at' => now(),
    ]);
    $delegatedAdmin = User::factory()->create();
    NodeAdminGrant::factory()->for($delegatedAdmin)->for($node)->create();
    $delegatedAdmin->refresh(); // the grant started the two-factor grace period

    $this->actingAs($delegatedAdmin)
        ->get(route('nodes.edit', $node))
        ->assertInertia(fn (Assert $page) => $page
            ->component('nodes/edit')
            ->where('node.filesystems.0.mount_point', '/')
            ->where('node.packages.0.version', '1.24.0-2ubuntu7')
            ->whereType('node.inventory_reported_at', 'string')
        );
});

test('the edit page says when the operation signer does not answer', function () {
    $node = Node::factory()->create();
    $delegatedAdmin = User::factory()->create();
    NodeAdminGrant::factory()->for($delegatedAdmin)->for($node)->create();
    $delegatedAdmin->refresh(); // the grant started the two-factor grace period

    $this->actingAs($delegatedAdmin)
        ->get(route('nodes.edit', $node))
        ->assertInertia(fn (Assert $page) => $page->where('signerUnreachableSince', null));

    Cache::put(SignsOperationsForNode::UNREACHABLE_CACHE_KEY, now()->toIso8601String(), now()->addMinutes(10));

    $this->actingAs($delegatedAdmin)
        ->get(route('nodes.edit', $node))
        ->assertInertia(fn (Assert $page) => $page->whereType('signerUnreachableSince', 'string'));
});

test('a delegated node admin cannot issue an enrollment token, change the hostname or lift a suspension', function () {
    $node = Node::factory()->create(['hostname' => 'node.example.com', 'suspended_at' => now()]);
    $delegatedAdmin = User::factory()->create();
    NodeAdminGrant::factory()->for($delegatedAdmin)->for($node)->create();
    $delegatedAdmin->refresh(); // the grant started the two-factor grace period

    $this->actingAs($delegatedAdmin)->post(route('nodes.enrollment-token', $node))->assertForbidden();
    $this->actingAs($delegatedAdmin)->post(route('nodes.unsuspend', $node))->assertForbidden();
    $this->actingAs($delegatedAdmin)
        ->put(route('nodes.update', $node), ['name' => $node->name, 'hostname' => 'mine.example.com'])
        ->assertForbidden();

    // The rest of the node stays theirs to edit.
    $this->actingAs($delegatedAdmin)
        ->put(route('nodes.update', $node), ['name' => 'renamed', 'hostname' => 'node.example.com'])
        ->assertSessionHasNoErrors();

    $this->actingAs($delegatedAdmin)
        ->get(route('nodes.edit', $node))
        ->assertInertia(fn (Assert $page) => $page->where('can', ['enroll' => false, 'changeHostname' => false, 'unsuspend' => false]));

    expect($node->refresh()->hostname)->toBe('node.example.com')
        ->and($node->name)->toBe('renamed')
        ->and($node->suspended_at)->not->toBeNull()
        ->and($node->enrollment_token_hash)->toBeNull();
});
