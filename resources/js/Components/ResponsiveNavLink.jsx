import { Link } from '@inertiajs/react';

export default function ResponsiveNavLink({
    active = false,
    className = '',
    children,
    ...props
}) {
    return (
        <Link
            {...props}
            className={`flex w-full items-start border-l-4 py-2 pe-4 ps-3 ${
                active
                    ? 'border-rose bg-surface-container text-on-surface focus:border-rose focus:bg-surface-container focus:text-on-surface'
                    : 'border-transparent text-on-surface/70 hover:border-line hover:bg-surface-container hover:text-on-surface focus:border-line focus:bg-surface-container focus:text-on-surface'
            } text-base font-medium transition duration-150 ease-in-out focus:outline-none ${className}`}
        >
            {children}
        </Link>
    );
}
