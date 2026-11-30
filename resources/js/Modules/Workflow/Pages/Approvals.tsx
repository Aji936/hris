import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { CheckCircle2, Download, History, Inbox, RotateCcw, XCircle } from 'lucide-react';
import { useState } from 'react';
import { formatIdr } from '../../Expense/types';

interface ApprovalItem {
    uid: string;
    id: number;
    module: 'ATTENDANCE' | 'EXPENSE' | 'SETTLEMENT' | 'PURCHASING';
    module_label: string;
    reference_number: string;
    title: string;
    requester_name: string;
    department_name: string;
    submitted_date: string;
    amount: string | null;
    status: string;
    status_label: string;
    detail_url: string;
    approve_endpoint: string | null;
    approve_payload: Record<string, unknown>;
    return_endpoint: string | null;
    reject_endpoint: string | null;
    attachments: Array<{ name: string; url: string }>;
    audit_history: Array<{ id: number; event: string; actor_name: string; created_at: string }>;
}

interface Props {
    items: ApprovalItem[];
    filters: {
        module?: string;
        search?: string;
    };
}

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Dashboard', href: '/dashboard' },
    { title: 'Pusat Persetujuan', href: '/workflow/approvals' },
];

export default function WorkflowApprovals({ items, filters }: Props) {
    const page = usePage<SharedData>();
    const flash = (page.props.flash ?? {}) as { success?: string; error?: string };

    const [moduleFilter, setModuleFilter] = useState(filters.module ?? 'ALL');
    const [search, setSearch] = useState(filters.search ?? '');
    const [activeItem, setActiveItem] = useState<ApprovalItem | null>(null);
    const [reasonText, setReasonText] = useState('');

    const applyFilter = (nextModule = moduleFilter): void => {
        router.get(
            '/workflow/approvals',
            {
                module: nextModule === 'ALL' ? undefined : nextModule,
                search: search || undefined,
            },
            { preserveState: true, preserveScroll: true },
        );
    };

    const handleQuickApprove = (item: ApprovalItem): void => {
        if (!item.approve_endpoint) return;
        router.post(
            item.approve_endpoint,
            {
                ...item.approve_payload,
                note: reasonText || undefined,
            },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setReasonText('');
                    setActiveItem(null);
                },
            },
        );
    };

    const handleQuickReturnOrReject = (item: ApprovalItem, kind: 'return' | 'reject'): void => {
        const endpoint = kind === 'return' ? item.return_endpoint : item.reject_endpoint;
        if (!endpoint || !reasonText.trim()) return;
        router.post(
            endpoint,
            { reason: reasonText.trim() },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setReasonText('');
                    setActiveItem(null);
                },
            },
        );
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Pusat Persetujuan Tertunda" />

            <div className="mx-auto w-full max-w-7xl space-y-5 px-3 py-4 sm:px-6 sm:py-6">
                <div className="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                    <div>
                        <h1 className="flex items-center gap-2 text-xl font-bold text-slate-900 sm:text-2xl">
                            <Inbox className="h-6 w-6 text-slate-800" />
                            Pusat Persetujuan Tertunda (Unified Inbox)
                        </h1>
                        <p className="text-xs text-slate-600 sm:text-sm">
                            Satu layar terpadu untuk meninjau persetujuan Kehadiran/Cuti, Pengeluaran, Penyelesaian, dan Pembelian Terpusat.
                        </p>
                    </div>
                    <span className="inline-flex w-fit items-center rounded-full bg-slate-900 px-3 py-1 text-xs font-semibold text-white">
                        {items.length} Item Menunggu Tindakan
                    </span>
                </div>

                {flash.success && (
                    <div className="rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">
                        {flash.success}
                    </div>
                )}
                {flash.error && (
                    <div className="rounded-lg border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-800">
                        {flash.error}
                    </div>
                )}

                {/* Filter Tabs & Search */}
                <div className="flex flex-col gap-3 rounded-xl border border-slate-200 bg-white p-3 sm:flex-row sm:items-center sm:justify-between">
                    <div className="flex flex-wrap gap-1.5">
                        {[
                            { key: 'ALL', label: 'Semua' },
                            { key: 'ATTENDANCE', label: 'Kehadiran & Cuti' },
                            { key: 'EXPENSE', label: 'Pengeluaran' },
                            { key: 'SETTLEMENT', label: 'Settlement' },
                            { key: 'PURCHASING', label: 'Pembelian' },
                        ].map((tab) => (
                            <button
                                key={tab.key}
                                type="button"
                                onClick={() => {
                                    setModuleFilter(tab.key);
                                    applyFilter(tab.key);
                                }}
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

                    <div className="flex gap-2">
                        <input
                            type="text"
                            value={search}
                            onChange={(e) => setSearch(e.target.value)}
                            placeholder="Cari referensi, nama..."
                            className="w-full rounded-lg border border-slate-300 px-3 py-1.5 text-xs sm:w-56"
                        />
                        <button
                            type="button"
                            onClick={() => applyFilter(moduleFilter)}
                            className="rounded-lg bg-slate-900 px-3 py-1.5 text-xs font-semibold text-white"
                        >
                            Cari
                        </button>
                    </div>
                </div>

                {/* Items List */}
                <div className="space-y-3">
                    {items.length === 0 ? (
                        <div className="rounded-xl border border-dashed border-slate-300 bg-white p-8 text-center text-sm text-slate-500">
                            Tidak ada item tertunda yang memerlukan persetujuan Anda saat ini.
                        </div>
                    ) : (
                        items.map((item) => (
                            <div
                                key={item.uid}
                                className="flex flex-col justify-between gap-3 rounded-xl border border-slate-200 bg-white p-4 shadow-xs sm:flex-row sm:items-center"
                            >
                                <div className="space-y-1">
                                    <div className="flex flex-wrap items-center gap-2">
                                        <span className="rounded-md bg-slate-100 px-2 py-0.5 text-[11px] font-semibold text-slate-700">
                                            {item.module_label}
                                        </span>
                                        <span className="font-mono text-xs font-semibold text-slate-600">{item.reference_number}</span>
                                        <span className="rounded-full bg-amber-100 px-2 py-0.5 text-[11px] font-semibold text-amber-800">
                                            {item.status_label}
                                        </span>
                                    </div>
                                    <h3 className="text-sm font-bold text-slate-900 sm:text-base">{item.title}</h3>
                                    <p className="text-xs text-slate-600">
                                        {item.requester_name} ({item.department_name}) · {item.submitted_date}
                                        {item.amount !== null && ` · Nilai: ${formatIdr(item.amount)}`}
                                    </p>

                                    {item.attachments.length > 0 && (
                                        <div className="flex flex-wrap gap-2 pt-1">
                                            {item.attachments.map((att, idx) => (
                                                <a
                                                    key={idx}
                                                    href={att.url}
                                                    target="_blank"
                                                    rel="noreferrer"
                                                    className="inline-flex items-center gap-1 rounded-md border border-slate-200 bg-slate-50 px-2 py-1 text-[11px] font-medium text-sky-700"
                                                >
                                                    <Download className="h-3 w-3" />
                                                    {att.name}
                                                </a>
                                            ))}
                                        </div>
                                    )}
                                </div>

                                <div className="flex flex-wrap gap-2">
                                    <button
                                        type="button"
                                        onClick={() => {
                                            setActiveItem(item);
                                            setReasonText('');
                                        }}
                                        className="rounded-lg bg-slate-900 px-3.5 py-2 text-xs font-semibold text-white"
                                    >
                                        Tinjau & Audit
                                    </button>
                                    <Link
                                        href={item.detail_url}
                                        className="rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs font-semibold text-slate-700"
                                    >
                                        Buka Modul
                                    </Link>
                                </div>
                            </div>
                        ))
                    )}
                </div>

                {/* Review & Audit Modal */}
                {activeItem && (
                    <div className="fixed inset-0 z-50 flex items-end justify-center bg-slate-900/50 p-0 sm:items-center sm:p-4">
                        <div className="max-h-[90vh] w-full max-w-xl overflow-y-auto rounded-t-2xl bg-white p-4 shadow-xl sm:rounded-2xl sm:p-6">
                            <div className="flex items-start justify-between border-b border-slate-200 pb-3">
                                <div>
                                    <div className="font-mono text-xs text-slate-500">
                                        {activeItem.module_label} · {activeItem.reference_number}
                                    </div>
                                    <h2 className="text-base font-bold text-slate-900">{activeItem.title}</h2>
                                    <p className="text-xs text-slate-600">
                                        {activeItem.requester_name} ({activeItem.department_name})
                                    </p>
                                </div>
                                <button type="button" onClick={() => setActiveItem(null)} className="p-1 text-slate-500">
                                    <XCircle className="h-5 w-5" />
                                </button>
                            </div>

                            <div className="mt-4 space-y-4 text-xs">
                                {activeItem.audit_history.length > 0 && (
                                    <div>
                                        <div className="mb-1.5 flex items-center gap-1 font-semibold text-slate-700">
                                            <History className="h-3.5 w-3.5" />
                                            Riwayat Audit Terbaru
                                        </div>
                                        <div className="space-y-1 rounded-lg bg-slate-50 p-2.5">
                                            {activeItem.audit_history.map((log) => (
                                                <div key={log.id} className="flex justify-between gap-2 text-[11px] text-slate-600">
                                                    <span>
                                                        <strong>{log.event}</strong> oleh {log.actor_name}
                                                    </span>
                                                    <span className="font-mono">{log.created_at}</span>
                                                </div>
                                            ))}
                                        </div>
                                    </div>
                                )}

                                {activeItem.approve_endpoint ? (
                                    <div className="space-y-2.5">
                                        <textarea
                                            rows={2}
                                            value={reasonText}
                                            onChange={(e) => setReasonText(e.target.value)}
                                            placeholder="Catatan persetujuan / alasan revisi atau penolakan..."
                                            className="w-full rounded-lg border border-slate-300 px-3 py-2 text-xs"
                                        />
                                        <div className="flex flex-wrap gap-2">
                                            <button
                                                type="button"
                                                onClick={() => handleQuickApprove(activeItem)}
                                                className="inline-flex items-center gap-1 rounded-lg bg-emerald-600 px-3 py-2 text-xs font-semibold text-white"
                                            >
                                                <CheckCircle2 className="h-4 w-4" />
                                                Setujui
                                            </button>
                                            {activeItem.return_endpoint && (
                                                <button
                                                    type="button"
                                                    disabled={!reasonText.trim()}
                                                    onClick={() => handleQuickReturnOrReject(activeItem, 'return')}
                                                    className="inline-flex items-center gap-1 rounded-lg bg-amber-600 px-3 py-2 text-xs font-semibold text-white disabled:opacity-50"
                                                >
                                                    <RotateCcw className="h-4 w-4" />
                                                    Kembalikan
                                                </button>
                                            )}
                                            {activeItem.reject_endpoint && (
                                                <button
                                                    type="button"
                                                    disabled={!reasonText.trim()}
                                                    onClick={() => handleQuickReturnOrReject(activeItem, 'reject')}
                                                    className="rounded-lg bg-rose-600 px-3 py-2 text-xs font-semibold text-white disabled:opacity-50"
                                                >
                                                    Tolak
                                                </button>
                                            )}
                                        </div>
                                    </div>
                                ) : (
                                    <Link
                                        href={activeItem.detail_url}
                                        className="inline-block rounded-lg bg-slate-900 px-4 py-2 text-xs font-semibold text-white"
                                    >
                                        Proses Pembayaran di Konsol Settlement
                                    </Link>
                                )}
                            </div>
                        </div>
                    </div>
                )}
            </div>
        </AppLayout>
    );
}
