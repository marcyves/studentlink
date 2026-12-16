import { BrandLockup } from '@/Components/StudentLinkBrand';
import UserMenu from '@/Components/UserMenu';
import { useT } from '@/i18n';

export default function AdminLayout({ children, title }) {
    const t = useT();
    return (
        <div className="flex flex-1 flex-col bg-surface">
            <header className="sticky top-0 z-30 border-b border-line bg-card">
                <div className="mx-auto flex min-h-[66px] max-w-6xl items-center justify-between gap-3 px-4 py-2">
                    <BrandLockup
                        href={route('admin.dashboard')}
                        role={t('Administration')}
                    />
                    <UserMenu />
                </div>
            </header>

            <main className="mx-auto max-w-6xl px-4 py-8">
                {title && (
                    <h1 className="mb-6 font-display text-4xl uppercase leading-none tracking-wide text-on-surface">
                        {title}
                    </h1>
                )}
                {children}
            </main>
        </div>
    );
}
