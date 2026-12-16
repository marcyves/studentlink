import { BrandLockup } from '@/Components/StudentLinkBrand';
import Icon from '@/Components/Icon';
import UserMenu from '@/Components/UserMenu';
import { useT } from '@/i18n';
import { Link, usePage } from '@inertiajs/react';

const navItems = [
    { name: 'dashboard', icon: 'dashboard', label: 'Accueil' },
    { name: 'student.groups.index', icon: 'groups', label: 'Groupes' },
    { name: 'student.evaluations.index', icon: 'rate_review', label: 'Évaluations' },
    { name: 'student.chat.index', icon: 'forum', label: 'Chat' },
    { name: 'profile.edit', icon: 'person', label: 'Profil' },
];

export default function StudentLayout({ children, title }) {
    const t = useT();
    const french = usePage().props.locale === 'fr';

    return (
        <div className={['flex flex-1 flex-col bg-surface', french ? null : 'pb-24'].filter(Boolean).join(' ')}>
            <header className="sticky top-0 z-30 border-b border-line bg-card">
                <div className="mx-auto flex min-h-[66px] max-w-lg items-center justify-between gap-3 px-4 py-2">
                    <BrandLockup href={route('dashboard')} />
                    <UserMenu />
                </div>
            </header>

            <main className="mx-auto max-w-lg px-4 py-6">
                {title && (
                    <h1 className="mb-5 font-display text-3xl uppercase leading-none tracking-wide text-on-surface">
                        {title}
                    </h1>
                )}
                {children}
            </main>

            <nav className="fixed bottom-0 left-0 right-0 border-t border-line bg-card">
                <div className="mx-auto grid max-w-lg grid-cols-5">
                    {navItems.map((item) => {
                        const active =
                            route().current(item.name) ||
                            (item.name === 'student.evaluations.index' &&
                                route().current('student.evaluations.*')) ||
                            (item.name === 'student.chat.index' &&
                                route().current('student.chat.*'));

                        return (
                            <Link
                                key={item.name}
                                href={route(item.name)}
                                className={`flex min-w-0 flex-col items-center gap-1 border-t-2 px-1 py-2 text-center text-[11px] font-medium leading-tight ${
                                    active
                                        ? 'border-rose font-semibold text-rose'
                                        : 'border-transparent text-on-surface/55'
                                }`}
                            >
                                <Icon name={item.icon} className="text-xl" />
                                {t(item.label)}
                            </Link>
                        );
                    })}
                </div>
            </nav>
        </div>
    );
}
