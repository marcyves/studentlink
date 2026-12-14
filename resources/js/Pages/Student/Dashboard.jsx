import DeliverablePreview from '@/Components/DeliverablePreview';
import FlashMessage from '@/Components/FlashMessage';
import Icon from '@/Components/Icon';
import InputError from '@/Components/InputError';
import InputLabel from '@/Components/InputLabel';
import PrimaryButton from '@/Components/PrimaryButton';
import SecondaryButton from '@/Components/SecondaryButton';
import TextInput from '@/Components/TextInput';
import StudentLayout from '@/Layouts/StudentLayout';
import { useT } from '@/i18n';
import { Head, Link, router, useForm } from '@inertiajs/react';

function JoinCourseForm() {
    const t = useT();
    const { data, setData, post, processing, reset, errors } = useForm({
        join_code: '',
    });

    return (
        <form
            onSubmit={(e) => {
                e.preventDefault();
                post(route('student.courses.join'), {
                    onSuccess: () => reset('join_code'),
                });
            }}
            className="space-y-2"
        >
            <div className="flex gap-2">
                <TextInput
                    value={data.join_code}
                    onChange={(e) => setData('join_code', e.target.value)}
                    placeholder={t('Code cours')}
                    className="flex-1"
                />
                <PrimaryButton disabled={processing}>{t('Rejoindre')}</PrimaryButton>
            </div>
            <InputError message={errors.join_code} />
        </form>
    );
}

function CreateGroupForm({ projects }) {
    const t = useT();
    const { data, setData, post, processing, reset, errors } = useForm({
        project_id: projects[0]?.id ?? '',
        name: '',
    });

    if (!projects.length) {
        return null;
    }

    return (
        <form
            onSubmit={(e) => {
                e.preventDefault();
                post(route('student.groups.store'), {
                    onSuccess: () => reset('name'),
                });
            }}
            className="space-y-3"
        >
            <p className="flex items-center gap-2 text-sm font-medium text-on-surface">
                <Icon name="group_add" className="text-primary-container" />
                {t('Créer un groupe')}
            </p>
            <select
                value={data.project_id}
                onChange={(e) => setData('project_id', e.target.value)}
                className="w-full rounded-studentlink border-gray-300 shadow-sm focus:border-primary-container focus:ring-primary-container"
            >
                {projects.map((p) => (
                    <option key={p.id} value={p.id}>
                        {p.course ? `${p.course} — ${p.title}` : p.title}
                    </option>
                ))}
            </select>
            <TextInput
                value={data.name}
                onChange={(e) => setData('name', e.target.value)}
                placeholder={t('Nom du groupe')}
                required
            />
            {errors.name && <p className="text-sm text-red-600">{errors.name}</p>}
            <PrimaryButton disabled={processing}>{t('Créer')}</PrimaryButton>
        </form>
    );
}

const deliverableHints = {
    none: "Aucun contenu n'est demandé. Confirmez simplement le rendu.",
    file: 'Déposez un fichier (10 Mo maximum).',
    link: "Indiquez l'adresse du livrable.",
    image: 'Déposez une image (8 Mo maximum).',
    video: 'Déposez une vidéo (50 Mo maximum).',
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
            <p className="text-xs text-on-surface/60">{t(deliverableHints[type])}</p>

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

function JoinGroupForm() {
    const t = useT();
    const { data, setData, post, processing, reset, errors } = useForm({
        invite_code: '',
    });

    return (
        <form
            onSubmit={(e) => {
                e.preventDefault();
                post(route('student.groups.join'), {
                    onSuccess: () => reset('invite_code'),
                });
            }}
            className="space-y-2"
        >
            <div className="flex gap-2">
                <TextInput
                    value={data.invite_code}
                    onChange={(e) => setData('invite_code', e.target.value)}
                    placeholder={t('Code groupe')}
                    className="flex-1"
                />
                <PrimaryButton disabled={processing}>{t('Rejoindre')}</PrimaryButton>
            </div>
            <InputError message={errors.invite_code} />
        </form>
    );
}

export default function Dashboard({
    groups,
    enrolledCourses,
    openProjects,
    showJoinCourse,
    showCreateOrJoinGroup,
    stats,
}) {
    const t = useT();

    return (
        <StudentLayout title={t('Tableau de bord')}>
            <Head title={t('Tableau de bord')} />
            <FlashMessage />

            <div className="mb-6 grid grid-cols-2 gap-3">
                <div className="rounded-studentlink border border-primary-container/20 bg-card p-4">
                    <p className="text-2xl font-bold text-primary-container">
                        {stats.groups}
                    </p>
                    <p className="text-xs text-on-surface/60">{t('Mes groupes')}</p>
                </div>
                <div className="rounded-studentlink border border-secondary/20 bg-card p-4">
                    <p className="text-2xl font-bold text-secondary">
                        {stats.pendingEvaluations}
                    </p>
                    <p className="text-xs text-on-surface/60">{t('Évaluations à faire')}</p>
                </div>
            </div>

            {showJoinCourse && (
                <section className="mb-6 space-y-3">
                    <h2 className="text-sm font-semibold uppercase tracking-wide text-on-surface/50">
                        {t('Rejoindre un cours')}
                    </h2>
                    <JoinCourseForm />
                    <p className="text-xs text-on-surface/50">
                        {t('Démo : code')} <strong>JOIN2026</strong>
                    </p>
                </section>
            )}

            {enrolledCourses.length > 0 && (
                <section className="mb-6 space-y-3">
                    <h2 className="text-sm font-semibold uppercase tracking-wide text-on-surface/50">
                        {t('Mes cours')}
                    </h2>
                    {enrolledCourses.map((course) => (
                        <article
                            key={course.id}
                            className="rounded-studentlink border border-primary-container/20 bg-card p-4"
                        >
                            <h3 className="font-semibold text-on-surface">{course.title}</h3>
                            {course.code && (
                                <p className="text-sm text-on-surface/60">{course.code}</p>
                            )}
                            {course.projects.length > 0 && (
                                <ul className="mt-3 space-y-1 text-sm text-on-surface/80">
                                    {course.projects.map((project) => (
                                        <li key={project.id}>
                                            <span className="font-medium">{project.title}</span>
                                            {' · '}
                                            {t('Livrable : :label', {
                                                label: project.deliverable_label,
                                            })}
                                            {project.group_name && (
                                                <>
                                                    {' · '}
                                                    {project.submission_label ?? '—'}
                                                </>
                                            )}
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </article>
                    ))}
                </section>
            )}

            {showCreateOrJoinGroup && (
                <section className="mb-6 space-y-4 rounded-studentlink border border-primary-container/20 bg-card p-4">
                    <h2 className="text-sm font-semibold uppercase tracking-wide text-on-surface/50">
                        {t('Créer ou rejoindre un groupe')}
                    </h2>
                    <CreateGroupForm projects={openProjects} />
                    <JoinGroupForm />
                </section>
            )}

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
                                    <p className="mt-1 text-xs text-on-surface/50">
                                        {t('Livrable : :label', { label: group.project.deliverable_label })}
                                    </p>
                                </div>
                                <span className="rounded-full bg-primary-container/10 px-2 py-1 text-xs font-medium text-primary-container">
                                    {group.submission?.label ?? '—'}
                                </span>
                            </div>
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
