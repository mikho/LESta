<?php

use App\Actions\Nodes\UpdateNode;
use App\Models\Account;
use App\Models\AuditEvent;
use App\Models\Membership;
use App\Models\Node;
use App\Models\NodeAdminGrant;
use Illuminate\Auth\Access\AuthorizationException;

test('a provider admin can update a node with an audit event', function () {
    $admin = Membership::factory()->providerAdmin()->create()->user;
    $node = Node::factory()->create();

    app(UpdateNode::class)->handle($admin, $node, ['name' => 'renamed', 'hostname' => 'renamed.example.net']);

    expect($node->refresh()->name)->toBe('renamed')
        ->and($node->hostname)->toBe('renamed.example.net')
        ->and(AuditEvent::where('action', 'node.updated')->where('auditable_id', $node->id)->exists())->toBeTrue();
});

test('a non-admin cannot update a node', function () {
    $account = Account::factory()->create();
    $owner = Membership::factory()->for($account)->owner()->create()->user;
    $node = Node::factory()->create();

    app(UpdateNode::class)->handle($owner, $node, ['name' => 'renamed', 'hostname' => 'renamed.example.net']);
})->throws(AuthorizationException::class);

test('a delegated node admin cannot change the node\'s mail host name, which is reserved platform-wide', function () {
    $node = Node::factory()->create(['mail_hostname' => 'mail.example.net']);
    $delegatedAdmin = NodeAdminGrant::factory()->for($node)->create()->user;

    expect(fn () => app(UpdateNode::class)->handle($delegatedAdmin, $node, ['name' => $node->name, 'hostname' => $node->hostname, 'mail_hostname' => 'victim-shop.example']))
        ->toThrow(AuthorizationException::class);

    app(UpdateNode::class)->handle($delegatedAdmin, $node, ['name' => 'renamed', 'hostname' => $node->hostname, 'mail_hostname' => 'mail.example.net']);

    expect($node->refresh()->mail_hostname)->toBe('mail.example.net')
        ->and($node->name)->toBe('renamed');
});
