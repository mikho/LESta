<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * One field of a cron schedule, by the grammar the node's cron capability enforces
 * (validateCronField in agent/internal/capability/cron/payload.go): a comma-separated list of "*",
 * a number or a range "N-M", each with an optional "/step", every number inside the field's range.
 */
class ValidCronField implements ValidationRule
{
    public function __construct(private int $min, private int $max) {}

    /**
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! $this->passes($value)) {
            $fail(__('Use *, a number from :min to :max, a range such as :min-:max, a list with commas, or a step such as */5.', ['min' => $this->min, 'max' => $this->max]));
        }
    }

    private function passes(string $value): bool
    {
        foreach (explode(',', $value) as $item) {
            if (preg_match('/^(\*|(\d{1,2})(?:-(\d{1,2}))?)(?:\/([1-9]\d{0,2}))?\z/', $item, $m) !== 1) {
                return false;
            }

            if ($m[1] === '*') {
                continue;
            }

            $low = (int) ($m[2] ?? '');
            $high = ($m[3] ?? '') === '' ? $low : (int) $m[3];

            if ($low < $this->min || $high > $this->max || $low > $high) {
                return false;
            }
        }

        return true;
    }
}
