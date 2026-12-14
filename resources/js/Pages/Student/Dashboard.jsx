import DeliverablePreview from '@/Components/DeliverablePreview';
import RichText from '@/Components/RichText';
import FlashMessage from '@/Components/FlashMessage';
import Icon from '@/Components/Icon';
import InputError from '@/Components/InputError';
import InputLabel from '@/Components/InputLabel';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import TextInput from '@/Components/TextInput';
import StudentLayout from '@/Layouts/StudentLayout';
import { useT } from '@/i18n';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';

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
        <form onSubmit={submit} className="mt-4 space-y-3 border-t border-primary-container/10 pt-3">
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
        <div className="mt-3 rounded-studentlink border border-primary-container/15 bg-surface-container/40 p-3">
            <p className="flex items-center gap-1 text-xs font-semibold uppercase tracking-wide text-on-surface/50">
                <Icon name="description" className="text-base" />
                {perGroup ? t('Sujet du groupe') : t('Sujet du projet')}
            </p>
            {subject.available ? (
                <a
                    href={subject.url}
                    className="mt-1 inline-flex items-center gap-1 text-sm font-medium text-primary-container hover:underline"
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
            className="mt-4 space-y-2 border-t border-primary-container/10 pt-3"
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

export default function Dashboard({ groups, stats }) {
    const t = useT();

    return (
        <StudentLayout title={t('Tableau de bord')}>
            <Head title={t('Tableau de bord')} />
            <FlashMessage />

            <section className="space-y-3">
                <div className="flex items-center justify-between">
                    <h2 className="text-sm font-semibold uppercase tracking-wide text-on-surface/50">
                        {t('Mes groupes')}
                    </h2>
                    {stats.pendingEvaluations > 0 && (
                        <Link
                            href={route('student.evaluations.index')}
                            className="text-xs font-medium text-secondary"
                        >
                            {stats.pendingEvaluations > 1
                                ? t(':count évaluations à faire', { count: stats.pendingEvaluations })
                                : t(':count évaluation à faire', { count: stats.pendingEvaluations })}{' '}
                            →
                        </Link>
                    )}
                </div>
                {groups.length === 0 ? (
                    <p className="rounded-studentlink border border-dashed border-outline-variant/50 p-6 text-center text-sm text-on-surface/60">
                        {t("Aucun groupe pour l'instant.")}
                    </p>
                ) : (
                    groups.map((group) => (
                        <article
                            key={group.id}
                            className="rounded-studentlink border border-primary-container/20 bg-card p-4"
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
                                <span className="rounded-full bg-primary-container/10 px-2 py-1 text-xs font-medium text-primary-container">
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
