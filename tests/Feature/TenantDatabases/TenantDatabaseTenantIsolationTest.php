<?php

use App\Actions\TenantDatabases\DeleteTenantDatabase;
use App\Actions\TenantDatabases\RotateTenantDatabasePassword;
use App\Enums\DatabaseUserAccess;
use App\Models\Account;
use App\Models\Membership;
use App\Models\Node;
use App\Models\NodeCapability;
use App\Models\ProvisioningOperation;
use App\Models\TenantDatabase;
use App\Models\TenantDatabaseUser;
use Illuminate\Auth\Access\AuthorizationException;

test('a member of another account cannot rotate a foreign tenant database password', function () {
    $node = Node::factory()->create();
    NodeCapability::factory()->for($node)->create(['capability' => 'database.tenant.v1']);
    $tenantDatabase = TenantDatabase::factory()->for($node)->create();

    $otherAccount = Account::factory()->create();
    $stranger = Membership::factory()->for($otherAccount)->owner()->create()->user;

    app(RotateTenantDatabasePassword::class)->handle($stranger, $tenantDatabase);
})->throws(AuthorizationException::class);

test('a member of another account cannot delete a foreign tenant database', function () {
    $node = Node::factory()->create();
    NodeCapability::factory()->for($node)->create(['capability' => 'database.tenant.v1']);
    $tenantDatabase = TenantDatabase::factory()->for($node)->create();

    $otherAccount = Account::factory()->create();
    $stranger = Membership::factory()->for($otherAccount)->owner()->create()->user;

    app(DeleteTenantDatabase::class)->handle($stranger, $tenantDatabase);
})->throws(AuthorizationException::class);

test('a member of another account reaches no page or action of a foreign tenant database', function () {
    $node = Node::factory()->create();
    NodeCapability::factory()->for($node)->create(['capability' => 'database.tenant.v1']);
    $tenantDatabase = TenantDatabase::factory()->for($node)->create();
    $databaseUser = TenantDatabaseUser::factory()->for($tenantDatabase)->create();
    $stranger = Membership::factory()->owner()->create()->user;

    $this->actingAs($stranger);

    $this->get(route('tenant-databases.edit', $tenantDatabase))->assertForbidden();
    $this->delete(route('tenant-databases.destroy', $tenantDatabase))->assertForbidden();
    $this->post(route('tenant-databases.rotate-password', $tenantDatabase))->assertForbidden();
    $this->post(route('tenant-databases.suspend', $tenantDatabase))->assertForbidden();
    $this->post(route('tenant-databases.unsuspend', $tenantDatabase))->assertForbidden();
    $this->post(route('tenant-databases.users.store', $tenantDatabase), ['label' => 'reader', 'access' => DatabaseUserAccess::cases()[0]->value])->assertForbidden();
    $this->patch(route('tenant-databases.users.update', [$tenantDatabase, $databaseUser]), ['access' => DatabaseUserAccess::cases()[0]->value])->assertForbidden();
    $this->delete(route('tenant-databases.users.destroy', [$tenantDatabase, $databaseUser]))->assertForbidden();
    $this->post(route('tenant-databases.users.rotate-password', [$tenantDatabase, $databaseUser]))->assertForbidden();

    expect(ProvisioningOperation::count())->toBe(0)
        ->and($tenantDatabase->refresh()->suspended_at)->toBeNull()
        ->and(TenantDatabaseUser::count())->toBe(1);
});

test('a stranger adding a user to a foreign database is refused before any name is checked', function () {
    $tenantDatabase = TenantDatabase::factory()->create(['label' => 'shop']);
    TenantDatabaseUser::factory()->for($tenantDatabase)->create(['label' => 'reader']);
    TenantDatabase::factory()->for($tenantDatabase->account)->create(['label' => 'shop_backup']);
    $stranger = Membership::factory()->owner()->create()->user;

    foreach (['reader', 'backup', 'free'] as $label) {
        $this->actingAs($stranger)
            ->post(route('tenant-databases.users.store', $tenantDatabase), ['label' => $label, 'access' => DatabaseUserAccess::cases()[0]->value, 'remote_hosts' => ['192.0.2.10']])
            ->assertForbidden();
    }
});
