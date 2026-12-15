import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import type { Part } from '@/types/account-backups';

export const PART_LABELS: Record<Part, string> = {
    files: 'Website files',
    databases: 'Databases',
    mail: 'Mailboxes',
};

export function PartChecklist({
    available,
    selected,
    onChange,
    idPrefix,
    counts,
}: {
    available: Part[];
    selected: Part[];
    onChange: (next: Part[]) => void;
    idPrefix: string;
    counts?: Record<Part, number>;
}) {
    return (
        <div className="space-y-2">
            {(Object.keys(PART_LABELS) as Part[]).map((part) => {
                const enabled = available.includes(part);

                return (
                    <div key={part} className="flex items-center gap-2">
                        <Checkbox
                            id={`${idPrefix}_${part}`}
                            checked={selected.includes(part)}
                            disabled={!enabled}
                            onCheckedChange={(checked) =>
                                onChange(
                                    checked
                                        ? [...selected, part]
                                        : selected.filter((p) => p !== part),
                                )
                            }
                        />
                        <Label htmlFor={`${idPrefix}_${part}`}>
                            {PART_LABELS[part]}
                            {counts && enabled ? ` (${counts[part]})` : ''}
                            {enabled ? '' : ' (none on this server)'}
                        </Label>
                    </div>
                );
            })}
        </div>
    );
}
