import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { type FormEvent, useRef, useState } from 'react';
import { Ban, Plus, RotateCcw, Search, Trash2, TriangleAlert } from 'lucide-react';
import {
    AdminConfirmDialog,
    type AdminConfirmation,
} from '@/components/admin/admin-confirm-dialog';
import { formatAdminDate, humanizeAdminValue } from '@/components/admin/format';
import { PageHeader } from '@/components/page-header';
import { UserAvatar } from '@/components/user-avatar';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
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
import subscriptions from '@/routes/admin/subscriptions';
import type {
    AdminOverride,
    AdminSubscriptionRow,
    AdminSubscriptionsPageProps,
} from '@/types/admin-billing';

function formatAdminShortDate(value: string | null): string {
    if (!value) return '—';
    return new Date(value).toLocaleDateString();
}

function providerBadge(status: string | null): {
    label: string;
    variant: 'default' | 'secondary' | 'destructive' | 'outline' | 'warning';
} {
    if (status === null) return { label: 'None', variant: 'outline' };
    const normalized = status.toLowerCase();
    if (['active', 'trialing'].includes(normalized)) return { label: humanizeAdminValue(status), variant: 'default' };
    if (['past_due', 'suspended', 'payment_failed'].includes(normalized)) return { label: humanizeAdminValue(status), variant: 'warning' };
    if (['canceled', 'cancelled', 'incomplete_expired', 'expired'].includes(normalized)) return { label: humanizeAdminValue(status), variant: 'destructive' };
    return { label: humanizeAdminValue(status), variant: 'outline' };
}

export default function AdminSubscriptionsIndex({
    accounts,
    filters,
    plans,
    sources,
    readiness,
}: AdminSubscriptionsPageProps) {
    const { auth } = usePage().props;
    const canManage = auth.adminAbilities.includes('admin.billing.manage');
    const [query, setQuery] = useState(filters.q);
    const [overrideTarget, setOverrideTarget] = useState<AdminSubscriptionRow | null>(null);
    const [revokeTarget, setRevokeTarget] = useState<{ account: AdminSubscriptionRow; override: AdminOverride } | null>(null);
    const [pending, setPending] = useState<{ confirmation: AdminConfirmation; run: () => void } | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [processing, setProcessing] = useState(false);
    const overrideTrigger = useRef<HTMLButtonElement | null>(null);
    const revokeTrigger = useRef<HTMLButtonElement | null>(null);

    function focusResults() {
        document.getElementById('subscriptions-results')?.focus();
    }

    function search(event: FormEvent) {
        event.preventDefault();
        router.get(subscriptions.index().url, { q: query.trim() || undefined }, { preserveScroll: true, onSuccess: focusResults });
    }

    function clearSearch() {
        setQuery('');
        router.get(subscriptions.index().url, {}, { preserveScroll: true, onSuccess: focusResults });
    }

    function openOverride(account: AdminSubscriptionRow, trigger: HTMLButtonElement) {
        overrideTrigger.current = trigger;
        setOverrideTarget(account);
    }

    function closeOverrideDialog() {
        setOverrideTarget(null);
        requestAnimationFrame(() => overrideTrigger.current?.focus());
    }

    function openRevoke(account: AdminSubscriptionRow, override: AdminOverride, trigger: HTMLButtonElement) {
        revokeTrigger.current = trigger;
        setRevokeTarget({ account, override });
    }

    function closeRevokeDialog() {
        setRevokeTarget(null);
        requestAnimationFrame(() => revokeTrigger.current?.focus());
    }

    function providerAction(
        account: AdminSubscriptionRow,
        provider: AdminSubscriptionRow['providers'][number],
        action: 'cancel' | 'resume',
    ) {
        setError(null);
        setPending({
            confirmation: {
                title: action === 'cancel' ? `Cancel ${account.account.name}'s ${provider.name === 'paypal' ? 'PayPal' : 'Stripe'} subscription?` : `Resume ${account.account.name}'s Stripe subscription?`,
                description: action === 'cancel'
                    ? provider.name === 'paypal'
                        ? 'PayPal cancels immediately and access ends immediately unless another entitlement applies.'
                        : 'Stripe cancels at the end of the current billing period. Local status and renewal dates are not edited directly.'
                    : 'Stripe resumes the subscription within its current grace period.',
                confirmLabel: action === 'cancel'
                    ? provider.name === 'paypal' ? 'Cancel immediately' : 'Cancel at period end'
                    : 'Resume subscription',
                destructive: action === 'cancel',
            },
            run: () => {
                setProcessing(true);
                router.post(
                    action === 'cancel'
                        ? subscriptions.cancel(account.account.id).url
                        : subscriptions.resume(account.account.id).url,
                    { provider: provider.name, subscription_id: provider.id },
                    {
                        preserveScroll: true,
                        onSuccess: () => setPending(null),
                        onError: (errors) => {
                            setPending(null);
                            setError(Object.values(errors)[0] ?? 'The provider action failed.');
                        },
                        onFinish: () => setProcessing(false),
                    },
                );
            },
        });
    }

    return (
        <>
            <Head title="Subscriptions — Administration" />
            <div className="mx-auto flex w-full max-w-7xl min-w-0 flex-1 flex-col gap-4 px-5 pt-4 pb-10">
                <PageHeader
                    title="Subscriptions and overrides"
                    description="One effective plan per account, local overrides, and every provider subscription it owns. Payment data and provider secrets are never exposed."
                />

                {!readiness.configured && (
                    <div role="status" className="flex flex-col gap-3 rounded-xl border border-warning/30 bg-warning-soft px-4 py-3 text-sm text-warning-soft-foreground sm:flex-row sm:items-start sm:justify-between">
                        <div className="flex items-start gap-2">
                            <TriangleAlert aria-hidden="true" className="mt-0.5 size-4 shrink-0" />
                            <div>
                                <p className="font-medium">Stripe billing is not configured.</p>
                                <p className="text-xs">Provider actions remain disabled until the platform settings are complete.</p>
                            </div>
                        </div>
                    </div>
                )}

                <form onSubmit={search} className="flex flex-wrap items-end gap-2" role="search">
                    <div className="min-w-0 flex-1 space-y-1.5">
                        <Label htmlFor="subscription-search">Search accounts</Label>
                        <Input
                            id="subscription-search"
                            type="search"
                            value={query}
                            onChange={(event) => setQuery(event.target.value)}
                            placeholder="Name, email, or owned workspace"
                        />
                    </div>
                    <Button type="submit" className="max-lg:min-h-11">
                        <Search data-icon="inline-start" />
                        Search
                    </Button>
                </form>

                {error && (
                    <p role="alert" className="rounded-md border border-destructive/40 bg-destructive/10 px-4 py-3 text-sm text-destructive">
                        {error}
                    </p>
                )}

                <div id="subscriptions-results" tabIndex={-1} className="outline-none">
                    {accounts.data.length === 0 ? (
                        <Card variant="transparent" role="status">
                            <CardContent className="flex flex-col items-center gap-3 p-8 text-center">
                                <p className="text-sm text-muted-foreground">No accounts match this search.</p>
                                <Button type="button" size="sm" variant="outline" className="max-lg:min-h-11" onClick={clearSearch}>
                                    Clear search
                                </Button>
                            </CardContent>
                        </Card>
                    ) : (
                        <div className="grid gap-3">
                            {accounts.data.map((account) => (
                                <Card key={account.account.id} className="gap-2 py-4">
                                    <CardHeader className="gap-2">
                                        <div className="flex flex-wrap items-start justify-between gap-3">
                                            <div className="flex min-w-0 items-start gap-3">
                                                <UserAvatar name={account.account.name} seed={account.account.id} />
                                                <div className="min-w-0">
                                                    <CardTitle as="h2" className="truncate">{account.account.name}</CardTitle>
                                                    <CardDescription className="truncate">
                                                        {account.account.email} · {account.account.workspacesCount} {account.account.workspacesCount === 1 ? 'owned workspace' : 'owned workspaces'}
                                                    </CardDescription>
                                                    <div className="mt-2 flex flex-wrap items-center gap-2">
                                                        <Badge variant="secondary" className="text-foreground">{account.effectivePlan.name}</Badge>
                                                        <span className="text-xs text-muted-foreground">Via {humanizeAdminValue(account.effectivePlan.source)}</span>
                                                        {account.effectivePlan.overrideExpiresAt && (
                                                            <span className="text-xs text-muted-foreground" title={formatAdminDate(account.effectivePlan.overrideExpiresAt)}>
                                                                Expires {formatAdminShortDate(account.effectivePlan.overrideExpiresAt)}
                                                            </span>
                                                        )}
                                                    </div>
                                                </div>
                                            </div>
                                            {canManage && (
                                                <Button
                                                    type="button"
                                                    size="sm"
                                                    variant="outline"
                                                    className="max-lg:min-h-11"
                                                    aria-label={`Add override for ${account.account.name}`}
                                                    onClick={(event) => openOverride(account, event.currentTarget)}
                                                >
                                                    <Plus data-icon="inline-start" />
                                                    Add override
                                                </Button>
                                            )}
                                        </div>
                                    </CardHeader>
                                    <CardContent className="grid gap-3">
                                        <div className="grid gap-2">
                                            {account.providers.length === 0 ? (
                                                <p className="text-xs text-muted-foreground">No provider subscriptions.</p>
                                            ) : (
                                                account.providers.map((provider) => {
                                                    const badge = providerBadge(provider.status);
                                                    return (
                                                        <div key={`${provider.name}-${provider.id}`} className="flex flex-col gap-2 rounded-lg border p-3 sm:flex-row sm:items-center sm:justify-between">
                                                            <div className="min-w-0">
                                                                <p className="text-sm font-medium">
                                                                    {provider.name === 'paypal' ? 'PayPal' : 'Stripe'} <Badge variant={badge.variant}>{badge.label}</Badge>
                                                                </p>
                                                                <p className="mt-1 text-xs text-muted-foreground">
                                                                    {provider.amount !== null && provider.currency
                                                                        ? `${new Intl.NumberFormat(undefined, { style: 'currency', currency: provider.currency }).format(provider.amount / 100)}${provider.interval ? ` / ${provider.interval}` : ''} · `
                                                                        : ''}
                                                                    {provider.currentPeriodEnd ? `Renews ${formatAdminShortDate(provider.currentPeriodEnd)}` : ''}
                                                                    {provider.endsAt ? ` Cancels ${formatAdminShortDate(provider.endsAt)}` : ''}
                                                                </p>
                                                                {provider.priceId && (
                                                                    <p className="font-mono text-[11px] break-all text-muted-foreground">{provider.priceId}</p>
                                                                )}
                                                            </div>
                                                            {canManage && (
                                                                <div className="flex flex-wrap gap-1.5">
                                                                    {provider.canCancel && (
                                                                        <Button
                                                                            type="button"
                                                                            size="sm"
                                                                            variant="destructive"
                                                                            className="focus-visible:ring-destructive/40 max-lg:min-h-11"
                                                                            aria-label={`Cancel ${account.account.name}'s ${provider.name} subscription`}
                                                                            onClick={() => providerAction(account, provider, 'cancel')}
                                                                        >
                                                                            <Ban data-icon="inline-start" />
                                                                            {provider.name === 'paypal' ? 'Cancel now' : 'Cancel at period end'}
                                                                        </Button>
                                                                    )}
                                                                    {provider.canResume && (
                                                                        <Button
                                                                            type="button"
                                                                            size="sm"
                                                                            variant="outline"
                                                                            className="max-lg:min-h-11"
                                                                            aria-label={`Resume ${account.account.name}'s Stripe subscription`}
                                                                            onClick={() => providerAction(account, provider, 'resume')}
                                                                        >
                                                                            <RotateCcw data-icon="inline-start" />
                                                                            Resume
                                                                        </Button>
                                                                    )}
                                                                </div>
                                                            )}
                                                        </div>
                                                    );
                                                })
                                            )}
                                        </div>
                                        {account.overrides.length > 0 && (
                                            <div className="grid gap-1">
                                                <p className="text-xs font-medium text-muted-foreground">Overrides ({account.overrides.length})</p>
                                                <OverrideList account={account} canManage={canManage} onRevoke={openRevoke} />
                                            </div>
                                        )}
                                    </CardContent>
                                </Card>
                            ))}
                        </div>
                    )}
                </div>

                {accounts.total > 0 && (
                    <footer className="flex flex-col gap-3 text-sm text-muted-foreground sm:flex-row sm:items-center sm:justify-between">
                        <p aria-live="polite">
                            Showing {accounts.from ?? 0}–{accounts.to ?? 0} of {accounts.total.toLocaleString()} accounts
                        </p>
                        {accounts.last_page > 1 && (
                            <nav className="flex flex-wrap gap-1" aria-label="Subscriptions pagination">
                                {accounts.links.map((link) =>
                                    link.url === null ? (
                                        <span key={link.label} className="rounded-md border px-3 py-2 opacity-50">
                                            {link.label.replace('&laquo;', '‹').replace('&raquo;', '›')}
                                        </span>
                                    ) : (
                                        <Link
                                            key={link.label}
                                            href={link.url}
                                            preserveScroll
                                            className={`min-h-9 rounded-md border px-3 py-2 focus-visible:ring-2 focus-visible:ring-ring/40 focus-visible:outline-none ${
                                                link.active ? 'bg-primary text-primary-foreground' : 'hover:bg-muted'
                                            }`}
                                        >
                                            {link.label.replace('&laquo;', '‹').replace('&raquo;', '›')}
                                        </Link>
                                    ),
                                )}
                            </nav>
                        )}
                    </footer>
                )}
            </div>

            <OverrideDialog
                key={overrideTarget?.account.id ?? 'none'}
                account={overrideTarget}
                plans={plans}
                sources={sources}
                onClose={closeOverrideDialog}
            />

            <RevokeOverrideDialog
                key={revokeTarget ? `${revokeTarget.account.account.id}-${revokeTarget.override.id}` : 'none'}
                target={revokeTarget}
                onClose={closeRevokeDialog}
            />

            <AdminConfirmDialog
                confirmation={pending?.confirmation ?? null}
                processing={processing}
                onCancel={() => setPending(null)}
                onConfirm={() => pending?.run()}
            />
        </>
    );
}

function OverrideList({
    account,
    canManage,
    onRevoke,
}: {
    account: AdminSubscriptionRow;
    canManage: boolean;
    onRevoke: (account: AdminSubscriptionRow, override: AdminOverride, trigger: HTMLButtonElement) => void;
}) {
    return (
        <ul className="divide-y divide-separator">
            {account.overrides.map((override) => (
                <li key={override.id} className="flex flex-col gap-1 py-2 first:pt-0 last:pb-0 sm:flex-row sm:items-center sm:justify-between">
                    <div className="min-w-0">
                        <p className="text-xs font-medium text-foreground">
                            {override.plan?.name ?? 'Deleted plan'}
                            <span className="font-normal text-muted-foreground"> via {humanizeAdminValue(override.source)}</span>
                        </p>
                        <p className="truncate text-xs text-muted-foreground" title={override.reason}>{override.reason}</p>
                    </div>
                    <div className="flex shrink-0 items-center gap-1">
                        <span className="text-xs whitespace-nowrap text-muted-foreground tabular-nums" title={`Started ${formatAdminDate(override.startsAt)}${override.expiresAt ? ` · Expires ${formatAdminDate(override.expiresAt)}` : ''}`}>
                            {override.expiresAt ? `Expires ${formatAdminShortDate(override.expiresAt)}` : 'No expiry'}
                        </span>
                        {canManage && (
                            <Button
                                type="button"
                                size="sm"
                                variant="destructive"
                                className="h-8 px-2 text-xs focus-visible:ring-destructive/40 max-lg:min-h-11"
                                aria-label={`Revoke ${override.plan?.name ?? 'plan'} override for ${account.account.name}`}
                                onClick={(event) => onRevoke(account, override, event.currentTarget)}
                            >
                                <Trash2 data-icon="inline-start" />
                                Revoke
                            </Button>
                        )}
                    </div>
                </li>
            ))}
        </ul>
    );
}

function OverrideDialog({
    account,
    plans,
    sources,
    onClose,
}: {
    account: AdminSubscriptionRow | null;
    plans: Array<{ code: string; name: string }>;
    sources: string[];
    onClose: () => void;
}) {
    const defaultSource = sources.includes('support_grant') ? 'support_grant' : (sources[0] ?? 'support_grant');
    const form = useForm({ plan: '', source: defaultSource, reason: '', expires_at: '' });

    function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        if (!account) return;
        form.post(subscriptions.overrides.store(account.account.id).url, {
            preserveScroll: true,
            onSuccess: () => {
                form.reset();
                onClose();
            },
            onError: (errors) => {
                const first = Object.keys(errors)[0];
                const fieldId = first === 'plan' ? 'override-plan' : first === 'source' ? 'override-source' : first === 'reason' ? 'override-reason' : first === 'expires_at' ? 'override-expiry' : null;
                if (fieldId) document.getElementById(fieldId)?.focus();
            },
        });
    }

    return (
        <Dialog open={account !== null} onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="max-h-[85vh] overflow-y-auto">
                <form onSubmit={submit} className="grid gap-4">
                    <DialogHeader>
                        <DialogTitle>Add account override</DialogTitle>
                        <DialogDescription>{account?.account.name} · {account?.account.email}</DialogDescription>
                    </DialogHeader>
                    <div className="space-y-2">
                        <Label htmlFor="override-plan">Plan</Label>
                        <Select value={form.data.plan} onValueChange={(value) => form.setData('plan', value)}>
                            <SelectTrigger id="override-plan" aria-invalid={!!form.errors.plan} className="min-h-11 w-full">
                                <SelectValue placeholder="Choose a plan" />
                            </SelectTrigger>
                            <SelectContent>
                                {plans.map((plan) => (
                                    <SelectItem key={plan.code} value={plan.code}>{plan.name}</SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                        {form.errors.plan && <p className="text-xs text-destructive">{form.errors.plan}</p>}
                    </div>
                    <div className="space-y-2">
                        <Label htmlFor="override-source">Source</Label>
                        <Select value={form.data.source} onValueChange={(value) => form.setData('source', value)}>
                            <SelectTrigger id="override-source" aria-invalid={!!form.errors.source} className="min-h-11 w-full">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                {sources.map((source) => (
                                    <SelectItem key={source} value={source}>{humanizeAdminValue(source)}</SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                        {form.errors.source && <p className="text-xs text-destructive">{form.errors.source}</p>}
                    </div>
                    <div className="space-y-2">
                        <Label htmlFor="override-reason">Reason</Label>
                        <Textarea id="override-reason" value={form.data.reason} onChange={(event) => form.setData('reason', event.target.value)} aria-invalid={!!form.errors.reason} maxLength={500} />
                        {form.errors.reason && <p className="text-xs text-destructive">{form.errors.reason}</p>}
                    </div>
                    <div className="space-y-2">
                        <Label htmlFor="override-expiry">Expiry (optional)</Label>
                        <Input id="override-expiry" type="date" value={form.data.expires_at} onChange={(event) => form.setData('expires_at', event.target.value)} aria-invalid={!!form.errors.expires_at} />
                        {form.errors.expires_at && <p className="text-xs text-destructive">{form.errors.expires_at}</p>}
                    </div>
                    <DialogFooter>
                        <Button type="button" variant="outline" className="max-sm:min-h-11" onClick={onClose}>Cancel</Button>
                        <Button type="submit" className="max-sm:min-h-11" disabled={form.processing}>{form.processing ? 'Saving…' : 'Add override'}</Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

function RevokeOverrideDialog({
    target,
    onClose,
}: {
    target: { account: AdminSubscriptionRow; override: AdminOverride } | null;
    onClose: () => void;
}) {
    const form = useForm({ reason: '' });

    function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        if (!target) return;
        form.patch(subscriptions.overrides.revoke({ user: target.account.account.id, override: target.override.id }).url, {
            preserveScroll: true,
            onSuccess: () => {
                form.reset();
                onClose();
            },
        });
    }

    return (
        <Dialog open={target !== null} onOpenChange={(open) => !open && onClose()}>
            <DialogContent>
                <form onSubmit={submit} className="grid gap-4">
                    <DialogHeader>
                        <DialogTitle>Revoke override</DialogTitle>
                        <DialogDescription>
                            {target?.account.account.name} · {target?.override.plan?.name ?? 'Deleted plan'}
                        </DialogDescription>
                    </DialogHeader>
                    <div className="space-y-2">
                        <Label htmlFor="revoke-reason">Reason</Label>
                        <Textarea id="revoke-reason" value={form.data.reason} onChange={(event) => form.setData('reason', event.target.value)} aria-invalid={!!form.errors.reason} maxLength={500} />
                        {form.errors.reason && <p className="text-xs text-destructive">{form.errors.reason}</p>}
                    </div>
                    <DialogFooter>
                        <Button type="button" variant="outline" className="max-sm:min-h-11" onClick={onClose}>Cancel</Button>
                        <Button type="submit" variant="destructive" className="max-sm:min-h-11" disabled={form.processing}>{form.processing ? 'Revoking…' : 'Revoke override'}</Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
