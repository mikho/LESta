<?php

use App\Models\CronJob;
use App\Models\MailAccount;
use App\Models\MailingList;
use App\Models\Membership;
use App\Rules\ValidCronField;
use App\Rules\ValidSshPublicKey;
use Illuminate\Support\Facades\Validator;

/**
 * The panel refuses what the node's capabilities would refuse, so the mistake is shown on the form
 * and not as a failed operation.
 */
function passesRule(mixed $value, mixed $rule): bool
{
    return Validator::make(['field' => $value], ['field' => [$rule]])->passes();
}

test('a cron field follows the grammar the node enforces', function (string $value, bool $valid) {
    expect(passesRule($value, new ValidCronField(0, 59)))->toBe($valid);
})->with([
    'every' => ['*', true],
    'a step' => ['*/15', true],
    'a list of numbers and ranges' => ['0,15,30-45', true],
    'a range with a step' => ['10-50/5', true],
    'above the range' => ['60', false],
    'a range the wrong way round' => ['30-10', false],
    'a step of zero' => ['*/0', false],
    'an empty item' => ['1,,2', false],
    'a name' => ['mon', false],
    'a second line' => ["5\n* * * * * root id", false],
    'a trailing line break' => ["5\n", false],
]);

test('a cron job with a field outside its range is refused on the form', function () {
    $owner = Membership::factory()->owner()->create()->user;

    $this->actingAs($owner)
        ->post(route('cron-jobs.store'), ['command' => "echo hello\necho more", 'hour' => '24', 'month' => '0', 'day_of_week' => '8'])
        ->assertSessionHasErrors(['command', 'hour', 'month', 'day_of_week']);
});

test('a cron command with a line break or a null byte is refused when it is added and when it is changed', function (string $command) {
    $membership = Membership::factory()->owner()->create();
    $cronJob = CronJob::factory()->for($membership->account)->create(['command' => 'echo original']);

    $this->actingAs($membership->user)->post(route('cron-jobs.store'), ['command' => $command])->assertSessionHasErrors('command');
    $this->actingAs($membership->user)->put(route('cron-jobs.update', $cronJob), ['command' => $command])->assertSessionHasErrors('command');

    expect($cronJob->refresh()->command)->toBe('echo original');
})->with([
    'a line feed' => "echo a\necho b",
    'a carriage return' => "echo a\recho b",
    'a null byte' => "echo a\0b",
]);

test('a forward or catch-all address cannot carry what an Exim redirect list reads as more than an address', function (string $value, bool $valid) {
    expect(passesRule($value, 'regex:'.MailAccount::FORWARD_PATTERN))->toBe($valid);
})->with([
    'an address' => ['Jane.Doe+news@example.com', true],
    'two addresses' => ['a@example.com,b@example.com', false],
    'an include' => [':include:/etc/passwd@example.com', false],
    'a pipe' => ['|/bin/sh@example.com', false],
    'a file' => ['/var/mail/x@example.com', false],
    'a trailing line break' => ["jane@example.com\n", false],
]);

test('a pattern ends at the end of the value, not before a trailing line break', function () {
    expect(passesRule("news\n", 'regex:'.MailingList::LOCAL_PART_PATTERN))->toBeFalse()
        ->and(passesRule('news', 'regex:'.MailingList::LOCAL_PART_PATTERN))->toBeTrue();
});

test('the comment of an SSH key is one printable line', function (string $comment, bool $valid) {
    // A real ssh-ed25519 line: the type and a 32-byte key, each with its length, in base64.
    $key = 'ssh-ed25519 '.base64_encode(pack('N', 11).'ssh-ed25519'.pack('N', 32).random_bytes(32));

    expect(passesRule($key.$comment, new ValidSshPublicKey))->toBe($valid);
})->with([
    'no comment' => ['', true],
    'a name' => [' jane@laptop', true],
    'a second key on a new line' => [" jane\nssh-ed25519 AAAA other", false],
    'too long' => [' '.str_repeat('a', 256), false],
]);

test('a node host name must be a host name', function (string $hostname, bool $valid) {
    $admin = Membership::factory()->providerAdmin()->create()->user;

    $response = $this->actingAs($admin)->post(route('nodes.store'), ['name' => 'node-a', 'hostname' => $hostname]);

    $valid ? $response->assertSessionHasNoErrors() : $response->assertSessionHasErrors('hostname');
})->with([
    'a name' => ['node-a.example.net', true],
    'an address' => ['10.0.0.50', true],
    'an option for ping' => ['-oProxyCommand=id', false],
    'a command' => ['node-a.example.net;id', false],
    'a space' => ['node a', false],
]);

test('a web domain accepts only a template the node has, and a bounded number of aliases', function () {
    $owner = Membership::factory()->owner()->create()->user;

    $this->actingAs($owner)
        ->post(route('domains.store'), ['domain' => 'example.com', 'web_template' => '../../etc/passwd', 'aliases' => array_map(fn (int $i): string => "a{$i}.example.com", range(1, 101))])
        ->assertSessionHasErrors(['web_template', 'aliases']);
});
