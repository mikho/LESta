import { Form } from '@inertiajs/react';
import { useState } from 'react';
import AccountBackupController from '@/actions/App/Http/Controllers/Backups/AccountBackupController';
import AccountBackupScheduleController from '@/actions/App/Http/Controllers/Backups/AccountBackupScheduleController';
import { PartChecklist } from '@/components/account-backup-parts';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import type { NodeInfo, Part, Schedule } from '@/types/account-backups';

export function BackUpNow({ node }: { node: NodeInfo }) {
    const [parts, setParts] = useState<Part[]>(node.parts);

    return (
        <Form
            {...AccountBackupController.store.form()}
            options={{ preserveScroll: true }}
            transform={(data) => ({ ...data, node: node.uuid, parts })}
            className="space-y-3 rounded-lg border p-4"
        >
            {({ processing, errors }) => (
                <>
                    <h3 className="text-sm font-medium">{node.name}</h3>

                    <PartChecklist
                        available={node.parts}
                        selected={parts}
                        onChange={setParts}
                        idPrefix={`backup_${node.uuid}`}
                        counts={node.counts}
                    />

                    <InputError message={errors.parts} />
                    <InputError message={errors.backup} />
                    <InputError message={errors.node} />

                    {!node.can_back_up && (
                        <p className="text-sm text-muted-foreground">
                            Backups are not available on this server yet.
                        </p>
                    )}

                    <Button
                        disabled={
                            processing ||
                            !node.can_back_up ||
                            parts.length === 0
                        }
                        data-test="back-up-now-button"
                    >
                        Back up now
                    </Button>
                </>
            )}
        </Form>
    );
}

export function ScheduleSection({ schedule }: { schedule: Schedule }) {
    const [frequency, setFrequency] = useState(schedule.frequency);
    const [parts, setParts] = useState<Part[]>(schedule.parts);

    return (
        <Form
            {...AccountBackupScheduleController.update.form()}
            options={{ preserveScroll: true }}
            transform={(data) => ({ ...data, frequency, parts })}
            className="space-y-3 rounded-lg border p-4"
            data-test="schedule-form"
        >
            {({ processing, errors }) => (
                <>
                    <div className="grid gap-2">
                        <Label htmlFor="schedule_frequency">
                            Automatic backups
                        </Label>
                        <Select
                            value={frequency}
                            onValueChange={(value) =>
                                setFrequency(value as Schedule['frequency'])
                            }
                        >
                            <SelectTrigger id="schedule_frequency">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="off">Off</SelectItem>
                                <SelectItem value="daily">
                                    Every night
                                </SelectItem>
                                <SelectItem value="weekly">
                                    Once a week
                                </SelectItem>
                            </SelectContent>
                        </Select>
                        <InputError message={errors.frequency} />
                    </div>

                    {frequency !== 'off' && (
                        <>
                            <PartChecklist
                                available={['files', 'databases', 'mail']}
                                selected={parts}
                                onChange={setParts}
                                idPrefix="schedule"
                            />
                            <InputError message={errors.parts} />
                        </>
                    )}

                    <p className="text-sm text-muted-foreground">
                        Runs at night (between 01:00 and 04:00 UTC, at a time
                        picked for your account). Automatic backups are kept
                        separately from the ones you make yourself.
                        {schedule.next_run_at && schedule.frequency !== 'off'
                            ? ` Next run: ${new Date(schedule.next_run_at).toLocaleString()}.`
                            : ''}
                    </p>

                    {schedule.last_message && (
                        <p
                            className="text-sm text-muted-foreground"
                            data-test="schedule-last-message"
                        >
                            Last run
                            {schedule.last_run_at
                                ? ` ${new Date(schedule.last_run_at).toLocaleString()}`
                                : ''}
                            : {schedule.last_message}
                        </p>
                    )}

                    <Button
                        disabled={processing}
                        data-test="save-schedule-button"
                    >
                        Save
                    </Button>
                </>
            )}
        </Form>
    );
}
