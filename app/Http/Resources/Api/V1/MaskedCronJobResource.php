<?php

namespace App\Http\Resources\Api\V1;

use App\Models\CronJob;
use Illuminate\Http\Request;

/**
 * A cron job in the admin API's list of every customer's cron jobs: the command as its program
 * alone, as the panel shows it to staff (CronJob::maskedCommand()).
 *
 * @mixin CronJob
 */
class MaskedCronJobResource extends CronJobResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [...parent::toArray($request), 'command' => $this->maskedCommand()];
    }
}
