import FlashMessage from '@/Components/FlashMessage';
import Icon from '@/Components/Icon';
import InputError from '@/Components/InputError';
import InputLabel from '@/Components/InputLabel';
import Modal from '@/Components/Modal';
import PrimaryButton from '@/Components/PrimaryButton';
import ProfessorLayout from '@/Layouts/ProfessorLayout';
import { useT } from '@/i18n';
import { Head, Link, useForm } from '@inertiajs/react';
import { useRef, useState } from 'react';

function targetValue(data) {
    if (data.audience === 'group' && data.group_id !== '') {
        return `group:${data.group_id}`;
    }

    if (data.audience === 'student' && data.student_id !== '') {
        return `student:${data.student_id}`;
    }

    return 'class';
}

function Coverage({ coverage }) {
    const t = useT();

    if (coverage.total === 0) {
        return (
            <p className="rounded-studentlink border border-dashed border-line bg-card px-4 py-3 text-sm text-on-surface/70">
                {t('Aucun étudiant inscrit à ce cours.')}
            </p>
        );
    }

    if (coverage.everyone_grouped) {
        return (
            <p className="flex items-center gap-2 rounded-studentlink border border-cyan bg-surface-container px-4 py-3 text-sm font-semibold text-ink">
                <Icon name="check_circle" className="text-cyan" />
                {t('Tous les étudiants ont un groupe.')}
            </p>
        );
    }

    return (
        <div className="rounded-studentlink border border-rose bg-rose/10 px-4 py-3 text-sm text-ink">
            <p className="flex items-center gap-2 font-semibold">
                <Icon name="warning" className="text-rose" />
                {coverage.missing_count > 1
                    ? t(":count étudiants n'ont pas de groupe.", { count: coverage.missing_count })
                    : t(":count étudiant n'a pas de groupe.", { count: coverage.missing_count })}
            </p>
            <ul className="mt-2 space-y-1">
                {coverage.missing.map((student) => (
                    <li key={student.id} className="font-medium">
                        {student.name}
                    </li>
                ))}
            </ul>
        </div>
    );
}

function StudentGroups({ student, omitGroupId = null, hideMissingBadge = false }) {
    const t = useT();

    if (!student.grouped) {
        if (hideMissingBadge) {
            return null;
        }

        return (
            <span className="mt-2 inline-flex bg-rose px-2 py-1 text-xs font-bold uppercase tracking-wide text-white">
                {t('Sans groupe')}
            </span>
        );
    }

    const visible = student.groups.filter((group) => group.id !== omitGroupId);

    if (visible.length === 0) {
        return null;
    }

    return (
        <ul className="mt-2 space-y-1">
            {visible.map((group) => (
                <li key={group.id}>
                    <span className="font-medium text-on-surface">{group.name}</span>
                    <span className="text-on-surface/60"> · {group.project}</span>
                </li>
            ))}
        </ul>
    );
}

function roleText(role, t) {
    if (role === 'consultant') {
        return t('consultant');
    }

    if (role === 'direction') {
        return t('direction');
    }

    if (role === 'both') {
        return t('consultant et direction');
    }

    return '';
}

function scoringText(cell, t) {
    const role = roleText(cell.role, t);

    if (cell.state === 'done') {
        return role ? t('Noté · :role', { role }) : t('Noté');
    }

    if (cell.state === 'pending') {
        return role ? t('Pas noté · :role', { role }) : t('Pas noté');
    }

    if (cell.state === 'no_group') {
        return t('Pas de groupe');
    }

    if (cell.state === 'no_teammates') {
        return t('Pas de collègue');
    }

    if (cell.state === 'no_round') {
        return t('Pas de manche');
    }

    if (cell.state === 'no_role') {
        return t('Pas dans ce rôle');
    }

    return '';
}

function ScoringMark({ cell }) {
    const t = useT();
    const text = scoringText(cell, t);
    const tone =
        cell.state === 'done'
            ? 'border-cyan bg-cyan text-ink'
            : cell.state === 'pending'
              ? 'border-rose bg-rose text-white'
              : 'border-line bg-surface-container text-on-surface/75';

    return (
        <span
            className={`inline-flex items-center gap-1 whitespace-nowrap border px-2 py-1 text-xs font-bold uppercase tracking-wide ${tone}`}
        >
            {cell.state === 'done' && <Icon name="check_circle" className="text-sm" filled />}
            {cell.state === 'pending' && <Icon name="cancel" className="text-sm" filled />}
            {text}
        </span>
    );
}

function ScoringTable({ courseId, rows, onWrite, omitGroupId = null, hideMissingBadge = false }) {
    const t = useT();

    return (
        <div className="relative overflow-x-auto">
            <table className="w-full min-w-[44rem] text-left text-sm">
                <thead className="border-b border-line bg-surface-container text-xs font-bold uppercase tracking-wide text-on-surface">
                    <tr>
                        <th scope="col" className="px-4 py-3">
                            {t('Étudiant')}
                        </th>
                        <th scope="col" className="px-4 py-3">
                            {t('Collègues (intra)')}
                        </th>
                        <th scope="col" className="px-4 py-3">
                            {t('Manche :round', { round: 1 })}
                        </th>
                        <th scope="col" className="px-4 py-3">
                            {t('Manche :round', { round: 2 })}
                        </th>
                        <th scope="col" aria-label={t('Actions')} className="px-4 py-3" />
                    </tr>
                </thead>
                <tbody className="divide-y divide-line">
                    {rows.map((student) => (
                        <StudentRow
                            key={student.id}
                            courseId={courseId}
                            student={student}
                            onWrite={onWrite}
                            omitGroupId={omitGroupId}
                            hideMissingBadge={hideMissingBadge}
                        />
                    ))}
                </tbody>
            </table>
        </div>
    );
}

function squareControlClass() {
    return 'inline-flex items-center rounded-none border border-on-surface bg-card px-3 py-1.5 text-xs font-bold uppercase tracking-wide text-on-surface hover:bg-ink hover:text-white';
}

function dangerControlClass() {
    return 'inline-flex items-center rounded-none border border-rose bg-card px-3 py-1.5 text-xs font-bold uppercase tracking-wide text-rose hover:bg-rose hover:text-white';
}

function kindLabel(kind, t) {
    return kind === 'inter' ? t('inter') : t('intra');
}

function RedoActions({ courseId, student }) {
    const t = useT();
    const redo = useForm({ kind: 'intra', confirm: true });
    const [confirmKind, setConfirmKind] = useState(null);
    const flags = student.redo ?? {
        intra: { can_authorize: false, authorized: false },
        inter: { can_authorize: false, authorized: false },
    };

    const closeConfirm = () => {
        if (!redo.processing) {
            setConfirmKind(null);
        }
    };

    const openConfirm = (kind) => {
        redo.setData({ kind, confirm: true });
        redo.clearErrors();
        setConfirmKind(kind);
    };

    const submit = () => {
        if (!confirmKind) {
            return;
        }

        redo.setData({ kind: confirmKind, confirm: true });
        redo.post(route('professor.courses.students.redo', [courseId, student.id]), {
            preserveScroll: true,
            onSuccess: () => setConfirmKind(null),
        });
    };

    const showIntra = flags.intra.can_authorize || flags.intra.authorized;
    const showInter = flags.inter.can_authorize || flags.inter.authorized;

    if (!showIntra && !showInter) {
        return null;
    }

    return (
        <div className="mt-2 space-y-2">
            {flags.intra.authorized && (
                <span className="inline-flex border border-cyan bg-cyan/20 px-2 py-1 text-xs font-bold uppercase tracking-wide text-ink">
                    {t('Refaire l\'intra autorisé')}
                </span>
            )}
            {flags.inter.authorized && (
                <span className="inline-flex border border-cyan bg-cyan/20 px-2 py-1 text-xs font-bold uppercase tracking-wide text-ink">
                    {t('Refaire l\'inter autorisé')}
                </span>
            )}
            <div className="flex flex-wrap gap-2">
                {flags.intra.can_authorize && (
                    <button type="button" onClick={() => openConfirm('intra')} className={squareControlClass()}>
                        {t('Autoriser à refaire l\'intra')}
                    </button>
                )}
                {flags.inter.can_authorize && (
                    <button type="button" onClick={() => openConfirm('inter')} className={squareControlClass()}>
                        {t('Autoriser à refaire l\'inter')}
                    </button>
                )}
            </div>
            <Modal show={confirmKind !== null} maxWidth="md" onClose={closeConfirm}>
                <div className="p-6">
                    <h2 className="text-lg font-medium text-on-surface">
                        {t('Autoriser :name à refaire :kind ?', {
                            name: student.name,
                            kind: kindLabel(confirmKind, t),
                        })}
                    </h2>
                    <p className="mt-2 text-sm text-on-surface/70">
                        {t(
                            ':name pourra modifier et renvoyer sa notation :kind déjà envoyée. Les notes actuelles restent valables jusqu\'au nouvel envoi.',
                            {
                                name: student.name,
                                kind: kindLabel(confirmKind, t),
                            },
                        )}
                    </p>
                    <InputError message={redo.errors.kind || redo.errors.confirm} className="mt-2" />
                    <div className="mt-6 flex justify-end gap-3">
                        <button type="button" onClick={closeConfirm} className="text-sm text-on-surface/60">
                            {t('Annuler')}
                        </button>
                        <button
                            type="button"
                            disabled={redo.processing}
                            onClick={submit}
                            className="rounded-none bg-rose px-3 py-2 text-sm font-bold uppercase tracking-wide text-white disabled:opacity-25"
                        >
                            {t('Autoriser')}
                        </button>
                    </div>
                </div>
            </Modal>
        </div>
    );
}

function StudentRow({ courseId, student, onWrite, omitGroupId = null, hideMissingBadge = false }) {
    const t = useT();
    const remove = useForm({ confirm: true });
    const [confirmDelete, setConfirmDelete] = useState(false);

    const closeConfirm = () => {
        if (!remove.processing) {
            setConfirmDelete(false);
        }
    };

    return (
        <tr className={student.grouped ? '' : 'bg-rose/10'}>
            <td className={`px-4 py-3 align-top ${student.grouped ? '' : 'border-l-4 border-rose'}`}>
                <p className="font-medium text-on-surface">{student.name}</p>
                <p className="text-xs text-on-surface/60">{student.email}</p>
                <div className="text-sm">
                    <StudentGroups
                        student={student}
                        omitGroupId={omitGroupId}
                        hideMissingBadge={hideMissingBadge}
                    />
                </div>
                {!student.grouped && !student.deletable && (
                    <p className="mt-2 text-xs text-on-surface/70">
                        {t('Compte non effaçable : cet étudiant a un groupe.')}
                    </p>
                )}
            </td>
            <td className="px-4 py-3 align-top">
                <ScoringMark cell={student.scoring.intra} />
            </td>
            <td className="px-4 py-3 align-top">
                <ScoringMark cell={student.scoring.round1} />
            </td>
            <td className="px-4 py-3 align-top">
                <ScoringMark cell={student.scoring.round2} />
            </td>
            <td className="px-4 py-3 align-top">
                <div className="flex flex-wrap gap-2">
                    <button type="button" onClick={() => onWrite(student.id)} className={squareControlClass()}>
                        {t('Écrire')}
                    </button>
                    {student.deletable && (
                        <button type="button" onClick={() => setConfirmDelete(true)} className={dangerControlClass()}>
                            {t('Effacer le compte')}
                        </button>
                    )}
                </div>
                <RedoActions courseId={courseId} student={student} />
                {student.deletable && (
                    <Modal show={confirmDelete} maxWidth="md" onClose={closeConfirm}>
                        <div className="p-6">
                            <h2 className="text-lg font-medium text-on-surface">
                                {t('Effacer le compte de :name ?', { name: student.name })}
                            </h2>
                            <p className="mt-2 text-sm text-on-surface/70">
                                {t(
                                    'Le compte de :name sera effacé. Cette personne ne pourra plus se connecter.',
                                    { name: student.name },
                                )}
                            </p>
                            <InputError message={remove.errors.confirm} className="mt-2" />
                            <div className="mt-6 flex justify-end gap-3">
                                <button type="button" onClick={closeConfirm} className="text-sm text-on-surface/60">
                                    {t('Annuler')}
                                </button>
                                <button
                                    type="button"
                                    disabled={remove.processing}
                                    onClick={() =>
                                        remove.delete(
                                            route('professor.courses.students.destroy', [courseId, student.id]),
                                            {
                                                onSuccess: () => setConfirmDelete(false),
                                            },
                                        )
                                    }
                                    className="rounded-studentlink bg-red-700 px-3 py-2 text-sm font-medium text-white disabled:opacity-25"
                                >
                                    {t('Effacer le compte')}
                                </button>
                            </div>
                        </div>
                    </Modal>
                )}
            </td>
        </tr>
    );
}

export default function CourseStudents({ course, sort, coverage, groups, students, sections }) {
    const t = useT();
    const messageRef = useRef(null);
    const { data, setData, post, processing, errors, reset } = useForm({
        audience: 'class',
        group_id: '',
        student_id: '',
        body: '',
    });
    const byId = Object.fromEntries(students.map((student) => [student.id, student]));

    const focusMessage = () => {
        document.getElementById('course-message')?.scrollIntoView({ behavior: 'smooth', block: 'center' });
        messageRef.current?.focus();
    };

    const applyTarget = (audience, groupId = '', studentId = '') => {
        setData({
            audience,
            group_id: groupId === '' ? '' : String(groupId),
            student_id: studentId === '' ? '' : String(studentId),
            body: data.body,
        });
    };

    const choose = (audience, groupId = '', studentId = '') => {
        applyTarget(audience, groupId, studentId);
        focusMessage();
    };

    const onTarget = (event) => {
        const value = event.target.value;

        if (value.startsWith('group:')) {
            applyTarget('group', value.slice('group:'.length));
            return;
        }

        if (value.startsWith('student:')) {
            applyTarget('student', '', value.slice('student:'.length));
            return;
        }

        applyTarget('class');
    };

    const submit = (event) => {
        event.preventDefault();
        post(route('professor.courses.messages.store', course.id), {
            preserveScroll: true,
            onSuccess: () => reset('body'),
        });
    };

    return (
        <ProfessorLayout title={t('Étudiants')}>
            <Head title={`${t('Étudiants')} — ${course.title}`} />
            <FlashMessage />

            <p className="mb-4">
                <Link
                    href={route('dashboard')}
                    className="inline-flex items-center gap-1 text-sm font-medium text-primary underline decoration-rose/60 underline-offset-2 hover:decoration-rose"
                >
                    <Icon name="arrow_back" className="text-base text-rose" />
                    {t('Retour aux cours')}
                </Link>
            </p>

            <h2 className="text-lg font-semibold text-on-surface">{course.title}</h2>
            <p className="mt-1 mb-6 text-sm text-on-surface/70">{t('Code :code', { code: course.code })}</p>

            <div className="mb-6">
                <Coverage coverage={coverage} />
            </div>

            <form
                id="course-message"
                onSubmit={submit}
                className="space-y-4 rounded-studentlink border border-line bg-card p-4"
            >
                <div className="flex flex-wrap items-end justify-between gap-3">
                    <h3 className="text-sm font-semibold text-on-surface">{t('Envoyer un message')}</h3>
                    <button type="button" onClick={() => choose('class')} className={squareControlClass()}>
                        {t('Écrire à la classe')}
                    </button>
                </div>

                <div>
                    <InputLabel htmlFor="message-target" value={t('Destinataire')} />
                    <select
                        id="message-target"
                        value={targetValue(data)}
                        onChange={onTarget}
                        className="mt-1 block w-full border-line shadow-sm focus:border-cyan focus:ring-cyan"
                    >
                        <option value="class">{t('Toute la classe')}</option>
                        {groups.length > 0 && (
                            <optgroup label={t('Un groupe')}>
                                {groups.map((group) => (
                                    <option key={group.id} value={`group:${group.id}`}>
                                        {group.name} · {group.project}
                                    </option>
                                ))}
                            </optgroup>
                        )}
                        {students.length > 0 && (
                            <optgroup label={t('Un étudiant')}>
                                {students.map((student) => (
                                    <option key={student.id} value={`student:${student.id}`}>
                                        {student.name}
                                    </option>
                                ))}
                            </optgroup>
                        )}
                    </select>
                    <InputError
                        message={errors.audience || errors.group_id || errors.student_id}
                        className="mt-2"
                    />
                </div>

                <div>
                    <InputLabel htmlFor="message-body" value={t('Message')} />
                    <textarea
                        id="message-body"
                        ref={messageRef}
                        value={data.body}
                        onChange={(event) => setData('body', event.target.value)}
                        placeholder={t('Votre message…')}
                        rows={4}
                        maxLength={2000}
                        required
                        className="mt-1 block w-full border-line shadow-sm focus:border-cyan focus:ring-cyan"
                    />
                    <InputError message={errors.body} className="mt-2" />
                </div>

                <PrimaryButton disabled={processing}>{t('Envoyer')}</PrimaryButton>
            </form>

            <div className="mb-4 mt-8 flex flex-wrap gap-2" role="group" aria-label={t('Tri')}>
                <Link
                    href={route('professor.courses.students', course.id)}
                    className={sort === 'alpha' ? 'sl-btn' : 'sl-btn-secondary'}
                    aria-current={sort === 'alpha' ? 'page' : undefined}
                >
                    {t('Ordre alphabétique')}
                </Link>
                <Link
                    href={route('professor.courses.students', { course: course.id, sort: 'group' })}
                    className={sort === 'group' ? 'sl-btn' : 'sl-btn-secondary'}
                    aria-current={sort === 'group' ? 'page' : undefined}
                >
                    {t('Par groupe')}
                </Link>
            </div>

            {coverage.total > 0 && sort === 'alpha' && (
                <div className="overflow-hidden rounded-studentlink border border-line bg-card">
                    <ScoringTable
                        courseId={course.id}
                        rows={students}
                        onWrite={(studentId) => choose('student', '', studentId)}
                    />
                </div>
            )}

            {coverage.total > 0 && sort === 'group' && (
                <div className="space-y-4">
                    {sections.map((section) => (
                        <section
                            key={section.key}
                            className="overflow-hidden rounded-studentlink border border-line bg-card"
                        >
                            <header
                                className={`flex flex-wrap items-center justify-between gap-3 px-4 py-3 ${
                                    section.ungrouped
                                        ? 'border-b border-rose bg-rose/10'
                                        : 'border-b border-line bg-surface-container'
                                }`}
                            >
                                <div>
                                    <h3 className="font-semibold text-on-surface">
                                        {section.ungrouped ? t('Sans groupe') : section.name}
                                    </h3>
                                    {!section.ungrouped && (
                                        <p className="text-xs text-on-surface/60">{section.project}</p>
                                    )}
                                </div>
                                {!section.ungrouped && (
                                    <button
                                        type="button"
                                        onClick={() => choose('group', section.group_id)}
                                        className={squareControlClass()}
                                    >
                                        {t('Écrire au groupe')}
                                    </button>
                                )}
                            </header>
                            <ScoringTable
                                courseId={course.id}
                                rows={section.student_ids.map((id) => byId[id])}
                                onWrite={(studentId) => choose('student', '', studentId)}
                                omitGroupId={section.ungrouped ? null : section.group_id}
                                hideMissingBadge={section.ungrouped}
                            />
                        </section>
                    ))}
                </div>
            )}
        </ProfessorLayout>
    );
}
