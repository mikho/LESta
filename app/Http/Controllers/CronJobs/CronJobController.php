<?php

namespace App\Http\Controllers\CronJobs;

use App\Actions\CronJobs\CreateCronJob;
use App\Actions\CronJobs\DeleteCronJob;
use App\Actions\CronJobs\SuspendCronJob;
use App\Actions\CronJobs\UnsuspendCronJob;
use App\Actions\CronJobs\UpdateCronJob;
use App\Concerns\ListsCustomerResources;
use App\Concerns\PresentsProvisioningStatus;
use App\Concerns\ResolvesCurrentAccount;
use App\Exceptions\NoCronCapableNodeAvailableException;
use App\Exceptions\ResourceQuotaExceededException;
use App\Http\Controllers\Controller;
use App\Http\Requests\CronJobs\StoreCronJobRequest;
use App\Http\Requests\CronJobs\UpdateCronJobRequest;
use App\Models\CronJob;
use App\Models\CronJobExecution;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class CronJobController extends Controller
{
    use ListsCustomerResources;
    use PresentsProvisioningStatus;
    use ResolvesCurrentAccount;

    /**
     * Show the account's cron job list.
     */
    public function index(Request $request): Response
    {
        if ($request->user()->can('viewAnyAcrossAccounts', CronJob::class)) {
            return Inertia::render('cron-jobs/index', [
                'cronJobs' => null,
                'search' => '',
                'customers' => $this->customerListing(
                    $request,
                    CronJob::query()->with(['latestProvisioningOperation']),
                    // Every customer's cron jobs, so the command as its program alone, as on the
                    // detail page this list links to; not sortable by the hidden arguments either.
                    fn (CronJob $item): array => [...$this->presentForIndex($item), 'command' => $item->maskedCommand()],
                    'id',
                ),
            ]);
        }

        $account = $this->resolveAccount($request->user());

        if ($account === null) {
            return Inertia::render('cron-jobs/index', ['cronJobs' => null, 'search' => '']);
        }

        Gate::authorize('viewAny', [CronJob::class, $account]);

        $search = trim((string) $request->string('search'));

        $cronJobs = $account->cronJobs()
            ->with('latestProvisioningOperation')
            ->when($search !== '', fn ($query) => $query->where('command', 'like', '%'.$search.'%'))
            ->orderBy('id')
            ->paginate(15)
            ->withQueryString();

        $cronJobs->through(fn (CronJob $cronJob): array => $this->presentForIndex($cronJob));

        return Inertia::render('cron-jobs/index', [
            'cronJobs' => $cronJobs,
            'search' => $search,
        ]);
    }

    /**
     * Show the form for creating a new cron job. No account -> nothing sensible to render; back
     * to the index, which shows the same real "no hosting account" notice.
     */
    public function create(Request $request): Response|RedirectResponse
    {
        $account = $this->resolveAccount($request->user());

        if ($account === null) {
            return to_route('cron-jobs.index');
        }

        Gate::authorize('create', [CronJob::class, $account]);

        return Inertia::render('cron-jobs/create');
    }

    /**
     * Store a newly created cron job.
     */
    public function store(StoreCronJobRequest $request): RedirectResponse
    {
        $account = $this->resolveAccount($request->user());

        if ($account === null) {
            return to_route('cron-jobs.index');
        }

        try {
            app(CreateCronJob::class)->handle($request->user(), $account, $request->validated());
        } catch (ResourceQuotaExceededException $e) {
            throw ValidationException::withMessages(['command' => $e->getMessage()]);
        } catch (NoCronCapableNodeAvailableException) {
            throw ValidationException::withMessages(['command' => __('No server can take this right now. Try again later or contact your provider.')]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Cron job created.')]);

        return to_route('cron-jobs.index');
    }

    /**
     * Show the form for editing a cron job.
     */
    public function edit(Request $request, CronJob $cronJob): Response
    {
        Gate::authorize('update', $cronJob);

        $cronJob->load([
            'latestProvisioningOperation',
            'executions' => fn ($query) => $query->latest('started_at')->limit(20),
        ]);

        return Inertia::render('cron-jobs/edit', [
            'cronJob' => $this->presentForEdit($cronJob),
        ]);
    }

    /**
     * Update the given cron job.
     */
    public function update(UpdateCronJobRequest $request, CronJob $cronJob): RedirectResponse
    {
        app(UpdateCronJob::class)->handle($request->user(), $cronJob, $request->validated());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Cron job updated.')]);

        return to_route('cron-jobs.edit', $cronJob);
    }

    /**
     * Suspend the given cron job.
     */
    public function suspend(Request $request, CronJob $cronJob): RedirectResponse
    {
        app(SuspendCronJob::class)->handle($request->user(), $cronJob);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Cron job suspended.')]);

        return back();
    }

    /**
     * Unsuspend the given cron job.
     */
    public function unsuspend(Request $request, CronJob $cronJob): RedirectResponse
    {
        app(UnsuspendCronJob::class)->handle($request->user(), $cronJob);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Cron job unsuspended.')]);

        return back();
    }

    /**
     * Delete the given cron job.
     */
    public function destroy(Request $request, CronJob $cronJob): RedirectResponse
    {
        app(DeleteCronJob::class)->handle($request->user(), $cronJob);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Cron job deleted.')]);

        return to_route('cron-jobs.index');
    }

    /**
     * Shape a cron job for the index listing. Panel pages shape their props inline;
     * App\Http\Resources\Api is the public API's.
     *
     * @return array<string, mixed>
     */
    private function presentForIndex(CronJob $cronJob): array
    {
        return [
            'uuid' => $cronJob->uuid,
            'minute' => $cronJob->minute,
            'hour' => $cronJob->hour,
            'day_of_month' => $cronJob->day_of_month,
            'month' => $cronJob->month,
            'day_of_week' => $cronJob->day_of_week,
            'command' => $cronJob->command,
            ...$cronJob->suspensionProps(),
            ...$this->provisioningProps($cronJob->latestProvisioningOperation),
        ];
    }

    /**
     * Shape a cron job for the edit page.
     *
     * @return array<string, mixed>
     */
    private function presentForEdit(CronJob $cronJob): array
    {
        return [
            'uuid' => $cronJob->uuid,
            'minute' => $cronJob->minute,
            'hour' => $cronJob->hour,
            'day_of_month' => $cronJob->day_of_month,
            'month' => $cronJob->month,
            'day_of_week' => $cronJob->day_of_week,
            'command' => $cronJob->command,
            ...$cronJob->suspensionProps(),
            ...$this->provisioningProps($cronJob->latestProvisioningOperation),
            'executions' => $cronJob->executions->map(fn (CronJobExecution $e): array => [
                'started_at' => $e->started_at->toIso8601String(),
                'finished_at' => $e->finished_at->toIso8601String(),
                'exit_code' => $e->exit_code,
                'output' => $e->output,
            ])->all(),
        ];
    }
}
