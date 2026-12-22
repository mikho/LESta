<?php

namespace App\Models;

use Database\Factories\AccountInvitationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * An invitation to join an account, mailed to an address as a link with a random token (only its
 * hash is stored). Nobody becomes a member, and no user is created, until the person who holds the
 * link accepts it: signed in as the user with that address, or by setting a password when the
 * address has no user yet. It works once and for EXPIRE_DAYS.
 *
 * @property int $id
 * @property int $account_id
 * @property int $role_id
 * @property int|null $invited_by
 * @property string $name
 * @property string $email
 * @property string $token_hash
 * @property Carbon $expires_at
 * @property Carbon|null $accepted_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['account_id', 'role_id', 'invited_by', 'name', 'email', 'token_hash', 'expires_at', 'accepted_at'])]
#[Hidden(['token_hash'])]
class AccountInvitation extends Model
{
    /** @use HasFactory<AccountInvitationFactory> */
    use HasFactory, MassPrunable;

    /** Days an invitation can be accepted. */
    public const int EXPIRE_DAYS = 7;

    /**
     * Invitations (the name and address of someone who may never have accepted) past
     * retention.invitations_days after they expired, removed by the scheduled model:prune.
     *
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        return static::query()->where('expires_at', '<', now()->subDays((int) config('retention.invitations_days')));
    }

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'accepted_at' => 'datetime'];
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * Not accepted and not expired.
     *
     * @param  Builder<AccountInvitation>  $query
     */
    public function scopeOpen(Builder $query): void
    {
        $query->whereNull('accepted_at')->where('expires_at', '>', now());
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /**
     * @return BelongsTo<Role, $this>
     */
    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function inviter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by');
    }
}
