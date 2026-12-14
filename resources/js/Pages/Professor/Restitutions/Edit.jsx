import FlashMessage from '@/Components/FlashMessage';
import InputError from '@/Components/InputError';
import Modal from '@/Components/Modal';
import PrimaryButton from '@/Components/PrimaryButton';
import TextInput from '@/Components/TextInput';
import ProfessorLayout from '@/Layouts/ProfessorLayout';
import { useT } from '@/i18n';
import { Head, Link, useForm } from '@inertiajs/react';
import { useState } from 'react';

function errorText(error) {
    if (!error) {
        return '';
    }

    return Array.isArray(error) ? error.filter(Boolean).join(' ') : error;
}

function emptyPair() {
    return { consultant_group_id: '', direction_group_id: '' };
}

export default function Edit({
    project,
    groups,
    rounds,
    consultant_criteria: consultantCriteria,
    direction_criteria: directionCriteria,
}) {
    const t = useT();
    const [confirmLaunch, setConfirmLaunch] = useState(false);
    const { data, setData, put, post, processing, errors } = useForm({
        rounds,
        consultant_criteria: consultantCriteria,
        direction_criteria: directionCriteria,
    });

    const locked = project.launched;
    const distinctSubjects = new Set(
        groups.filter((group) => group.subject_key).map((group) => group.subject_key),
    ).size;

    const updateCriterion = (key, index, label) => {
        const criteria = data[key].map((criterion, criterionIndex) =>
            criterionIndex === index ? { ...criterion, label } : criterion,
        );
        setData(key, criteria);
    };

    const addCriterion = (key) => {
        setData(key, [...data[key], { id: null, label: '' }]);
    };

    const removeCriterion = (key, index) => {
        setData(
            key,
            data[key].filter((_, criterionIndex) => criterionIndex !== index),
        );
    };

    const updatePair = (roundIndex, pairIndex, field, value) => {
        const next = data.rounds.map((round, currentRound) => {
            if (currentRound !== roundIndex) {
                return round;
            }

            return {
                pairs: round.pairs.map((pair, currentPair) =>
                    currentPair === pairIndex ? { ...pair, [field]: value } : pair,
                ),
            };
        });
        setData('rounds', next);
    };

    const addPair = (roundIndex) => {
        const next = data.rounds.map((round, currentRound) =>
            currentRound === roundIndex
                ? { pairs: [...round.pairs, emptyPair()] }
                : round,
        );
        setData('rounds', next);
    };

    const removePair = (roundIndex, pairIndex) => {
        const next = data.rounds.map((round, currentRound) => {
            if (currentRound !== roundIndex) {
                return round;
            }

            const pairs = round.pairs.filter((_, currentPair) => currentPair !== pairIndex);

            return { pairs: pairs.length ? pairs : [emptyPair()] };
        });
        setData('rounds', next);
    };

    const addRound = () => {
        setData('rounds', [...data.rounds, { pairs: [emptyPair()] }]);
    };

    const removeRound = (roundIndex) => {
        const next = data.rounds.filter((_, currentRound) => currentRound !== roundIndex);
        setData('rounds', next.length ? next : [{ pairs: [emptyPair()] }]);
    };

    const submit = (event) => {
        event.preventDefault();

        if (locked) {
            return;
        }

        put(route('professor.restitutions.update', project.id));
    };

    const launch = () => {
        post(route('professor.restitutions.launch', project.id), {
            onFinish: () => setConfirmLaunch(false),
        });
    };

    return (
        <ProfessorLayout title={t('Restitution')}>
            <Head title={t('Restitution')} />
            <FlashMessage />

            <p className="mb-2 text-sm text-on-surface/60">
                {project.course} · {project.title}
            </p>
            {!locked && (
                <p className="mb-6 max-w-2xl text-sm text-on-surface/80">
                    {t('Préparez les manches, puis lancez. Tant que la restitution n\'est pas lancée, les étudiants ne voient ni l\'appariement, ni le sujet de l\'autre équipe.')}
                </p>
            )}
            {!locked && (
                <p className="mb-6 max-w-2xl border-l-4 border-secondary pl-3 text-sm text-on-surface/80">
                    {t('Enregistrer retire l\'évaluation inter-groupe automatique de ce projet. L\'évaluation entre coéquipiers reste sur la grille intra-groupe.')}
                </p>
            )}
            {locked && (
                <p className="mb-6 max-w-2xl border-l-4 border-tertiary pl-3 text-sm text-on-surface/80">
                    {t('Restitution lancée le :date. Les équipes voient leur rôle. La grille intra-groupe reste modifiable.', {
                        date: project.launched_at,
                    })}
                </p>
            )}

            <section className="mb-8 grid gap-4 lg:grid-cols-3">
                <article className="rounded-studentlink border border-line bg-card p-4">
                    <h2 className="font-semibold text-on-surface">{t('Grille intra-groupe')}</h2>
                    <p className="mt-2 text-sm text-on-surface/70">
                        {t('Les coéquipiers se notent entre eux. Les poids totalisent 100.')}
                    </p>
                    <p className="mt-2 text-sm text-on-surface/60">
                        {project.intra.criteria_count > 1
                            ? t(':count critères', { count: project.intra.criteria_count })
                            : t(':count critère', { count: project.intra.criteria_count })}
                    </p>
                    <Link
                        href={route('professor.rubrics.edit', project.id)}
                        className="mt-4 inline-flex text-sm font-semibold underline decoration-rose underline-offset-2"
                    >
                        {t('Régler la grille intra-groupe')}
                    </Link>
                </article>
                <GridCard
                    title={t('Grille A')}
                    text={t('L\'équipe direction note la prestation consultante, de 1 à 4.')}
                    criteria={data.consultant_criteria}
                    error={errorText(errors.consultant_criteria)}
                    locked={locked}
                    onChange={(index, label) => updateCriterion('consultant_criteria', index, label)}
                    onAdd={() => addCriterion('consultant_criteria')}
                    onRemove={(index) => removeCriterion('consultant_criteria', index)}
                />
                <GridCard
                    title={t('Grille B')}
                    text={t('L\'équipe consultante note le jeu de la direction, de 1 à 4.')}
                    criteria={data.direction_criteria}
                    error={errorText(errors.direction_criteria)}
                    locked={locked}
                    onChange={(index, label) => updateCriterion('direction_criteria', index, label)}
                    onAdd={() => addCriterion('direction_criteria')}
                    onRemove={(index) => removeCriterion('direction_criteria', index)}
                />
            </section>

            <form onSubmit={submit} className="max-w-3xl space-y-6">
                <div className="flex items-end justify-between gap-3">
                    <h2 className="font-semibold text-on-surface">{t('Appariement')}</h2>
                    {!locked && (
                        <button
                            type="button"
                            onClick={addRound}
                            className="text-sm font-semibold text-on-surface underline decoration-rose underline-offset-2"
                        >
                            {t('Ajouter une manche')}
                        </button>
                    )}
                </div>

                {groups.length < 2 && (
                    <p className="text-sm text-on-surface/70">
                        {t('Aucune équipe. Déposez les sujets du projet avant d\'apparier.')}
                    </p>
                )}
                {groups.length >= 2 && distinctSubjects < 2 && (
                    <p className="text-sm text-on-surface/70">
                        {t('Il faut au moins deux équipes portant des sujets différents.')}
                    </p>
                )}

                {data.rounds.map((round, roundIndex) => (
                    <section
                        key={roundIndex}
                        className="space-y-4 rounded-studentlink border border-line bg-card p-4"
                    >
                        <div className="flex items-center justify-between gap-3">
                            <h3 className="font-medium text-on-surface">
                                {t('Manche :round', { round: roundIndex + 1 })}
                            </h3>
                            {!locked && data.rounds.length > 1 && (
                                <button
                                    type="button"
                                    onClick={() => removeRound(roundIndex)}
                                    className="text-sm text-red-600"
                                >
                                    {t('Retirer la manche')}
                                </button>
                            )}
                        </div>

                        {round.pairs.map((pair, pairIndex) => (
                            <div
                                key={pairIndex}
                                className="grid gap-3 sm:grid-cols-[1fr_1fr_auto]"
                            >
                                <TeamSelect
                                    label={t('Équipe consultante')}
                                    value={pair.consultant_group_id}
                                    groups={groups}
                                    disabled={locked}
                                    onChange={(value) =>
                                        updatePair(roundIndex, pairIndex, 'consultant_group_id', value)
                                    }
                                />
                                <TeamSelect
                                    label={t('Équipe direction')}
                                    value={pair.direction_group_id}
                                    groups={groups}
                                    disabled={locked}
                                    onChange={(value) =>
                                        updatePair(roundIndex, pairIndex, 'direction_group_id', value)
                                    }
                                />
                                {!locked && (
                                    <button
                                        type="button"
                                        onClick={() => removePair(roundIndex, pairIndex)}
                                        className="self-end pb-2 text-sm text-red-600"
                                    >
                                        {t('Retirer la paire')}
                                    </button>
                                )}
                            </div>
                        ))}

                        {!locked && (
                            <button
                                type="button"
                                onClick={() => addPair(roundIndex)}
                                className="text-sm font-semibold text-on-surface underline decoration-rose underline-offset-2"
                            >
                                {t('Ajouter une paire')}
                            </button>
                        )}
                    </section>
                ))}

                <InputError message={errorText(errors.rounds)} />
                <InputError message={errorText(errors.launch)} />

                {!locked && (
                    <div className="flex flex-wrap gap-3">
                        <PrimaryButton disabled={processing}>
                            {t('Enregistrer l\'appariement')}
                        </PrimaryButton>
                        <button
                            type="button"
                            onClick={() => setConfirmLaunch(true)}
                            disabled={processing}
                            className="sl-btn-secondary"
                        >
                            {t('Lancer la restitution')}
                        </button>
                        <Link
                            href={route('dashboard')}
                            className="inline-flex items-center rounded-studentlink border border-line px-4 py-2 text-sm text-on-surface"
                        >
                            {t('Annuler')}
                        </Link>
                    </div>
                )}

                {locked && (
                    <Link
                        href={route('dashboard')}
                        className="inline-flex items-center rounded-studentlink border border-line px-4 py-2 text-sm text-on-surface"
                    >
                        {t('Retour')}
                    </Link>
                )}
            </form>

            <Modal show={confirmLaunch && !locked} maxWidth="md" onClose={() => setConfirmLaunch(false)}>
                <div className="p-6">
                    <h2 className="text-lg font-medium text-on-surface">
                        {t('Lancer la restitution')}
                    </h2>
                    <p className="mt-2 text-sm text-on-surface/70">
                        {t('Le lancement montre à chaque équipe son rôle. La direction peut alors télécharger le sujet des consultants. Cette étape ne se défait pas.')}
                    </p>
                    <InputError message={errorText(errors.launch) || errorText(errors.rounds)} className="mt-2" />
                    <div className="mt-6 flex justify-end gap-3">
                        <button
                            type="button"
                            onClick={() => setConfirmLaunch(false)}
                            className="text-sm text-on-surface/60"
                        >
                            {t('Annuler')}
                        </button>
                        <PrimaryButton disabled={processing} onClick={launch}>
                            {t('Confirmer le lancement')}
                        </PrimaryButton>
                    </div>
                </div>
            </Modal>
        </ProfessorLayout>
    );
}

function GridCard({ title, text, criteria, error, locked, onChange, onAdd, onRemove }) {
    const t = useT();

    return (
        <article className="rounded-studentlink border border-line bg-card p-4">
            <h2 className="font-semibold text-on-surface">{title}</h2>
            <p className="mt-2 text-sm text-on-surface/70">{text}</p>
            <div className="mt-4 space-y-3">
                {criteria.map((criterion, index) => (
                    <div key={criterion.id ?? `new-${index}`} className="flex items-start gap-2">
                        {locked ? (
                            <p className="text-sm text-on-surface">{criterion.label}</p>
                        ) : (
                            <>
                                <TextInput
                                    value={criterion.label}
                                    onChange={(event) => onChange(index, event.target.value)}
                                    className="w-full"
                                    placeholder={t('Critère')}
                                />
                                <button
                                    type="button"
                                    onClick={() => onRemove(index)}
                                    className="shrink-0 pt-2 text-sm text-red-600"
                                >
                                    {t('Suppr.')}
                                </button>
                            </>
                        )}
                    </div>
                ))}
            </div>
            {error && <p className="mt-2 text-sm text-red-600">{error}</p>}
            {!locked && (
                <button
                    type="button"
                    onClick={onAdd}
                    className="mt-3 text-sm font-semibold text-on-surface underline decoration-rose underline-offset-2"
                >
                    {t('+ Ajouter un critère')}
                </button>
            )}
        </article>
    );
}

function TeamSelect({ label, value, groups, disabled, onChange }) {
    const t = useT();

    return (
        <label className="block text-sm text-on-surface">
            <span className="font-medium">{label}</span>
            <select
                value={String(value ?? '')}
                disabled={disabled}
                onChange={(event) => onChange(event.target.value)}
                className="mt-1 w-full rounded-studentlink border border-line bg-card px-3 py-2 text-sm text-on-surface disabled:opacity-70"
            >
                <option value="">{t('Choisir une équipe')}</option>
                {groups.map((group) => (
                    <option key={group.id} value={String(group.id)} disabled={!group.subject_available}>
                        {group.name}
                        {' · '}
                        {group.subject_available
                            ? group.subject_name
                            : t('Sujet manquant')}
                        {group.members_count > 1
                            ? ` · ${t(':count membres', { count: group.members_count })}`
                            : ` · ${t(':count membre', { count: group.members_count })}`}
                    </option>
                ))}
            </select>
        </label>
    );
}
