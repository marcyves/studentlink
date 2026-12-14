import FlashMessage from '@/Components/FlashMessage';
import PrimaryButton from '@/Components/PrimaryButton';
import TextInput from '@/Components/TextInput';
import ProfessorLayout from '@/Layouts/ProfessorLayout';
import { useT } from '@/i18n';
import { Head, Link, useForm } from '@inertiajs/react';

export default function Edit({ project, rubric, restitutionActive = false }) {
    const t = useT();
    const { data, setData, put, processing, errors } = useForm({
        name: rubric.name,
        criteria: rubric.criteria.length
            ? rubric.criteria
            : [{ label: '', weight: 100, max_score: 5 }],
    });

    const updateCriterion = (index, field, value) => {
        const criteria = [...data.criteria];
        criteria[index] = { ...criteria[index], [field]: value };
        setData('criteria', criteria);
    };

    const addCriterion = () => {
        setData('criteria', [
            ...data.criteria,
            { label: '', weight: 10, max_score: 5 },
        ]);
    };

    const removeCriterion = (index) => {
        setData(
            'criteria',
            data.criteria.filter((_, i) => i !== index),
        );
    };

    const totalWeight = data.criteria.reduce(
        (sum, c) => sum + Number(c.weight || 0),
        0,
    );
    const weightsAreValid = totalWeight === 100;
    const criteriaError = Array.isArray(errors.criteria)
        ? errors.criteria[0]
        : errors.criteria;
    const fieldErrors = Object.entries(errors)
        .filter(([key]) => key.startsWith('criteria.'))
        .flatMap(([, message]) => (Array.isArray(message) ? message : [message]))
        .filter(Boolean);

    return (
        <ProfessorLayout title={t('Configuration des grilles')}>
            <Head title={t('Configuration des grilles')} />
            <FlashMessage />

            <p className="mb-6 text-sm text-on-surface/60">
                {project.course} · {project.title}
            </p>

            {restitutionActive && (
                <p className="mb-6 border-l-4 border-primary-container pl-3 text-sm text-on-surface/80">
                    {t('Cette grille sert à l\'évaluation intra-groupe. Les grilles A et B de la restitution se règlent à part.')}{' '}
                    <Link
                        href={route('professor.restitutions.edit', project.id)}
                        className="font-semibold underline decoration-rose underline-offset-2"
                    >
                        {t('Restitution')}
                    </Link>
                </p>
            )}

            <form
                onSubmit={(e) => {
                    e.preventDefault();
                    if (!weightsAreValid) {
                        return;
                    }
                    put(route('professor.rubrics.update', project.id));
                }}
                className="max-w-2xl space-y-6"
            >
                <div>
                    <label className="text-sm font-medium text-on-surface">
                        {t('Nom de la grille')}
                    </label>
                    <TextInput
                        value={data.name}
                        onChange={(e) => setData('name', e.target.value)}
                        className="mt-1 w-full"
                    />
                </div>

                <div className="space-y-4">
                    <div className="flex items-center justify-between">
                        <h2 className="font-medium text-on-surface">{t('Critères')}</h2>
                        <p
                            className={`text-sm ${
                                weightsAreValid
                                    ? 'text-tertiary'
                                    : 'text-red-600'
                            }`}
                        >
                            {t('Poids total : :total %', { total: totalWeight })}
                        </p>
                    </div>

                    {data.criteria.map((criterion, index) => (
                        <div
                            key={index}
                            className="grid gap-3 rounded-studentlink border border-line bg-card p-4 sm:grid-cols-[1fr_100px_100px_auto]"
                        >
                            <TextInput
                                value={criterion.label}
                                onChange={(e) =>
                                    updateCriterion(index, 'label', e.target.value)
                                }
                                placeholder={t('Critère')}
                            />
                            <TextInput
                                type="number"
                                min="1"
                                max="100"
                                value={criterion.weight}
                                onChange={(e) =>
                                    updateCriterion(index, 'weight', e.target.value)
                                }
                                placeholder={t('Poids %')}
                            />
                            <TextInput
                                type="number"
                                min="1"
                                max="10"
                                value={criterion.max_score}
                                onChange={(e) =>
                                    updateCriterion(
                                        index,
                                        'max_score',
                                        e.target.value,
                                    )
                                }
                                placeholder={t('Max')}
                            />
                            <button
                                type="button"
                                onClick={() => removeCriterion(index)}
                                className="text-sm text-red-600"
                            >
                                {t('Suppr.')}
                            </button>
                        </div>
                    ))}

                    {!weightsAreValid && (
                        <p className="text-sm text-red-600">
                            {t('La somme des poids doit être égale à 100.')}
                        </p>
                    )}

                    {weightsAreValid && criteriaError && (
                        <p className="text-sm text-red-600">{criteriaError}</p>
                    )}

                    {weightsAreValid &&
                        fieldErrors.map((message, index) => (
                            <p key={`${index}-${message}`} className="text-sm text-red-600">
                                {message}
                            </p>
                        ))}

                    <button
                        type="button"
                        onClick={addCriterion}
                        className="text-sm font-semibold text-on-surface underline decoration-rose underline-offset-2"
                    >
                        {t('+ Ajouter un critère')}
                    </button>
                </div>

                <div className="flex gap-3">
                    <PrimaryButton disabled={processing || !weightsAreValid}>
                        {t('Enregistrer')}
                    </PrimaryButton>
                    <Link
                        href={route('dashboard')}
                        className="inline-flex items-center rounded-studentlink border border-line px-4 py-2 text-sm text-on-surface"
                    >
                        {t('Annuler')}
                    </Link>
                </div>
            </form>
        </ProfessorLayout>
    );
}
