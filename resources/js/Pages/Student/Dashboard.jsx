import CourseMessages from '@/Components/CourseMessages';
import DeliverablePreview from '@/Components/DeliverablePreview';
import RichText from '@/Components/RichText';
import Icon from '@/Components/Icon';
import InputError from '@/Components/InputError';
import InputLabel from '@/Components/InputLabel';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import TextInput from '@/Components/TextInput';
import StudentLayout from '@/Layouts/StudentLayout';
import { useT } from '@/i18n';
import { Head, Link, router, useForm, usePage, usePoll } from '@inertiajs/react';
import { useEffect, useState } from 'react';

const DASHBOARD_POLL_MS = 2000;

const dashboardPollRequest = {
    only: ['groups', 'stats', 'messages'],
};

const dashboardPollOptions = {
    mode: 'rest',
};

function revisionRank(revision) {
    const parts = Array.isArray(revision) ? revision : [];

    return [0, 1, 2].map((index) => Number(parts[index]) || 0);
}

function compareRevision(left, right) {
    const a = revisionRank(left);
    const b = revisionRank(right);

    for (let index = 0; index < a.length; index += 1) {
        if (a[index] !== b[index]) {
            return a[index] - b[index];
        }
    }

    return 0;
}

function snapshotIsStale(incoming, current) {
    const currentById = new Map(current.map((group) => [group.id, group.revision]));

    return incoming.some((group) => {
        const previous = currentById.get(group.id);

        return previous !== undefined && compareRevision(group.revision, previous) < 0;
    });
}

function depositReopened(incoming, current) {
    const currentById = new Map(current.map((group) => [group.id, group]));

    return incoming.some((group) => {
        const previous = currentById.get(group.id);

        return previous !== undefined
            && previous.can_submit === false
            && group.can_submit === true
            && compareRevision(group.revision, previous.revision) > 0;
    });
}

const deliverableHints = {
    none: "Aucun contenu n'est demandé. Confirmez simplement le rendu.",
    file: 'Déposez un fichier (:limit Mo maximum).',
    link: "Indiquez l'adresse du livrable.",
    image: 'Déposez une image (:limit Mo maximum).',
    video: 'Déposez une vidéo (:limit Mo maximum).',
    youtube: "Collez l'URL d'une vidéo YouTube.",
};

function submitLabel(type, t) {
    return t({
        none: 'Marquer comme rendu',
        file: 'Déposer le fichier',
        link: 'Enregistrer le lien',
        image: "Déposer l'image",
        video: 'Déposer la vidéo',
        youtube: 'Enregistrer la vidéo',
    }[type]);
}

function GroupSubmissionForm({ group }) {
    const t = useT();
    const { maxUploadMegabytes } = usePage().props;
    const type = group.project.deliverable_type;
    const submitted = group.submission?.status === 'submitted';
    const uploads = type === 'file' || type === 'image' || type === 'video';
    const { data, setData, post, processing, errors } = useForm({
        url: '',
        file: null,
    });

    if (type === 'none' && submitted) {
        return null;
    }

    const submit = (e) => {
        e.preventDefault();
        post(route('student.groups.submission.store', group.id), {
            preserveScroll: true,
            forceFormData: uploads,
        });
    };

    return (
        <form onSubmit={submit} className="mt-4 space-y-3 border-t border-line pt-3">
            <p className="text-xs text-on-surface/60">
                {t(deliverableHints[type], { limit: maxUploadMegabytes })}
            </p>

            {(type === 'link' || type === 'youtube') && (
                <div>
                    <InputLabel htmlFor={`deliverable-url-${group.id}`} value={t('Adresse')} />
                    <TextInput
                        id={`deliverable-url-${group.id}`}
                        type="url"
                        value={data.url}
                        onChange={(e) => setData('url', e.target.value)}
                        placeholder={
                            type === 'youtube'
                                ? 'https://www.youtube.com/watch?v=...'
                                : 'https://'
                        }
                        className="mt-1 block w-full"
                        required
                    />
                    <InputError message={errors.url} className="mt-2" />
                </div>
            )}

            {uploads && (
                <div>
                    <InputLabel htmlFor={`deliverable-file-${group.id}`} value={t('Fichier')} />
                    <input
                        id={`deliverable-file-${group.id}`}
                        type="file"
                        accept={
                            type === 'image'
                                ? 'image/jpeg,image/png,image/gif,image/webp,image/bmp'
                                : type === 'video'
                                  ? 'video/*'
                                  : undefined
                        }
                        onChange={(e) => setData('file', e.target.files?.[0] ?? null)}
                        className="mt-1 block w-full text-sm text-on-surface/80"
                        required
                    />
                    <InputError message={errors.file} className="mt-2" />
                </div>
            )}

            <PrimaryButton disabled={processing}>{submitLabel(type, t)}</PrimaryButton>
        </form>
    );
}

function SubjectFile({ group }) {
    const t = useT();
    const subject = group.subject;

    if (!subject || (!subject.available && subject.mode !== 'per_group')) {
        return null;
    }

    const perGroup = subject.mode === 'per_group';

    return (
        <div className="mt-3 rounded-studentlink border border-line bg-surface-container/40 p-3">
            <p className="flex items-center gap-1 text-xs font-semibold uppercase tracking-wide text-on-surface/50">
                <Icon name="description" className="text-base" />
                {perGroup ? t('Sujet du groupe') : t('Sujet du projet')}
            </p>
            {subject.available ? (
                <a
                    href={subject.url}
                    className="mt-1 inline-flex items-center gap-1 text-sm font-medium text-primary underline decoration-rose/60 underline-offset-2 hover:decoration-rose"
                >
                    <Icon name="download" className="text-base" />
                    {subject.name || t('Télécharger le sujet')}
                </a>
            ) : (
                <p className="mt-1 text-sm text-on-surface/60">
                    {perGroup
                        ? t("Le professeur n'a pas encore déposé le sujet de ce groupe.")
                        : t("Le professeur n'a pas encore déposé le sujet.")}
                </p>
            )}
        </div>
    );
}

function DeliverableChangeRequest({ group }) {
    const t = useT();
    const count = group.change_requests_count ?? 0;
    const total = group.change_requests_required ?? 0;

    if (group.is_poster && total === 0) {
        return (
            <p className="mt-3 text-xs text-on-surface/60">
                {t('Vous êtes seul dans le groupe : ce livrable ne peut pas être annulé.')}
            </p>
        );
    }

    if (group.is_poster) {
        return (
            <p className="mt-3 text-xs text-on-surface/60">
                {t(
                    "Vous avez déposé le livrable. Les autres membres (:count/:total) doivent tous demander un changement pour l'archiver.",
                    { count, total },
                )}
            </p>
        );
    }

    if (group.change_requested) {
        return (
            <p className="mt-3 text-xs text-on-surface/60">
                {t('Vous avez demandé un changement (:count/:total).', { count, total })}
            </p>
        );
    }

    if (!group.can_request_change) {
        return null;
    }

    return (
        <form
            onSubmit={(e) => {
                e.preventDefault();
                router.post(route('student.groups.submission.change-request', group.id), {}, {
                    preserveScroll: true,
                });
            }}
            className="mt-4 space-y-2 border-t border-line pt-3"
        >
            <p className="text-xs text-on-surface/60">
                {t(
                    "Livrable déposé par :name. Une demande de tous les autres membres l'archive et permet d'en déposer un nouveau.",
                    { name: group.poster_name || t('un membre') },
                )}
            </p>
            <SecondaryButton type="submit">{t('Demander un changement')}</SecondaryButton>
        </form>
    );
}

function DashboardFlash({ banner }) {
    if (!banner?.success && !banner?.error) {
        return null;
    }

    return (
        <div className="mb-4 space-y-3">
            {banner.success && (
                <div className="rounded-studentlink border border-tertiary-container/30 bg-tertiary-container/10 px-4 py-3 text-sm text-on-surface">
                    {banner.success}
                </div>
            )}
            {banner.error && (
                <div className="rounded-studentlink border border-red-300 bg-red-50 px-4 py-3 text-sm text-red-800">
                    {banner.error}
                </div>
            )}
        </div>
    );
}

export default function Dashboard({ groups, stats, messages = [] }) {
    const t = useT();
    const pageFlash = usePage().props.flash;
    const [snapshot, setSnapshot] = useState({ groups, stats });
    const [appliedGroups, setAppliedGroups] = useState(groups);
    const [banner, setBanner] = useState(pageFlash);
    const [bannerSource, setBannerSource] = useState(pageFlash);

    if (pageFlash !== bannerSource) {
        setBannerSource(pageFlash);
        setBanner(pageFlash);
    }

    if (groups !== appliedGroups) {
        setAppliedGroups(groups);
        if (!snapshotIsStale(groups, snapshot.groups)) {
            if (depositReopened(groups, snapshot.groups) && pageFlash === bannerSource) {
                setBanner(null);
            }
            setSnapshot({ groups, stats });
        }
    }

    // Classmates leave this page open. Poll so a cancelled deliverable
    // brings the file deposit back without a manual reload.
    usePoll(DASHBOARD_POLL_MS, dashboardPollRequest, dashboardPollOptions);

    useEffect(() => {
        const refreshWhenVisible = () => {
            if (document.visibilityState !== 'visible') {
                return;
            }

            router.reload(dashboardPollRequest);
        };

        document.addEventListener('visibilitychange', refreshWhenVisible);

        return () => document.removeEventListener('visibilitychange', refreshWhenVisible);
    }, []);

    const visibleGroups = snapshot.groups;
    const visibleStats = snapshot.stats;

    return (
        <StudentLayout title={t('Tableau de bord')}>
            <Head title={t('Tableau de bord')} />
            <DashboardFlash banner={banner} />
            <CourseMessages messages={messages} />

            <section className="space-y-3">
                <div className="flex items-center justify-between">
                    <h2 className="text-sm font-semibold uppercase tracking-wide text-on-surface/50">
                        {t('Mes groupes')}
                    </h2>
                    {visibleStats.pendingEvaluations > 0 && (
                        <Link
                            href={route('student.evaluations.index')}
                            className="text-xs font-medium text-secondary"
                        >
                            {visibleStats.pendingEvaluations > 1
                                ? t(':count évaluations à faire', { count: visibleStats.pendingEvaluations })
                                : t(':count évaluation à faire', { count: visibleStats.pendingEvaluations })}{' '}
                            →
                        </Link>
                    )}
                </div>
                {visibleGroups.length === 0 ? (
                    <p className="rounded-studentlink border border-dashed border-line p-6 text-center text-sm text-on-surface/60">
                        {t("Aucun groupe pour l'instant.")}
                    </p>
                ) : (
                    visibleGroups.map((group) => (
                        <article
                            key={group.id}
                            className="rounded-studentlink border border-line bg-card p-4"
                        >
                            <div className="flex items-start justify-between gap-2">
                                <div>
                                    <h3 className="font-semibold text-on-surface">
                                        {group.name}
                                    </h3>
                                    <p className="text-sm text-on-surface/60">
                                        {group.project.title} · {group.project.course}
                                    </p>
                                    {group.project.course_description && (
                                        <div className="mt-2">
                                            <p className="text-xs font-semibold uppercase tracking-wide text-on-surface/50">
                                                {t('Description du cours')}
                                            </p>
                                            <RichText
                                                html={group.project.course_description}
                                                className="mt-1 text-sm text-on-surface/70"
                                            />
                                        </div>
                                    )}
                                    <p className="mt-1 text-xs text-on-surface/50">
                                        {t('Livrable : :label', { label: group.project.deliverable_label })}
                                    </p>
                                </div>
                                <span className="bg-surface-container px-2 py-1 text-xs font-semibold uppercase tracking-wide text-ink">
                                    {group.submission?.label ?? '—'}
                                </span>
                            </div>
                            {group.project.description && (
                                <RichText
                                    html={group.project.description}
                                    className="mt-3 text-sm text-on-surface/80"
                                />
                            )}
                            <div className="mt-3 flex items-center justify-between gap-3 text-xs text-on-surface/50">
                                <span>
                                    {group.members_count > 1
                                        ? t(':count membres', { count: group.members_count })
                                        : t(':count membre', { count: group.members_count })}
                                </span>
                                <span>{t('Code : :code', { code: group.invite_code })}</span>
                                <button
                                    type="button"
                                    onClick={() => {
                                        if (
                                            window.confirm(
                                                t('Quitter le groupe « :name » ?', {
                                                    name: group.name,
                                                }),
                                            )
                                        ) {
                                            router.post(
                                                route('student.groups.leave', group.id),
                                                {},
                                                { preserveScroll: true },
                                            );
                                        }
                                    }}
                                    className="font-medium text-red-700 hover:underline"
                                >
                                    {t('Quitter le groupe')}
                                </button>
                            </div>
                            <SubjectFile group={group} />
                            {group.deliverable && (
                                <div className="mt-3">
                                    <DeliverablePreview deliverable={group.deliverable} />
                                </div>
                            )}
                            {group.can_submit ? (
                                <GroupSubmissionForm group={group} />
                            ) : (
                                <DeliverableChangeRequest group={group} />
                            )}
                        </article>
                    ))
                )}
            </section>
        </StudentLayout>
    );
}
