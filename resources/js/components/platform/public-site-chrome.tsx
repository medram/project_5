import { Link, usePage } from '@inertiajs/react';
import AppLogo from '@/components/app-logo';
import { Button } from '@/components/ui/button';
import { Separator } from '@/components/ui/separator';
import { useAppearance } from '@/hooks/use-appearance';
import { useCurrentUrl } from '@/hooks/use-current-url';
import { cn } from '@/lib/utils';
import { dashboard, home, login, register } from '@/routes';

export function PublicSiteHeader() {
    const { auth, platform } = usePage().props;
    const { isCurrentUrl } = useCurrentUrl();
    const authPaths = [login().url, register().url];
    const navigation = (platform?.menus.header ?? []).filter(
        (item) => !authPaths.includes(new URL(item.href, 'http://localhost').pathname),
    );

    return (
        <>
            <a
                href="#main-content"
                className="sr-only rounded-lg bg-card px-4 py-3 text-foreground focus-visible:not-sr-only focus-visible:absolute focus-visible:top-2 focus-visible:left-2 focus-visible:z-50 focus-visible:ring-2 focus-visible:ring-ring"
            >
                Skip to main content
            </a>
            <header className="w-full border-b border-border">
                <nav
                    aria-label="Main navigation"
                    className="mx-auto flex min-h-16 w-full max-w-6xl flex-wrap items-center justify-between gap-x-6 gap-y-1 px-4 py-2 sm:px-6"
                >
                    <Link
                        href={home()}
                        className="inline-flex min-h-11 min-w-0 max-w-full items-center gap-2 rounded-lg focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                    >
                        <AppLogo />
                    </Link>
                    <div className="flex max-w-full flex-wrap items-center gap-x-1">
                        {navigation.map((item) => (
                            <a
                                key={`${item.label}-${item.href}`}
                                href={item.href}
                                aria-current={isCurrentUrl(item.href) ? 'page' : undefined}
                                className={cn(
                                    'inline-flex min-h-11 max-w-full items-center rounded-lg px-3 text-sm break-words hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none',
                                    isCurrentUrl(item.href)
                                        ? 'font-medium text-foreground'
                                        : 'text-muted-foreground',
                                )}
                            >
                                {item.label}
                            </a>
                        ))}
                        {auth.user ? (
                            <Button asChild className="min-h-11">
                                <Link href={dashboard()}>Dashboard</Link>
                            </Button>
                        ) : (
                            <>
                                {(platform?.visibility.registration ?? true) && (
                                    <Button asChild variant="ghost" className="min-h-11">
                                        <Link href={register()}>Register</Link>
                                    </Button>
                                )}
                                <Button asChild className="min-h-11">
                                    <Link href={login()}>Log in</Link>
                                </Button>
                            </>
                        )}
                    </div>
                </nav>
            </header>
        </>
    );
}

export function PublicSiteFooter() {
    const { name, platform } = usePage().props;
    const { isCurrentUrl } = useCurrentUrl();
    const { resolvedAppearance, updateAppearance } = useAppearance();
    const items = platform?.menus.footer ?? [];
    const supportEmail = platform?.visibility.contact ? platform.supportEmail : null;

    return (
        <footer className="mx-auto w-full max-w-6xl px-4 pb-6 sm:px-6">
            {(items.length > 0 || supportEmail) && (
                <nav aria-label="Footer navigation" className="flex flex-wrap items-center gap-x-6">
                    {items.map((item) => (
                        <a
                            key={`${item.label}-${item.href}`}
                            href={item.href}
                            aria-current={isCurrentUrl(item.href) ? 'page' : undefined}
                            className="inline-flex min-h-11 items-center rounded-lg text-sm text-muted-foreground hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                        >
                            {item.label}
                        </a>
                    ))}
                    {supportEmail && (
                        <a
                            href={`mailto:${supportEmail}`}
                            className="inline-flex min-h-11 items-center rounded-lg text-sm break-all text-muted-foreground hover:text-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                        >
                            {supportEmail}
                        </a>
                    )}
                </nav>
            )}
            <Separator />
            <div className="flex flex-wrap items-center justify-between gap-x-4 pt-3 text-sm text-muted-foreground">
                <p>© {new Date().getFullYear()} {platform?.siteName ?? name}</p>
                <Button
                    type="button"
                    variant="ghost"
                    className="min-h-11"
                    onClick={() => updateAppearance(resolvedAppearance === 'dark' ? 'light' : 'dark')}
                >
                    {resolvedAppearance === 'dark' ? 'Light mode' : 'Dark mode'}
                </Button>
            </div>
        </footer>
    );
}
