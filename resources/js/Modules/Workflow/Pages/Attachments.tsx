import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';
import { Head, router } from '@inertiajs/react';
import { Download, FileSpreadsheet, FileText, Paperclip } from 'lucide-react';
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
    filters: {
        module?: string;
        start_date?: string;
        end_date?: string;
        search?: string;
    };
}

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Dashboard', href: '/dashboard' },
    { title: 'Pusat Lampiran', href: '/workflow/attachments' },
];

export default function WorkflowAttachments({ attachments, filters }: Props) {
    const [moduleFilter, setModuleFilter] = useState(filters.module ?? 'ALL');
    const [startDate, setStartDate] = useState(filters.start_date ?? '');
    const [endDate, setEndDate] = useState(filters.end_date ?? '');
    const [search, setSearch] = useState(filters.search ?? '');

    const handleFilter = (nextModule = moduleFilter): void => {
        setModuleFilter(nextModule);
        router.get(
            '/workflow/attachments',
            {
                module: nextModule === 'ALL' ? undefined : nextModule,
                start_date: startDate || undefined,
                end_date: endDate || undefined,
                search: search || undefined,
            },
            { preserveState: true, preserveScroll: true },
        );
    };

    const buildCsvUrl = (): string => {
        const params = new URLSearchParams();
        if (moduleFilter && moduleFilter !== 'ALL') params.set('module', moduleFilter);
        if (startDate) params.set('start_date', startDate);
        if (endDate) params.set('end_date', endDate);
        if (search) params.set('search', search);
        const qs = params.toString();
        return qs ? `/workflow/attachments/export-csv?${qs}` : '/workflow/attachments/export-csv';
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Repositori Lampiran Terpusat" />

            <div className="mx-auto w-full max-w-6xl space-y-5 px-3 py-4 sm:px-6 sm:py-6">
                <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                    <div>
                        <h1 className="flex items-center gap-2 text-xl font-bold text-slate-900 sm:text-2xl">
                            <Paperclip className="h-6 w-6 text-slate-800" />
                            Daftar &amp; Repositori Lampiran Terpusat
                        </h1>
                        <p className="text-xs text-slate-600 sm:text-sm">
                            Akses surat sakit/izin, bukti koreksi absensi, kuitansi klaim biaya, dan dokumen pengumuman perusahaan.
                        </p>
                    </div>

                    <a
                        href={buildCsvUrl()}
                        className="inline-flex w-fit items-center gap-1.5 rounded-lg bg-emerald-700 px-3.5 py-2 text-xs font-semibold text-white"
                    >
                        <FileSpreadsheet className="h-4 w-4" />
                        Ekspor Daftar CSV
                    </a>
                </div>

                {/* Filters */}
                <div className="space-y-3 rounded-xl border border-slate-200 bg-white p-3.5">
                    <div className="flex flex-wrap gap-1.5">
                        {[
                            { key: 'ALL', label: 'Semua' },
                            { key: 'ANNOUNCEMENT', label: 'Pengumuman' },
                            { key: 'ATTENDANCE', label: 'Surat Izin / Kehadiran' },
                            { key: 'EXPENSE', label: 'Kuitansi Pengeluaran' },
                        ].map((tab) => (
                            <button
                                key={tab.key}
                                type="button"
                                onClick={() => handleFilter(tab.key)}
                                className={`rounded-lg px-3 py-1.5 text-xs font-semibold ${
                                    moduleFilter === tab.key
                                        ? 'bg-slate-900 text-white'
                                        : 'border border-slate-200 bg-slate-50 text-slate-700'
                                }`}
                            >
                                {tab.label}
                            </button>
                        ))}
                    </div>

                    <div className="grid grid-cols-1 gap-2 sm:grid-cols-4">
                        <input
                            type="date"
                            value={startDate}
                            onChange={(e) => setStartDate(e.target.value)}
                            aria-label="Dari Tanggal"
                            className="rounded-lg border border-slate-300 px-3 py-1.5 text-xs"
                        />
                        <input
                            type="date"
                            value={endDate}
                            onChange={(e) => setEndDate(e.target.value)}
                            aria-label="Sampai Tanggal"
                            className="rounded-lg border border-slate-300 px-3 py-1.5 text-xs"
                        />
                        <input
                            type="text"
                            value={search}
                            onChange={(e) => setSearch(e.target.value)}
                            placeholder="Cari nama berkas / pemilik..."
                            className="rounded-lg border border-slate-300 px-3 py-1.5 text-xs"
                        />
                        <button
                            type="button"
                            onClick={() => handleFilter(moduleFilter)}
                            className="rounded-lg bg-slate-900 px-3 py-1.5 text-xs font-semibold text-white"
                        >
                            Terapkan Filter
                        </button>
                    </div>
                </div>

                <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3">
                    {attachments.length === 0 ? (
                        <div className="col-span-full rounded-xl border border-dashed border-slate-300 bg-white p-8 text-center text-sm text-slate-500">
                            Belum ada berkas lampiran pada filter ini.
                        </div>
                    ) : (
                        attachments.map((att) => (
                            <div
                                key={att.uid}
                                className="flex flex-col justify-between gap-3 rounded-xl border border-slate-200 bg-white p-4 shadow-xs"
                            >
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
