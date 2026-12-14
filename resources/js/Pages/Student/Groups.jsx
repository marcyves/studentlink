import FlashMessage from '@/Components/FlashMessage';
import RichText from '@/Components/RichText';
import Icon from '@/Components/Icon';
import InputError from '@/Components/InputError';
import PrimaryButton from '@/Components/PrimaryButton';
import TextInput from '@/Components/TextInput';
import StudentLayout from '@/Layouts/StudentLayout';
import { useT } from '@/i18n';
import { Head, useForm } from '@inertiajs/react';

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
            <div className="flex min-w-0 gap-2">
                <TextInput
                    value={data.join_code}
                    onChange={(e) => setData('join_code', e.target.value)}
                    placeholder={t('Code cours')}
                    className="min-w-0 flex-1"
                />
                <PrimaryButton className="shrink-0" disabled={processing}>
                    {t('Rejoindre')}
                </PrimaryButton>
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
    const selected = projects.find((project) => String(project.id) === String(data.project_id));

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
            {selected?.course_description && (
                <div>
                    <p className="text-xs font-semibold uppercase tracking-wide text-on-surface/50">
                        {t('Description du cours')}
                    </p>
                    <RichText
                        html={selected.course_description}
                        className="mt-1 text-sm text-on-surface/70"
                    />
                </div>
            )}
            {selected?.description && (
                <RichText html={selected.description} className="text-sm text-on-surface/80" />
            )}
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

function ProfessorProjects({ projects }) {
    const t = useT();

    if (!projects.length) {
        return null;
    }

    return (
        <div className="space-y-4">
            <p className="flex items-center gap-2 text-sm font-medium text-on-surface">
                <Icon name="groups" className="text-primary-container" />
                {t('Groupes du professeur')}
            </p>
            {projects.map((project) => (
                <JoinProfessorProject key={project.id} project={project} />
            ))}
        </div>
    );
}

function JoinProfessorProject({ project }) {
    const t = useT();
    const { data, setData, post, processing, errors } = useForm({
        group_id: project.groups[0] ? String(project.groups[0].id) : '',
    });

    return (
        <div className="space-y-2">
            <p className="text-sm text-on-surface">
                {project.course ? `${project.course} — ${project.title}` : project.title}
            </p>
            {project.course_description && (
                <div>
                    <p className="text-xs font-semibold uppercase tracking-wide text-on-surface/50">
                        {t('Description du cours')}
                    </p>
                    <RichText
                        html={project.course_description}
                        className="mt-1 text-sm text-on-surface/70"
                    />
                </div>
            )}
            {project.description && (
                <RichText html={project.description} className="text-sm text-on-surface/80" />
            )}
            <p className="text-xs text-on-surface/60">
                {t('Les groupes sont créés par le professeur. Rejoignez le vôtre.')}
            </p>
            {project.groups.length === 0 ? (
                <p className="text-sm text-on-surface/60">
                    {t("Aucun groupe n'a encore été créé.")}
                </p>
            ) : (
                <form
                    onSubmit={(e) => {
                        e.preventDefault();
                        post(route('student.groups.join-assigned'), { preserveScroll: true });
                    }}
                    className="space-y-2"
                >
                    <select
                        value={data.group_id}
                        onChange={(e) => setData('group_id', e.target.value)}
                        className="w-full rounded-studentlink border-gray-300 shadow-sm focus:border-primary-container focus:ring-primary-container"
                    >
                        {project.groups.map((group) => (
                            <option key={group.id} value={group.id}>
                                {group.name}
                                {' — '}
                                {group.has_subject
                                    ? t('Sujet déjà déposé')
                                    : t('Sujet pas encore déposé')}
                            </option>
                        ))}
                    </select>
                    <InputError message={errors.group_id} />
                    <PrimaryButton disabled={processing}>{t('Rejoindre ce groupe')}</PrimaryButton>
                </form>
            )}
        </div>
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
            <div className="flex min-w-0 gap-2">
                <TextInput
                    value={data.invite_code}
                    onChange={(e) => setData('invite_code', e.target.value)}
                    placeholder={t('Code groupe')}
                    className="min-w-0 flex-1"
                />
                <PrimaryButton className="shrink-0" disabled={processing}>
                    {t('Rejoindre')}
                </PrimaryButton>
            </div>
            <InputError message={errors.invite_code} />
        </form>
    );
}

export default function Groups({
    openProjects,
    professorProjects = [],
    showJoinCourse,
    showCreateOrJoinGroup,
}) {
    const t = useT();

    return (
        <StudentLayout title={t('Groupes')}>
            <Head title={t('Groupes')} />
            <FlashMessage />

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

            {showCreateOrJoinGroup && (
                <section className="space-y-4 rounded-studentlink border border-primary-container/20 bg-card p-4">
                    <h2 className="text-sm font-semibold uppercase tracking-wide text-on-surface/50">
                        {t('Créer ou rejoindre un groupe')}
                    </h2>
                    <CreateGroupForm projects={openProjects} />
                    <ProfessorProjects projects={professorProjects} />
                    <JoinGroupForm />
                </section>
            )}

            {!showJoinCourse && !showCreateOrJoinGroup && (
                <p className="rounded-studentlink border border-dashed border-outline-variant/50 p-6 text-center text-sm text-on-surface/60">
                    {t("Aucun projet n'attend de groupe.")}
                </p>
            )}
        </StudentLayout>
    );
}
