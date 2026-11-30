import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { Head, router, usePage } from '@inertiajs/react';
import {
    AlertTriangle,
    Banknote,
    CheckCircle2,
    Clock,
    Download,
    FileText,
    Plus,
    RotateCcw,
    Trash2,
    Upload,
    XCircle,
} from 'lucide-react';
import { useMemo, useState, type FormEvent } from 'react';
import {
    type ApprovedAdvanceOption,
    type ExpenseClaimRecord,
    type ExpenseClaimStatusValue,
    type ExpenseClaimTypeValue,
    type ExpenseReceiptRecord,
    type OptionItem,
    type PaginatedResponse,
    type ReceiptVerificationStatusValue,
    formatIdr,
} from '../types';

interface Props {
    claims: PaginatedResponse<ExpenseClaimRecord>;
    approvedAdvances: ApprovedAdvanceOption[];
    statusCounts: Record<string, number>;
    currentEmployeeId: number | null;
    claimTypes: OptionItem[];
    receiptStatuses: OptionItem[];
    expenseAccounts: OptionItem[];
    categories: OptionItem[];
    capabilities: {
        canCreate: boolean;
        canApproveManager: boolean;
        canVerifyAccounting: boolean;
        canManageSettlements: boolean;
    };
    filters: {
        status?: string;
        claim_type?: string;
        search?: string;
    };
}

interface DraftItem {
    description: string;
    quantity: string;
    unit_price: string;
}

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Dashboard', href: '/dashboard' },
    { title: 'Klaim Pengeluaran', href: '/expenses' },
];

function statusBadge(status: ExpenseClaimStatusValue): { label: string; className: string } {
    switch (status) {
        case 'PENDING_MANAGER':
            return { label: 'Menunggu Atasan', className: 'bg-amber-100 text-amber-800 border-amber-200' };
        case 'PENDING_ACCOUNTING':
            return { label: 'Verifikasi Accounting', className: 'bg-sky-100 text-sky-800 border-sky-200' };
        case 'RETURNED':
            return { label: 'Dikembalikan', className: 'bg-orange-100 text-orange-800 border-orange-200' };
        case 'APPROVED':
            return { label: 'Disetujui Accounting', className: 'bg-emerald-100 text-emerald-800 border-emerald-200' };
        case 'REJECTED':
            return { label: 'Ditolak', className: 'bg-rose-100 text-rose-800 border-rose-200' };
        case 'CANCELLED':
            return { label: 'Dibatalkan', className: 'bg-slate-100 text-slate-700 border-slate-200' };
    }
}

function receiptBadge(status: ReceiptVerificationStatusValue): { label: string; className: string } {
    switch (status) {
        case 'COMPLETE':
            return { label: 'Lengkap', className: 'bg-emerald-100 text-emerald-800' };
        case 'BLURRY_DAMAGED':
            return { label: 'Rusak / Buram', className: 'bg-amber-100 text-amber-800' };
        case 'RESUBMIT_REQUIRED':
            return { label: 'Minta Kirim Ulang', className: 'bg-rose-100 text-rose-800' };
        default:
            return { label: 'Belum Diverifikasi', className: 'bg-slate-100 text-slate-700' };
    }
}

export default function ExpenseIndex({
    claims,
    approvedAdvances,
    statusCounts,
    currentEmployeeId,
    claimTypes,
    expenseAccounts,
    categories,
    capabilities,
    filters,
}: Props) {
    const page = usePage<SharedData>();
    const flash = (page.props.flash ?? {}) as { success?: string; error?: string };

    const [showCreateForm, setShowCreateForm] = useState(false);
    const [selectedClaim, setSelectedClaim] = useState<ExpenseClaimRecord | null>(null);
    const [submitting, setSubmitting] = useState(false);

    // Search & filter state
    const [searchText, setSearchText] = useState(filters.search ?? '');
    const [filterStatus, setFilterStatus] = useState(filters.status ?? '');
    const [filterType, setFilterType] = useState(filters.claim_type ?? '');

    // Create Claim Form State
    const [claimType, setClaimType] = useState<ExpenseClaimTypeValue>('REIMBURSEMENT');
    const [relatedAdvanceId, setRelatedAdvanceId] = useState<string>('');
    const [category, setCategory] = useState<string>(categories[0]?.value ?? 'TRANSPORT');
    const [expenseAccount, setExpenseAccount] = useState<string>(expenseAccounts[0]?.value ?? '6100-OPERASIONAL');
    const [title, setTitle] = useState('');
    const [description, setDescription] = useState('');
    const [claimDate, setClaimDate] = useState(new Date().toISOString().slice(0, 10));
    const [periodStart, setPeriodStart] = useState('');
    const [periodEnd, setPeriodEnd] = useState('');
    const [destination, setDestination] = useState('');
    const [cashAdvanceAmount, setCashAdvanceAmount] = useState('');
    const [items, setItems] = useState<DraftItem[]>([{ description: '', quantity: '1', unit_price: '' }]);
    const [receiptFiles, setReceiptFiles] = useState<File[]>([]);

    // Detail Modal Action State
    const [actionReason, setActionReason] = useState('');
    const [actionMode, setActionMode] = useState<'none' | 'return' | 'reject' | 'resubmit'>('none');
    const [resubmitTitle, setResubmitTitle] = useState('');
    const [resubmitActual, setResubmitActual] = useState('');
    const [resubmitFiles, setResubmitFiles] = useState<File[]>([]);
    const [extraReceiptFiles, setExtraReceiptFiles] = useState<File[]>([]);
    const [receiptVerifyNotes, setReceiptVerifyNotes] = useState<Record<number, string>>({});

    const calculatedItemsTotal = useMemo(() => {
        return items.reduce((sum, item) => {
            const qty = Number(item.quantity || 0);
            const price = Number(item.unit_price || 0);
            return sum + (Number.isNaN(qty) || Number.isNaN(price) ? 0 : qty * price);
        }, 0);
    }, [items]);

    const resolvedAdvanceNumber = useMemo(() => {
        if (relatedAdvanceId) {
            const found = approvedAdvances.find((adv) => String(adv.id) === relatedAdvanceId);
            if (found) {
                return Number(found.cash_advance_amount);
            }
        }
        return Number(cashAdvanceAmount || 0);
    }, [relatedAdvanceId, approvedAdvances, cashAdvanceAmount]);

    const advanceDifferencePreview = useMemo(() => {
        if (claimType !== 'ADVANCE_SETTLEMENT') {
            return 0;
        }
        return calculatedItemsTotal - resolvedAdvanceNumber;
    }, [claimType, calculatedItemsTotal, resolvedAdvanceNumber]);

    const applyFilters = (nextStatus = filterStatus, nextType = filterType, nextSearch = searchText): void => {
        router.get(
            '/expenses',
            {
                status: nextStatus || undefined,
                claim_type: nextType || undefined,
                search: nextSearch || undefined,
            },
            { preserveState: true, preserveScroll: true },
        );
    };

    const handleAddItem = (): void => {
        setItems((prev) => [...prev, { description: '', quantity: '1', unit_price: '' }]);
    };

    const handleRemoveItem = (idx: number): void => {
        setItems((prev) => (prev.length > 1 ? prev.filter((_, i) => i !== idx) : prev));
    };

    const handleSubmitClaim = (e: FormEvent): void => {
        e.preventDefault();
        setSubmitting(true);

        const formData = new FormData();
        formData.append('claim_type', claimType);
        formData.append('category', category);
        formData.append('expense_account', expenseAccount);
        formData.append('title', title);
        formData.append('description', description);
        formData.append('claim_date', claimDate);

        if (relatedAdvanceId) {
            formData.append('related_advance_id', relatedAdvanceId);
        }
        if (claimType === 'TRAVEL_TRANSPORT') {
            if (periodStart) formData.append('period_start', periodStart);
            if (periodEnd) formData.append('period_end', periodEnd);
            if (destination) formData.append('destination', destination);
        }
        if (claimType === 'CASH_ADVANCE' || claimType === 'ADVANCE_SETTLEMENT') {
            formData.append('cash_advance_amount', String(resolvedAdvanceNumber));
        }
        if (claimType !== 'CASH_ADVANCE') {
            formData.append('actual_amount', String(calculatedItemsTotal));
            const validItems = items.filter((item) => item.description.trim() !== '');
            validItems.forEach((item, index) => {
                const qty = Number(item.quantity || 1);
                const price = Number(item.unit_price || 0);
                formData.append(`items[${index}][description]`, item.description);
                formData.append(`items[${index}][quantity]`, String(qty));
                formData.append(`items[${index}][unit_price]`, String(price));
                formData.append(`items[${index}][amount]`, String(qty * price));
            });
        }

        receiptFiles.forEach((file, idx) => {
            formData.append(`receipts[${idx}]`, file);
        });

        router.post('/expenses', formData, {
            forceFormData: true,
            onSuccess: () => {
                setShowCreateForm(false);
                setTitle('');
                setDescription('');
                setCashAdvanceAmount('');
                setRelatedAdvanceId('');
                setItems([{ description: '', quantity: '1', unit_price: '' }]);
                setReceiptFiles([]);
            },
            onFinish: () => setSubmitting(false),
        });
    };

    const refreshSelectedClaim = (claimId: number): void => {
        const latest = claims.data.find((c) => c.id === claimId);
        if (latest) {
            setSelectedClaim(latest);
        }
    };

    const handleApproveClaim = (claim: ExpenseClaimRecord): void => {
        router.post(
            `/expenses/${claim.id}/approve`,
            { note: actionReason || undefined },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setActionReason('');
                    setSelectedClaim(null);
                },
            },
        );
    };

    const handleReturnOrReject = (claim: ExpenseClaimRecord, type: 'return' | 'reject'): void => {
        if (!actionReason.trim()) return;
        router.post(
            `/expenses/${claim.id}/${type}`,
            { reason: actionReason },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setActionReason('');
                    setActionMode('none');
                    setSelectedClaim(null);
                },
            },
        );
    };

    const handleCancelClaim = (claim: ExpenseClaimRecord): void => {
        router.post(
            `/expenses/${claim.id}/cancel`,
            {},
            {
                preserveScroll: true,
                onSuccess: () => setSelectedClaim(null),
            },
        );
    };

    const handleVerifyReceipt = (receipt: ExpenseReceiptRecord, status: ReceiptVerificationStatusValue): void => {
        router.post(
            `/expenses/receipts/${receipt.id}/verify`,
            {
                verification_status: status,
                verification_note: receiptVerifyNotes[receipt.id] ?? '',
            },
            {
                preserveScroll: true,
                onSuccess: () => {
                    if (selectedClaim) {
                        refreshSelectedClaim(selectedClaim.id);
                    }
                    setSelectedClaim(null);
                },
            },
        );
    };

    const handleUploadExtraReceipts = (e: FormEvent, claim: ExpenseClaimRecord): void => {
        e.preventDefault();
        if (extraReceiptFiles.length === 0) return;

        const formData = new FormData();
        extraReceiptFiles.forEach((file, idx) => formData.append(`receipts[${idx}]`, file));

        router.post(`/expenses/${claim.id}/receipts`, formData, {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => {
                setExtraReceiptFiles([]);
                setSelectedClaim(null);
            },
        });
    };

    const handleResubmitClaim = (e: FormEvent, claim: ExpenseClaimRecord): void => {
        e.preventDefault();
        const formData = new FormData();
        if (resubmitTitle.trim()) formData.append('title', resubmitTitle.trim());
        if (resubmitActual.trim()) formData.append('actual_amount', resubmitActual.trim());
        if (actionReason.trim()) formData.append('resubmit_note', actionReason.trim());
        resubmitFiles.forEach((file, idx) => formData.append(`receipts[${idx}]`, file));

        router.post(`/expenses/${claim.id}/resubmit`, formData, {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => {
                setActionMode('none');
                setActionReason('');
                setResubmitFiles([]);
                setSelectedClaim(null);
            },
        });
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Klaim Pengeluaran" />

            <div className="mx-auto w-full max-w-7xl space-y-5 px-3 py-4 sm:px-6 sm:py-6">
                {/* Header */}
                <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                    <div>
                        <h1 className="text-xl font-bold tracking-tight text-slate-900 sm:text-2xl">
                            Pengajuan & Verifikasi Pengeluaran
                        </h1>
                        <p className="text-xs text-slate-600 sm:text-sm">
                            Reimbursement, Cash Advance, Settlement Uang Muka, Perjalanan Dinas, dan Verifikasi Kuitansi.
                        </p>
                    </div>

                    <div className="flex flex-wrap gap-2">
                        {capabilities.canManageSettlements && (
                            <button
                                type="button"
                                onClick={() => router.get('/settlements')}
                                className="inline-flex items-center gap-1.5 rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs font-semibold text-slate-700 shadow-xs hover:bg-slate-50 sm:text-sm"
                            >
                                <Banknote className="h-4 w-4 text-emerald-600" />
                                Kelola Settlement
                            </button>
                        )}

                        {capabilities.canCreate && (
                            <button
                                type="button"
                                onClick={() => setShowCreateForm((prev) => !prev)}
                                className="inline-flex items-center gap-1.5 rounded-lg bg-slate-900 px-3.5 py-2 text-xs font-semibold text-white shadow-xs hover:bg-slate-800 sm:text-sm"
                            >
                                <Plus className="h-4 w-4" />
                                {showCreateForm ? 'Tutup Form' : 'Ajukan Pengeluaran'}
                            </button>
                        )}
                    </div>
                </div>

                {/* Flash Messages */}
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

                {/* Status Summary Grid */}
                <div className="grid grid-cols-2 gap-2.5 sm:grid-cols-5">
                    {[
                        { key: 'PENDING_MANAGER', label: 'Menunggu Atasan', tone: 'text-amber-700 bg-amber-50 border-amber-200' },
                        { key: 'PENDING_ACCOUNTING', label: 'Verifikasi Accounting', tone: 'text-sky-700 bg-sky-50 border-sky-200' },
                        { key: 'RETURNED', label: 'Perlu Revisi', tone: 'text-orange-700 bg-orange-50 border-orange-200' },
                        { key: 'APPROVED', label: 'Disetujui', tone: 'text-emerald-700 bg-emerald-50 border-emerald-200' },
                        { key: 'REJECTED', label: 'Ditolak', tone: 'text-rose-700 bg-rose-50 border-rose-200' },
                    ].map((card) => (
                        <button
                            key={card.key}
                            type="button"
                            onClick={() => {
                                const next = filterStatus === card.key ? '' : card.key;
                                setFilterStatus(next);
                                applyFilters(next, filterType, searchText);
                            }}
                            className={`rounded-xl border p-3 text-left transition ${card.tone} ${
                                filterStatus === card.key ? 'ring-2 ring-slate-900' : ''
                            }`}
                        >
                            <div className="text-[11px] font-medium opacity-85">{card.label}</div>
                            <div className="mt-1 text-lg font-bold">{statusCounts[card.key] ?? 0}</div>
                        </button>
                    ))}
                </div>

                {/* Create Claim Form */}
                {showCreateForm && (
                    <form
                        onSubmit={handleSubmitClaim}
                        className="space-y-4 rounded-xl border border-slate-200 bg-white p-4 shadow-xs sm:p-6"
                    >
                        <div className="flex items-center justify-between border-b border-slate-100 pb-3">
                            <h2 className="text-base font-semibold text-slate-900">Formulir Pengajuan Pengeluaran Baru</h2>
                            <span className="text-xs text-slate-500">Alur: Karyawan → Atasan → Accounting</span>
                        </div>

                        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3">
                            <div>
                                <label className="mb-1 block text-xs font-medium text-slate-700">Jenis Pengajuan</label>
                                <select
                                    value={claimType}
                                    onChange={(e) => setClaimType(e.target.value as ExpenseClaimTypeValue)}
                                    className="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm"
                                >
                                    {claimTypes.map((opt) => (
                                        <option key={opt.value} value={opt.value}>
                                            {opt.label}
                                        </option>
                                    ))}
                                </select>
                            </div>

                            <div>
                                <label className="mb-1 block text-xs font-medium text-slate-700">Kategori Biaya</label>
                                <select
                                    value={category}
                                    onChange={(e) => setCategory(e.target.value)}
                                    className="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm"
                                >
                                    {categories.map((opt) => (
                                        <option key={opt.value} value={opt.value}>
                                            {opt.label}
                                        </option>
                                    ))}
                                </select>
                            </div>

                            <div>
                                <label className="mb-1 block text-xs font-medium text-slate-700">Akun Biaya (COA)</label>
                                <select
                                    value={expenseAccount}
                                    onChange={(e) => setExpenseAccount(e.target.value)}
                                    className="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm"
                                >
                                    {expenseAccounts.map((opt) => (
                                        <option key={opt.value} value={opt.value}>
                                            {opt.label}
                                        </option>
                                    ))}
                                </select>
                            </div>

                            <div className="sm:col-span-2">
                                <label className="mb-1 block text-xs font-medium text-slate-700">Judul / Keperluan</label>
                                <input
                                    type="text"
                                    required
                                    value={title}
                                    onChange={(e) => setTitle(e.target.value)}
                                    placeholder="Contoh: Kunjungan Klien Surabaya / Pembelian ATK Gudang"
                                    className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
                                />
                            </div>

                            <div>
                                <label className="mb-1 block text-xs font-medium text-slate-700">Tanggal Pengajuan</label>
                                <input
                                    type="date"
                                    required
                                    value={claimDate}
                                    onChange={(e) => setClaimDate(e.target.value)}
                                    className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
                                />
                            </div>
                        </div>

                        {/* Travel & Transport fields */}
                        {claimType === 'TRAVEL_TRANSPORT' && (
                            <div className="grid grid-cols-1 gap-3 rounded-lg bg-slate-50 p-3 sm:grid-cols-3">
                                <div>
                                    <label className="mb-1 block text-xs font-medium text-slate-700">Kota / Tujuan Dinas</label>
                                    <input
                                        type="text"
                                        value={destination}
                                        onChange={(e) => setDestination(e.target.value)}
                                        placeholder="Contoh: Bandung - Jakarta"
                                        className="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm"
                                    />
                                </div>
                                <div>
                                    <label className="mb-1 block text-xs font-medium text-slate-700">Tanggal Berangkat</label>
                                    <input
                                        type="date"
                                        value={periodStart}
                                        onChange={(e) => setPeriodStart(e.target.value)}
                                        className="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm"
                                    />
                                </div>
                                <div>
                                    <label className="mb-1 block text-xs font-medium text-slate-700">Tanggal Kembali</label>
                                    <input
                                        type="date"
                                        value={periodEnd}
                                        onChange={(e) => setPeriodEnd(e.target.value)}
                                        className="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm"
                                    />
                                </div>
                            </div>
                        )}

                        {/* Cash Advance / Settlement Advance Reference */}
                        {(claimType === 'CASH_ADVANCE' || claimType === 'ADVANCE_SETTLEMENT') && (
                            <div className="grid grid-cols-1 gap-3 rounded-lg border border-sky-200 bg-sky-50/70 p-3 sm:grid-cols-2">
                                {claimType === 'ADVANCE_SETTLEMENT' && (
                                    <div>
                                        <label className="mb-1 block text-xs font-medium text-slate-700">
                                            Pilih Cash Advance Disetujui (Opsional)
                                        </label>
                                        <select
                                            value={relatedAdvanceId}
                                            onChange={(e) => setRelatedAdvanceId(e.target.value)}
                                            className="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm"
                                        >
                                            <option value="">-- Input Nominal Uang Muka Manual --</option>
                                            {approvedAdvances.map((adv) => (
                                                <option key={adv.id} value={adv.id}>
                                                    {adv.claim_number} - {adv.title} ({formatIdr(adv.cash_advance_amount)})
                                                </option>
                                            ))}
                                        </select>
                                    </div>
                                )}

                                <div>
                                    <label className="mb-1 block text-xs font-medium text-slate-700">
                                        Nominal Uang Muka (Cash Advance IDR)
                                    </label>
                                    <input
                                        type="number"
                                        min="0"
                                        step="1000"
                                        disabled={Boolean(relatedAdvanceId)}
                                        value={relatedAdvanceId ? String(resolvedAdvanceNumber) : cashAdvanceAmount}
                                        onChange={(e) => setCashAdvanceAmount(e.target.value)}
                                        placeholder="Contoh: 1500000"
                                        className="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm disabled:bg-slate-100"
                                    />
                                </div>
                            </div>
                        )}

                        {/* Itemized Expenses (for non-Cash-Advance) */}
                        {claimType !== 'CASH_ADVANCE' && (
                            <div className="space-y-2">
                                <div className="flex items-center justify-between">
                                    <label className="text-xs font-semibold text-slate-700">Rincian Item Biaya</label>
                                    <button
                                        type="button"
                                        onClick={handleAddItem}
                                        className="inline-flex items-center gap-1 rounded-md border border-slate-300 px-2.5 py-1 text-xs font-medium text-slate-700 hover:bg-slate-50"
                                    >
                                        <Plus className="h-3.5 w-3.5" />
                                        Tambah Item
                                    </button>
                                </div>

                                <div className="space-y-2">
                                    {items.map((item, idx) => (
                                        <div key={idx} className="grid grid-cols-12 gap-2 rounded-lg border border-slate-200 p-2.5">
                                            <input
                                                type="text"
                                                required
                                                value={item.description}
                                                onChange={(e) => {
                                                    const next = [...items];
                                                    next[idx].description = e.target.value;
                                                    setItems(next);
                                                }}
                                                placeholder="Deskripsi item biaya"
                                                className="col-span-12 rounded-md border border-slate-300 px-2.5 py-1.5 text-sm sm:col-span-5"
                                            />
                                            <input
                                                type="number"
                                                min="1"
                                                step="0.5"
                                                value={item.quantity}
                                                onChange={(e) => {
                                                    const next = [...items];
                                                    next[idx].quantity = e.target.value;
                                                    setItems(next);
                                                }}
                                                placeholder="Qty"
                                                className="col-span-4 rounded-md border border-slate-300 px-2.5 py-1.5 text-sm sm:col-span-2"
                                            />
                                            <input
                                                type="number"
                                                min="0"
                                                step="500"
                                                required
                                                value={item.unit_price}
                                                onChange={(e) => {
                                                    const next = [...items];
                                                    next[idx].unit_price = e.target.value;
                                                    setItems(next);
                                                }}
                                                placeholder="Harga Satuan (IDR)"
                                                className="col-span-6 rounded-md border border-slate-300 px-2.5 py-1.5 text-sm sm:col-span-4"
                                            />
                                            <button
                                                type="button"
                                                onClick={() => handleRemoveItem(idx)}
                                                aria-label="Hapus item"
                                                className="col-span-2 flex items-center justify-center rounded-md border border-rose-200 text-rose-600 hover:bg-rose-50 sm:col-span-1"
                                            >
                                                <Trash2 className="h-4 w-4" />
                                            </button>
                                        </div>
                                    ))}
                                </div>

                                <div className="flex flex-col gap-1 rounded-lg bg-slate-50 px-3 py-2.5 text-xs sm:flex-row sm:items-center sm:justify-between sm:text-sm">
                                    <span className="font-medium text-slate-700">Total Biaya Aktual: {formatIdr(calculatedItemsTotal)}</span>
                                    {claimType === 'ADVANCE_SETTLEMENT' && (
                                        <span
                                            className={`font-semibold ${
                                                advanceDifferencePreview > 0
                                                    ? 'text-amber-700'
                                                    : advanceDifferencePreview < 0
                                                      ? 'text-sky-700'
                                                      : 'text-emerald-700'
                                            }`}
                                        >
                                            {advanceDifferencePreview > 0
                                                ? `Kurang Bayar (Perusahaan Bayar): ${formatIdr(advanceDifferencePreview)}`
                                                : advanceDifferencePreview < 0
                                                  ? `Lebih Bayar (Wajib Kembalikan): ${formatIdr(Math.abs(advanceDifferencePreview))}`
                                                  : 'Selisih Rp 0 (Seimbang)'}
                                        </span>
                                    )}
                                </div>
                            </div>
                        )}

                        <div>
                            <label className="mb-1 block text-xs font-medium text-slate-700">Catatan / Keterangan</label>
                            <textarea
                                rows={2}
                                value={description}
                                onChange={(e) => setDescription(e.target.value)}
                                placeholder="Keterangan tambahan mengenai transaksi atau bukti kuitansi"
                                className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
                            />
                        </div>

                        <div>
                            <label className="mb-1 block text-xs font-medium text-slate-700">
                                Unggah Foto / PDF Tanda Terima (Kuitansi)
                            </label>
                            <input
                                type="file"
                                multiple
                                accept="image/*,.pdf"
                                onChange={(e) => setReceiptFiles(Array.from(e.target.files ?? []))}
                                className="block w-full text-xs text-slate-600 file:mr-3 file:rounded-lg file:border-0 file:bg-slate-900 file:px-3 file:py-2 file:text-xs file:font-semibold file:text-white"
                            />
                            {receiptFiles.length > 0 && (
                                <p className="mt-1 text-xs text-slate-600">{receiptFiles.length} berkas dipilih</p>
                            )}
                        </div>

                        <div className="flex justify-end gap-2 pt-2">
                            <button
                                type="button"
                                onClick={() => setShowCreateForm(false)}
                                className="rounded-lg border border-slate-300 px-4 py-2 text-sm font-medium text-slate-700"
                            >
                                Batal
                            </button>
                            <button
                                type="submit"
                                disabled={submitting}
                                className="rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white hover:bg-slate-800 disabled:opacity-60"
                            >
                                {submitting ? 'Mengirim...' : 'Kirim Pengajuan'}
                            </button>
                        </div>
                    </form>
                )}

                {/* Filter Bar */}
                <div className="flex flex-col gap-2 rounded-xl border border-slate-200 bg-white p-3 sm:flex-row sm:items-center">
                    <input
                        type="text"
                        value={searchText}
                        onChange={(e) => setSearchText(e.target.value)}
                        onKeyDown={(e) => {
                            if (e.key === 'Enter') applyFilters(filterStatus, filterType, searchText);
                        }}
                        placeholder="Cari nomor klaim, judul, atau nama karyawan..."
                        className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm sm:flex-1"
                    />
                    <select
                        value={filterType}
                        onChange={(e) => {
                            setFilterType(e.target.value);
                            applyFilters(filterStatus, e.target.value, searchText);
                        }}
                        className="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm"
                    >
                        <option value="">Semua Jenis</option>
                        {claimTypes.map((opt) => (
                            <option key={opt.value} value={opt.value}>
                                {opt.label}
                            </option>
                        ))}
                    </select>
                    <button
                        type="button"
                        onClick={() => applyFilters(filterStatus, filterType, searchText)}
                        className="rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white"
                    >
                        Filter
                    </button>
                </div>

                {/* Mobile Cards (360px friendly) */}
                <div className="space-y-3 lg:hidden">
                    {claims.data.length === 0 ? (
                        <div className="rounded-xl border border-slate-200 bg-white p-6 text-center text-sm text-slate-500">
                            Belum ada data klaim pengeluaran.
                        </div>
                    ) : (
                        claims.data.map((claim) => {
                            const badge = statusBadge(claim.status);
                            const rBadge = receiptBadge(claim.receipt_status);
                            return (
                                <div key={claim.id} className="space-y-2.5 rounded-xl border border-slate-200 bg-white p-4 shadow-xs">
                                    <div className="flex items-start justify-between gap-2">
                                        <div>
                                            <span className="font-mono text-xs font-semibold text-slate-500">{claim.claim_number}</span>
                                            <h3 className="text-sm font-semibold text-slate-900">{claim.title}</h3>
                                            <p className="text-xs text-slate-600">
                                                {claim.employee?.full_name} · {claim.claim_date}
                                            </p>
                                        </div>
                                        <span className={`rounded-full border px-2 py-0.5 text-[11px] font-semibold ${badge.className}`}>
                                            {badge.label}
                                        </span>
                                    </div>

                                    <div className="grid grid-cols-3 gap-2 rounded-lg bg-slate-50 p-2 text-xs">
                                        <div>
                                            <div className="text-[10px] text-slate-500">Uang Muka</div>
                                            <div className="font-semibold text-slate-800">{formatIdr(claim.cash_advance_amount)}</div>
                                        </div>
                                        <div>
                                            <div className="text-[10px] text-slate-500">Aktual</div>
                                            <div className="font-semibold text-slate-800">{formatIdr(claim.actual_amount)}</div>
                                        </div>
                                        <div>
                                            <div className="text-[10px] text-slate-500">Selisih</div>
                                            <div className="font-semibold text-slate-900">{formatIdr(claim.difference_amount)}</div>
                                        </div>
                                    </div>

                                    <div className="flex items-center justify-between pt-1">
                                        <span className={`rounded-full px-2 py-0.5 text-[11px] font-medium ${rBadge.className}`}>
                                            Kuitansi: {rBadge.label} ({claim.receipts?.length ?? 0})
                                        </span>
                                        <button
                                            type="button"
                                            onClick={() => {
                                                setSelectedClaim(claim);
                                                setActionMode('none');
                                                setActionReason('');
                                                setResubmitTitle(claim.title);
                                                setResubmitActual(claim.actual_amount);
                                            }}
                                            className="rounded-lg bg-slate-900 px-3 py-1.5 text-xs font-semibold text-white"
                                        >
                                            Detail & Aksi
                                        </button>
                                    </div>
                                </div>
                            );
                        })
                    )}
                </div>

                {/* Desktop Table */}
                <div className="hidden overflow-hidden rounded-xl border border-slate-200 bg-white shadow-xs lg:block">
                    <table className="w-full text-left text-sm">
                        <thead className="border-b border-slate-200 bg-slate-50 text-xs uppercase text-slate-600">
                            <tr>
                                <th className="px-4 py-3">No. Klaim & Tanggal</th>
                                <th className="px-4 py-3">Karyawan</th>
                                <th className="px-4 py-3">Jenis & Judul</th>
                                <th className="px-4 py-3 text-right">Uang Muka</th>
                                <th className="px-4 py-3 text-right">Aktual</th>
                                <th className="px-4 py-3 text-right">Selisih</th>
                                <th className="px-4 py-3">Status & Kuitansi</th>
                                <th className="px-4 py-3 text-right">Aksi</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-slate-100">
                            {claims.data.map((claim) => {
                                const badge = statusBadge(claim.status);
                                const rBadge = receiptBadge(claim.receipt_status);
                                return (
                                    <tr key={claim.id} className="hover:bg-slate-50/60">
                                        <td className="px-4 py-3">
                                            <div className="font-mono text-xs font-semibold text-slate-800">{claim.claim_number}</div>
                                            <div className="text-xs text-slate-500">{claim.claim_date}</div>
                                        </td>
                                        <td className="px-4 py-3">
                                            <div className="font-medium text-slate-900">{claim.employee?.full_name}</div>
                                            <div className="text-xs text-slate-500">{claim.employee?.department?.name ?? '-'}</div>
                                        </td>
                                        <td className="px-4 py-3">
                                            <div className="font-medium text-slate-900">{claim.title}</div>
                                            <div className="text-xs text-slate-500">
                                                {claimTypes.find((t) => t.value === claim.claim_type)?.label ?? claim.claim_type}
                                            </div>
                                        </td>
                                        <td className="px-4 py-3 text-right font-mono text-xs">{formatIdr(claim.cash_advance_amount)}</td>
                                        <td className="px-4 py-3 text-right font-mono text-xs">{formatIdr(claim.actual_amount)}</td>
                                        <td className="px-4 py-3 text-right font-mono text-xs font-semibold">{formatIdr(claim.difference_amount)}</td>
                                        <td className="px-4 py-3 space-y-1">
                                            <span className={`inline-block rounded-full border px-2 py-0.5 text-[11px] font-semibold ${badge.className}`}>
                                                {badge.label}
                                            </span>
                                            <div>
                                                <span className={`inline-block rounded-full px-2 py-0.5 text-[11px] font-medium ${rBadge.className}`}>
                                                    {rBadge.label} ({claim.receipts?.length ?? 0})
                                                </span>
                                            </div>
                                        </td>
                                        <td className="px-4 py-3 text-right">
                                            <button
                                                type="button"
                                                onClick={() => {
                                                    setSelectedClaim(claim);
                                                    setActionMode('none');
                                                    setActionReason('');
                                                    setResubmitTitle(claim.title);
                                                    setResubmitActual(claim.actual_amount);
                                                }}
                                                className="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-semibold text-slate-800 hover:bg-slate-50"
                                            >
                                                Detail
                                            </button>
                                        </td>
                                    </tr>
                                );
                            })}
                        </tbody>
                    </table>
                </div>

                {/* Claim Detail & Verification Modal */}
                {selectedClaim && (
                    <div className="fixed inset-0 z-50 flex items-end justify-center bg-slate-900/50 p-0 sm:items-center sm:p-4">
                        <div className="max-h-[92vh] w-full max-w-3xl overflow-y-auto rounded-t-2xl bg-white p-4 shadow-xl sm:rounded-2xl sm:p-6">
                            <div className="flex items-start justify-between border-b border-slate-200 pb-3">
                                <div>
                                    <div className="font-mono text-xs font-semibold text-slate-500">{selectedClaim.claim_number}</div>
                                    <h2 className="text-lg font-bold text-slate-900">{selectedClaim.title}</h2>
                                    <p className="text-xs text-slate-600">
                                        {selectedClaim.employee?.full_name} · {selectedClaim.expense_account}
                                    </p>
                                </div>
                                <button
                                    type="button"
                                    onClick={() => setSelectedClaim(null)}
                                    className="rounded-lg p-1 text-slate-500 hover:bg-slate-100"
                                >
                                    <XCircle className="h-5 w-5" />
                                </button>
                            </div>

                            <div className="mt-4 space-y-4 text-sm">
                                {selectedClaim.returned_reason && (
                                    <div className="rounded-lg border border-orange-200 bg-orange-50 p-3 text-xs text-orange-900">
                                        <strong>Alasan Pengembalian (Revisi #{selectedClaim.revision_count}):</strong> {selectedClaim.returned_reason}
                                    </div>
                                )}
                                {selectedClaim.rejection_reason && (
                                    <div className="rounded-lg border border-rose-200 bg-rose-50 p-3 text-xs text-rose-900">
                                        <strong>Alasan Penolakan:</strong> {selectedClaim.rejection_reason}
                                    </div>
                                )}

                                <div className="grid grid-cols-3 gap-2 rounded-xl bg-slate-50 p-3 text-xs">
                                    <div>
                                        <span className="text-slate-500">Uang Muka</span>
                                        <div className="text-sm font-bold text-slate-900">{formatIdr(selectedClaim.cash_advance_amount)}</div>
                                    </div>
                                    <div>
                                        <span className="text-slate-500">Biaya Aktual</span>
                                        <div className="text-sm font-bold text-slate-900">{formatIdr(selectedClaim.actual_amount)}</div>
                                    </div>
                                    <div>
                                        <span className="text-slate-500">Selisih</span>
                                        <div className="text-sm font-bold text-slate-900">{formatIdr(selectedClaim.difference_amount)}</div>
                                    </div>
                                </div>

                                {/* Line Items */}
                                {selectedClaim.items && selectedClaim.items.length > 0 && (
                                    <div>
                                        <h3 className="mb-2 text-xs font-semibold uppercase text-slate-500">Rincian Item</h3>
                                        <div className="divide-y divide-slate-100 rounded-lg border border-slate-200">
                                            {selectedClaim.items.map((item) => (
                                                <div key={item.id} className="flex items-center justify-between px-3 py-2 text-xs">
                                                    <div>
                                                        <div className="font-medium text-slate-800">{item.description}</div>
                                                        <div className="text-slate-500">
                                                            {item.quantity} × {formatIdr(item.unit_price)}
                                                        </div>
                                                    </div>
                                                    <div className="font-mono font-semibold text-slate-900">{formatIdr(item.amount)}</div>
                                                </div>
                                            ))}
                                        </div>
                                    </div>
                                )}

                                {/* Receipts & Accounting Verification */}
                                <div>
                                    <h3 className="mb-2 text-xs font-semibold uppercase text-slate-500">
                                        Lampiran Tanda Terima / Kuitansi
                                    </h3>
                                    <div className="space-y-2">
                                        {(selectedClaim.receipts ?? []).length === 0 ? (
                                            <p className="text-xs text-slate-500">Tidak ada lampiran kuitansi.</p>
                                        ) : (
                                            selectedClaim.receipts?.map((rcp) => {
                                                const rb = receiptBadge(rcp.verification_status);
                                                return (
                                                    <div key={rcp.id} className="space-y-2 rounded-lg border border-slate-200 p-3">
                                                        <div className="flex flex-wrap items-center justify-between gap-2">
                                                            <div className="flex items-center gap-2 text-xs">
                                                                <FileText className="h-4 w-4 text-slate-500" />
                                                                <span className="font-medium text-slate-800">{rcp.original_name}</span>
                                                                <span className={`rounded-full px-2 py-0.5 text-[11px] font-medium ${rb.className}`}>
                                                                    {rb.label}
                                                                </span>
                                                            </div>
                                                            <a
                                                                href={`/expenses/receipts/${rcp.id}/download`}
                                                                target="_blank"
                                                                rel="noreferrer"
                                                                className="inline-flex items-center gap-1 text-xs font-semibold text-sky-700 hover:underline"
                                                            >
                                                                <Download className="h-3.5 w-3.5" />
                                                                Unduh
                                                            </a>
                                                        </div>
                                                        {rcp.verification_note && (
                                                            <p className="text-xs text-slate-600">Catatan Accounting: {rcp.verification_note}</p>
                                                        )}

                                                        {capabilities.canVerifyAccounting &&
                                                            selectedClaim.status === 'PENDING_ACCOUNTING' && (
                                                                <div className="space-y-2 border-t border-slate-100 pt-2">
                                                                    <input
                                                                        type="text"
                                                                        value={receiptVerifyNotes[rcp.id] ?? ''}
                                                                        onChange={(e) =>
                                                                            setReceiptVerifyNotes((prev) => ({
                                                                                ...prev,
                                                                                [rcp.id]: e.target.value,
                                                                            }))
                                                                        }
                                                                        placeholder="Catatan verifikasi kuitansi (opsional)"
                                                                        className="w-full rounded-md border border-slate-300 px-2.5 py-1.5 text-xs"
                                                                    />
                                                                    <div className="flex flex-wrap gap-1.5">
                                                                        <button
                                                                            type="button"
                                                                            onClick={() => handleVerifyReceipt(rcp, 'COMPLETE')}
                                                                            className="rounded-md bg-emerald-600 px-2.5 py-1 text-[11px] font-semibold text-white"
                                                                        >
                                                                            Lengkap
                                                                        </button>
                                                                        <button
                                                                            type="button"
                                                                            onClick={() => handleVerifyReceipt(rcp, 'BLURRY_DAMAGED')}
                                                                            className="rounded-md bg-amber-600 px-2.5 py-1 text-[11px] font-semibold text-white"
                                                                        >
                                                                            Rusak / Buram
                                                                        </button>
                                                                        <button
                                                                            type="button"
                                                                            onClick={() => handleVerifyReceipt(rcp, 'RESUBMIT_REQUIRED')}
                                                                            className="rounded-md bg-rose-600 px-2.5 py-1 text-[11px] font-semibold text-white"
                                                                        >
                                                                            Minta Kirim Ulang
                                                                        </button>
                                                                    </div>
                                                                </div>
                                                            )}
                                                    </div>
                                                );
                                            })
                                        )}
                                    </div>

                                    {/* Owner upload supplemental receipt */}
                                    {currentEmployeeId === selectedClaim.employee_id &&
                                        ['PENDING_MANAGER', 'PENDING_ACCOUNTING', 'RETURNED'].includes(selectedClaim.status) && (
                                            <form
                                                onSubmit={(e) => handleUploadExtraReceipts(e, selectedClaim)}
                                                className="mt-2 flex flex-col gap-2 rounded-lg bg-slate-50 p-2.5 sm:flex-row sm:items-center"
                                            >
                                                <input
                                                    type="file"
                                                    multiple
                                                    accept="image/*,.pdf"
                                                    onChange={(e) => setExtraReceiptFiles(Array.from(e.target.files ?? []))}
                                                    className="text-xs text-slate-600"
                                                />
                                                <button
                                                    type="submit"
                                                    disabled={extraReceiptFiles.length === 0}
                                                    className="inline-flex items-center justify-center gap-1 rounded-md bg-slate-800 px-3 py-1.5 text-xs font-semibold text-white disabled:opacity-50"
                                                >
                                                    <Upload className="h-3.5 w-3.5" />
                                                    Unggah Susulan
                                                </button>
                                            </form>
                                        )}
                                </div>

                                {/* Workflow Actions for Manager / Accounting */}
                                {((capabilities.canApproveManager && selectedClaim.status === 'PENDING_MANAGER') ||
                                    (capabilities.canVerifyAccounting && selectedClaim.status === 'PENDING_ACCOUNTING')) && (
                                    <div className="space-y-2 rounded-xl border border-slate-200 bg-slate-50 p-3">
                                        <div className="flex items-center gap-1.5 text-xs font-semibold text-slate-800">
                                            <Clock className="h-4 w-4 text-sky-600" />
                                            Tindakan Persetujuan ({selectedClaim.status === 'PENDING_MANAGER' ? 'Atasan' : 'Accounting'})
                                        </div>
                                        <textarea
                                            rows={2}
                                            value={actionReason}
                                            onChange={(e) => setActionReason(e.target.value)}
                                            placeholder="Catatan persetujuan / alasan pengembalian atau penolakan..."
                                            className="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs"
                                        />
                                        <div className="flex flex-wrap gap-2">
                                            <button
                                                type="button"
                                                onClick={() => handleApproveClaim(selectedClaim)}
                                                className="inline-flex items-center gap-1 rounded-lg bg-emerald-600 px-3 py-2 text-xs font-semibold text-white hover:bg-emerald-700"
                                            >
                                                <CheckCircle2 className="h-4 w-4" />
                                                Setujui
                                            </button>
                                            <button
                                                type="button"
                                                onClick={() => handleReturnOrReject(selectedClaim, 'return')}
                                                disabled={!actionReason.trim()}
                                                className="inline-flex items-center gap-1 rounded-lg bg-amber-600 px-3 py-2 text-xs font-semibold text-white hover:bg-amber-700 disabled:opacity-50"
                                            >
                                                <RotateCcw className="h-4 w-4" />
                                                Kembalikan (Revisi)
                                            </button>
                                            <button
                                                type="button"
                                                onClick={() => handleReturnOrReject(selectedClaim, 'reject')}
                                                disabled={!actionReason.trim()}
                                                className="inline-flex items-center gap-1 rounded-lg bg-rose-600 px-3 py-2 text-xs font-semibold text-white hover:bg-rose-700 disabled:opacity-50"
                                            >
                                                <AlertTriangle className="h-4 w-4" />
                                                Tolak
                                            </button>
                                        </div>
                                    </div>
                                )}

                                {/* Owner Resubmit / Cancel */}
                                {currentEmployeeId === selectedClaim.employee_id &&
                                    ['PENDING_MANAGER', 'PENDING_ACCOUNTING', 'RETURNED'].includes(selectedClaim.status) && (
                                        <div className="space-y-3 border-t border-slate-200 pt-3">
                                            {selectedClaim.status === 'RETURNED' && actionMode !== 'resubmit' && (
                                                <button
                                                    type="button"
                                                    onClick={() => setActionMode('resubmit')}
                                                    className="mr-2 rounded-lg bg-slate-900 px-3 py-2 text-xs font-semibold text-white"
                                                >
                                                    Revisi & Ajukan Ulang
                                                </button>
                                            )}

                                            {actionMode === 'resubmit' && (
                                                <form
                                                    onSubmit={(e) => handleResubmitClaim(e, selectedClaim)}
                                                    className="space-y-2 rounded-xl border border-slate-200 p-3"
                                                >
                                                    <div className="text-xs font-semibold text-slate-800">Ajukan Ulang Klaim</div>
                                                    <input
                                                        type="text"
                                                        value={resubmitTitle}
                                                        onChange={(e) => setResubmitTitle(e.target.value)}
                                                        placeholder="Judul perbaikan"
                                                        className="w-full rounded-md border border-slate-300 px-2.5 py-1.5 text-xs"
                                                    />
                                                    <input
                                                        type="number"
                                                        value={resubmitActual}
                                                        onChange={(e) => setResubmitActual(e.target.value)}
                                                        placeholder="Nominal aktual (IDR)"
                                                        className="w-full rounded-md border border-slate-300 px-2.5 py-1.5 text-xs"
                                                    />
                                                    <input
                                                        type="text"
                                                        value={actionReason}
                                                        onChange={(e) => setActionReason(e.target.value)}
                                                        placeholder="Catatan revisi untuk approver"
                                                        className="w-full rounded-md border border-slate-300 px-2.5 py-1.5 text-xs"
                                                    />
                                                    <input
                                                        type="file"
                                                        multiple
                                                        accept="image/*,.pdf"
                                                        onChange={(e) => setResubmitFiles(Array.from(e.target.files ?? []))}
                                                        className="text-xs"
                                                    />
                                                    <div className="flex gap-2">
                                                        <button
                                                            type="submit"
                                                            className="rounded-lg bg-emerald-600 px-3 py-1.5 text-xs font-semibold text-white"
                                                        >
                                                            Kirim Ulang
                                                        </button>
                                                        <button
                                                            type="button"
                                                            onClick={() => setActionMode('none')}
                                                            className="rounded-lg border border-slate-300 px-3 py-1.5 text-xs"
                                                        >
                                                            Batal
                                                        </button>
                                                    </div>
                                                </form>
                                            )}

                                            <button
                                                type="button"
                                                onClick={() => handleCancelClaim(selectedClaim)}
                                                className="rounded-lg border border-rose-300 px-3 py-2 text-xs font-semibold text-rose-700 hover:bg-rose-50"
                                            >
                                                Batalkan Klaim
                                            </button>
                                        </div>
                                    )}
                            </div>
                        </div>
                    </div>
                )}
            </div>
        </AppLayout>
    );
}
