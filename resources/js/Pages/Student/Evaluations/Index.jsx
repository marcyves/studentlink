import FlashMessage from '@/Components/FlashMessage';
import Icon from '@/Components/Icon';
import StudentLayout from '@/Layouts/StudentLayout';
import { useT } from '@/i18n';
import { Head, Link } from '@inertiajs/react';

function SetCard({ evaluation }) {
    const t = useT();
    const isInter = evaluation.type === 'inter';
    const isScale = evaluation.mode === 'scale';
    const team = (evaluation.targets ?? []).join(', ');
    const countLabel = isScale
        ? t('Manche :round', { round: evaluation.round })
        : isInter
        ? evaluation.target_count > 1
            ? t(':count groupes', { count: evaluation.target_count })
            : t(':count groupe', { count: evaluation.target_count })
        : evaluation.target_count > 1
          ? t(':count coéquipiers', { count: evaluation.target_count })
          : t(':count coéquipier', { count: evaluation.target_count });

    return (
        <Link
            href={route('student.evaluations.show', evaluation.id)}
            className="block rounded-studentlink border border-line bg-card p-4 transition hover:border-rose"
        >
            <div className="flex items-start justify-between gap-3">
                <div>
                    <span
                        className={`inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-xs font-medium ${
                            isScale
                                ? 'bg-rose text-white'
                                : isInter
                                ? 'bg-cyan text-ink'
                                : 'bg-ink text-white'
                        }`}
                    >
                        <Icon
                            name={isScale ? 'co_present' : isInter ? 'groups' : 'person'}
                            className="text-sm"
                            filled
                        />
                        {evaluation.type_label}
                    </span>
                    <h3 className="mt-2 font-semibold text-on-surface">
                        {evaluation.project.title}
                    </h3>
                    <p className="text-sm text-on-surface/60">
                        {(evaluation.targets ?? []).join(' · ')}
                    </p>
                    <p className="mt-1 text-xs text-on-surface/50">{countLabel}</p>
                    {isScale && (
                        <p className="mt-2 text-sm text-on-surface/80">
                            {evaluation.reviewer_role === 'direction'
                                ? t('Vous jouez la direction et notez :team.', { team })
                                : t('Vous présentez et notez la direction de :team.', { team })}
                        </p>
                    )}
                </div>
                <span
                    className={`shrink-0 rounded-full px-2 py-1 text-xs font-medium ${
                        evaluation.status === 'pending'
                            ? 'bg-rose text-white'
                            : 'bg-tertiary-container/20 text-tertiary'
                    }`}
                >
                    {evaluation.status_label}
                </span>
            </div>
            {evaluation.redo_authorized && (
                <p className="mt-3 border-l-4 border-cyan pl-3 text-xs font-medium text-on-surface">
                    {t('Votre professeur vous autorise à modifier cette notation déjà envoyée.')}
                </p>
            )}
            {isInter && (evaluation.excluded_groups ?? []).length > 0 && (
                <p className="mt-3 border-l-4 border-secondary pl-3 text-xs text-on-surface/80">
                    {t(
                        'Sur « :project », vous n\'évaluez pas les groupes qui ont reçu le même sujet : :groups.',
                        {
                            project: evaluation.project.title,
                            groups: evaluation.excluded_groups.join(', '),
                        },
                    )}
                </p>
            )}
            {evaluation.project.ends_at && (
                <p className="mt-3 text-xs text-on-surface/50">
                    {t('Échéance : :date', { date: evaluation.project.ends_at })}
                </p>
            )}
        </Link>
    );
}

export default function Index({ pending, completed, stats, sameSubjectExclusions = [] }) {
    const t = useT();
    const notedProjects = new Set(
        [...pending, ...completed]
            .filter((evaluation) => (evaluation.excluded_groups ?? []).length > 0)
            .map((evaluation) => evaluation.project.id),
    );
    const exclusions = sameSubjectExclusions.filter(
        (item) => !notedProjects.has(item.project_id),
    );

    return (
        <StudentLayout title={t('Évaluations par les pairs')}>
            <Head title={t('Évaluations')} />
            <FlashMessage />

            {exclusions.map((item) => (
                <p
                    key={item.project_id}
                    className="mb-4 border-l-4 border-secondary pl-3 text-sm text-on-surface/80"
                >
                    {t(
                        'Sur « :project », vous n\'évaluez pas les groupes qui ont reçu le même sujet : :groups.',
                        {
                            project: item.project,
                            groups: item.groups.join(', '),
                        },
                    )}
                </p>
            ))}

            <div className="mb-6 grid grid-cols-2 gap-3">
                <div className="rounded-studentlink border border-secondary/20 bg-card p-4">
                    <p className="text-2xl font-bold text-secondary">{stats.pending}</p>
                    <p className="text-xs text-on-surface/60">{t('À faire')}</p>
                </div>
                <div className="rounded-studentlink border border-tertiary/20 bg-card p-4">
                    <p className="text-2xl font-bold text-tertiary">{stats.completed}</p>
                    <p className="text-xs text-on-surface/60">{t('Terminées')}</p>
                </div>
            </div>

            <section className="mb-8 space-y-3">
                <h2 className="flex items-center gap-2 text-sm font-semibold uppercase tracking-wide text-on-surface/50">
                    <Icon name="pending_actions" className="text-base" />
                    {t('À compléter')}
                </h2>
                {pending.length === 0 ? (
                    <p className="rounded-studentlink border border-dashed border-line p-6 text-center text-sm text-on-surface/60">
                        {t('Aucune évaluation en attente.')}
                    </p>
                ) : (
                    pending.map((evaluation) => (
                        <SetCard key={`${evaluation.type}-${evaluation.id}`} evaluation={evaluation} />
                    ))
                )}
            </section>

            {completed.length > 0 && (
                <section className="space-y-3">
                    <h2 className="flex items-center gap-2 text-sm font-semibold uppercase tracking-wide text-on-surface/50">
                        <Icon name="check_circle" className="text-base" />
                        {t('Terminées')}
                    </h2>
                    {completed.map((evaluation) => (
                        <SetCard key={`${evaluation.type}-${evaluation.id}`} evaluation={evaluation} />
                    ))}
                </section>
            )}
        </StudentLayout>
    );
}
