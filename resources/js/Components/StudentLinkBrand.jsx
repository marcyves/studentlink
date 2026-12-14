import Icon from '@/Components/Icon';
import { Link } from '@inertiajs/react';

export function BrandLockup({ href = '/', role = '', className = '' }) {
    const content = (
        <>
            <span className="sl-mark" aria-hidden="true">
                <Icon name="school" filled className="text-[22px]" />
            </span>
            <span className="min-w-0">
                <span className="block truncate font-display text-xl uppercase leading-none tracking-wide text-on-surface">
                    StudentLink
                </span>
                {role && (
                    <span className="mt-1 block text-[10px] font-semibold uppercase tracking-[0.16em] text-on-surface/55">
                        {role}
                    </span>
                )}
            </span>
        </>
    );

    const classes = `flex min-w-0 items-center gap-3 ${className}`;

    if (!href) {
        return <div className={classes}>{content}</div>;
    }

    return (
        <Link href={href} className={classes}>
            {content}
        </Link>
    );
}

export default function StudentLinkBrand({
    className = '',
    iconClassName = 'text-[40px]',
    titleClassName = 'font-display text-5xl uppercase leading-[0.9] tracking-wide text-on-surface md:text-6xl',
    showTagline = true,
}) {
    return (
        <div className={`text-center ${className}`}>
            <div className="mb-5 flex items-center justify-center">
                <span className="inline-flex h-16 w-16 items-center justify-center bg-cyan text-ink">
                    <Icon
                        name="school"
                        filled
                        className={iconClassName}
                    />
                </span>
            </div>
            <h1 className={titleClassName}>StudentLink</h1>
            <span className="mx-auto mt-4 block h-[3px] w-12 bg-rose" />
            {showTagline && (
                <p className="mt-4 text-base text-on-surface/70 md:text-lg">
                    L&apos;excellence académique par la collaboration.
                </p>
            )}
        </div>
    );
}
