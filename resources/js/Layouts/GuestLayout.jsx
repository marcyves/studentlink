import StudentLinkBrand from '@/Components/StudentLinkBrand';
import ThemeToggle from '@/Components/ThemeToggle';
import { Link } from '@inertiajs/react';

export default function GuestLayout({ children }) {
    return (
        <div className="relative flex min-h-screen flex-col bg-surface">
            <header className="flex min-h-[66px] items-center justify-end border-b border-line bg-card px-4">
                <ThemeToggle />
            </header>
            <div className="flex flex-1 flex-col items-center justify-center px-4 py-10">
                <Link href="/" className="mb-8">
                    <StudentLinkBrand
                        showTagline={false}
                        titleClassName="font-display text-4xl uppercase leading-none tracking-wide text-on-surface"
                    />
                </Link>

                <div className="w-full max-w-md border border-line bg-card">
                    <div className="h-1.5 bg-cyan" />
                    <div className="p-6 md:p-8">{children}</div>
                </div>
            </div>
        </div>
    );
}
