<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Lifetimes
    |--------------------------------------------------------------------------
    |
    | How long the short-lived things the panel hands out stay valid. The
    | defaults are deliberately short; raise one only for a reason you can
    | name. A node's enrollment token is used once, by the installer. Signing
    | in as a customer ends on its own. A passkey challenge is the time an
    | administrator has to touch the key. A hand-off is the link that opens
    | webmail or the database tool already signed in.
    |
    */

    'enrollment_token_minutes' => max(1, (int) env('LIFETIME_ENROLLMENT_TOKEN_MINUTES', 30)),

    'impersonation_minutes' => max(1, (int) env('LIFETIME_IMPERSONATION_MINUTES', 60)),

    'passkey_challenge_minutes' => max(1, (int) env('LIFETIME_PASSKEY_CHALLENGE_MINUTES', 2)),

    'handoff_seconds' => max(10, (int) env('LIFETIME_HANDOFF_SECONDS', 60)),

];
