import FlashMessage from '@/Components/FlashMessage';
import Icon from '@/Components/Icon';
import ProfessorAccessForm from '@/Components/ProfessorAccessForm';
import StudentLinkBrand from '@/Components/StudentLinkBrand';
import ThemeToggle from '@/Components/ThemeToggle';
import { useT } from '@/i18n';
import { Head, Link } from '@inertiajs/react';

const features = [
    {
        icon: 'groups',
        title: 'Groupes autonomes',
        text: 'Constituez votre équipe, rejoignez un cours et coordonnez-vous via le chat de groupe.',
    },
    {
        icon: 'rate_review',
        title: 'Évaluation par les pairs',
        text: 'Notation inter-groupe et intra-groupe, guidée par des grilles configurables.',
    },
    {
        icon: 'dashboard',
        title: 'Pilotage enseignant',
        text: 'Suivez les rendus, configurez les critères et exportez les notes consolidées.',
    },
];

export default function Welcome({ auth, canLogin, canRegister, registrationHint }) {
    const t = useT();
    return (
        <>
            <Head title={t('Accueil')} />

            <div className="flex min-h-screen flex-col bg-surface">
                <header className="border-b border-line bg-card">
                    <div className="mx-auto flex min-h-[66px] w-full max-w-6xl items-center justify-between gap-3 px-4 py-2 md:px-8">
                    <Link href="/" className="flex min-w-0 items-center gap-3">
                        <span className="sl-mark" aria-hidden="true">
                            <Icon name="school" filled className="text-[22px]" />
                        </span>
                        <span className="truncate font-display text-xl uppercase leading-none tracking-wide text-on-surface">
                            StudentLink
                        </span>
                    </Link>

                    <nav className="flex items-center gap-2 sm:gap-3">
                        <ThemeToggle />
                        {auth.user ? (
                            <Link
                                href={route('dashboard')}
                                className="sl-btn"
                            >
                                {t('Mon espace')}
                            </Link>
                        ) : (
                            <>
                                {canLogin && (
                                    <Link
                                        href={route('login')}
                                        className="px-3 py-2 text-sm font-semibold text-on-surface transition hover:text-rose"
                                    >
                                        {t('Connexion')}
                                    </Link>
                                )}
                                {canRegister && (
                                    <Link
                                        href={route('register')}
                                        className="sl-btn"
                                    >
                                        {t('Créer un compte')}
                                    </Link>
                                )}
                            </>
                        )}
                    </nav>
                    </div>
                </header>

                <main className="mx-auto flex w-full max-w-6xl flex-1 flex-col px-4 pb-16 pt-12 md:px-8 md:pt-20">
                    <FlashMessage />
                    <section className="mx-auto max-w-3xl text-center">
                        <StudentLinkBrand showTagline={false} />

                        <p className="mt-6 text-lg text-on-surface/70 md:text-xl">
                            {t('Plateforme de collaboration académique — autonomie étudiante, évaluation par les pairs, supervision enseignante.')}
                        </p>

                        {!auth.user && (
                            <div className="mt-8 flex flex-col items-center justify-center gap-3 sm:flex-row">
                                {canRegister && (
                                    <Link
                                        href={route('register')}
                                        className="sl-btn w-full sm:w-auto"
                                    >
                                        <Icon name="person_add" />
                                        {t('Commencer gratuitement')}
                                    </Link>
                                )}
                                {canLogin && (
                                    <Link
                                        href={route('login')}
                                        className="sl-btn-secondary w-full sm:w-auto"
                                    >
                                        <Icon name="login" />
                                        {t('Se connecter')}
                                    </Link>
                                )}
                            </div>
                        )}
                    </section>

                    <section className="mt-16 grid gap-4 md:mt-24 md:grid-cols-3 md:gap-6">
                        {features.map((feature) => (
                            <article
                                key={feature.title}
                                className="border border-line bg-card p-6 md:p-8"
                            >
                                <div className="mb-5 flex h-12 w-12 items-center justify-center bg-cyan text-ink">
                                    <Icon name={feature.icon} />
                                </div>
                                <h2 className="font-display text-2xl uppercase leading-none tracking-wide text-on-surface">
                                    {t(feature.title)}
                                </h2>
                                <p className="mt-3 text-sm leading-relaxed text-on-surface/70">
                                    {t(feature.text)}
                                </p>
                            </article>
                        ))}
                    </section>

                    {!auth.user && canLogin && canRegister && (
                        <section className="mt-16 bg-ink p-8 text-center text-white md:mt-24 md:p-12">
                            <h2 className="font-display text-3xl uppercase leading-none tracking-wide md:text-4xl">
                                {t('Prêt à rejoindre votre promotion ?')}
                            </h2>
                            <p className="mx-auto mt-4 max-w-lg text-sm text-white/80">
                                {registrationHint
                                    ? t('Inscrivez-vous avec votre adresse institutionnelle (:hint), puis rejoignez un cours avec le code fourni par votre enseignant.', { hint: registrationHint })
                                    : t('Inscrivez-vous avec votre adresse institutionnelle, puis rejoignez un cours avec le code fourni par votre enseignant.')}
                            </p>
                            <div className="mt-6 flex flex-col items-center justify-center gap-3 sm:flex-row">
                                <Link
                                    href={route('register')}
                                    className="inline-flex items-center justify-center bg-white px-5 py-2.5 text-sm font-bold uppercase tracking-wide text-ink transition hover:bg-rose hover:text-white"
                                >
                                    {t('Créer un compte')}
                                </Link>
                                <Link
                                    href={route('login')}
                                    className="text-sm font-semibold text-white underline decoration-rose underline-offset-4 hover:text-cyan"
                                >
                                    {t("J'ai déjà un compte")}
                                </Link>
                            </div>
                        </section>
                    )}

                    {!auth.user && (
                        <section
                            id="professor-access"
                            className="mt-16 bg-surface-container p-8 md:mt-24 md:p-12"
                        >
                            <div className="mx-auto max-w-md">
                                <h2 className="text-center font-display text-3xl uppercase leading-none tracking-wide text-on-surface">
                                    {t('Vous êtes professeur ?')}
                                </h2>
                                <p className="mt-2 text-center text-sm text-on-surface/60">
                                    {t('Les comptes enseignants sont créés par un administrateur. Demandez un accès ci-dessous.')}
                                </p>
                                <div className="mt-6">
                                    <ProfessorAccessForm />
                                </div>
                            </div>
                        </section>
                    )}
                </main>

                <footer className="bg-ink py-8 text-center text-xs font-medium uppercase tracking-[0.16em] text-white/80">
                    StudentLink
                </footer>
            </div>
        </>
    );
}
