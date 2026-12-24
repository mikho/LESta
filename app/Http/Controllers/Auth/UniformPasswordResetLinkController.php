<?php

namespace App\Http\Controllers\Auth;

use Illuminate\Contracts\Support\Responsable;
use Illuminate\Support\Timebox;
use Laravel\Fortify\Http\Controllers\PasswordResetLinkController;
use Laravel\Fortify\Http\Requests\SendPasswordResetLinkRequest;

/**
 * Fortify's forgot-password form, answered in the same time whether or not the address has a
 * user. The broker's own timebox (auth.timebox_duration) is shorter than hashing a new token for
 * a known address, so a known address was answered later than an unknown one. The mail itself is
 * sent after the response (User::sendPasswordResetNotification).
 */
class UniformPasswordResetLinkController extends PasswordResetLinkController
{
    public const int MINIMUM_MICROSECONDS = 1_000_000;

    public function store(SendPasswordResetLinkRequest $request): Responsable
    {
        return app(Timebox::class)->call(fn (): Responsable => parent::store($request), self::MINIMUM_MICROSECONDS);
    }
}
