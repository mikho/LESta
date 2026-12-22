<?php

namespace App\Models;

use App\Concerns\Suspendable;
use App\Contracts\ProviderAdminManaged;
use App\Enums\NodeCapabilityStatus;
use App\Enums\NodeCapabilityType;
use App\Enums\NodeEnrollmentStatus;
use App\Enums\PhpVersion;
use App\Enums\SuspensionSource;
use Database\Factories\NodeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * @property int $id
 * @property string $uuid
 * @property string $name
 * @property string $hostname
 * @property string|null $mail_hostname
 * @property bool $backups_scheduled
 * @property bool $ssh_open whether the node's ssh port is open, as the node last reported (node.ssh-access.v1)
 * @property string|null $enrollment_token_hash
 * @property Carbon|null $enrollment_token_expires_at
 * @property string|null $node_credential_hash
 * @property NodeEnrollmentStatus $enrollment_status
 * @property string|null $protocol_version
 * @property string|null $agent_version
 * @property Carbon|null $last_seen_at
 * @property Carbon|null $suspended_at
 * @property SuspensionSource|null $suspension_source
 * @property list<array{name: string, state: string}>|null $service_states
 * @property array<string, int|float>|null $resources
 * @property list<string>|null $php_versions
 * @property list<array{mount_point: string, total_bytes: int, free_bytes: int, available_bytes: int}>|null $filesystems
 * @property list<array{name: string, version: string}>|null $packages
 * @property Carbon|null $inventory_reported_at when filesystems and packages were last reported
 * @property string|null $result_public_key the hex public key the node's appliers sign every result with
 * @property bool|null $ping_ok
 * @property float|null $ping_ms
 * @property Carbon|null $pinged_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['uuid', 'name', 'hostname', 'mail_hostname'])]
#[Hidden(['node_credential_hash', 'enrollment_token_hash'])]
class Node extends Model implements ProviderAdminManaged
{
    /** @use HasFactory<NodeFactory> */
    use HasFactory, Suspendable;

    /**
     * 2x the 60-second heartbeat interval every node's daemon-config.json currently uses
     * (AgentHeartbeatController::store always responds with a hardcoded next_heartbeat_seconds:
     * 60 -- nothing today negotiates or persists a different interval per node). Missing exactly
     * one heartbeat at that interval should not yet flip a healthy node to unreachable, but
     * missing two clearly should. If next_heartbeat_seconds ever becomes genuinely dynamic per
     * node, this constant must move to a per-node computed value instead of staying fixed.
     */
    public const AGENT_UNREACHABLE_AFTER_SECONDS = 120;

    /**
     * Whether this node's agent has heartbeat-confirmed itself recently enough to trust its own
     * and its capabilities' last-known state. A node that has never checked in at all
     * (last_seen_at null) is never considered reachable.
     */
    public function isAgentReachable(): bool
    {
        return $this->last_seen_at !== null
            && now()->diffInSeconds($this->last_seen_at, true) <= self::AGENT_UNREACHABLE_AFTER_SECONDS;
    }

    /**
     * Route model binding resolves by uuid, not the internal auto-increment id, matching every
     * other admin-managed resource's own route key convention (DnsZone, CronJob, WebDomain,
     * TenantDatabase).
     */
    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'suspended_at' => 'datetime',
            'suspension_source' => SuspensionSource::class,
            'enrollment_token_expires_at' => 'datetime',
            'enrollment_status' => NodeEnrollmentStatus::class,
            'last_seen_at' => 'datetime',
            'service_states' => 'array',
            'resources' => 'array',
            'php_versions' => 'array',
            'filesystems' => 'array',
            'packages' => 'array',
            'inventory_reported_at' => 'datetime',
            'ping_ok' => 'boolean',
            'ping_ms' => 'float',
            'pinged_at' => 'datetime',
            'backups_scheduled' => 'boolean',
            'ssh_open' => 'boolean',
        ];
    }

    /**
     * Issue a fresh, one-time enrollment token for this node, valid for lifetimes.enrollment_token_minutes (30 by default). The raw
     * token is returned once and never stored; only its sha256 hash is persisted, matching
     * node_credential_hash's own hashing convention below.
     *
     * Also revokes this node's own current long-lived credential outright (node_credential_hash
     * is cleared, not just left to go stale behind enrollment_status changing): the node cannot
     * authenticate again until it completes enrollment with the new token, minting a genuinely
     * new credential via completeEnrollment() below. This is the real rotation/revocation path
     * for a suspected-compromised credential on an already-enrolled node -- see Actions\Nodes\
     * IssueNodeEnrollmentToken, which records a distinct audit action for this exact case
     * (revoking a live credential) versus a node's first-ever enrollment, even though both call
     * this same method. The resulting status is Revoked rather than Pending specifically when a
     * real credential is being cut off here, not "pending its first enrollment" -- both statuses
     * equally block AuthenticateNodeCredential (it requires exactly Enrolled), so this only ever
     * affects what an operator sees, never enforcement.
     */
    public function issueEnrollmentToken(): string
    {
        $token = bin2hex(random_bytes(40));

        $this->forceFill([
            'enrollment_token_hash' => hash('sha256', $token),
            'enrollment_token_expires_at' => now()->addMinutes(config('lifetimes.enrollment_token_minutes')),
            'enrollment_status' => $this->enrollment_status === NodeEnrollmentStatus::Enrolled
                ? NodeEnrollmentStatus::Revoked
                : NodeEnrollmentStatus::Pending,
            'node_credential_hash' => null,
        ])->save();

        return $token;
    }

    /**
     * Complete enrollment: mint a fresh node credential, clear the now-spent enrollment token,
     * and record the reporting agent's own version metadata. The raw credential is returned
     * once and never stored; only its sha256 hash is persisted.
     */
    public function completeEnrollment(string $protocolVersion, string $agentVersion): string
    {
        $credential = bin2hex(random_bytes(40));

        $this->forceFill([
            'node_credential_hash' => hash('sha256', $credential),
            'enrollment_token_hash' => null,
            'enrollment_token_expires_at' => null,
            'enrollment_status' => NodeEnrollmentStatus::Enrolled,
            'protocol_version' => $protocolVersion,
            'agent_version' => $agentVersion,
            'last_seen_at' => now(),
        ])->save();

        return $credential;
    }

    /**
     * The first node that is not suspended, has a non-suspended capability of the given type and
     * (with real nodes) a recent heartbeat that reported the capability running: where a new
     * resource goes when nothing has placed it yet. A capability an admin declared and never
     * installed, or one whose service is down, takes no new resources.
     */
    public static function firstWithActiveCapability(NodeCapabilityType $type): ?self
    {
        $realNodes = config('provisioning.driver') === 'daemon';

        return static::query()
            ->whereNull('suspended_at')
            ->whereHas('capabilities', fn ($query) => $query
                ->where('capability', $type->value)
                ->whereNull('suspended_at')
                // The fake provisioner has no agent to report a status, and a capability without
                // status tracking never leaves "not installed".
                ->when($realNodes && $type->supportsStatusTracking(), fn ($query) => $query->where('status', NodeCapabilityStatus::Running->value)))
            // With real nodes, only one whose agent is heard from: a resource placed on a dead
            // node waits for ever. The fake provisioner has no agents, so nothing to hear from.
            ->when($realNodes, fn ($query) => $query->where('last_seen_at', '>=', now()->subSeconds(self::AGENT_UNREACHABLE_AFTER_SECONDS)))
            ->orderBy('id')
            ->first();
    }

    /**
     * The PHP versions a domain on this node can use: the ones its agent reported installed, or
     * every version the panel knows when the node has not reported any (an older agent, or PHP
     * not installed yet), so nothing is restricted without evidence.
     *
     * @return list<string>
     */
    public function availablePhpVersions(): array
    {
        $all = array_column(PhpVersion::cases(), 'value');
        $reported = array_values(array_intersect($all, $this->php_versions ?? []));

        return $reported === [] ? $all : $reported;
    }

    /**
     * @throws ValidationException when this node reported its PHP versions and $version is not one of them
     */
    public function assertPhpVersionAvailable(?string $version): void
    {
        if ($version === null || in_array($version, $this->availablePhpVersions(), true)) {
            return;
        }

        throw ValidationException::withMessages([
            'php_version' => __('PHP :version is not installed on this server. Available: :available.', [
                'version' => $version,
                'available' => implode(', ', $this->availablePhpVersions()),
            ]),
        ]);
    }

    /**
     * Whether this node has a non-suspended capability of the given type declared.
     */
    public function hasCapability(NodeCapabilityType $type): bool
    {
        // Read from the loaded relation: asked several times a request, one query in all.
        return $this->capabilities->contains(
            fn (NodeCapability $capability): bool => $capability->capability === $type->value && $capability->suspended_at === null,
        );
    }

    /**
     * The web domain for this node's own hostname, once it has a certificate: the one vhost that
     * hosts webmail and Adminer, so those tools open on the node's address and never on a
     * customer's domain. Null until an admin has created that domain and its certificate is issued.
     */
    public function toolsWebDomain(): ?WebDomain
    {
        return WebDomain::query()
            ->where('node_id', $this->id)
            ->where('domain', WebDomain::normalizeDomain($this->hostname))
            ->whereHas('account', fn ($account) => $account->where('is_platform', true))
            ->whereNotNull('certificate_issued_at')
            ->first();
    }

    /**
     * Whether webmail can be opened on this node: mail.webmail.v1 is declared, and the node's own
     * hostname has a certified web domain to serve it from (see toolsWebDomain).
     */
    public function hasWebmailAvailable(): bool
    {
        return $this->hasCapability(NodeCapabilityType::Webmail) && $this->toolsWebDomain() !== null;
    }

    /**
     * Whether Adminer can be opened on this node: tools.adminer.v1 is declared, the node runs
     * nginx (the only server that renders the hand-off), and the node's own hostname has a
     * certified web domain to serve it from (see toolsWebDomain).
     */
    public function hasAdminerAvailable(): bool
    {
        return $this->hasCapability(NodeCapabilityType::Adminer)
            && $this->hasCapability(NodeCapabilityType::WebNginx)
            && $this->toolsWebDomain() !== null;
    }

    /**
     * @return HasMany<NodeAgentUpgrade, $this>
     */
    public function agentUpgrades(): HasMany
    {
        return $this->hasMany(NodeAgentUpgrade::class);
    }

    /**
     * @return HasMany<NodeCapability, $this>
     */
    public function capabilities(): HasMany
    {
        return $this->hasMany(NodeCapability::class);
    }

    /**
     * @return HasMany<WebDomain, $this>
     */
    public function webDomains(): HasMany
    {
        return $this->hasMany(WebDomain::class);
    }

    /**
     * @return HasMany<DnsZone, $this>
     */
    public function dnsZones(): HasMany
    {
        return $this->hasMany(DnsZone::class);
    }

    /**
     * @return HasMany<TenantDatabase, $this>
     */
    public function tenantDatabases(): HasMany
    {
        return $this->hasMany(TenantDatabase::class);
    }

    /**
     * @return HasMany<CronJob, $this>
     */
    public function cronJobs(): HasMany
    {
        return $this->hasMany(CronJob::class);
    }

    /**
     * @return HasMany<MailDomain, $this>
     */
    public function mailDomains(): HasMany
    {
        return $this->hasMany(MailDomain::class);
    }

    /**
     * @return HasMany<ProvisioningOperation, $this>
     */
    public function provisioningOperations(): HasMany
    {
        return $this->hasMany(ProvisioningOperation::class);
    }

    /**
     * @return HasMany<Backup, $this>
     */
    public function backups(): HasMany
    {
        return $this->hasMany(Backup::class);
    }

    /**
     * @return HasMany<NodeAdminGrant, $this>
     */
    public function adminGrants(): HasMany
    {
        return $this->hasMany(NodeAdminGrant::class);
    }
}
