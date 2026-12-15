import { Form } from '@inertiajs/react';
import WebDomainController from '@/actions/App/Http/Controllers/Domains/WebDomainController';
import { FormCheckbox } from '@/components/form-checkbox';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Textarea } from '@/components/ui/textarea';
import type { WebDomain } from '@/types';

export function DomainSettingsForm({ webDomain }: { webDomain: WebDomain }) {
    return (
        <Form
            {...WebDomainController.update.form(webDomain)}
            transform={(data) => ({
                ...data,
                aliases:
                    typeof data.aliases === 'string'
                        ? data.aliases
                              .split('\n')
                              .map((alias: string) => alias.trim())
                              .filter((alias: string) => alias !== '')
                        : [],
                hotlink_allowed_hosts:
                    typeof data.hotlink_allowed_hosts === 'string'
                        ? data.hotlink_allowed_hosts
                              .split('\n')
                              .map((host: string) => host.trim())
                              .filter((host: string) => host !== '')
                        : [],
                php_version:
                    data.php_version === 'none' ? null : data.php_version,
            })}
            options={{ preserveScroll: true }}
            className="scroll-mt-4 space-y-6"
            id="settings"
        >
            {({ processing, errors }) => (
                <>
                    <fieldset className="space-y-6 rounded-lg border p-4">
                        <legend className="sr-only">Site</legend>
                        <Heading variant="small" title="Site" />
                        <div className="grid gap-2">
                            <Label htmlFor="domain">Domain</Label>

                            <Input
                                id="domain"
                                name="domain"
                                required
                                defaultValue={webDomain.domain}
                            />

                            <InputError message={errors.domain} />
                        </div>

                        <div className="grid gap-2">
                            <Label htmlFor="aliases">
                                Other addresses for the same site, one per line
                            </Label>

                            <Textarea
                                id="aliases"
                                name="aliases"
                                rows={4}
                                defaultValue={webDomain.aliases.join('\n')}
                            />

                            <InputError message={errors.aliases} />
                        </div>

                        <div className="grid gap-2">
                            <Label htmlFor="php_version">PHP</Label>

                            <Select
                                name="php_version"
                                defaultValue={webDomain.php_version ?? 'none'}
                            >
                                <SelectTrigger id="php_version">
                                    <SelectValue placeholder="Select a PHP version" />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="none">
                                        No PHP (plain HTML files only)
                                    </SelectItem>
                                    {[
                                        ...new Set([
                                            ...webDomain.php_versions,
                                            ...(webDomain.php_version
                                                ? [webDomain.php_version]
                                                : []),
                                        ]),
                                    ]
                                        .sort()
                                        .map((version) => (
                                            <SelectItem
                                                key={version}
                                                value={version}
                                            >
                                                PHP {version}
                                            </SelectItem>
                                        ))}
                                </SelectContent>
                            </Select>

                            <p className="text-sm text-muted-foreground">
                                WordPress and most site software need PHP.
                            </p>

                            <InputError message={errors.php_version} />
                        </div>
                    </fieldset>

                    <fieldset className="space-y-6 rounded-lg border p-4">
                        <legend className="sr-only">HTTPS</legend>
                        <Heading variant="small" title="HTTPS" />
                        <div className="grid gap-2">
                            <Label htmlFor="ssl_mode">Certificate</Label>

                            <Select
                                name="ssl_mode"
                                defaultValue={webDomain.ssl_mode}
                            >
                                <SelectTrigger id="ssl_mode">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="lets_encrypt">
                                        Automatic (free certificate from
                                        Let&apos;s Encrypt)
                                    </SelectItem>
                                    <SelectItem value="manual">
                                        My own certificate
                                    </SelectItem>
                                    <SelectItem value="none">
                                        Off (HTTP only)
                                    </SelectItem>
                                </SelectContent>
                            </Select>

                            <InputError message={errors.ssl_mode} />

                            {webDomain.ssl_mode === 'lets_encrypt' && (
                                <p
                                    className="text-sm text-muted-foreground"
                                    data-test="certificate-status"
                                >
                                    {webDomain.certificate_issued_at
                                        ? `Certificate issued ${new Date(webDomain.certificate_issued_at).toLocaleDateString()}${webDomain.certificate_expires_at ? `, expires ${new Date(webDomain.certificate_expires_at).toLocaleDateString()}` : ''}.`
                                        : 'Certificate not issued yet.'}
                                </p>
                            )}

                            {webDomain.last_certificate_error && (
                                <p
                                    className="text-sm text-red-600 dark:text-red-400"
                                    data-test="certificate-error"
                                >
                                    {webDomain.last_certificate_error}
                                </p>
                            )}
                        </div>
                    </fieldset>

                    <fieldset className="space-y-6 rounded-lg border p-4">
                        <legend className="sr-only">Protection</legend>
                        <Heading
                            variant="small"
                            title="Protection"
                            description="Keep other sites from using your images, and block common attacks."
                        />
                        <div className="grid gap-2">
                            <div className="flex items-center gap-2">
                                <FormCheckbox
                                    id="hotlink_protection"
                                    name="hotlink_protection"
                                    defaultChecked={
                                        webDomain.hotlink_protection
                                    }
                                />
                                <Label htmlFor="hotlink_protection">
                                    Hotlink protection
                                </Label>
                            </div>

                            <p className="text-sm text-muted-foreground">
                                Stops other sites from showing this
                                domain&apos;s images on their pages. This domain
                                and its aliases are always allowed, and so are
                                visitors who arrive without a referrer.
                            </p>

                            <Label htmlFor="hotlink_allowed_hosts">
                                Other sites allowed to show your images (one per
                                line)
                            </Label>

                            <Textarea
                                id="hotlink_allowed_hosts"
                                name="hotlink_allowed_hosts"
                                rows={3}
                                placeholder="partner.example"
                                defaultValue={webDomain.hotlink_allowed_hosts.join(
                                    '\n',
                                )}
                            />

                            <InputError
                                message={errors.hotlink_allowed_hosts}
                            />
                        </div>

                        <div className="grid gap-2">
                            <Label htmlFor="waf_mode">
                                Web application firewall
                            </Label>

                            <Select
                                name="waf_mode"
                                defaultValue={webDomain.waf_mode}
                            >
                                <SelectTrigger id="waf_mode">
                                    <SelectValue placeholder="Select a mode" />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="off">Off</SelectItem>
                                    <SelectItem value="detect">
                                        Detect only (log, never block)
                                    </SelectItem>
                                    <SelectItem value="block">Block</SelectItem>
                                </SelectContent>
                            </Select>

                            <p className="text-sm text-muted-foreground">
                                Blocks common attacks such as SQL injection
                                using the OWASP Core Rule Set. Start with Detect
                                only to see what would be blocked. If the node
                                cannot enable it, the update fails and the
                                previous settings stay.
                            </p>

                            <InputError message={errors.waf_mode} />
                        </div>

                        <details
                            className="rounded-md border p-3"
                            open={
                                webDomain.waf_preset !== 'none' ||
                                webDomain.waf_excluded_rules.length > 0
                            }
                        >
                            <summary className="cursor-pointer text-sm font-medium">
                                Fine-tune the firewall
                            </summary>
                            <div className="mt-4 space-y-6">
                                <div className="grid gap-2">
                                    <Label htmlFor="waf_preset">
                                        Firewall preset
                                    </Label>

                                    <Select
                                        name="waf_preset"
                                        defaultValue={webDomain.waf_preset}
                                    >
                                        <SelectTrigger id="waf_preset">
                                            <SelectValue placeholder="Select a preset" />
                                        </SelectTrigger>
                                        <SelectContent>
                                            <SelectItem value="none">
                                                None
                                            </SelectItem>
                                            <SelectItem value="wordpress">
                                                WordPress
                                            </SelectItem>
                                            <SelectItem value="drupal">
                                                Drupal
                                            </SelectItem>
                                            <SelectItem value="nextcloud">
                                                Nextcloud
                                            </SelectItem>
                                            <SelectItem value="dokuwiki">
                                                DokuWiki
                                            </SelectItem>
                                            <SelectItem value="xenforo">
                                                XenForo
                                            </SelectItem>
                                        </SelectContent>
                                    </Select>

                                    <p className="text-sm text-muted-foreground">
                                        A preset lets the application&apos;s own
                                        admin and editing areas accept the HTML,
                                        scripts and file uploads they need,
                                        while the rest of the site stays fully
                                        protected. WordPress is limited to its
                                        admin, login and REST areas. The others
                                        use the exclusions the OWASP Core Rule
                                        Set maintains for each application.
                                    </p>

                                    <InputError message={errors.waf_preset} />
                                </div>

                                <div className="grid gap-2">
                                    <Label htmlFor="waf_excluded_rules">
                                        Rules to turn off
                                    </Label>

                                    <Input
                                        id="waf_excluded_rules"
                                        name="waf_excluded_rules"
                                        defaultValue={webDomain.waf_excluded_rules.join(
                                            ', ',
                                        )}
                                        placeholder="942100, 920350"
                                        inputMode="numeric"
                                        autoComplete="off"
                                    />

                                    <p className="text-sm text-muted-foreground">
                                        Comma separated. Turns off these rules
                                        for this domain only, for example when a
                                        rule blocks a legitimate form.
                                    </p>

                                    <InputError
                                        message={errors.waf_excluded_rules}
                                    />
                                </div>
                            </div>
                        </details>
                    </fieldset>

                    <details
                        className="rounded-lg border p-4"
                        open={
                            webDomain.web_server !== 'nginx' ||
                            webDomain.web_template !== 'default'
                        }
                    >
                        <summary className="cursor-pointer text-sm font-medium">
                            Advanced
                        </summary>
                        <div className="mt-4 space-y-6">
                            <div className="grid gap-2">
                                <Label htmlFor="web_server">Web server</Label>

                                <Select
                                    name="web_server"
                                    defaultValue={webDomain.web_server}
                                >
                                    <SelectTrigger id="web_server">
                                        <SelectValue placeholder="Select a web server" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="nginx">
                                            nginx (recommended)
                                        </SelectItem>
                                        <SelectItem value="apache">
                                            Apache, for sites that need
                                            .htaccess
                                        </SelectItem>
                                    </SelectContent>
                                </Select>

                                <p className="text-sm text-muted-foreground">
                                    Apache works only if this server offers it.
                                </p>

                                <InputError message={errors.web_server} />
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="web_template">Template</Label>

                                <Input
                                    id="web_template"
                                    name="web_template"
                                    defaultValue={webDomain.web_template}
                                />

                                <InputError message={errors.web_template} />
                            </div>
                        </div>
                    </details>

                    <div className="flex items-center gap-4">
                        <Button
                            disabled={processing}
                            data-test="update-domain-button"
                        >
                            Save
                        </Button>
                    </div>
                </>
            )}
        </Form>
    );
}
