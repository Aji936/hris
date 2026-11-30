import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';
import { Head, router } from '@inertiajs/react';
import { Download, FileText, Paperclip } from 'lucide-react';
import { useState } from 'react';

interface AttachmentItem {
    uid: string;
    module: string;
    module_label: string;
    reference_number: string;
    title: string;
    file_name: string;
    owner_name: string;
    status_label: string;
    uploaded_at: string;
    download_url: string;
}

interface Props {
    attachments: AttachmentItem[];
    filters: { module?: string };
}

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Dashboard', href: '/dashboard' },
    { title: 'Pusat Lampiran', href: '/workflow/attachments' },
];

export default function WorkflowAttachments({ attachments, filters }: Props) {
    const [moduleFilter, setModuleFilter] = useState(filters.module ?? 'ALL');

    const handleFilter = (next: string): void => {
        setModuleFilter(next);
        router.get(
            '/workflow/attachments',
            { module: next === 'ALL' ? undefined : next },
            { preserveState: true, preserveScroll: true },
        );
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Repositori Lampiran Terpusat" />

            <div className="mx-auto w-full max-w-6xl space-y-5 px-3 py-4 sm:px-6 sm:py-6">
                <div>
                    <h1 className="flex items-center gap-2 text-xl font-bold text-slate-900 sm:text-2xl">
                        <Paperclip className="h-6 w-6 text-slate-800" />
                        Daftar &amp; Repositori Lampiran Terpusat
                    </h1>
                    <p className="text-xs text-slate-600 sm:text-sm">
                        Akses dokumen pengumuman, surat sakit/izin, kuitansi pengeluaran, serta lampiran pengadaan dalam satu tempat.
                    </p>
                </div>

                <div className="flex flex-wrap gap-1.5">
                    {[
                        { key: 'ALL', label: 'Semua' },
                        { key: 'ANNOUNCEMENT', label: 'Pengumuman' },
                        { key: 'ATTENDANCE', label: 'Cuti / Izin' },
                        { key: 'EXPENSE', label: 'Kuitansi Pengeluaran' },
                        { key: 'PURCHASING', label: 'Pembelian & GRN' },
                    ].map((tab) => (
                        <button
                            key={tab.key}
                            type="button"
                            onClick={() => handleFilter(tab.key)}
                            className={`rounded-lg px-3 py-1.5 text-xs font-semibold ${
                                moduleFilter === tab.key ? 'bg-slate-900 text-white' : 'border border-slate-200 bg-white text-slate-700'
                            }`}
                        >
                            {tab.label}
                        </button>
                    ))}
                </div>

                <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3">
                    {attachments.length === 0 ? (
                        <div className="col-span-full rounded-xl border border-dashed border-slate-300 bg-white p-8 text-center text-sm text-slate-500">
                            Belum ada berkas lampiran yang tersedia.
                        </div>
                    ) : (
                        attachments.map((att) => (
                            <div key={att.uid} className="flex flex-col justify-between gap-3 rounded-xl border border-slate-200 bg-white p-4 shadow-xs">
                                <div className="space-y-1">
                                    <div className="flex items-center justify-between gap-2 text-[11px]">
                                        <span className="rounded-md bg-slate-100 px-2 py-0.5 font-semibold text-slate-700">
                                            {att.module_label}
                                        </span>
                                        <span className="font-mono text-slate-500">{att.uploaded_at}</span>
                                    </div>
                                    <div className="flex items-center gap-1.5 pt-1 font-medium text-slate-900">
                                        <FileText className="h-4 w-4 shrink-0 text-slate-500" />
                                        <span className="truncate text-sm">{att.file_name}</span>
                                    </div>
                                    <p className="text-xs text-slate-600">
                                        {att.reference_number} · {att.title}
                                    </p>
                                    <p className="text-[11px] text-slate-500">
                                        Pemilik: {att.owner_name} · Status: {att.status_label}
                                    </p>
                                </div>

                                <a
                                    href={att.download_url}
                                    target="_blank"
                                    rel="noreferrer"
                                    className="inline-flex items-center justify-center gap-1.5 rounded-lg bg-slate-900 px-3 py-2 text-xs font-semibold text-white"
                                >
                                    <Download className="h-3.5 w-3.5" />
                                    Unduh Berkas
                                </a>
                            </div>
                        ))
                    )}
                </div>
            </div>
        </AppLayout>
    );
}
