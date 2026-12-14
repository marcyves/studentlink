import { Link } from '@inertiajs/react';

export default function NavLink({
    active = false,
    className = '',
    children,
    ...props
}) {
    return (
        <Link
            {...props}
            className={
                'inline-flex items-center border-b-2 px-1 pt-1 text-sm font-medium leading-5 transition duration-150 ease-in-out focus:outline-none ' +
                (active
                    ? 'border-rose text-on-surface focus:border-rose'
                    : 'border-transparent text-on-surface/60 hover:border-line hover:text-on-surface focus:border-line focus:text-on-surface') +
                className
            }
        >
            {children}
        </Link>
    );
}
