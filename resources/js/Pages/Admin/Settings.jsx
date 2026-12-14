import Checkbox from '@/Components/Checkbox';
import FlashMessage from '@/Components/FlashMessage';
import Icon from '@/Components/Icon';
import InputError from '@/Components/InputError';
import InputLabel from '@/Components/InputLabel';
import PrimaryButton from '@/Components/PrimaryButton';
import TextInput from '@/Components/TextInput';
import AdminLayout from '@/Layouts/AdminLayout';
import { useT } from '@/i18n';
import { Head, Link, useForm } from '@inertiajs/react';

export default function Settings({ settings }) {
    const t = useT();
    const { data, setData, patch, processing, errors } = useForm({
        require_registration_domain: settings.require_registration_domain,
        max_upload_megabytes: settings.max_upload_megabytes,
    });

    const saveSettings = (e) => {
        e.preventDefault();
        patch(route('admin.settings.update'), { preserveScroll: true });
    };

    return (
        <AdminLayout title={t('Paramètres')}>
            <Head title={t('Paramètres · Admin')} />
            <FlashMessage />

            <p className="mb-6">
                <Link
                    href={route('admin.dashboard')}
                    className="inline-flex items-center gap-1 text-sm font-medium text-primary underline decoration-rose/60 underline-offset-2 hover:decoration-rose"
                >
                    <Icon name="arrow_back" className="text-base text-rose" />
                    {t("Retour à l'administration")}
                </Link>
            </p>

            <form onSubmit={saveSettings} className="space-y-6">
                <section className="rounded-studentlink border border-line bg-card p-5">
                    <h2 className="text-lg font-semibold text-on-surface">
                        {t('Inscription étudiante')}
                    </h2>
                    <p className="mt-1 text-sm text-on-surface/60">
                        {t("Si activé, seules les adresses dont le domaine correspond à un cours sont acceptées. Sans domaines explicites sur un cours, c'est le domaine e-mail du professeur qui s'applique.")}
                    </p>

                    <label className="mt-4 flex items-start gap-3">
                        <Checkbox
                            name="require_registration_domain"
                            checked={data.require_registration_domain}
                            onChange={(e) =>
                                setData(
                                    'require_registration_domain',
                                    e.target.checked,
                                )
                            }
                        />
                        <span className="text-sm text-on-surface">
                            {t("Restreindre l'inscription aux domaines e-mail autorisés")}
                        </span>
                    </label>
                </section>

                <section className="rounded-studentlink border border-line bg-card p-5">
                    <h2 className="text-lg font-semibold text-on-surface">
                        {t('Taille des envois')}
                    </h2>
                    <p className="mt-1 text-sm text-on-surface/60">
                        {t(
                            "Taille maximale d'un fichier déposé, pour un sujet comme pour un livrable. Par défaut, :default Mo. Un fichier plus lourd est refusé. Ce réglage ne peut pas dépasser :max Mo : le serveur PHP accepte :server Mo, et un réglage d'administration ne relève pas cette limite.",
                            {
                                default: settings.default_upload_megabytes,
                                max: settings.max_upload_megabytes_ceiling,
                                server: settings.server_upload_megabytes,
                            },
                        )}
                    </p>
                    <p className="mt-3 text-sm font-medium text-on-surface">
                        {t('Limite actuelle : :limit Mo.', {
                            limit: settings.max_upload_megabytes,
                        })}
                    </p>

                    <div className="mt-4">
                        <InputLabel
                            htmlFor="max_upload_megabytes"
                            value={t('Taille maximale (Mo)')}
                        />
                        <TextInput
                            id="max_upload_megabytes"
                            type="number"
                            min={1}
                            max={settings.max_upload_megabytes_ceiling}
                            value={data.max_upload_megabytes}
                            onChange={(e) =>
                                setData('max_upload_megabytes', e.target.value)
                            }
                            className="mt-1 block w-32"
                            required
                        />
                        <InputError
                            message={errors.max_upload_megabytes}
                            className="mt-2"
                        />
                    </div>

                    <PrimaryButton className="mt-4" disabled={processing}>
                        {t('Enregistrer')}
                    </PrimaryButton>
                </section>
            </form>
        </AdminLayout>
    );
}
