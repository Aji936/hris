import { type BreadcrumbItem, type SharedData } from '@/types';
import { Transition } from '@headlessui/react';
import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { FormEventHandler } from 'react';

import DeleteUser from '@/components/delete-user';
import HeadingSmall from '@/components/heading-small';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/app-layout';
import SettingsLayout from '@/layouts/settings/layout';

const breadcrumbs: BreadcrumbItem[] = [
    {
        title: 'Profile settings',
        href: '/settings/profile',
    },
];

interface EmployeeProfileSummary {
    employee_code: string;
    full_name: string;
    phone_number?: string | null;
    address?: string | null;
    work_category?: string;
    department_name?: string | null;
    position_title?: string | null;
    shift_name?: string | null;
    shift_window?: string | null;
}

type NotificationPreferences = {
    [key: string]: boolean;
    approval_results: boolean;
    returned_revisions: boolean;
    attendance_anomalies: boolean;
    settlement_updates: boolean;
    policy_announcements: boolean;
};

export default function Profile({
    mustVerifyEmail,
    status,
    employeeProfile = null,
    notificationPreferences = {
        approval_results: true,
        returned_revisions: true,
        attendance_anomalies: true,
        settlement_updates: true,
        policy_announcements: true,
    },
}: {
    mustVerifyEmail: boolean;
    status?: string;
    employeeProfile?: EmployeeProfileSummary | null;
    notificationPreferences?: NotificationPreferences;
}) {
    const { auth } = usePage<SharedData>().props;

    const { data, setData, patch, errors, processing, recentlySuccessful } = useForm<{
        name: string;
        email: string;
        notification_preferences: NotificationPreferences;
    }>({
        name: auth.user.name,
        email: auth.user.email,
        notification_preferences: notificationPreferences,
    });

    const submit: FormEventHandler = (e) => {
        e.preventDefault();

        patch(route('profile.update'));
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Profile settings" />

            <SettingsLayout>
                <div className="space-y-6">
                    <HeadingSmall title="Profile information" description="Update your name and email address" />

                    <form onSubmit={submit} className="space-y-6">
                        <div className="grid gap-2">
                            <Label htmlFor="name">Name</Label>

                            <Input
                                id="name"
                                className="mt-1 block w-full"
                                value={data.name}
                                onChange={(e) => setData('name', e.target.value)}
                                required
                                autoComplete="name"
                                placeholder="Full name"
                            />

                            <InputError className="mt-2" message={errors.name} />
                        </div>

                        <div className="grid gap-2">
                            <Label htmlFor="email">Email address</Label>

                            <Input
                                id="email"
                                type="email"
                                className="mt-1 block w-full"
                                value={data.email}
                                onChange={(e) => setData('email', e.target.value)}
                                required
                                autoComplete="username"
                                placeholder="Email address"
                            />

                            <InputError className="mt-2" message={errors.email} />
                        </div>

                        {mustVerifyEmail && auth.user.email_verified_at === null && (
                            <div>
                                <p className="mt-2 text-sm text-neutral-800">
                                    Your email address is unverified.
                                    <Link
                                        href={route('verification.send')}
                                        method="post"
                                        as="button"
                                        className="rounded-md text-sm text-neutral-600 underline hover:text-neutral-900 focus:ring-2 focus:ring-offset-2 focus:outline-hidden"
                                    >
                                        Click here to re-send the verification email.
                                    </Link>
                                </p>

                                {status === 'verification-link-sent' && (
                                    <div className="mt-2 text-sm font-medium text-green-600">
                                        A new verification link has been sent to your email address.
                                    </div>
                                )}
                            </div>
                        )}

                        {/* Verification of Personal Employment, Department & Shift Info */}
                        {employeeProfile && (
                            <div className="rounded-xl border border-slate-200 bg-slate-50/70 p-4 space-y-2 text-xs">
                                <div className="font-semibold text-slate-900">Verifikasi Data Karyawan, Departemen &amp; Pola Shift</div>
                                <div className="grid grid-cols-1 gap-2 sm:grid-cols-2">
                                    <div>
                                        <span className="text-slate-500">NIK / Nama:</span>{' '}
                                        <strong>
                                            {employeeProfile.employee_code} — {employeeProfile.full_name}
                                        </strong>
                                    </div>
                                    <div>
                                        <span className="text-slate-500">Departemen &amp; Jabatan:</span>{' '}
                                        <strong>
                                            {employeeProfile.department_name ?? '-'} · {employeeProfile.position_title ?? '-'}
                                        </strong>
                                    </div>
                                    <div>
                                        <span className="text-slate-500">Kategori Kerja &amp; Shift:</span>{' '}
                                        <strong>
                                            {employeeProfile.work_category ?? 'NON_SHIFT'} ({employeeProfile.shift_name ?? 'Reguler'}
                                            {employeeProfile.shift_window ? ` · ${employeeProfile.shift_window}` : ''})
                                        </strong>
                                    </div>
                                    <div>
                                        <span className="text-slate-500">No. Telepon:</span>{' '}
                                        <strong>{employeeProfile.phone_number ?? '-'}</strong>
                                    </div>
                                </div>
                            </div>
                        )}

                        {/* Notification Preferences */}
                        <div className="rounded-xl border border-slate-200 p-4 space-y-2.5 text-xs">
                            <div className="flex items-center justify-between">
                                <span className="font-semibold text-slate-900">Preferensi Notifikasi Internal</span>
                                <Link href="/settings/password" className="font-semibold text-sky-700 hover:underline">
                                    Perbarui Kata Sandi &rarr;
                                </Link>
                            </div>
                            <div className="grid grid-cols-1 gap-2 sm:grid-cols-2">
                                {[
                                    { key: 'approval_results', label: 'Hasil persetujuan / penolakan pengajuan' },
                                    { key: 'returned_revisions', label: 'Pengajuan dikembalikan untuk revisi' },
                                    { key: 'attendance_anomalies', label: 'Peringatan anomali / error kehadiran' },
                                    { key: 'settlement_updates', label: 'Progres penyelesaian pembayaran biaya' },
                                    { key: 'policy_announcements', label: 'Pengumuman & konfirmasi kebijakan HR' },
                                ].map((pref) => {
                                    const prefKey = pref.key as keyof NotificationPreferences;
                                    return (
                                        <label key={pref.key} className="flex items-center gap-2 text-slate-700">
                                            <input
                                                type="checkbox"
                                                checked={Boolean(data.notification_preferences?.[prefKey])}
                                                onChange={(e) =>
                                                    setData('notification_preferences', {
                                                        ...data.notification_preferences,
                                                        [prefKey]: e.target.checked,
                                                    })
                                                }
                                            />
                                            <span>{pref.label}</span>
                                        </label>
                                    );
                                })}
                            </div>
                        </div>

                        <div className="flex items-center gap-4">
                            <Button disabled={processing}>Save</Button>

                            <Transition
                                show={recentlySuccessful}
                                enter="transition ease-in-out"
                                enterFrom="opacity-0"
                                leave="transition ease-in-out"
                                leaveTo="opacity-0"
                            >
                                <p className="text-sm text-neutral-600">Saved</p>
                            </Transition>
                        </div>
                    </form>
                </div>

                <DeleteUser />
            </SettingsLayout>
        </AppLayout>
    );
}
