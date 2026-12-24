<?php

use App\Actions\Files\ObserveFiles;
use App\Actions\Files\ObserveWebLog;
use App\Enums\ProvisioningStatus;
use App\Http\Requests\Files\StoreFileRequest;
use App\Models\AccountNodeIdentity;
use App\Models\AuditEvent;
use App\Models\Membership;
use App\Models\Node;
use App\Models\ProvisioningOperation;
use App\Models\WebDomain;

test('an owner can dispatch an observe operation to list a path', function () {
    $node = Node::factory()->create();
    $webDomain = WebDomain::factory()->for($node)->create();
    AccountNodeIdentity::factory()->for($webDomain->account)->for($node)->create(['system_username' => 'lesta-t'.$webDomain->account_id]);
    $owner = Membership::factory()->for($webDomain->account)->owner()->create()->user;

    $response = $this->actingAs($owner)->postJson(route('domains.files.observe', $webDomain), ['path' => 'sub/dir']);

    $response->assertStatus(202)->assertJsonStructure(['operation_id']);

    $operation = ProvisioningOperation::find($response->json('operation_id'));

    expect($operation)->not->toBeNull()
        ->and($operation->capability)->toBe('files.manager.v1')
        ->and($operation->operation->value)->toBe('observe')
        ->and($operation->resource_id)->toBe($webDomain->uuid)
        ->and($operation->payload['path'])->toBe('sub/dir');
});

test('a non-owner member cannot open the file manager, list a path or read a file operation', function () {
    $node = Node::factory()->create();
    $webDomain = WebDomain::factory()->for($node)->create();
    AccountNodeIdentity::factory()->for($webDomain->account)->for($node)->create(['system_username' => 'lesta-t'.$webDomain->account_id]);
    $owner = Membership::factory()->for($webDomain->account)->owner()->create()->user;
    $member = Membership::factory()->for($webDomain->account)->member()->create()->user;
    $read = app(ObserveFiles::class)->handle($owner, $webDomain, 'wp-config.php');

    $this->actingAs($member)->get(route('domains.files.index', $webDomain))->assertForbidden();
    $this->actingAs($member)->postJson(route('domains.files.observe', $webDomain), ['path' => ''])->assertForbidden();
    $this->actingAs($member)->getJson(route('domains.files.operation-status', [$webDomain, $read]))->assertForbidden();
});

test('a non-owner member still reads a log operation', function () {
    $node = Node::factory()->create();
    $webDomain = WebDomain::factory()->for($node)->create();
    AccountNodeIdentity::factory()->for($webDomain->account)->for($node)->create(['system_username' => 'lesta-t'.$webDomain->account_id]);
    $member = Membership::factory()->for($webDomain->account)->member()->create()->user;
    $log = app(ObserveWebLog::class)->handle($member, $webDomain, ObserveWebLog::KINDS[0], 'tail');

    $this->actingAs($member)->getJson(route('domains.files.operation-status', [$webDomain, $log]))->assertOk();
});

test('someone outside the account reaches nothing in the file manager', function () {
    $node = Node::factory()->create();
    $webDomain = WebDomain::factory()->for($node)->create();
    $outsider = Membership::factory()->owner()->create()->user;

    $this->actingAs($outsider)->get(route('domains.files.index', $webDomain))->assertForbidden();
    $this->actingAs($outsider)->postJson(route('domains.files.observe', $webDomain), ['path' => ''])->assertForbidden();
    $this->actingAs($outsider)->postJson(route('domains.files.store', $webDomain), ['path' => 'a.txt', 'content_base64' => 'YQ=='])->assertForbidden();
});

test('an owner can create a new file, recording an audit event', function () {
    // Left on its way to the node: a finished upload no longer holds the file (ClearsFileManagerUpload).
    config(['provisioning.driver' => 'daemon']);
    $node = Node::factory()->create();
    $webDomain = WebDomain::factory()->for($node)->create();
    AccountNodeIdentity::factory()->for($webDomain->account)->for($node)->create(['system_username' => 'lesta-t'.$webDomain->account_id]);
    $owner = Membership::factory()->for($webDomain->account)->owner()->create()->user;

    $response = $this->actingAs($owner)->postJson(route('domains.files.store', $webDomain), [
        'path' => 'index.html',
        'content_base64' => base64_encode('<h1>hi</h1>'),
    ]);

    $response->assertStatus(202);

    $operation = ProvisioningOperation::find($response->json('operation_id'));

    expect($operation->operation->value)->toBe('create')
        ->and($operation->payload['path'])->toBe('index.html')
        ->and($operation->payload['content_base64'])->toBe(base64_encode('<h1>hi</h1>'))
        ->and(AuditEvent::where('action', 'web_domain.file_created')->where('auditable_id', $webDomain->id)->exists())->toBeTrue();
});

test('a non-owner member cannot create a file', function () {
    $node = Node::factory()->create();
    $webDomain = WebDomain::factory()->for($node)->create();
    AccountNodeIdentity::factory()->for($webDomain->account)->for($node)->create(['system_username' => 'lesta-t'.$webDomain->account_id]);
    $member = Membership::factory()->for($webDomain->account)->member()->create()->user;

    $this->actingAs($member)
        ->postJson(route('domains.files.store', $webDomain), ['path' => 'index.html'])
        ->assertForbidden();
});

test('an owner can rename a file via update', function () {
    $node = Node::factory()->create();
    $webDomain = WebDomain::factory()->for($node)->create();
    AccountNodeIdentity::factory()->for($webDomain->account)->for($node)->create(['system_username' => 'lesta-t'.$webDomain->account_id]);
    $owner = Membership::factory()->for($webDomain->account)->owner()->create()->user;

    $response = $this->actingAs($owner)->putJson(route('domains.files.update', $webDomain), [
        'path' => 'old.html',
        'new_path' => 'new.html',
    ]);

    $response->assertStatus(202);

    $operation = ProvisioningOperation::find($response->json('operation_id'));

    expect($operation->operation->value)->toBe('update')
        ->and($operation->payload['new_path'])->toBe('new.html');
});

test('update requires exactly one of new_path or content_base64', function () {
    $node = Node::factory()->create();
    $webDomain = WebDomain::factory()->for($node)->create();
    AccountNodeIdentity::factory()->for($webDomain->account)->for($node)->create(['system_username' => 'lesta-t'.$webDomain->account_id]);
    $owner = Membership::factory()->for($webDomain->account)->owner()->create()->user;

    $this->actingAs($owner)
        ->putJson(route('domains.files.update', $webDomain), ['path' => 'index.html'])
        ->assertInvalid(['new_path']);

    $this->actingAs($owner)
        ->putJson(route('domains.files.update', $webDomain), [
            'path' => 'index.html',
            'new_path' => 'other.html',
            'content_base64' => base64_encode('x'),
        ])
        ->assertInvalid(['new_path']);
});

test('an owner can delete a file', function () {
    $node = Node::factory()->create();
    $webDomain = WebDomain::factory()->for($node)->create();
    AccountNodeIdentity::factory()->for($webDomain->account)->for($node)->create(['system_username' => 'lesta-t'.$webDomain->account_id]);
    $owner = Membership::factory()->for($webDomain->account)->owner()->create()->user;

    $response = $this->actingAs($owner)->deleteJson(route('domains.files.destroy', $webDomain), [
        'path' => 'gone.html',
    ]);

    $response->assertStatus(202);

    $operation = ProvisioningOperation::find($response->json('operation_id'));

    expect($operation->operation->value)->toBe('delete')
        ->and($operation->payload['recursive'])->toBeFalse();
});

test('operationStatus reports the real operation outcome', function () {
    $node = Node::factory()->create();
    $webDomain = WebDomain::factory()->for($node)->create();
    AccountNodeIdentity::factory()->for($webDomain->account)->for($node)->create(['system_username' => 'lesta-t'.$webDomain->account_id]);
    $owner = Membership::factory()->for($webDomain->account)->owner()->create()->user;

    $operation = ProvisioningOperation::factory()->create([
        'provisionable_type' => $webDomain->getMorphClass(),
        'provisionable_id' => $webDomain->id,
        'node_id' => $node->id,
        'resource_id' => $webDomain->uuid,
        'capability' => 'files.manager.v1',
        'status' => ProvisioningStatus::Applied,
        'data' => ['type' => 'file', 'content_base64' => 'aGk='],
    ]);

    $this->actingAs($owner)
        ->getJson(route('domains.files.operation-status', [$webDomain, $operation]))
        ->assertOk()
        ->assertJson([
            'status' => 'applied',
            'data' => ['type' => 'file', 'content_base64' => 'aGk='],
        ]);
});

test('operationStatus 404s for an operation belonging to a different web domain', function () {
    $node = Node::factory()->create();
    $webDomain = WebDomain::factory()->for($node)->create();
    AccountNodeIdentity::factory()->for($webDomain->account)->for($node)->create(['system_username' => 'lesta-t'.$webDomain->account_id]);
    $otherDomain = WebDomain::factory()->for($node)->create();
    AccountNodeIdentity::factory()->for($otherDomain->account)->for($node)->create(['system_username' => 'lesta-t'.$otherDomain->account_id]);
    $owner = Membership::factory()->for($webDomain->account)->owner()->create()->user;

    $operation = ProvisioningOperation::factory()->create([
        'provisionable_type' => $otherDomain->getMorphClass(),
        'provisionable_id' => $otherDomain->id,
        'node_id' => $node->id,
        'resource_id' => $otherDomain->uuid,
        'capability' => 'files.manager.v1',
    ]);

    $this->actingAs($owner)
        ->getJson(route('domains.files.operation-status', [$webDomain, $operation]))
        ->assertNotFound();
});

test('an owner can upload a file well past the old 64 KB payload limit', function () {
    // Left on its way to the node: a finished upload no longer holds the file (ClearsFileManagerUpload).
    config(['provisioning.driver' => 'daemon']);
    $node = Node::factory()->create();
    $webDomain = WebDomain::factory()->for($node)->create();
    AccountNodeIdentity::factory()->for($webDomain->account)->for($node)->create(['system_username' => 'lesta-t'.$webDomain->account_id]);
    $owner = Membership::factory()->for($webDomain->account)->owner()->create()->user;

    $content = base64_encode(random_bytes(1024 * 1024));

    $response = $this->actingAs($owner)->postJson(route('domains.files.store', $webDomain), ['path' => 'big.bin', 'content_base64' => $content]);

    $response->assertStatus(202);

    expect(ProvisioningOperation::find($response->json('operation_id'))->payload['content_base64'])->toBe($content);
});

test('an upload over the size limit is refused with a clear message, not a server error', function () {
    $node = Node::factory()->create();
    $webDomain = WebDomain::factory()->for($node)->create();
    AccountNodeIdentity::factory()->for($webDomain->account)->for($node)->create(['system_username' => 'lesta-t'.$webDomain->account_id]);
    $owner = Membership::factory()->for($webDomain->account)->owner()->create()->user;

    $tooBig = str_repeat('A', StoreFileRequest::maxContentBase64Length() + 4);

    $this->actingAs($owner)
        ->postJson(route('domains.files.store', $webDomain), ['path' => 'huge.bin', 'content_base64' => $tooBig])
        ->assertStatus(422)
        ->assertJsonValidationErrors('content_base64')
        ->assertJsonPath('errors.content_base64.0', 'This file is larger than 4 MB, the most the file manager can upload.');

    expect(ProvisioningOperation::where('capability', 'files.manager.v1')->where('resource_id', $webDomain->uuid)->exists())->toBeFalse();
});

test('an outsider and a plain member cannot rename, overwrite or delete a file', function (string $who) {
    $node = Node::factory()->create();
    $webDomain = WebDomain::factory()->for($node)->create();
    AccountNodeIdentity::factory()->for($webDomain->account)->for($node)->create(['system_username' => 'lesta-t'.$webDomain->account_id]);
    $user = $who === 'member'
        ? Membership::factory()->for($webDomain->account)->member()->create()->user
        : Membership::factory()->owner()->create()->user;

    $this->actingAs($user)->putJson(route('domains.files.update', $webDomain), ['path' => 'old.html', 'new_path' => 'new.html'])->assertForbidden();
    $this->actingAs($user)->putJson(route('domains.files.update', $webDomain), ['path' => 'old.html', 'content_base64' => 'YQ=='])->assertForbidden();
    $this->actingAs($user)->deleteJson(route('domains.files.destroy', $webDomain), ['path' => 'old.html'])->assertForbidden();

    expect(ProvisioningOperation::where('capability', 'files.manager.v1')->count())->toBe(0);
})->with(['member', 'outsider']);

test('a path the node would refuse is refused on the form, and nothing is sent', function (string $path) {
    $node = Node::factory()->create();
    $webDomain = WebDomain::factory()->for($node)->create();
    AccountNodeIdentity::factory()->for($webDomain->account)->for($node)->create(['system_username' => 'lesta-t'.$webDomain->account_id]);
    $owner = Membership::factory()->for($webDomain->account)->owner()->create()->user;

    $this->actingAs($owner)->postJson(route('domains.files.observe', $webDomain), ['path' => $path])->assertJsonValidationErrors('path');
    $this->actingAs($owner)->postJson(route('domains.files.store', $webDomain), ['path' => $path, 'content_base64' => 'YQ=='])->assertJsonValidationErrors('path');
    $this->actingAs($owner)->putJson(route('domains.files.update', $webDomain), ['path' => $path, 'new_path' => 'ok.html'])->assertJsonValidationErrors('path');
    $this->actingAs($owner)->putJson(route('domains.files.update', $webDomain), ['path' => 'ok.html', 'new_path' => $path])->assertJsonValidationErrors('new_path');
    $this->actingAs($owner)->deleteJson(route('domains.files.destroy', $webDomain), ['path' => $path])->assertJsonValidationErrors('path');

    expect(ProvisioningOperation::where('capability', 'files.manager.v1')->count())->toBe(0);
})->with([
    'a parent folder' => '../other/index.php',
    'a parent folder inside' => 'a/../../b',
    'an absolute path' => '/etc/passwd',
    'a null byte' => "index.php\0.txt",
]);

test('an account that used up its file manager requests is refused, and another account is not', function () {
    $node = Node::factory()->create();
    $webDomain = WebDomain::factory()->for($node)->create();
    AccountNodeIdentity::factory()->for($webDomain->account)->for($node)->create(['system_username' => 'lesta-t'.$webDomain->account_id]);
    $owner = Membership::factory()->for($webDomain->account)->owner()->create()->user;
    $otherOwner = Membership::factory()->for($webDomain->account)->owner()->create()->user;
    $otherDomain = WebDomain::factory()->for($node)->create();
    AccountNodeIdentity::factory()->for($otherDomain->account)->for($node)->create(['system_username' => 'lesta-t'.$otherDomain->account_id]);
    $outsideOwner = Membership::factory()->for($otherDomain->account)->owner()->create()->user;

    foreach (range(1, 60) as $ignored) {
        $this->actingAs($owner)->postJson(route('domains.files.observe', $webDomain), ['path' => ''])->assertStatus(202);
    }

    // The account's budget is spent, whichever of its owners asks.
    $this->actingAs($otherOwner)->postJson(route('domains.files.observe', $webDomain), ['path' => ''])->assertTooManyRequests();
    $this->actingAs($otherOwner)->postJson(route('domains.logs.observe', $webDomain), ['kind' => ObserveWebLog::KINDS[0], 'mode' => 'tail'])->assertTooManyRequests();
    $this->actingAs($outsideOwner)->postJson(route('domains.files.observe', $otherDomain), ['path' => ''])->assertStatus(202);
});
