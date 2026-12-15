import FlashMessage from '@/Components/FlashMessage';
import Icon from '@/Components/Icon';
import InputError from '@/Components/InputError';
import InputLabel from '@/Components/InputLabel';
import Modal from '@/Components/Modal';
import PrimaryButton from '@/Components/PrimaryButton';
import RichText from '@/Components/RichText';
import RichTextEditor from '@/Components/RichTextEditor';
import TextInput from '@/Components/TextInput';
import ProfessorLayout from '@/Layouts/ProfessorLayout';
import { useT } from '@/i18n';
import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';

function IconAction({ label, icon, onClick, disabled = false, tone = 'primary' }) {
    const toneClass =
        tone === 'danger'
            ? 'text-red-700 hover:bg-red-50'
            : 'text-primary-container hover:bg-surface-container';

    return (
        <button
            type="button"
            onClick={onClick}
            disabled={disabled}
            title={label}
            aria-label={label}
            className={`inline-flex h-9 w-9 items-center justify-center rounded-studentlink ${toneClass} focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-rose focus-visible:ring-offset-2 focus-visible:ring-offset-surface disabled:opacity-40`}
        >
            <Icon name={icon} className="text-xl" />
        </button>
    );
}

function CreateCourseForm({ initiallyOpen = false }) {
    const t = useT();
    const { data, setData, post, processing, errors, reset } = useForm({
        title: '',
        description: '',
        code: '',
        join_code: '',
    });
    const [open, setOpen] = useState(
        () =>
            initiallyOpen ||
            Boolean(
                errors.title ||
                    errors.description ||
                    errors.code ||
                    errors.join_code,
            ),
    );

    const submit = (e) => {
        e.preventDefault();

        post(route('professor.courses.store'), {
            preserveScroll: true,
            onSuccess: () => {
                reset();
                setOpen(false);
            },
        });
    };

    if (!open) {
        return (
            <div className="mb-8">
                <button
                    type="button"
                    onClick={() => setOpen(true)}
                    className="sl-btn"
                >
                    <Icon name="add" className="text-base" />
                    {t('Nouveau cours')}
                </button>
            </div>
        );
    }

    return (
        <form
            onSubmit={submit}
            className="mb-8 space-y-4 rounded-studentlink border border-line bg-card p-4"
        >
            <div>
                <h2 className="text-sm font-semibold text-on-surface">{t('Nouveau cours')}</h2>
                <p className="mt-1 text-xs text-on-surface/60">
                    {t("Les étudiants rejoignent le cours avec le code d'inscription.")}
                </p>
            </div>

            <div>
                <InputLabel htmlFor="course-title" value={t('Titre')} />
                <TextInput
                    id="course-title"
                    value={data.title}
                    onChange={(e) => setData('title', e.target.value)}
                    className="mt-1 block w-full"
                    required
                />
                <InputError message={errors.title} className="mt-2" />
            </div>

            <div>
                <InputLabel htmlFor="course-description" value={t('Description')} />
                <RichTextEditor
                    id="course-description"
                    value={data.description}
                    onChange={(html) => setData('description', html)}
                    placeholder={t('Décrivez le cours…')}
                />
                <InputError message={errors.description} className="mt-2" />
            </div>

            <div className="grid gap-4 sm:grid-cols-2">
                <div>
                    <InputLabel htmlFor="course-code" value={t('Code du cours')} />
                    <TextInput
                        id="course-code"
                        value={data.code}
                        onChange={(e) => setData('code', e.target.value)}
                        placeholder="MPWD-2026"
                        className="mt-1 block w-full"
                        required
                    />
                    <InputError message={errors.code} className="mt-2" />
                </div>
                <div>
                    <InputLabel htmlFor="course-join-code" value={t("Code d'inscription")} />
                    <TextInput
                        id="course-join-code"
                        value={data.join_code}
                        onChange={(e) => setData('join_code', e.target.value)}
                        placeholder="JOIN2026"
                        className="mt-1 block w-full"
                        required
                    />
                    <InputError message={errors.join_code} className="mt-2" />
                </div>
            </div>

            <div className="flex items-center gap-3">
                <PrimaryButton disabled={processing}>{t('Créer le cours')}</PrimaryButton>
                {!initiallyOpen && (
                    <button
                        type="button"
                        onClick={() => setOpen(false)}
                        className="text-sm text-on-surface/60"
                    >
                        {t('Annuler')}
                    </button>
                )}
            </div>
        </form>
    );
}

function DeliverableTypeSelect({ id, value, onChange, types }) {
    return (
        <select
            id={id}
            value={value}
            onChange={onChange}
            className="mt-1 block w-full rounded-studentlink border-line shadow-sm focus:border-cyan focus:ring-cyan"
            required
        >
            {types.map((type) => (
                <option key={type.value} value={type.value}>
                    {type.label}
                </option>
            ))}
        </select>
    );
}

function createProjectHasErrors(errors = {}) {
    return Boolean(
        errors.starts_at ||
            errors.ends_at ||
            errors.deliverable_type ||
            errors.subject ||
            errors.subjects ||
            errors.groups_per_subject ||
            errors.subject_mode ||
            Object.keys(errors).some((key) => key.startsWith('subjects.')),
    );
}

function CreateProjectForm({ course, deliverableTypes, open, onOpenChange }) {
    const t = useT();
    const { maxUploadMegabytes } = usePage().props;
    const { data, setData, post, processing, errors, reset, transform } = useForm({
        title: '',
        description: '',
        deliverable_type: 'none',
        subject_mode: 'shared',
        subject: null,
        groups_per_subject: '',
        subjects: [],
        starts_at: '',
        ends_at: '',
    });
    const perSubject = positiveCount(data.groups_per_subject);
    const subjectFileCount = Array.isArray(data.subjects) ? data.subjects.length : 0;

    const submit = (e) => {
        e.preventDefault();
        transform((payload) =>
            payload.subject_mode === 'per_group'
                ? { ...payload, subject: null }
                : { ...payload, subjects: [], groups_per_subject: '' },
        );
        post(route('professor.courses.projects.store', course.id), {
            preserveScroll: true,
            forceFormData: true,
            onSuccess: () => {
                reset();
                onOpenChange(false);
            },
        });
    };

    if (!open) {
        return null;
    }

    return (
        <form
            onSubmit={submit}
            className="mb-4 space-y-4 rounded-studentlink border border-dashed border-line bg-card p-4"
        >
            <h3 className="text-sm font-semibold text-on-surface">{t('Nouveau projet')}</h3>

            <div className="grid gap-4 lg:grid-cols-2 lg:gap-6">
                <div className="space-y-3">
                    <div>
                        <InputLabel htmlFor={`project-title-${course.id}`} value={t('Titre')} />
                        <TextInput
                            id={`project-title-${course.id}`}
                            value={data.title}
                            onChange={(e) => setData('title', e.target.value)}
                            className="mt-1 block w-full"
                            required
                        />
                        <InputError message={errors.title} className="mt-2" />
                    </div>

                    <div>
                        <InputLabel
                            htmlFor={`project-description-${course.id}`}
                            value={t('Description')}
                        />
                        <RichTextEditor
                            id={`project-description-${course.id}`}
                            value={data.description}
                            onChange={(html) => setData('description', html)}
                            placeholder={t('Décrivez le projet…')}
                            contentClassName="lg:min-h-48"
                        />
                        <InputError message={errors.description} className="mt-2" />
                    </div>
                </div>

                <div className="space-y-3">
                    <div>
                        <InputLabel
                            htmlFor={`project-deliverable-${course.id}`}
                            value={t('Type de livrable')}
                        />
                        <DeliverableTypeSelect
                            id={`project-deliverable-${course.id}`}
                            value={data.deliverable_type}
                            types={deliverableTypes}
                            onChange={(e) => setData('deliverable_type', e.target.value)}
                        />
                        <InputError message={errors.deliverable_type} className="mt-2" />
                    </div>

                    <fieldset>
                        <legend className="text-sm font-medium text-on-surface">
                            {t('Sujet du projet')}
                        </legend>
                        <div className="mt-2 space-y-2">
                            {[
                                {
                                    value: 'shared',
                                    label: t('Sujet unique'),
                                    hint: t(
                                        'Un fichier pour tous les groupes. Les étudiants créent leurs groupes.',
                                    ),
                                },
                                {
                                    value: 'per_group',
                                    label: t('Sujets par groupe'),
                                    hint: t(
                                        'Vous indiquez combien de groupes partagent chaque sujet. L\'application crée les groupes à partir des fichiers.',
                                    ),
                                },
                            ].map((mode) => (
                                <label
                                    key={mode.value}
                                    className="flex cursor-pointer gap-2 rounded-studentlink border border-line p-3"
                                >
                                    <input
                                        type="radio"
                                        name={`subject-mode-${course.id}`}
                                        value={mode.value}
                                        checked={data.subject_mode === mode.value}
                                        onChange={() =>
                                            setData({
                                                ...data,
                                                subject_mode: mode.value,
                                                subject:
                                                    mode.value === 'shared' ? data.subject : null,
                                            })
                                        }
                                        className="mt-1 border-line text-primary-container focus:ring-cyan"
                                    />
                                    <span>
                                        <span className="block text-sm font-medium text-on-surface">
                                            {mode.label}
                                        </span>
                                        <span className="mt-1 block text-xs text-on-surface/60">
                                            {mode.hint}
                                        </span>
                                    </span>
                                </label>
                            ))}
                        </div>
                        <InputError message={errors.subject_mode} className="mt-2" />
                    </fieldset>

                    {data.subject_mode === 'shared' ? (
                        <div>
                            <InputLabel
                                htmlFor={`project-subject-${course.id}`}
                                value={t('Fichier du sujet')}
                            />
                            <input
                                id={`project-subject-${course.id}`}
                                type="file"
                                onChange={(e) => setData('subject', e.target.files?.[0] ?? null)}
                                className="mt-1 block w-full text-sm text-on-surface/80"
                            />
                            <p className="mt-1 text-xs text-on-surface/60">
                                {t('Vous pouvez le déposer maintenant ou plus tard. Taille maximale : :limit Mo.', {
                                    limit: maxUploadMegabytes,
                                })}
                            </p>
                            <InputError message={errors.subject} className="mt-2" />
                        </div>
                    ) : (
                        <div className="space-y-3">
                            <div>
                                <InputLabel
                                    htmlFor={`groups-per-subject-${course.id}`}
                                    value={t('Groupes par sujet')}
                                />
                                <TextInput
                                    id={`groups-per-subject-${course.id}`}
                                    type="number"
                                    min="1"
                                    max="20"
                                    step="1"
                                    inputMode="numeric"
                                    value={data.groups_per_subject}
                                    onChange={(e) => setData('groups_per_subject', e.target.value)}
                                    className="mt-1 block w-full"
                                    placeholder="2"
                                    required
                                />
                                <p className="mt-1 text-xs text-on-surface/60">
                                    {t(
                                        'Combien de groupes sont créés avec chaque sujet. 4 fichiers et 2 groupes par sujet créent 8 groupes : chaque fichier est utilisé par 2 groupes.',
                                    )}
                                </p>
                                <InputError message={errors.groups_per_subject} className="mt-2" />
                            </div>
                            <div>
                                <InputLabel
                                    htmlFor={`project-subjects-${course.id}`}
                                    value={t('Fichiers des sujets')}
                                />
                                <input
                                    id={`project-subjects-${course.id}`}
                                    type="file"
                                    multiple
                                    onChange={(e) =>
                                        setData('subjects', Array.from(e.target.files ?? []))
                                    }
                                    className="mt-1 block w-full text-sm text-on-surface/80"
                                    required
                                />
                                <p className="mt-1 text-xs text-on-surface/60">
                                    {t('Taille maximale : :limit Mo.', { limit: maxUploadMegabytes })}
                                </p>
                                <InputError
                                    message={fieldError(errors, 'subjects')}
                                    className="mt-2"
                                />
                            </div>
                            {perSubject && subjectFileCount > 0 && (
                                <p className="text-sm font-medium text-on-surface">
                                    {assignmentPreview(t, subjectFileCount, perSubject)}
                                </p>
                            )}
                        </div>
                    )}

                    <div>
                        <InputLabel htmlFor={`project-start-${course.id}`} value={t('Début')} />
                        <TextInput
                            id={`project-start-${course.id}`}
                            type="date"
                            value={data.starts_at}
                            onChange={(e) => setData('starts_at', e.target.value)}
                            className="mt-1 block w-full"
                            required
                        />
                        <InputError message={errors.starts_at} className="mt-2" />
                    </div>

                    <div>
                        <InputLabel htmlFor={`project-end-${course.id}`} value={t('Fin')} />
                        <TextInput
                            id={`project-end-${course.id}`}
                            type="date"
                            value={data.ends_at}
                            onChange={(e) => setData('ends_at', e.target.value)}
                            className="mt-1 block w-full"
                            required
                        />
                        <InputError message={errors.ends_at} className="mt-2" />
                    </div>
                </div>
            </div>

            <div className="flex items-center gap-3">
                <PrimaryButton disabled={processing}>{t('Créer le projet')}</PrimaryButton>
                {course.projects.length > 0 && (
                    <button
                        type="button"
                        onClick={() => onOpenChange(false)}
                        className="text-sm text-on-surface/60"
                    >
                        {t('Annuler')}
                    </button>
                )}
            </div>
        </form>
    );
}

function EditCourseForm({ course }) {
    const t = useT();
    const { data, setData, put, processing, errors } = useForm({
        title: course.title,
        description: course.description ?? '',
        code: course.code,
        join_code: course.join_code,
    });
    const [open, setOpen] = useState(
        () =>
            Boolean(
                errors.title ||
                    errors.description ||
                    errors.code ||
                    errors.join_code,
            ),
    );

    const submit = (e) => {
        e.preventDefault();
        put(route('professor.courses.update', course.id), {
            preserveScroll: true,
            onSuccess: () => setOpen(false),
        });
    };

    if (!open) {
        return (
            <IconAction label={t('Modifier')} icon="edit" onClick={() => setOpen(true)} />
        );
    }

    return (
        <form
            onSubmit={submit}
            className="mt-3 w-full space-y-3 rounded-studentlink border border-line bg-card p-4"
        >
            <h3 className="text-sm font-semibold text-on-surface">{t('Modifier le cours')}</h3>
            <div>
                <InputLabel htmlFor={`edit-course-title-${course.id}`} value={t('Titre')} />
                <TextInput
                    id={`edit-course-title-${course.id}`}
                    value={data.title}
                    onChange={(e) => setData('title', e.target.value)}
                    className="mt-1 block w-full"
                    required
                />
                <InputError message={errors.title} className="mt-2" />
            </div>
            <div>
                <InputLabel
                    htmlFor={`edit-course-description-${course.id}`}
                    value={t('Description')}
                />
                <RichTextEditor
                    id={`edit-course-description-${course.id}`}
                    value={data.description}
                    onChange={(html) => setData('description', html)}
                    placeholder={t('Décrivez le cours…')}
                />
                <InputError message={errors.description} className="mt-2" />
            </div>
            <div className="grid gap-4 sm:grid-cols-2">
                <div>
                    <InputLabel htmlFor={`edit-course-code-${course.id}`} value={t('Code du cours')} />
                    <TextInput
                        id={`edit-course-code-${course.id}`}
                        value={data.code}
                        onChange={(e) => setData('code', e.target.value)}
                        className="mt-1 block w-full"
                        required
                    />
                    <InputError message={errors.code} className="mt-2" />
                </div>
                <div>
                    <InputLabel
                        htmlFor={`edit-course-join-${course.id}`}
                        value={t("Code d'inscription")}
                    />
                    <TextInput
                        id={`edit-course-join-${course.id}`}
                        value={data.join_code}
                        onChange={(e) => setData('join_code', e.target.value)}
                        className="mt-1 block w-full"
                        required
                    />
                    <InputError message={errors.join_code} className="mt-2" />
                </div>
            </div>
            <div className="flex items-center gap-3">
                <PrimaryButton disabled={processing}>{t('Enregistrer')}</PrimaryButton>
                <button
                    type="button"
                    onClick={() => setOpen(false)}
                    className="text-sm text-on-surface/60"
                >
                    {t('Annuler')}
                </button>
            </div>
        </form>
    );
}

function DeleteCourseControl({ course }) {
    const t = useT();
    const { delete: destroy, processing, errors, transform } = useForm({
        delete_students: false,
    });
    const [open, setOpen] = useState(false);

    const remove = (deleteStudents) => {
        transform(() => ({ delete_students: deleteStudents }));
        destroy(route('professor.courses.destroy', course.id), {
            preserveScroll: true,
            onSuccess: () => setOpen(false),
        });
    };

    return (
        <>
            <IconAction
                label={t('Effacer')}
                icon="delete"
                tone="danger"
                onClick={() => setOpen(true)}
                disabled={processing}
            />
            <Modal show={open} maxWidth="md" onClose={() => setOpen(false)}>
                <div className="p-6">
                    <h2 className="text-lg font-medium text-on-surface">
                        {course.is_empty ? t('Êtes-vous sûr ?') : t('Cours non vide')}
                    </h2>
                    {course.is_empty ? (
                        <p className="mt-2 text-sm text-on-surface/70">
                            {t("Ce cours n'a aucun projet. Faut-il aussi effacer les étudiants inscrits ? Ceux qui sont aussi dans un autre cours sont conservés.")}
                        </p>
                    ) : (
                        <p className="mt-2 text-sm text-on-surface/70">
                            {t("Supprimez d'abord les projets de ce cours. Rien n'a été effacé.")}
                        </p>
                    )}
                    <InputError message={errors.delete_students} className="mt-2" />
                    <div className="mt-6 flex flex-wrap justify-end gap-3">
                        <button
                            type="button"
                            onClick={() => setOpen(false)}
                            className="text-sm text-on-surface/60"
                        >
                            {t('Annuler')}
                        </button>
                        {course.is_empty && (
                            <>
                                <button
                                    type="button"
                                    onClick={() => remove(false)}
                                    disabled={processing}
                                    className="rounded-studentlink border border-red-300 bg-card px-3 py-2 text-sm font-medium text-red-700"
                                >
                                    {t('Effacer le cours seulement')}
                                </button>
                                <button
                                    type="button"
                                    onClick={() => remove(true)}
                                    disabled={processing}
                                    className="rounded-studentlink bg-red-700 px-3 py-2 text-sm font-medium text-white"
                                >
                                    {t('Effacer le cours et les étudiants')}
                                </button>
                            </>
                        )}
                    </div>
                </div>
            </Modal>
        </>
    );
}

function ProjectDeliverableForm({ project, deliverableTypes }) {
    const t = useT();
    const { data, setData, put, processing, errors } = useForm({
        deliverable_type: project.deliverable_type,
    });
    const [open, setOpen] = useState(() => Boolean(errors.deliverable_type));

    const submit = (e) => {
        e.preventDefault();
        put(route('professor.projects.deliverable.update', project.id), {
            preserveScroll: true,
            onSuccess: () => setOpen(false),
        });
    };

    if (!open) {
        return (
            <button type="button" onClick={() => setOpen(true)} className="sl-btn-secondary">
                <Icon name="edit" className="text-base" />
                {t('Modifier le livrable')}
            </button>
        );
    }

    return (
        <form
            onSubmit={submit}
            className="mt-3 w-full basis-full space-y-3 rounded-studentlink border border-line bg-card p-4"
        >
            <h4 className="text-sm font-semibold text-on-surface">{t('Livrable demandé')}</h4>
            <p className="text-xs text-on-surface/60">
                {t('Les groupes déjà enregistrés utilisent ce type.')}
            </p>
            <div>
                <InputLabel
                    htmlFor={`project-deliverable-required-${project.id}`}
                    value={t('Type de livrable')}
                />
                <DeliverableTypeSelect
                    id={`project-deliverable-required-${project.id}`}
                    value={data.deliverable_type}
                    types={deliverableTypes}
                    onChange={(e) => setData('deliverable_type', e.target.value)}
                />
                <InputError message={errors.deliverable_type} className="mt-2" />
            </div>
            <div className="flex items-center gap-3">
                <PrimaryButton disabled={processing}>{t('Enregistrer')}</PrimaryButton>
                <button
                    type="button"
                    onClick={() => setOpen(false)}
                    className="text-sm text-on-surface/60"
                >
                    {t('Annuler')}
                </button>
            </div>
        </form>
    );
}

function EditProjectForm({ project, deliverableTypes }) {
    const t = useT();
    const { data, setData, put, processing, errors } = useForm({
        title: project.title,
        description: project.description ?? '',
        deliverable_type: project.deliverable_type,
        starts_at: project.starts_on,
        ends_at: project.ends_on,
    });
    const [open, setOpen] = useState(
        () =>
            Boolean(
                errors.title ||
                    errors.description ||
                    errors.deliverable_type ||
                    errors.starts_at ||
                    errors.ends_at,
            ),
    );

    const submit = (e) => {
        e.preventDefault();
        put(route('professor.projects.update', project.id), {
            preserveScroll: true,
            onSuccess: () => setOpen(false),
        });
    };

    if (!open) {
        return (
            <IconAction label={t('Modifier')} icon="edit" onClick={() => setOpen(true)} />
        );
    }

    return (
        <form
            onSubmit={submit}
            className="mt-3 w-full space-y-3 rounded-studentlink border border-line bg-card p-4"
        >
            <h4 className="text-sm font-semibold text-on-surface">{t('Modifier le projet')}</h4>
            <div>
                <InputLabel htmlFor={`edit-project-title-${project.id}`} value={t('Titre')} />
                <TextInput
                    id={`edit-project-title-${project.id}`}
                    value={data.title}
                    onChange={(e) => setData('title', e.target.value)}
                    className="mt-1 block w-full"
                    required
                />
                <InputError message={errors.title} className="mt-2" />
            </div>
            <div>
                <InputLabel
                    htmlFor={`edit-project-description-${project.id}`}
                    value={t('Description')}
                />
                <RichTextEditor
                    id={`edit-project-description-${project.id}`}
                    value={data.description}
                    onChange={(html) => setData('description', html)}
                    placeholder={t('Décrivez le projet…')}
                />
                <InputError message={errors.description} className="mt-2" />
            </div>
            <div>
                <InputLabel
                    htmlFor={`edit-project-deliverable-${project.id}`}
                    value={t('Type de livrable')}
                />
                <DeliverableTypeSelect
                    id={`edit-project-deliverable-${project.id}`}
                    value={data.deliverable_type}
                    types={deliverableTypes}
                    onChange={(e) => setData('deliverable_type', e.target.value)}
                />
                <InputError message={errors.deliverable_type} className="mt-2" />
            </div>
            <div className="grid gap-4 sm:grid-cols-2">
                <div>
                    <InputLabel htmlFor={`edit-project-start-${project.id}`} value={t('Début')} />
                    <TextInput
                        id={`edit-project-start-${project.id}`}
                        type="date"
                        value={data.starts_at}
                        onChange={(e) => setData('starts_at', e.target.value)}
                        className="mt-1 block w-full"
                        required
                    />
                    <InputError message={errors.starts_at} className="mt-2" />
                </div>
                <div>
                    <InputLabel htmlFor={`edit-project-end-${project.id}`} value={t('Fin')} />
                    <TextInput
                        id={`edit-project-end-${project.id}`}
                        type="date"
                        value={data.ends_at}
                        onChange={(e) => setData('ends_at', e.target.value)}
                        className="mt-1 block w-full"
                        required
                    />
                    <InputError message={errors.ends_at} className="mt-2" />
                </div>
            </div>
            <div className="flex items-center gap-3">
                <PrimaryButton disabled={processing}>{t('Enregistrer')}</PrimaryButton>
                <button
                    type="button"
                    onClick={() => setOpen(false)}
                    className="text-sm text-on-surface/60"
                >
                    {t('Annuler')}
                </button>
            </div>
        </form>
    );
}

function DeleteProjectControl({ project }) {
    const t = useT();
    const { delete: destroy, processing, errors, transform } = useForm({
        purge: false,
    });
    const [open, setOpen] = useState(false);

    const remove = () => {
        transform(() => ({ purge: !project.is_empty }));
        destroy(route('professor.projects.destroy', project.id), {
            preserveScroll: true,
            onSuccess: () => setOpen(false),
        });
    };

    return (
        <>
            <IconAction
                label={t('Effacer')}
                icon="delete"
                tone="danger"
                onClick={() => setOpen(true)}
                disabled={processing}
            />
            <Modal show={open} maxWidth="md" onClose={() => setOpen(false)}>
                <div className="p-6">
                    <h2 className="text-lg font-medium text-on-surface">
                        {t('Êtes-vous sûr ?')}
                    </h2>
                    <p className="mt-2 text-sm text-on-surface/70">
                        {project.is_empty
                            ? t('Ce projet sera effacé.')
                            : t('Ce projet, ses groupes et ses livrables seront effacés. Les étudiants restent inscrits au cours et dans les autres projets.')}
                    </p>
                    <InputError message={errors.purge} className="mt-2" />
                    <div className="mt-6 flex justify-end gap-3">
                        <button
                            type="button"
                            onClick={() => setOpen(false)}
                            className="text-sm text-on-surface/60"
                        >
                            {t('Annuler')}
                        </button>
                        <button
                            type="button"
                            onClick={remove}
                            disabled={processing}
                            className="rounded-studentlink bg-red-700 px-3 py-2 text-sm font-medium text-white"
                        >
                            {project.is_empty ? t('Effacer') : t('Tout effacer')}
                        </button>
                    </div>
                </div>
            </Modal>
        </>
    );
}

function fileFieldClass() {
    return 'mt-1 block w-full text-sm text-on-surface/80';
}

function positiveCount(value) {
    const parsed = Number(value);

    return Number.isInteger(parsed) && parsed >= 1 && parsed <= 20 ? parsed : null;
}

function assignmentPreview(t, files, per) {
    const total = files * per;

    if (per === 1) {
        return t(':files fichiers : :total groupes seront créés, un sujet par groupe.', {
            files,
            total,
        });
    }

    return t(':files fichiers et :per groupes par sujet : :total groupes seront créés.', {
        files,
        per,
        total,
    });
}

function fieldError(errors, name) {
    if (errors[name]) {
        return errors[name];
    }

    const key = Object.keys(errors).find((entry) => entry.startsWith(`${name}.`));

    return key ? errors[key] : '';
}

function subjectChoices(groups) {
    const seen = new Map();

    groups.forEach((group) => {
        if (!group.subject?.available || !group.subject_share) {
            return;
        }

        const existing = seen.get(group.subject_share);

        if (existing) {
            existing.count += 1;
            return;
        }

        seen.set(group.subject_share, {
            id: group.id,
            name: group.subject.name || '',
            groupName: group.name,
            count: 1,
        });
    });

    return [...seen.values()];
}

function subjectChoiceLabel(t, choice, ambiguous) {
    const base =
        choice.count > 1
            ? `${choice.name} · ${t(':count groupes', { count: choice.count })}`
            : choice.name;

    return ambiguous ? `${base} · ${choice.groupName}` : base;
}

function subjectCohorts(groups) {
    const cohorts = [];
    const seen = new Map();

    groups.forEach((group) => {
        const key = group.subject_share || `solo-${group.id}`;

        if (!seen.has(key)) {
            const cohort = { key, groups: [] };
            seen.set(key, cohort);
            cohorts.push(cohort);
        }

        seen.get(key).groups.push(group);
    });

    return cohorts;
}

function SubjectTrashButton({ label, onClick }) {
    return (
        <button
            type="button"
            onClick={onClick}
            title={label}
            aria-label={label}
            className="ml-auto inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-studentlink text-on-surface/40 transition hover:bg-surface-container hover:text-rose focus:outline-none focus-visible:ring-2 focus-visible:ring-rose focus-visible:ring-offset-2 focus-visible:ring-offset-surface"
        >
            <Icon name="delete" className="text-lg" />
        </button>
    );
}

function SubjectDocumentRow({ href, name, onRemove, removeLabel }) {
    return (
        <div className="mt-2 flex w-full items-center gap-3">
            <a
                href={href}
                className="flex min-w-0 items-center gap-1 overflow-hidden text-sm font-medium text-primary underline decoration-rose/60 underline-offset-2 hover:decoration-rose"
            >
                <Icon name="download" className="shrink-0 text-base" />
                <span className="min-w-0 truncate">{name}</span>
            </a>
            {onRemove && <SubjectTrashButton label={removeLabel} onClick={onRemove} />}
        </div>
    );
}

function ProjectSubjectPanel({ project }) {
    const t = useT();
    const { maxUploadMegabytes } = usePage().props;
    const { data, setData, post, processing, errors, reset } = useForm({ subject: null });
    const remove = useForm({ confirm: true });
    const [confirmDelete, setConfirmDelete] = useState(false);
    const [inputKey, setInputKey] = useState(0);
    const available = Boolean(project.subject?.available);
    const removeLabel = t('Effacer le sujet');

    const upload = (e) => {
        e.preventDefault();
        post(route('professor.projects.subject.store', project.id), {
            preserveScroll: true,
            forceFormData: true,
            onSuccess: () => {
                reset();
                setInputKey((key) => key + 1);
            },
        });
    };

    return (
        <div className="border-b border-line px-4 py-3">
            <p className="flex items-center gap-1 text-sm font-medium text-on-surface">
                <Icon name="description" className="text-base text-primary-container" />
                {t('Sujet unique')}
            </p>
            <p className="mt-1 text-xs text-on-surface/60">
                {t("Tous les groupes de ce projet voient ce fichier. Ce n'est pas le livrable.")}
            </p>
            {available && (
                <SubjectDocumentRow
                    href={project.subject.url}
                    name={project.subject.name || t('Télécharger le sujet')}
                    onRemove={() => setConfirmDelete(true)}
                    removeLabel={removeLabel}
                />
            )}
            {!available && (
                <form onSubmit={upload} className="mt-3 flex flex-wrap items-end gap-3">
                    <div className="min-w-[12rem] flex-1">
                        <InputLabel
                            htmlFor={`subject-file-${project.id}`}
                            value={t('Fichier du sujet')}
                        />
                        <input
                            key={inputKey}
                            id={`subject-file-${project.id}`}
                            type="file"
                            onChange={(e) => setData('subject', e.target.files?.[0] ?? null)}
                            className={fileFieldClass()}
                            required
                        />
                        <p className="mt-1 text-xs text-on-surface/60">
                            {t('Taille maximale : :limit Mo.', { limit: maxUploadMegabytes })}
                        </p>
                        <InputError message={data.subject ? errors.subject : ''} className="mt-2" />
                    </div>
                    <PrimaryButton disabled={processing}>{t('Déposer le sujet')}</PrimaryButton>
                </form>
            )}
            <Modal show={confirmDelete} maxWidth="md" onClose={() => setConfirmDelete(false)}>
                <div className="p-6">
                    <h2 className="text-lg font-medium text-on-surface">{t('Êtes-vous sûr ?')}</h2>
                    <p className="mt-2 text-sm text-on-surface/70">
                        {t('Le fichier du sujet sera effacé. Les groupes et les livrables restent.')}
                    </p>
                    <InputError message={errors.confirm} className="mt-2" />
                    <div className="mt-6 flex justify-end gap-3">
                        <button
                            type="button"
                            onClick={() => setConfirmDelete(false)}
                            className="text-sm text-on-surface/60"
                        >
                            {t('Annuler')}
                        </button>
                        <button
                            type="button"
                            disabled={remove.processing}
                            onClick={() =>
                                remove.delete(route('professor.projects.subject.destroy', project.id), {
                                    preserveScroll: true,
                                    onSuccess: () => setConfirmDelete(false),
                                })
                            }
                            className="rounded-studentlink bg-red-700 px-3 py-2 text-sm font-medium text-white"
                        >
                            {t('Effacer le sujet')}
                        </button>
                    </div>
                </div>
            </Modal>
        </div>
    );
}

function AddSharedSubjectsForm({ project, idSuffix = '', onDone }) {
    const t = useT();
    const { maxUploadMegabytes } = usePage().props;
    const lockedCount = project.groups_per_subject;
    const { data, setData, post, processing, errors, reset } = useForm({
        groups_per_subject: lockedCount ?? '',
        subjects: [],
    });
    const [inputKey, setInputKey] = useState(0);
    const perSubject = lockedCount ?? positiveCount(data.groups_per_subject);
    const subjectFileCount = Array.isArray(data.subjects) ? data.subjects.length : 0;
    const fieldId = (name) => `${name}-${project.id}${idSuffix}`;

    const submit = (e) => {
        e.preventDefault();
        post(route('professor.projects.subjects.store', project.id), {
            preserveScroll: true,
            forceFormData: true,
            onSuccess: () => {
                reset();
                setInputKey((key) => key + 1);
                onDone?.();
            },
        });
    };

    return (
        <form onSubmit={submit} className="space-y-3">
            <h4 className="text-sm font-semibold text-on-surface">
                {project.groups.length > 0 ? t('Ajouter des sujets') : t('Créer les groupes')}
            </h4>
            <p className="text-xs text-on-surface/60">
                {lockedCount
                    ? t(
                          'Les nouveaux fichiers utilisent le même nombre : :per groupes par sujet.',
                          { per: lockedCount },
                      )
                    : t(
                          'Indiquez combien de groupes partagent chaque sujet, puis déposez les fichiers.',
                      )}
            </p>
            {!lockedCount && (
                <div>
                    <InputLabel
                        htmlFor={fieldId('add-groups-per-subject')}
                        value={t('Groupes par sujet')}
                    />
                    <TextInput
                        id={fieldId('add-groups-per-subject')}
                        type="number"
                        min="1"
                        max="20"
                        step="1"
                        inputMode="numeric"
                        value={data.groups_per_subject}
                        onChange={(e) => setData('groups_per_subject', e.target.value)}
                        className="mt-1 block w-full"
                        placeholder="2"
                        required
                    />
                    <InputError message={errors.groups_per_subject} className="mt-2" />
                </div>
            )}
            <div>
                <InputLabel htmlFor={fieldId('add-subjects')} value={t('Fichiers des sujets')} />
                <input
                    key={inputKey}
                    id={fieldId('add-subjects')}
                    type="file"
                    multiple
                    onChange={(e) => setData('subjects', Array.from(e.target.files ?? []))}
                    className={fileFieldClass()}
                    required
                />
                <p className="mt-1 text-xs text-on-surface/60">
                    {t('Taille maximale : :limit Mo.', { limit: maxUploadMegabytes })}
                </p>
                <InputError message={fieldError(errors, 'subjects')} className="mt-2" />
            </div>
            {perSubject && subjectFileCount > 0 && (
                <p className="text-sm font-medium text-on-surface">
                    {assignmentPreview(t, subjectFileCount, perSubject)}
                </p>
            )}
            <PrimaryButton disabled={processing}>
                {project.groups.length > 0 ? t('Ajouter des sujets') : t('Créer les groupes')}
            </PrimaryButton>
        </form>
    );
}

function AddProjectGroupForm({ project, onClose }) {
    const t = useT();
    const { maxUploadMegabytes } = usePage().props;
    const perGroup = project.subject_mode === 'per_group';
    const choices = perGroup ? subjectChoices(project.groups) : [];
    const { data, setData, post, processing, errors, reset, transform } = useForm({
        name: '',
        subject: null,
        existing_group_id: choices[0] ? String(choices[0].id) : '',
        subject_source: 'upload',
    });
    const [inputKey, setInputKey] = useState(0);
    const chooseExisting = perGroup && data.subject_source === 'existing' && choices.length > 0;
    const nameCounts = choices.reduce((counts, choice) => {
        counts.set(choice.name, (counts.get(choice.name) ?? 0) + 1);
        return counts;
    }, new Map());

    const submit = (e) => {
        e.preventDefault();
        transform((payload) => {
            if (!perGroup) {
                return { name: payload.name };
            }

            if (payload.subject_source === 'existing') {
                return {
                    name: payload.name,
                    existing_group_id: payload.existing_group_id,
                };
            }

            return {
                name: payload.name,
                subject: payload.subject,
            };
        });
        post(route('professor.projects.groups.store', project.id), {
            preserveScroll: true,
            preserveState: true,
            forceFormData: true,
            onSuccess: () => {
                reset();
                setInputKey((key) => key + 1);
                onClose();
            },
        });
    };

    return (
        <form onSubmit={submit} className="space-y-3">
            <div className="flex items-center justify-between gap-3">
                <h4 className="text-sm font-semibold text-on-surface">{t('Nouveau groupe')}</h4>
                <button type="button" onClick={onClose} className="text-sm text-on-surface/60">
                    {t('Annuler')}
                </button>
            </div>
            <p className="text-xs text-on-surface/60">
                {perGroup
                    ? choices.length > 0
                        ? t(
                              'Déposez un nouveau fichier ou choisissez un sujet déjà utilisé. Un seul groupe est ajouté. Les groupes déjà créés restent.',
                          )
                        : t(
                              'Déposez le fichier de sujet de ce groupe. Un seul groupe est ajouté. Les groupes déjà créés restent.',
                          )
                    : t(
                          'Ce groupe partage le fichier du projet. Les groupes déjà créés restent.',
                      )}
            </p>
            <div>
                <InputLabel htmlFor={`add-group-name-${project.id}`} value={t('Nom du groupe')} />
                <TextInput
                    id={`add-group-name-${project.id}`}
                    value={data.name}
                    onChange={(e) => setData('name', e.target.value)}
                    className="mt-1 block w-full"
                    required
                />
                <InputError message={errors.name} className="mt-2" />
            </div>
            {perGroup && choices.length > 0 && (
                <fieldset>
                    <legend className="text-sm font-medium text-on-surface">{t('Sujet du groupe')}</legend>
                    <div className="mt-2 space-y-2">
                        {[
                            { value: 'upload', label: t('Nouveau fichier') },
                            { value: 'existing', label: t('Sujet déjà utilisé') },
                        ].map((source) => (
                            <label
                                key={source.value}
                                className="flex cursor-pointer gap-2 rounded-studentlink border border-line p-3"
                            >
                                <input
                                    type="radio"
                                    name={`add-group-source-${project.id}`}
                                    value={source.value}
                                    checked={data.subject_source === source.value}
                                    onChange={() => setData('subject_source', source.value)}
                                    className="mt-1 border-line text-primary-container focus:ring-cyan"
                                />
                                <span className="text-sm font-medium text-on-surface">{source.label}</span>
                            </label>
                        ))}
                    </div>
                </fieldset>
            )}
            {perGroup && !chooseExisting && (
                <div>
                    <InputLabel htmlFor={`add-group-subject-${project.id}`} value={t('Fichier du sujet')} />
                    <input
                        key={inputKey}
                        id={`add-group-subject-${project.id}`}
                        type="file"
                        onChange={(e) => setData('subject', e.target.files?.[0] ?? null)}
                        className={fileFieldClass()}
                        required
                    />
                    <p className="mt-1 text-xs text-on-surface/60">
                        {t('Taille maximale : :limit Mo.', { limit: maxUploadMegabytes })}
                    </p>
                    <InputError message={errors.subject} className="mt-2" />
                </div>
            )}
            {chooseExisting && (
                <div>
                    <InputLabel
                        htmlFor={`add-group-existing-${project.id}`}
                        value={t('Sujet déjà utilisé')}
                    />
                    <select
                        id={`add-group-existing-${project.id}`}
                        value={data.existing_group_id}
                        onChange={(e) => setData('existing_group_id', e.target.value)}
                        className="mt-1 block w-full rounded-studentlink border-line shadow-sm focus:border-cyan focus:ring-cyan"
                        required
                    >
                        {choices.map((choice) => (
                            <option key={choice.id} value={choice.id}>
                                {subjectChoiceLabel(t, choice, (nameCounts.get(choice.name) ?? 0) > 1)}
                            </option>
                        ))}
                    </select>
                    <InputError message={errors.existing_group_id || errors.subject} className="mt-2" />
                </div>
            )}
            <PrimaryButton disabled={processing}>{t('Créer le groupe')}</PrimaryButton>
        </form>
    );
}

function GroupSubjectForm({ project, group, cohortSize = 1, embedded = false }) {
    const t = useT();
    const { maxUploadMegabytes } = usePage().props;
    const { data, setData, post, processing, errors, reset } = useForm({ subject: null });
    const remove = useForm({ confirm: true });
    const [confirmDelete, setConfirmDelete] = useState(false);
    const [inputKey, setInputKey] = useState(0);
    const available = Boolean(group.subject?.available);
    const removeLabel = t('Effacer le sujet');

    const upload = (e) => {
        e.preventDefault();
        post(route('professor.projects.groups.subject.store', [project.id, group.id]), {
            preserveScroll: true,
            forceFormData: true,
            onSuccess: () => {
                reset();
                setInputKey((key) => key + 1);
            },
        });
    };

    return (
        <div
            className={
                embedded
                    ? 'mb-3 border-b border-line pb-3'
                    : 'rounded-studentlink border border-line bg-surface-container/40 p-3'
            }
        >
            <p className="flex items-center gap-1 text-xs font-semibold uppercase tracking-wide text-on-surface/50">
                <Icon name="description" className="text-base" />
                {cohortSize > 1 ? t('Sujet partagé') : t('Sujet du groupe')}
            </p>
            <p className="mt-1 text-xs text-on-surface/60">
                {cohortSize > 1
                    ? t("Ce fichier est partagé par :count groupes. Ce n'est pas le livrable.", {
                          count: cohortSize,
                      })
                    : t("Seul ce groupe voit ce fichier. Ce n'est pas le livrable.")}
            </p>
            {available && (
                <SubjectDocumentRow
                    href={group.subject.url}
                    name={group.subject.name || t('Télécharger le sujet')}
                    onRemove={() => setConfirmDelete(true)}
                    removeLabel={removeLabel}
                />
            )}
            {!available && (
                <form onSubmit={upload} className="mt-3 space-y-2">
                    <InputLabel htmlFor={`group-subject-${group.id}`} value={t('Fichier du sujet')} />
                    <input
                        key={inputKey}
                        id={`group-subject-${group.id}`}
                        type="file"
                        onChange={(e) => setData('subject', e.target.files?.[0] ?? null)}
                        className={fileFieldClass()}
                        required
                    />
                    <p className="text-xs text-on-surface/60">
                        {t('Taille maximale : :limit Mo.', { limit: maxUploadMegabytes })}
                    </p>
                    <InputError message={data.subject ? errors.subject : ''} className="mt-2" />
                    <PrimaryButton disabled={processing}>{t('Déposer le sujet')}</PrimaryButton>
                </form>
            )}
            <Modal show={confirmDelete} maxWidth="md" onClose={() => setConfirmDelete(false)}>
                <div className="p-6">
                    <h2 className="text-lg font-medium text-on-surface">{t('Êtes-vous sûr ?')}</h2>
                    <p className="mt-2 text-sm text-on-surface/70">
                        {cohortSize > 1
                            ? t(
                                  'Ce fichier est partagé par :count groupes. Il sera effacé pour chacun. Les groupes et les livrables restent.',
                                  { count: cohortSize },
                              )
                            : t(
                                  'Le fichier du sujet de ce groupe sera effacé. Le groupe et son livrable restent.',
                              )}
                    </p>
                    <InputError message={remove.errors.confirm} className="mt-2" />
                    <div className="mt-6 flex justify-end gap-3">
                        <button
                            type="button"
                            onClick={() => setConfirmDelete(false)}
                            className="text-sm text-on-surface/60"
                        >
                            {t('Annuler')}
                        </button>
                        <button
                            type="button"
                            disabled={remove.processing}
                            onClick={() =>
                                remove.delete(
                                    route('professor.projects.groups.subject.destroy', [
                                        project.id,
                                        group.id,
                                    ]),
                                    {
                                        preserveScroll: true,
                                        onSuccess: () => setConfirmDelete(false),
                                    },
                                )
                            }
                            className="rounded-studentlink bg-red-700 px-3 py-2 text-sm font-medium text-white"
                        >
                            {t('Effacer le sujet')}
                        </button>
                    </div>
                </div>
            </Modal>
        </div>
    );
}

function DeleteProfessorGroupControl({ project, group, sharesSubjectWith = 0 }) {
    const t = useT();
    const { delete: destroy, processing, errors } = useForm({ confirm: true });
    const [open, setOpen] = useState(false);

    return (
        <>
            <IconAction
                label={t('Effacer le groupe')}
                icon="delete"
                tone="danger"
                onClick={() => setOpen(true)}
                disabled={processing}
            />
            <Modal show={open} maxWidth="md" onClose={() => setOpen(false)}>
                <div className="p-6">
                    <h2 className="text-lg font-medium text-on-surface">{t('Êtes-vous sûr ?')}</h2>
                    <p className="mt-2 text-sm text-on-surface/70">
                        {project.subject_mode !== 'per_group'
                            ? t(
                                  'Ce groupe sera effacé. Le fichier du projet reste. Les étudiants restent inscrits au cours.',
                              )
                            : sharesSubjectWith > 1
                              ? t(
                                    'Ce groupe sera effacé. Le sujet reste pour les :count autres groupes qui le partagent. Les étudiants restent inscrits au cours.',
                                    { count: sharesSubjectWith },
                                )
                              : sharesSubjectWith === 1
                                ? t(
                                      "Ce groupe sera effacé. Le sujet reste pour l'autre groupe qui le partage. Les étudiants restent inscrits au cours.",
                                  )
                                : t(
                                      'Ce groupe et son sujet seront effacés. Les étudiants restent inscrits au cours.',
                                  )}
                    </p>
                    <InputError message={errors.confirm} className="mt-2" />
                    <div className="mt-6 flex justify-end gap-3">
                        <button
                            type="button"
                            onClick={() => setOpen(false)}
                            className="text-sm text-on-surface/60"
                        >
                            {t('Annuler')}
                        </button>
                        <button
                            type="button"
                            disabled={processing}
                            onClick={() =>
                                destroy(route('professor.projects.groups.destroy', [project.id, group.id]), {
                                    preserveScroll: true,
                                    onSuccess: () => setOpen(false),
                                })
                            }
                            className="rounded-studentlink bg-red-700 px-3 py-2 text-sm font-medium text-white"
                        >
                            {t('Effacer le groupe')}
                        </button>
                    </div>
                </div>
            </Modal>
        </>
    );
}

function subjectUploadFailed(errors = {}) {
    return Boolean(
        errors.subjects ||
            errors.groups_per_subject ||
            Object.keys(errors).some((key) => key.startsWith('subjects.')),
    );
}

function GroupMemberList({ group }) {
    const members = group.members ?? [];

    if (members.length === 0) {
        return null;
    }

    return (
        <ul className="mt-1 list-disc space-y-0.5 pl-4 text-on-surface/80 marker:text-rose">
            {members.map((member) => (
                <li key={member.id} className="break-words">
                    {member.name}
                </li>
            ))}
        </ul>
    );
}

function isHttpUrl(value) {
    return typeof value === 'string' && /^https?:\/\//i.test(value);
}

function GroupDeliverableLink({ deliverable }) {
    const t = useT();

    if (!deliverable?.submitted) {
        return null;
    }

    const isFile =
        deliverable.type === 'file' ||
        deliverable.type === 'image' ||
        deliverable.type === 'video';
    const href = isFile ? deliverable.url : deliverable.link;

    if (!href || (!isFile && !isHttpUrl(href))) {
        return null;
    }

    const className =
        'mt-2 inline-flex items-center gap-1 font-medium text-primary underline decoration-rose/60 underline-offset-2 hover:decoration-rose';

    if (isFile) {
        return (
            <a href={href} download={deliverable.original_name || true} className={className}>
                <Icon name="download" className="text-base" />
                {t('Télécharger :name', {
                    name: deliverable.original_name || t('le fichier'),
                })}
            </a>
        );
    }

    return (
        <a href={href} target="_blank" rel="noopener noreferrer" className={className}>
            <Icon name="link" className="text-base" />
            {t('Voir le livrable')}
        </a>
    );
}

function ProfessorGroupRow({ project, group, sharesSubjectWith = 0 }) {
    const t = useT();
    const { errors, auth } = usePage().props;
    const perGroup = project.subject_mode === 'per_group';
    const ownedByProfessor = group.created_by === auth.user.id;
    const [editing, setEditing] = useState(
        () => perGroup && subjectUploadFailed(errors ?? {}) && project.groups[0]?.id === group.id,
    );

    return (
        <div className="min-w-0">
            <div className="flex flex-wrap items-start justify-between gap-x-3 gap-y-2">
                <div className="min-w-0">
                    <p className="break-words font-semibold text-on-surface">{group.name}</p>
                    <p className="text-on-surface/60">
                        {group.members_count > 1
                            ? t(':count membres', { count: group.members_count })
                            : t(':count membre', { count: group.members_count })}
                    </p>
                    <GroupMemberList group={group} />
                    <GroupDeliverableLink deliverable={group.deliverable} />
                    {(perGroup || ownedByProfessor) && (
                        <p className="text-on-surface/60">
                            {t('Code : :code', { code: group.invite_code })}
                        </p>
                    )}
                </div>
                <div className="flex shrink-0 items-center gap-2">
                    <span
                        className={`px-2 py-1 text-xs font-semibold uppercase tracking-wide ${
                            group.submission_status === 'submitted'
                                ? 'bg-cyan text-ink'
                                : 'border border-line bg-card text-on-surface/70'
                        }`}
                    >
                        {group.submission_label ?? '—'}
                    </span>
                    {perGroup && !editing && (
                        <IconAction
                            label={t('Modifier le groupe')}
                            icon="edit"
                            onClick={() => setEditing(true)}
                        />
                    )}
                    {(perGroup || ownedByProfessor) && (
                        <DeleteProfessorGroupControl
                            project={project}
                            group={group}
                            sharesSubjectWith={sharesSubjectWith}
                        />
                    )}
                </div>
            </div>
            {editing && (
                <div className="mt-3 rounded-studentlink border border-line bg-card p-4">
                    <div className="mb-3 flex items-center justify-between gap-3">
                        <h4 className="text-sm font-semibold text-on-surface">
                            {t('Modifier le groupe')}
                        </h4>
                        <button
                            type="button"
                            onClick={() => setEditing(false)}
                            className="text-sm text-on-surface/60"
                        >
                            {t('Annuler')}
                        </button>
                    </div>
                    <AddSharedSubjectsForm
                        project={project}
                        idSuffix={`-${group.id}`}
                        onDone={() => setEditing(false)}
                    />
                </div>
            )}
        </div>
    );
}

function ProfessorGroupCard({ project, group, sharesSubjectWith = 0, showSubject = false }) {
    return (
        <article className="flex h-full min-w-0 flex-col border border-line border-t-4 border-t-rose bg-surface-container p-4 text-sm shadow-ipag">
            {showSubject && (
                <GroupSubjectForm project={project} group={group} cohortSize={1} embedded />
            )}
            <ProfessorGroupRow
                project={project}
                group={group}
                sharesSubjectWith={sharesSubjectWith}
            />
        </article>
    );
}

function signalSentence(signal, t) {
    const type = signal.type === 'intra' ? t('Intra-groupe') : t('Inter-groupe');
    const values = {
        name: signal.reviewer_name,
        gap: signal.gap,
        type,
        targets: signal.targets,
    };

    if (signal.kind === 'high') {
        return t(':name note en moyenne :gap points au-dessus des autres (:type, :targets cibles).', values);
    }

    if (signal.kind === 'low') {
        return t(':name note en moyenne :gap points en dessous des autres (:type, :targets cibles).', values);
    }

    return t(':name ne classe pas les cibles comme les autres (:type, :targets cibles).', values);
}

function projectPeriod(project, t) {
    if (project.starts_at && project.ends_at) {
        return t('Du :start au :end', {
            start: project.starts_at,
            end: project.ends_at,
        });
    }

    return t('Échéance :date', { date: project.ends_at ?? '—' });
}

export default function Dashboard({ courses, deliverableTypes }) {
    const t = useT();
    return (
        <ProfessorLayout title={t("Vue d'ensemble")}>
            <Head title={t("Vue d'ensemble professeur")} />
            <FlashMessage />

            {courses.length === 0 && (
                <p className="mb-4 text-sm text-on-surface/70">
                    {t("Aucun cours pour le moment. Créez le vôtre pour que les étudiants puissent s'inscrire.")}
                </p>
            )}

            <CreateCourseForm initiallyOpen={courses.length === 0} />

            {courses.map((course) => (
                <ProfessorCourse
                    key={course.id}
                    course={course}
                    deliverableTypes={deliverableTypes}
                />
            ))}
        </ProfessorLayout>
    );
}

function ProfessorCourse({ course, deliverableTypes }) {
    const t = useT();
    const { errors, flash } = usePage().props;
    const [creatingProject, setCreatingProject] = useState(
        () => course.projects.length === 0 || createProjectHasErrors(errors),
    );
    const [addingGroupId, setAddingGroupId] = useState(
        () => flash?.add_group_project_id ?? null,
    );

    return (
                <section className="mb-8">
                    <div className="mb-4 flex flex-wrap items-end justify-between gap-2">
                        <div>
                            <h2 className="text-lg font-semibold text-on-surface">
                                {course.title}
                            </h2>
                            {course.description && (
                                <RichText
                                    html={course.description}
                                    className="mt-1 max-w-2xl text-sm text-on-surface/70"
                                />
                            )}
                            <p className="text-sm text-on-surface/60">
                                {course.students_count > 1
                                    ? t(':code · :count étudiants · code inscription : :join', {
                                        code: course.code,
                                        count: course.students_count,
                                        join: course.join_code,
                                    })
                                    : t(':code · :count étudiant · code inscription : :join', {
                                        code: course.code,
                                        count: course.students_count,
                                        join: course.join_code,
                                    })}
                            </p>
                            <div className="mt-2 flex flex-wrap items-center gap-4">
                                <Link
                                    href={route('professor.courses.students', course.id)}
                                    className="inline-flex items-center gap-1 text-sm font-medium text-primary underline decoration-rose/60 underline-offset-2 hover:decoration-rose"
                                >
                                    <Icon name="groups" className="text-base" />
                                    {t('Liste des étudiants')}
                                </Link>
                                <Link
                                    href={route('professor.courses.activity', course.id)}
                                    className="inline-flex items-center gap-1 text-sm font-medium text-primary underline decoration-rose/60 underline-offset-2 hover:decoration-rose"
                                >
                                    <Icon name="monitoring" className="text-base" />
                                    {t('Activité de la classe')}
                                </Link>
                                <EditCourseForm course={course} />
                                <DeleteCourseControl course={course} />
                                {!creatingProject && (
                                    <IconAction
                                        label={t('Nouveau projet')}
                                        icon="add"
                                        onClick={() => setCreatingProject(true)}
                                    />
                                )}
                            </div>
                        </div>
                        <div className="flex gap-4 text-sm">
                            <span>
                                <strong>{course.stats.groups}</strong>{' '}
                                {course.stats.groups > 1 ? t('groupes') : t('groupe')}
                            </span>
                            <span>
                                <strong>{course.stats.submitted}</strong>{' '}
                                {course.stats.submitted > 1 ? t('rendus') : t('rendu')}
                            </span>
                        </div>
                    </div>

                    <CreateProjectForm
                        course={course}
                        deliverableTypes={deliverableTypes}
                        open={creatingProject}
                        onOpenChange={setCreatingProject}
                    />

                    {course.projects.map((project) => (
                        <div
                            key={project.id}
                            className="mb-4 overflow-hidden rounded-studentlink border border-line bg-card"
                        >
                            <div className="flex flex-wrap items-center justify-between gap-2 border-b border-line bg-surface-container px-4 py-3">
                                <div>
                                    <h3 className="font-medium text-on-surface">
                                        {project.title}
                                    </h3>
                                    {project.description && (
                                        <RichText
                                            html={project.description}
                                            className="mt-1 max-w-2xl text-sm text-on-surface/70"
                                        />
                                    )}
                                    <p className="text-xs text-on-surface/60">
                                        {projectPeriod(project, t)} · {t('Livrable : :label', { label: project.deliverable_label })} · {t('Sujet : :label', { label: project.subject_label })}
                                        {project.groups_per_subject > 1
                                            ? ` · ${t(':per groupes par sujet', { per: project.groups_per_subject })}`
                                            : project.groups_per_subject === 1
                                              ? ` · ${t('1 groupe par sujet')}`
                                              : ''}
                                        {' · '}
                                        {project.groups_count > 1
                                            ? t(':count groupes', { count: project.groups_count })
                                            : t(':count groupe', { count: project.groups_count })}
                                    </p>
                                    <div className="mt-2 flex flex-wrap items-center gap-4">
                                        <EditProjectForm
                                            project={project}
                                            deliverableTypes={deliverableTypes}
                                        />
                                        <ProjectDeliverableForm
                                            key={`${project.id}-${project.deliverable_type}`}
                                            project={project}
                                            deliverableTypes={deliverableTypes}
                                        />
                                        <DeleteProjectControl project={project} />
                                        {addingGroupId !== project.id && (
                                            <IconAction
                                                label={t('Nouveau groupe')}
                                                icon="add"
                                                onClick={() => setAddingGroupId(project.id)}
                                            />
                                        )}
                                    </div>
                                </div>
                                {project.subject_mode === 'per_group' && (
                                    <Link
                                        href={route('professor.restitutions.edit', project.id)}
                                        className="sl-btn-secondary"
                                    >
                                        <Icon name="co_present" className="text-base" />
                                        {t('Restitution')}
                                        {project.restitution?.label && (
                                            <span className="opacity-80">
                                                ({project.restitution.label})
                                            </span>
                                        )}
                                    </Link>
                                )}
                                <Link
                                    href={route('professor.rubrics.edit', project.id)}
                                    className="sl-btn"
                                >
                                    <Icon name="tune" className="text-base" />
                                    {t('Grille')}
                                    {project.rubric && (
                                        <span className="opacity-80">
                                            ({project.rubric.criteria_count > 1
                                                ? t(':count critères', { count: project.rubric.criteria_count })
                                                : t(':count critère', { count: project.rubric.criteria_count })})
                                        </span>
                                    )}
                                </Link>
                                <a
                                    href={route('professor.grades.export', project.id)}
                                    className="sl-btn-secondary"
                                >
                                    <Icon name="download" className="text-base" />
                                    {t('Export CSV')}
                                </a>
                            </div>

                            {addingGroupId === project.id && (
                                <div className="border-b border-line px-4 py-3">
                                    <AddProjectGroupForm
                                        project={project}
                                        onClose={() => setAddingGroupId(null)}
                                    />
                                </div>
                            )}

                            {project.subject_mode !== 'per_group' && (
                                <ProjectSubjectPanel project={project} />
                            )}

                            {project.score_signals.length > 0 && (
                                <div className="border-b border-amber-200 bg-amber-100 px-4 py-3 text-sm text-amber-800">
                                    <p className="flex items-center gap-1 font-medium">
                                        <Icon name="compare_arrows" className="text-base" />
                                        {t('Écarts avec les autres évaluateurs')}
                                    </p>
                                    <p className="mt-1 text-xs">
                                        {t("Comparaison des notes déjà envoyées. La moyenne du projet n'est pas modifiée.")}
                                    </p>
                                    <ul className="mt-2 space-y-1">
                                        {project.score_signals.map((signal) => (
                                            <li key={`${signal.type}-${signal.reviewer_id}-${signal.kind}`}>
                                                {signalSentence(signal, t)}
                                            </li>
                                        ))}
                                    </ul>
                                </div>
                            )}

                            {project.subject_mode === 'per_group' && project.groups.length === 0 && (
                                <div className="border-b border-line px-4 py-3">
                                    <AddSharedSubjectsForm project={project} />
                                </div>
                            )}

                            <div className="p-4">
                                {project.groups.length === 0 ? (
                                    <p className="py-2 text-sm text-on-surface/50">
                                        {project.subject_mode === 'per_group'
                                            ? t('Aucun groupe. Déposez les fichiers de sujet pour les créer.')
                                            : t('Aucun groupe constitué.')}
                                    </p>
                                ) : (
                                    <ul className="grid grid-cols-1 gap-4 md:grid-cols-2 lg:grid-cols-3">
                                        {project.subject_mode === 'per_group'
                                            ? subjectCohorts(project.groups).flatMap((cohort) => {
                                                  const shared = cohort.groups.length > 1;
                                                  const cells = [];

                                                  if (shared) {
                                                      cells.push(
                                                          <li
                                                              key={`subject-${cohort.key}`}
                                                              className="min-w-0 md:col-span-2 lg:col-span-3"
                                                          >
                                                              <GroupSubjectForm
                                                                  project={project}
                                                                  group={cohort.groups[0]}
                                                                  cohortSize={cohort.groups.length}
                                                              />
                                                          </li>,
                                                      );
                                                  }

                                                  cohort.groups.forEach((group) => {
                                                      cells.push(
                                                          <li key={group.id} className="min-w-0">
                                                              <ProfessorGroupCard
                                                                  project={project}
                                                                  group={group}
                                                                  sharesSubjectWith={cohort.groups.length - 1}
                                                                  showSubject={!shared}
                                                              />
                                                          </li>,
                                                      );
                                                  });

                                                  return cells;
                                              })
                                            : project.groups.map((group) => (
                                                  <li key={group.id} className="min-w-0">
                                                      <ProfessorGroupCard
                                                          project={project}
                                                          group={group}
                                                      />
                                                  </li>
                                              ))}
                                    </ul>
                                )}
                            </div>
                        </div>
                    ))}
                </section>
    );
}
