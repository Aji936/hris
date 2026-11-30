import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';
import { Head, Link } from '@inertiajs/react';
import { AlertTriangle, Bell, CheckCircle2, Info, RotateCcw } from 'lucide-react';
import { useState } from 'react';

interface NotificationItem {
    id: string;
    category: 'RETURNED' | 'APPROVAL_RESULT' | 'ATTENDANCE_ERROR' | 'SETTLEMENT_PROGRESS' | 'ANNOUNCEMENT' | string;
    category_label: string;
    severity: 'warning' | 'success' | 'danger' | 'info' | string;
    title: string;
    message: string;
    url: string;
    timestamp: string;
}

interface Props {
    notifications: NotificationItem[];
}

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Dashboard', href: '/dashboard' },
    { title: 'Notifikasi & Anomali', href: '/workflow/notifications' },
];

export default function WorkflowNotifications({ notifications }: Props) {
    const [category, setCategory] = useState<string>('ALL');

    const visible = category === 'ALL' ? notifications : notifications.filter((n) => n.category === category);

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Daftar Pemberitahuan & Anomali" />

            <div className="mx-auto w-full max-w-5xl space-y-5 px-3 py-4 sm:px-6 sm:py-6">
                <div className="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                    <div>
                        <h1 className="flex items-center gap-2 text-xl font-bold text-slate-900 sm:text-2xl">
                            <Bell className="h-6 w-6 text-slate-800" />
                            Pemberitahuan, Revisi &amp; Anomali
                        </h1>
                        <p className="text-xs text-slate-600 sm:text-sm">
                            Hasil persetujuan, pengajuan yang dikembalikan untuk revisi, kesalahan absensi, serta progres penyelesaian biaya.
                        </p>
                    </div>
                    <Link
                        href="/settings/profile"
                        className="w-fit rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-semibold text-slate-700"
                    >
                        Atur Preferensi Notifikasi
                    </Link>
                </div>

                <div className="flex flex-wrap gap-1.5">
                    {[
                        { key: 'ALL', label: 'Semua' },
                        { key: 'RETURNED', label: 'Dikembalikan / Revisi' },
                        { key: 'ATTENDANCE_ERROR', label: 'Error Kehadiran' },
                        { key: 'APPROVAL_RESULT', label: 'Hasil Persetujuan' },
                        { key: 'SETTLEMENT_PROGRESS', label: 'Progres Pembayaran' },
                        { key: 'ANNOUNCEMENT', label: 'Kebijakan HR' },
                    ].map((tab) => (
                        <button
                            key={tab.key}
                            type="button"
                            onClick={() => setCategory(tab.key)}
                            className={`rounded-lg px-3 py-1.5 text-xs font-semibold ${
                                category === tab.key ? 'bg-slate-900 text-white' : 'border border-slate-200 bg-white text-slate-700'
                            }`}
                        >
                            {tab.label}
                        </button>
                    ))}
                </div>

                <div className="space-y-2.5">
                    {visible.length === 0 ? (
                        <div className="rounded-xl border border-dashed border-slate-300 bg-white p-8 text-center text-sm text-slate-500">
                            Tidak ada pemberitahuan pada kategori ini.
                        </div>
                    ) : (
                        visible.map((item) => (
                            <div
                                key={item.id}
                                className="flex flex-col justify-between gap-3 rounded-xl border border-slate-200 bg-white p-4 shadow-xs sm:flex-row sm:items-center"
                            >
                                <div className="flex items-start gap-3">
                                    <div className="mt-0.5 shrink-0">
                                        {item.severity === 'danger' ? (
                                            <AlertTriangle className="h-5 w-5 text-rose-600" />
                                        ) : item.severity === 'warning' ? (
                                            <RotateCcw className="h-5 w-5 text-amber-600" />
                                        ) : item.severity === 'success' ? (
                                            <CheckCircle2 className="h-5 w-5 text-emerald-600" />
                                        ) : (
                                            <Info className="h-5 w-5 text-sky-600" />
                                        )}
                                    </div>
                                    <div className="space-y-0.5">
                                        <div className="flex flex-wrap items-center gap-2">
                                            <span className="rounded-md bg-slate-100 px-2 py-0.5 text-[11px] font-semibold text-slate-700">
                                                {item.category_label}
                                            </span>
                                            <span className="font-mono text-[11px] text-slate-500">{item.timestamp}</span>
                                        </div>
                                        <h3 className="text-sm font-bold text-slate-900">{item.title}</h3>
                                        <p className="text-xs text-slate-600">{item.message}</p>
                                    </div>
                                </div>

                                <Link
                                    href={item.url}
                                    className="w-fit shrink-0 rounded-lg bg-slate-900 px-3 py-1.5 text-xs font-semibold text-white"
                                >
                                    Tindak Lanjuti
                                </Link>
                            </div>
                        ))
                    )}
                </div>
            </div>
        </AppLayout>
    );
}
