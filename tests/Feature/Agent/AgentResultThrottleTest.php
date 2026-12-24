<?php

use App\Models\Node;

test('a node posting many operation results still gets its heartbeat through', function () {
    $credential = Node::factory()->create()->completeEnrollment('1', '1.0.0');

    foreach (range(1, 130) as $ignored) {
        expect($this->withToken($credential)->postJson('/agent/v1/operation-results', [])->status())->not->toBe(429);
    }

    $this->withToken($credential)->postJson('/agent/v1/heartbeat', [])->assertStatus(422);
});
