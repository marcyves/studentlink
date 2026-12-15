import { localeTags, useT } from '@/i18n';
import { usePage } from '@inertiajs/react';

function formatWhen(iso, locale) {
    const date = new Date(iso);

    if (Number.isNaN(date.getTime())) {
        return '';
    }

    return date.toLocaleString(localeTags[locale] ?? 'fr-FR', {
        day: '2-digit',
        month: 'short',
        hour: '2-digit',
        minute: '2-digit',
    });
}

export default function CourseMessages({ messages }) {
    const t = useT();
    const { locale } = usePage().props;

    if (!messages?.length) {
        return null;
    }

    return (
        <section className="mb-6 space-y-3">
            <h2 className="text-sm font-semibold uppercase tracking-wide text-on-surface/50">
                {t('Messages du professeur')}
            </h2>
            <ul className="space-y-3">
                {messages.map((message) => {
                    const personal = message.audience === 'student';

                    return (
                        <li
                            key={message.id}
                            className={`rounded-studentlink border border-line border-l-4 bg-surface-container px-4 py-3 ${
                                personal ? 'border-l-rose' : 'border-l-cyan'
                            }`}
                        >
                            <p className="text-xs font-semibold uppercase tracking-wide text-on-surface/60">
                                {personal ? t('Pour vous') : t('Toute la classe')}
                                {' · '}
                                <span className="font-medium normal-case tracking-normal text-on-surface">
                                    {message.course}
                                </span>
                            </p>
                            <p className="mt-1 text-xs text-on-surface/60">{message.sender}</p>
                            <p className="mt-2 whitespace-pre-wrap text-sm text-on-surface">{message.body}</p>
                            <p className="mt-2 text-[10px] text-on-surface/40">
                                {formatWhen(message.created_at, locale)}
                            </p>
                        </li>
                    );
                })}
            </ul>
        </section>
    );
}
