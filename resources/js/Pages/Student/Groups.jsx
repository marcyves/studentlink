import FlashMessage from '@/Components/FlashMessage';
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

export default function Groups({ openProjects, showJoinCourse, showCreateOrJoinGroup }) {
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
