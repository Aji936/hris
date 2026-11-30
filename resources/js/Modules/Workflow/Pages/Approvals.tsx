import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { CheckCircle2, Download, History, Inbox, RotateCcw, Settings2, XCircle } from 'lucide-react';
import { useState } from 'react';
import { formatIdr } from '../../Expense/types';

interface ApprovalStepEntry {
    step: string;
    actor: string;
    at: string;
    done: boolean;
}

interface ApprovalItem {
    uid: string;
    id: number;
    module: 'ATTENDANCE' | 'EXPENSE' | 'SETTLEMENT';
    module_label: string;
    reference_number: string;
    title: string;
    description?: string | null;
    requester_name: string;
    requester_code: string;
    department_id?: number | null;
    department_name: string;
    submitted_date: string;
    period_label?: string | null;
    amount: string | null;
    urgency: 'HIGH' | 'NORMAL';
    urgency_label: string;
    status: string;
    status_label: string;
    returned_note?: string | null;
    detail_url: string;
    approve_endpoint: string | null;
    approve_payload: Record<string, unknown>;
    return_endpoint: string | null;
    reject_endpoint: string | null;
    attachments: Array<{ name: string; url: string }>;
    approval_steps: ApprovalStepEntry[];
    audit_history: Array<{ id: number; event: string; actor_name: string; created_at: string }>;
}

interface Props {
    items: ApprovalItem[];
    departments: Array<{ id: number; name: string }>;
    canManageRouting: boolean;
    filters: {
        module?: string;
        department_id?: string;
        urgency?: string;
        search?: string;
    };
}

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Dashboard', href: '/dashboard' },
    { title: 'Pusat Persetujuan', href: '/workflow/approvals' },
];

export default function WorkflowApprovals({ items, departments, canManageRouting, filters }: Props) {
    const page = usePage<SharedData>();
    const flash = (page.props.flash ?? {}) as { success?: string; error?: string };

    const [moduleFilter, setModuleFilter] = useState(filters.module ?? 'ALL');
    const [departmentId, setDepartmentId] = useState(filters.department_id ?? '');
    const [urgency, setUrgency] = useState(filters.urgency ?? 'ALL');
    const [search, setSearch] = useState(filters.search ?? '');
    const [activeItem, setActiveItem] = useState<ApprovalItem | null>(null);
    const [reasonText, setReasonText] = useState('');

    const applyFilter = (
        nextModule = moduleFilter,
        nextDept = departmentId,
        nextUrgency = urgency,
    ): void => {
        router.get(
            '/workflow/approvals',
            {
                module: nextModule === 'ALL' ? undefined : nextModule,
                department_id: nextDept || undefined,
                urgency: nextUrgency === 'ALL' ? undefined : nextUrgency,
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
            <Head title="Pusat Persetujuan Terpadu" />

            <div className="mx-auto w-full max-w-7xl space-y-5 px-3 py-4 sm:px-6 sm:py-6">
                <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                    <div>
                        <h1 className="flex items-center gap-2 text-xl font-bold text-slate-900 sm:text-2xl">
                            <Inbox className="h-6 w-6 text-slate-800" />
                            Pusat Persetujuan Terpadu (Unified Approval Inbox)
                        </h1>
                        <p className="text-xs text-slate-600 sm:text-sm">
                            Tinjau seluruh pengajuan Kehadiran/Cuti/Lembur, Klaim Pengeluaran, dan Penyelesaian Uang Muka dalam satu layar.
                        </p>
                    </div>

                    <div className="flex flex-wrap items-center gap-2">
                        <span className="inline-flex items-center rounded-full bg-slate-900 px-3 py-1 text-xs font-semibold text-white">
                            {items.length} Menunggu Tindakan
                        </span>
                        {canManageRouting && (
                            <Link
                                href="/workflow/routing"
                                className="inline-flex items-center gap-1.5 rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-semibold text-slate-800 hover:bg-slate-50"
                            >
                                <Settings2 className="h-3.5 w-3.5" />
                                Rute Persetujuan
                            </Link>
                        )}
                    </div>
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

                {/* Filter Tabs + Department + Urgency + Search */}
                <div className="space-y-3 rounded-xl border border-slate-200 bg-white p-3.5">
                    <div className="flex flex-wrap gap-1.5">
                        {[
                            { key: 'ALL', label: 'Semua Modul' },
                            { key: 'ATTENDANCE', label: 'Kehadiran / Cuti / Shift' },
                            { key: 'EXPENSE', label: 'Klaim Pengeluaran' },
                            { key: 'SETTLEMENT', label: 'Penyelesaian Biaya' },
                        ].map((tab) => (
                            <button
                                key={tab.key}
                                type="button"
                                onClick={() => {
                                    setModuleFilter(tab.key);
                                    applyFilter(tab.key, departmentId, urgency);
                                }}
                                className={`rounded-lg px-3 py-1.5 text-xs font-semibold ${moduleFilter === tab.key
                                        ? 'bg-slate-900 text-white'
                                        : 'border border-slate-200 bg-slate-50 text-slate-700'
                                    }`}
                            >
                                {tab.label}
                            </button>
                        ))}
                    </div>

                    <div className="grid grid-cols-1 gap-2 sm:grid-cols-4">
                        <select
                            value={departmentId}
                            onChange={(e) => {
                                setDepartmentId(e.target.value);
                                applyFilter(moduleFilter, e.target.value, urgency);
                            }}
                            className="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs"
                        >
                            <option value="">Semua Departemen</option>
                            {departments.map((d) => (
                                <option key={d.id} value={d.id}>
                                    {d.name}
                                </option>
                            ))}
                        </select>

                        <select
                            value={urgency}
                            onChange={(e) => {
                                setUrgency(e.target.value);
                                applyFilter(moduleFilter, departmentId, e.target.value);
                            }}
                            className="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs"
                        >
                            <option value="ALL">Semua Urgensi</option>
                            <option value="HIGH">Mendesak (Cash Advance / &ge;48 Jam / Selisih)</option>
                            <option value="NORMAL">Normal</option>
                        </select>

                        <input
                            type="text"
                            value={search}
                            onChange={(e) => setSearch(e.target.value)}
                            placeholder="Cari referensi, nama..."
                            className="rounded-lg border border-slate-300 px-3 py-1.5 text-xs"
                        />

                        <button
                            type="button"
                            onClick={() => applyFilter(moduleFilter, departmentId, urgency)}
                            className="rounded-lg bg-slate-900 px-3 py-1.5 text-xs font-semibold text-white"
                        >
                            Terapkan Filter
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
                                        <span
                                            className={`rounded-full px-2 py-0.5 text-[11px] font-semibold ${item.urgency === 'HIGH'
                                                    ? 'bg-rose-100 text-rose-800'
                                                    : 'bg-amber-100 text-amber-800'
                                                }`}
                                        >
                                            {item.urgency_label} · {item.status_label}
                                        </span>
                                    </div>
                                    <h3 className="text-sm font-bold text-slate-900 sm:text-base">{item.title}</h3>
                                    <p className="text-xs text-slate-600">
                                        {item.requester_name} ({item.requester_code}) · {item.department_name} · {item.submitted_date}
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
                                        Detail &amp; Persetujuan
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

                {/* Detail, Approval History & Audit Modal */}
                {activeItem && (
                    <div className="fixed inset-0 z-50 flex items-end justify-center bg-slate-900/50 p-0 sm:items-center sm:p-4">
                        <div className="max-h-[92vh] w-full max-w-2xl overflow-y-auto rounded-t-2xl bg-white p-4 shadow-xl sm:rounded-2xl sm:p-6">
                            <div className="flex items-start justify-between border-b border-slate-200 pb-3">
                                <div>
                                    <div className="font-mono text-xs text-slate-500">
                                        {activeItem.module_label} · {activeItem.reference_number}
                                    </div>
                                    <h2 className="text-base font-bold text-slate-900 sm:text-lg">{activeItem.title}</h2>
                                    <p className="text-xs text-slate-600">
                                        {activeItem.requester_name} ({activeItem.department_name}) · {activeItem.period_label}
                                    </p>
                                </div>
                                <button type="button" onClick={() => setActiveItem(null)} className="p-1 text-slate-500">
                                    <XCircle className="h-5 w-5" />
                                </button>
                            </div>

                            <div className="mt-4 space-y-4 text-xs">
                                {activeItem.description && (
                                    <div className="rounded-lg bg-slate-50 p-3 text-slate-700">
                                        <strong>Keterangan / Alasan:</strong> {activeItem.description}
                                    </div>
                                )}

                                {activeItem.returned_note && (
                                    <div className="rounded-lg border border-orange-200 bg-orange-50 p-3 text-orange-900">
                                        <strong>Catatan Pengembalian / Revisi Sebelumnya:</strong> {activeItem.returned_note}
                                    </div>
                                )}

                                {/* Approval Chain History */}
                                <div>
                                    <div className="mb-1.5 font-semibold text-slate-700">Jejak Persetujuan Berjenjang</div>
                                    <div className="space-y-1.5 rounded-lg border border-slate-200 p-3">
                                        {activeItem.approval_steps.map((step, i) => (
                                            <div key={i} className="flex items-center justify-between gap-2">
                                                <span className={step.done ? 'font-semibold text-emerald-700' : 'text-slate-600'}>
                                                    {step.done ? '✓ ' : '• '}
                                                    {step.step} — {step.actor}
                                                </span>
                                                <span className="font-mono text-[11px] text-slate-500">{step.at}</span>
                                            </div>
                                        ))}
                                    </div>
                                </div>

                                {activeItem.attachments.length > 0 && (
                                    <div>
                                        <div className="mb-1.5 font-semibold text-slate-700">Lampiran Bukti / Kuitansi</div>
                                        <div className="flex flex-wrap gap-2">
                                            {activeItem.attachments.map((att, i) => (
                                                <a
                                                    key={i}
                                                    href={att.url}
                                                    target="_blank"
                                                    rel="noreferrer"
                                                    className="inline-flex items-center gap-1 rounded-md border border-slate-300 px-2.5 py-1.5 font-semibold text-sky-700"
                                                >
                                                    <Download className="h-3.5 w-3.5" />
                                                    {att.name}
                                                </a>
                                            ))}
                                        </div>
                                    </div>
                                )}

                                {activeItem.audit_history.length > 0 && (
                                    <div>
                                        <div className="mb-1.5 flex items-center gap-1 font-semibold text-slate-700">
                                            <History className="h-3.5 w-3.5" />
                                            Catatan Audit (AuditLog)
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
                                    <div className="space-y-2.5 border-t border-slate-200 pt-3">
                                        <label className="block font-semibold text-slate-700">
                                            Komentar Persetujuan (Wajib diisi jika Mengembalikan atau Menolak)
                                        </label>
                                        <textarea
                                            rows={2}
                                            value={reasonText}
                                            onChange={(e) => setReasonText(e.target.value)}
                                            placeholder="Tulis catatan persetujuan atau alasan pengembalian/penolakan..."
                                            className="w-full rounded-lg border border-slate-300 px-3 py-2 text-xs"
                                        />
                                        <div className="flex flex-wrap gap-2">
                                            <button
                                                type="button"
                                                onClick={() => handleQuickApprove(activeItem)}
                                                className="inline-flex items-center gap-1 rounded-lg bg-emerald-600 px-3.5 py-2 text-xs font-semibold text-white"
                                            >
                                                <CheckCircle2 className="h-4 w-4" />
                                                Setujui
                                            </button>
                                            {activeItem.return_endpoint && (
                                                <button
                                                    type="button"
                                                    disabled={!reasonText.trim()}
                                                    onClick={() => handleQuickReturnOrReject(activeItem, 'return')}
                                                    className="inline-flex items-center gap-1 rounded-lg bg-amber-600 px-3.5 py-2 text-xs font-semibold text-white disabled:opacity-50"
                                                >
                                                    <RotateCcw className="h-4 w-4" />
                                                    Kembalikan (Revisi)
                                                </button>
                                            )}
                                            {activeItem.reject_endpoint && (
                                                <button
                                                    type="button"
                                                    disabled={!reasonText.trim()}
                                                    onClick={() => handleQuickReturnOrReject(activeItem, 'reject')}
                                                    className="rounded-lg bg-rose-600 px-3.5 py-2 text-xs font-semibold text-white disabled:opacity-50"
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
