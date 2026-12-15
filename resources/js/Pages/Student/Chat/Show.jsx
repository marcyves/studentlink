import Icon from '@/Components/Icon';
import PrimaryButton from '@/Components/PrimaryButton';
import TextInput from '@/Components/TextInput';
import StudentLayout from '@/Layouts/StudentLayout';
import { localeTags, useT } from '@/i18n';
import {
    POLL_INTERVAL_MS,
    isNearBottom,
    latestMessageId,
    mergeMessages,
    planArrival,
} from '@/lib/chatRefresh';
import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';

function MessageBubble({ message, isOwn, fresh }) {
    const { locale } = usePage().props;
    const time = new Date(message.created_at).toLocaleTimeString(localeTags[locale] ?? 'fr-FR', {
        hour: '2-digit',
        minute: '2-digit',
    });

    return (
        <div className={`flex ${isOwn ? 'justify-end' : 'justify-start'}`}>
            <div
                data-message-id={message.id}
                className={`max-w-[85%] rounded-studentlink px-3 py-2 ${
                    fresh ? 'sl-chat-arrive' : ''
                } ${
                    isOwn
                        ? 'bg-ink text-white'
                        : 'border border-line bg-surface-container text-on-surface'
                }`}
            >
                {!isOwn && (
                    <p className="mb-1 text-xs font-semibold text-secondary">
                        {message.user.name}
                    </p>
                )}
                <p className="whitespace-pre-wrap text-sm">{message.body}</p>
                <p
                    className={`mt-1 text-[10px] ${
                        isOwn ? 'text-white/70' : 'text-on-surface/40'
                    }`}
                >
                    {time}
                </p>
            </div>
        </div>
    );
}

function arrivalLabel(incoming, t) {
    if (incoming.length === 1) {
        return t('Nouveau message de :name', { name: incoming[0].user?.name ?? '' });
    }

    return t(':count nouveaux messages', { count: incoming.length });
}

export default function Show({ group, messages: initialMessages, members }) {
    const t = useT();
    const { auth } = usePage().props;
    const [messages, setMessages] = useState(initialMessages);
    const [trackedGroupId, setTrackedGroupId] = useState(group.id);
    const [unseenBelow, setUnseenBelow] = useState(0);
    const [backgroundCount, setBackgroundCount] = useState(0);
    const [highlightIds, setHighlightIds] = useState(() => new Set());
    const [liveStatus, setLiveStatus] = useState('');
    const scrollerRef = useRef(null);
    const messagesRef = useRef(initialMessages);
    const stickRef = useRef(true);
    const shouldFollow = useRef(true);
    const scrollingRef = useRef(false);
    const ingestRef = useRef(() => {});
    const pullRef = useRef(async () => {});
    const { data, setData, post, processing, reset } = useForm({ body: '' });

    if (group.id !== trackedGroupId) {
        setTrackedGroupId(group.id);
        messagesRef.current = initialMessages;
        stickRef.current = true;
        shouldFollow.current = true;
        setMessages(initialMessages);
        setUnseenBelow(0);
        setBackgroundCount(0);
        setHighlightIds(new Set());
        setLiveStatus('');
    }

    const viewerId = auth.user.id;

    ingestRef.current = (incoming, { ownSend = false } = {}) => {
        const { messages: next, fresh } = mergeMessages(messagesRef.current, incoming);

        if (fresh.length === 0) {
            if (ownSend) {
                shouldFollow.current = true;
                setMessages((current) => current.slice());
            }

            return;
        }

        const plan = planArrival({
            fresh,
            viewerId,
            ownSend,
            atBottom: stickRef.current,
            tabHidden: typeof document !== 'undefined' && document.hidden,
        });

        messagesRef.current = next;
        if (plan.scroll) {
            shouldFollow.current = true;
            scrollingRef.current = true;
        }
        setMessages(next);

        if (plan.bannerIncrement > 0) {
            setUnseenBelow((count) => count + plan.bannerIncrement);
        }

        if (plan.titleIncrement > 0) {
            setBackgroundCount((count) => count + plan.titleIncrement);
        }

        if (plan.highlightIds.length > 0) {
            setHighlightIds((current) => {
                const nextIds = new Set(current);
                plan.highlightIds.forEach((id) => nextIds.add(id));

                return nextIds;
            });
            window.setTimeout(() => {
                setHighlightIds((current) => {
                    const nextIds = new Set(current);
                    plan.highlightIds.forEach((id) => nextIds.delete(id));

                    return nextIds;
                });
            }, 1600);
        }

        const incomingFromOthers = fresh.filter((message) => message.user?.id !== viewerId);

        if (incomingFromOthers.length > 0 && (plan.bannerIncrement > 0 || plan.highlightIds.length > 0)) {
            setLiveStatus(arrivalLabel(incomingFromOthers, t));
        }
    };

    useEffect(() => {
        if (!shouldFollow.current) {
            return undefined;
        }

        shouldFollow.current = false;
        const el = scrollerRef.current;

        if (!el) {
            scrollingRef.current = false;

            return undefined;
        }

        scrollingRef.current = true;
        el.scrollTop = el.scrollHeight;
        const frame = window.requestAnimationFrame(() => {
            scrollingRef.current = false;
            stickRef.current = isNearBottom(el);
        });

        return () => window.cancelAnimationFrame(frame);
    }, [messages]);

    useEffect(() => {
        let stopped = false;
        let timer = 0;

        const pull = async (ownSend = false) => {
            const after = latestMessageId(messagesRef.current);

            try {
                const { data: payload } = await window.axios.get(
                    route('student.chat.messages', group.id),
                    { params: { after } },
                );

                if (!stopped && Array.isArray(payload?.messages)) {
                    ingestRef.current(payload.messages, { ownSend });
                }
            } catch {
                // The next tick retries. The draft and the thread stay put.
            }
        };

        pullRef.current = pull;

        const schedule = () => {
            timer = window.setTimeout(async () => {
                await pull(false);

                if (!stopped) {
                    schedule();
                }
            }, POLL_INTERVAL_MS);
        };

        pull(false);
        schedule();

        const onVisibility = () => {
            if (document.hidden) {
                return;
            }

            setBackgroundCount(0);
            pull(false);
        };

        document.addEventListener('visibilitychange', onVisibility);

        return () => {
            stopped = true;
            window.clearTimeout(timer);
            document.removeEventListener('visibilitychange', onVisibility);
        };
    }, [group.id]);

    useEffect(() => {
        if (!window.Echo) {
            return undefined;
        }

        const channel = window.Echo.private(`group.${group.id}`);

        channel.listen('.message.sent', (payload) => {
            if (payload?.message) {
                ingestRef.current([payload.message]);
            }
        });

        return () => {
            channel.stopListening('.message.sent');
            window.Echo.leave(`group.${group.id}`);
        };
    }, [group.id]);

    const onScroll = () => {
        if (scrollingRef.current) {
            return;
        }

        const near = isNearBottom(scrollerRef.current);
        stickRef.current = near;

        if (near) {
            setUnseenBelow(0);
        }
    };

    const jumpToLatest = () => {
        const el = scrollerRef.current;
        stickRef.current = true;
        setUnseenBelow(0);

        if (!el) {
            return;
        }

        scrollingRef.current = true;
        el.scrollTo({ top: el.scrollHeight, behavior: 'smooth' });

        const done = () => {
            scrollingRef.current = false;
            stickRef.current = true;
        };

        el.addEventListener('scrollend', done, { once: true });
        window.setTimeout(done, 700);
    };

    const submit = (e) => {
        e.preventDefault();
        post(route('student.chat.store', group.id), {
            preserveScroll: true,
            preserveState: true,
            onSuccess: (page) => {
                reset('body');
                const incoming = page?.props?.messages;

                if (Array.isArray(incoming)) {
                    ingestRef.current(incoming, { ownSend: true });
                } else {
                    pullRef.current(true);
                }
            },
        });
    };

    const baseTitle = t('Chat — :name', { name: group.name });
    const title =
        backgroundCount === 0
            ? baseTitle
            : backgroundCount === 1
              ? t('Nouveau message — :name', { name: group.name })
              : t(':count nouveaux messages — :name', {
                    count: backgroundCount,
                    name: group.name,
                });

    return (
        <StudentLayout title={group.name}>
            <Head title={title} />
            <p className="sr-only" role="status" aria-live="polite">
                {liveStatus}
            </p>

            <Link
                href={route('student.chat.index')}
                className="mb-3 inline-flex items-center gap-1 text-sm font-semibold text-on-surface"
            >
                <Icon name="arrow_back" className="text-base text-rose" />
                {t('Groupes')}
            </Link>

            <p className="mb-4 text-xs text-on-surface/50">
                {t(':project · :count en ligne (membres : :members)', {
                    project: group.project,
                    count: members.length,
                    members: members.join(', '),
                })}
            </p>

            <div className="relative mb-4">
                <div
                    ref={scrollerRef}
                    onScroll={onScroll}
                    className="flex max-h-[55vh] min-h-[280px] flex-col gap-3 overflow-y-auto rounded-studentlink border border-line bg-surface-container/30 p-3"
                >
                    {messages.length === 0 ? (
                        <p className="m-auto text-sm text-on-surface/50">
                            {t('Aucun message — lancez la conversation.')}
                        </p>
                    ) : (
                        messages.map((message) => (
                            <MessageBubble
                                key={message.id}
                                message={message}
                                isOwn={message.user.id === auth.user.id}
                                fresh={highlightIds.has(message.id)}
                            />
                        ))
                    )}
                </div>

                {unseenBelow > 0 && (
                    <button
                        type="button"
                        onClick={jumpToLatest}
                        className="absolute bottom-3 left-1/2 z-10 inline-flex -translate-x-1/2 items-center gap-1 bg-rose px-3 py-2 text-xs font-bold uppercase tracking-wide text-white shadow-ipag"
                    >
                        <Icon name="arrow_downward" className="text-sm" />
                        {unseenBelow === 1
                            ? t('Nouveau message')
                            : t(':count nouveaux messages', { count: unseenBelow })}
                    </button>
                )}
            </div>

            <form onSubmit={submit} className="flex gap-2">
                <TextInput
                    value={data.body}
                    onChange={(e) => setData('body', e.target.value)}
                    placeholder={t('Votre message…')}
                    className="flex-1"
                    required
                />
                <PrimaryButton disabled={processing} aria-label={t('Envoyer')}>
                    <Icon name="send" />
                </PrimaryButton>
            </form>
        </StudentLayout>
    );
}
