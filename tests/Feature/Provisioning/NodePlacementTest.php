<?php

use App\Actions\Provisioning\CompletesProvisioningOperation;
use App\Actions\Provisioning\ResolvesMailCapableNode;
use App\Contracts\OperationCompletionHandler;
use App\Exceptions\NoMailCapableNodeAvailableException;
use App\Models\Node;
use App\Models\NodeCapability;

function mailNode(?DateTimeInterface $lastSeenAt): Node
{
    $node = Node::factory()->create(['last_seen_at' => $lastSeenAt]);
    NodeCapability::factory()->for($node)->create(['capability' => 'mail.smtp-imap.v1']);

    return $node;
}

test('with real nodes a new resource goes to a node that is heard from', function () {
    config(['provisioning.driver' => 'daemon']);
    mailNode(now()->subHour());
    mailNode(null);
    $alive = mailNode(now()->subSeconds(30));

    expect(app(ResolvesMailCapableNode::class)->resolve()[0]->is($alive))->toBeTrue();
});

test('with real nodes and none heard from, nothing is placed', function () {
    config(['provisioning.driver' => 'daemon']);
    mailNode(now()->subHour());

    app(ResolvesMailCapableNode::class)->resolve();
})->throws(NoMailCapableNodeAvailableException::class);

test('the fake provisioner places without a heartbeat', function () {
    config(['provisioning.driver' => 'fake']);
    $node = mailNode(null);

    expect(app(ResolvesMailCapableNode::class)->resolve()[0]->is($node))->toBeTrue();
});

test('every completion handler implements the handler contract', function () {
    foreach (CompletesProvisioningOperation::HANDLERS as $handler) {
        expect(is_subclass_of($handler, OperationCompletionHandler::class))->toBeTrue($handler);
    }
});
