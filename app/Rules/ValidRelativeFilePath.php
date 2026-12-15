<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * A path below a site's web root, by the grammar the node's files capability enforces
 * (validateRelativePath in agent/internal/capability/files/payload.go): relative, no ".." segment,
 * no null byte, at most 1024 characters. The node still resolves the path against the web root
 * itself; this shows the mistake on the form.
 */
class ValidRelativeFilePath implements ValidationRule
{
    /**
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)
            || strlen($value) > 1024
            || str_contains($value, "\0")
            || str_starts_with($value, '/')
            || in_array('..', explode('/', $value), true)) {
            $fail(__('Give a path inside the site, without a leading slash and without "..".'));
        }
    }
}
