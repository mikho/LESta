import { Form } from '@inertiajs/react';
import { useState } from 'react';
import AccountBackupDestinationController from '@/actions/App/Http/Controllers/Backups/AccountBackupDestinationController';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import type { Destination } from '@/types/account-backups';

export function StorageSection({
    destination,
}: {
    destination: Destination | null;
}) {
    const [enabled, setEnabled] = useState(destination?.enabled ?? true);

    return (
        <section
            className="space-y-3 rounded-lg border p-4"
            data-test="storage-section"
        >
            <h2 className="text-sm font-medium">Copy to your own storage</h2>
            <p className="text-sm text-muted-foreground">
                After each backup, a copy is sent to a bucket you own on any
                S3-compatible service (Amazon S3, Backblaze B2, Wasabi,
                Cloudflare R2, MinIO and others), as a standard .tar.gz you can
                open anywhere. That keeps your data safe if this server is lost.
                Copies are never deleted from here: set a lifecycle rule on your
                bucket to remove old ones. Use a key that can only write to this
                bucket.
            </p>

            <Form
                {...AccountBackupDestinationController.update.form()}
                options={{ preserveScroll: true }}
                transform={(data) => ({
                    ...data,
                    enabled: enabled ? '1' : '0',
                })}
                className="space-y-3"
            >
                {({ processing, errors }) => (
                    <>
                        <div className="grid gap-3 sm:grid-cols-2">
                            <div className="grid gap-2 sm:col-span-2">
                                <Label htmlFor="storage_endpoint">
                                    Service address
                                </Label>
                                <Input
                                    id="storage_endpoint"
                                    name="endpoint"
                                    defaultValue={destination?.endpoint}
                                    placeholder="https://s3.eu-west-1.amazonaws.com"
                                    autoComplete="off"
                                    required
                                />
                                <InputError message={errors.endpoint} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="storage_region">Region</Label>
                                <Input
                                    id="storage_region"
                                    name="region"
                                    defaultValue={destination?.region}
                                    placeholder="eu-west-1"
                                    autoComplete="off"
                                    required
                                />
                                <InputError message={errors.region} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="storage_bucket">Bucket</Label>
                                <Input
                                    id="storage_bucket"
                                    name="bucket"
                                    defaultValue={destination?.bucket}
                                    autoComplete="off"
                                    required
                                />
                                <InputError message={errors.bucket} />
                            </div>
                            <div className="grid gap-2 sm:col-span-2">
                                <Label htmlFor="storage_prefix">
                                    Folder in the bucket (optional)
                                </Label>
                                <Input
                                    id="storage_prefix"
                                    name="prefix"
                                    defaultValue={destination?.prefix}
                                    placeholder="lesta-backups/"
                                    autoComplete="off"
                                />
                                <InputError message={errors.prefix} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="storage_access_key">
                                    Access key
                                </Label>
                                <Input
                                    id="storage_access_key"
                                    name="access_key"
                                    placeholder={
                                        destination?.has_keys
                                            ? 'Saved. Leave empty to keep it.'
                                            : ''
                                    }
                                    autoComplete="off"
                                    required={!destination?.has_keys}
                                />
                                <InputError message={errors.access_key} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="storage_secret_key">
                                    Secret key
                                </Label>
                                <Input
                                    id="storage_secret_key"
                                    name="secret_key"
                                    type="password"
                                    placeholder={
                                        destination?.has_keys
                                            ? 'Saved. Leave empty to keep it.'
                                            : ''
                                    }
                                    autoComplete="new-password"
                                    required={!destination?.has_keys}
                                />
                                <InputError message={errors.secret_key} />
                            </div>
                        </div>

                        <div className="flex items-center gap-2">
                            <Checkbox
                                id="storage_enabled"
                                checked={enabled}
                                onCheckedChange={(checked) =>
                                    setEnabled(checked === true)
                                }
                            />
                            <Label htmlFor="storage_enabled">
                                Copy new backups here automatically
                            </Label>
                        </div>

                        <div className="flex gap-2">
                            <Button
                                disabled={processing}
                                data-test="save-storage-button"
                            >
                                Save
                            </Button>
                        </div>
                    </>
                )}
            </Form>

            {destination && (
                <Form
                    {...AccountBackupDestinationController.destroy.form()}
                    options={{ preserveScroll: true }}
                >
                    {({ processing }) => (
                        <Button
                            variant="outline"
                            size="sm"
                            disabled={processing}
                        >
                            Remove my storage
                        </Button>
                    )}
                </Form>
            )}
        </section>
    );
}
