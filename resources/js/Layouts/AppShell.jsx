import { usePage } from '@inertiajs/react';

export default function AppShell({ children }) {
    const copyright = usePage().props.copyright;

    return (
        <div className="flex min-h-full flex-1 flex-col">
            <div className="flex flex-1 flex-col">{children}</div>
            {copyright ? (
                <footer className="sl-copyright">{copyright}</footer>
            ) : null}
        </div>
    );
}
