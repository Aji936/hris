import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { Head, router, usePage } from '@inertiajs/react';
import {
    AlertTriangle,
    CheckCircle2,
    Download,
    PackageCheck,
    Plus,
    RotateCcw,
    ShoppingBag,
    Trash2,
    Truck,
    XCircle,
} from 'lucide-react';
import { useMemo, useState, type FormEvent } from 'react';
import { formatIdr, type OptionItem, type PaginatedResponse } from '../../Expense/types';

type PurchaseRequestStatusValue =
    | 'SUBMITTED'
    | 'MANAGER_APPROVED'
    | 'PURCHASING_APPROVED'
    | 'PO_ISSUED'
    | 'SHIPPED'
    | 'RECEIVED'
    | 'COMPLETED'
    | 'RETURNED'
    | 'REJECTED'
    | 'CANCELLED';

interface PurchaseOrderRecord {
    id: number;
    po_number: string;
    supplier_name: string;
    supplier_contact?: string | null;
    supplier_address?: string | null;
    po_date: string;
    expected_delivery_date?: string | null;
    status: string;
    total_amount: string;
    payment_terms?: string | null;
    notes?: string | null;
}

interface PurchaseDeliveryRecord {
    id: number;
    delivery_number: string;
    courier_name?: string | null;
    tracking_number?: string | null;
    shipped_date: string;
    estimated_arrival_date?: string | null;
    status: string;
    notes?: string | null;
}

interface PurchaseReceiptRecord {
    id: number;
    receipt_number: string;
    received_date: string;
    condition_status: string;
    received_qty_total: string;
    shortage_qty: string;
    damaged_qty: string;
    discrepancy_notes?: string | null;
    attachment_original_name?: string | null;
}

interface PurchaseRequestRecord {
    id: number;
    request_number: string;
    employee_id: number;
    department_id?: number | null;
    request_type: string;
    budget_category: string;
    title: string;
    justification?: string | null;
    request_date: string;
    needed_by_date?: string | null;
    estimated_total: string;
    status: PurchaseRequestStatusValue;
    attachment_original_name?: string | null;
    returned_reason?: string | null;
    rejection_reason?: string | null;
    revision_count: number;
    employee?: {
        id: number;
        full_name: string;
        department?: { id: number; name: string } | null;
    };
    department?: { id: number; name: string } | null;
    items?: Array<{
        id: number;
        item_name: string;
        specification?: string | null;
        unit: string;
        quantity: string;
        estimated_unit_price: string;
        estimated_subtotal: string;
    }>;
    purchase_order?: PurchaseOrderRecord | null;
    deliveries?: PurchaseDeliveryRecord[];
    receipts?: PurchaseReceiptRecord[];
}

interface Props {
    requests: PaginatedResponse<PurchaseRequestRecord>;
    recap: {
        byDepartment: Array<{ department_name: string; request_count: number; total_amount: string }>;
        byBudgetCategory: Array<{ budget_category: string; request_count: number; total_amount: string }>;
        topItems: Array<{ item_name: string; unit: string; total_qty: string; total_amount: string }>;
    };
    ownActiveOrders: Array<{ id: number; request_number: string; title: string; status: string }>;
    statusCounts: Record<string, number>;
    currentEmployeeId: number | null;
    departments: Array<{ id: number; name: string }>;
    requestTypes: OptionItem[];
    conditionStatuses: OptionItem[];
    budgetCategories: OptionItem[];
    capabilities: {
        canCreate: boolean;
        canApproveManager: boolean;
        canManagePurchasing: boolean;
    };
    filters: {
        status?: string;
        request_type?: string;
        department_id?: string;
        search?: string;
    };
}

interface DraftPrItem {
    item_name: string;
    specification: string;
    unit: string;
    quantity: string;
    estimated_unit_price: string;
}

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Dashboard', href: '/dashboard' },
    { title: 'Pembelian Terpusat', href: '/procurement' },
];

const PIPELINE_STEPS: Array<{ key: PurchaseRequestStatusValue; label: string }> = [
    { key: 'SUBMITTED', label: 'Diajukan' },
    { key: 'MANAGER_APPROVED', label: 'Disetujui Atasan' },
    { key: 'PURCHASING_APPROVED', label: 'Disetujui Purchasing' },
    { key: 'PO_ISSUED', label: 'PO Diterbitkan' },
    { key: 'SHIPPED', label: 'Dikirim' },
    { key: 'RECEIVED', label: 'Diterima' },
    { key: 'COMPLETED', label: 'Selesai' },
];

function prStatusBadge(status: PurchaseRequestStatusValue): { label: string; className: string } {
    switch (status) {
        case 'SUBMITTED':
            return { label: 'Diajukan', className: 'bg-amber-100 text-amber-800 border-amber-200' };
        case 'MANAGER_APPROVED':
            return { label: 'Disetujui Atasan', className: 'bg-sky-100 text-sky-800 border-sky-200' };
        case 'PURCHASING_APPROVED':
            return { label: 'Disetujui Purchasing', className: 'bg-indigo-100 text-indigo-800 border-indigo-200' };
        case 'PO_ISSUED':
            return { label: 'PO Diterbitkan', className: 'bg-purple-100 text-purple-800 border-purple-200' };
        case 'SHIPPED':
            return { label: 'Dikirim', className: 'bg-cyan-100 text-cyan-800 border-cyan-200' };
        case 'RECEIVED':
            return { label: 'Diterima', className: 'bg-teal-100 text-teal-800 border-teal-200' };
        case 'COMPLETED':
            return { label: 'Selesai', className: 'bg-emerald-100 text-emerald-800 border-emerald-200' };
        case 'RETURNED':
            return { label: 'Dikembalikan', className: 'bg-orange-100 text-orange-800 border-orange-200' };
        case 'REJECTED':
            return { label: 'Ditolak', className: 'bg-rose-100 text-rose-800 border-rose-200' };
        case 'CANCELLED':
            return { label: 'Dibatalkan', className: 'bg-slate-100 text-slate-700 border-slate-200' };
    }
}

export default function ProcurementIndex({
    requests,
    recap,
    ownActiveOrders,
    statusCounts,
    currentEmployeeId,
    requestTypes,
    conditionStatuses,
    budgetCategories,
    capabilities,
    filters,
}: Props) {
    const page = usePage<SharedData>();
    const flash = (page.props.flash ?? {}) as { success?: string; error?: string };

    const [activeTab, setActiveTab] = useState<'requests' | 'recap'>('requests');
    const [showCreateForm, setShowCreateForm] = useState(false);
    const [selectedPr, setSelectedPr] = useState<PurchaseRequestRecord | null>(null);

    // Filters
    const [search, setSearch] = useState(filters.search ?? '');
    const [filterStatus, setFilterStatus] = useState(filters.status ?? '');
    const [filterType, setFilterType] = useState(filters.request_type ?? '');

    // New PR Form
    const [requestType, setRequestType] = useState('GENERAL');
    const [relatedRequestId, setRelatedRequestId] = useState('');
    const [budgetCategory, setBudgetCategory] = useState(budgetCategories[0]?.value ?? 'OPEX_OPERATIONAL');
    const [title, setTitle] = useState('');
    const [justification, setJustification] = useState('');
    const [neededByDate, setNeededByDate] = useState('');
    const [items, setItems] = useState<DraftPrItem[]>([
        { item_name: '', specification: '', unit: 'unit', quantity: '1', estimated_unit_price: '' },
    ]);
    const [attachment, setAttachment] = useState<File | null>(null);

    // Action States
    const [noteOrReason, setNoteOrReason] = useState('');
    const [supplierName, setSupplierName] = useState('');
    const [supplierContact, setSupplierContact] = useState('');
    const [poDate, setPoDate] = useState(new Date().toISOString().slice(0, 10));
    const [paymentTerms, setPaymentTerms] = useState('NET 30');

    const [courierName, setCourierName] = useState('');
    const [trackingNumber, setTrackingNumber] = useState('');
    const [shippedDate, setShippedDate] = useState(new Date().toISOString().slice(0, 10));

    const [receivedDate, setReceivedDate] = useState(new Date().toISOString().slice(0, 10));
    const [conditionStatus, setConditionStatus] = useState('COMPLETE_GOOD');
    const [receivedQtyTotal, setReceivedQtyTotal] = useState('1');
    const [shortageQty, setShortageQty] = useState('0');
    const [damagedQty, setDamagedQty] = useState('0');
    const [discrepancyNotes, setDiscrepancyNotes] = useState('');
    const [receiptAttachment, setReceiptAttachment] = useState<File | null>(null);

    const estimatedTotal = useMemo(() => {
        return items.reduce((sum, item) => {
            const qty = Number(item.quantity || 0);
            const price = Number(item.estimated_unit_price || 0);
            return sum + (Number.isNaN(qty) || Number.isNaN(price) ? 0 : qty * price);
        }, 0);
    }, [items]);

    const applyFilter = (nextStatus = filterStatus, nextType = filterType): void => {
        router.get(
            '/procurement',
            {
                status: nextStatus || undefined,
                request_type: nextType || undefined,
                search: search || undefined,
            },
            { preserveState: true, preserveScroll: true },
        );
    };

    const handleSubmitPr = (e: FormEvent): void => {
        e.preventDefault();
        const formData = new FormData();
        formData.append('request_type', requestType);
        formData.append('budget_category', budgetCategory);
        formData.append('title', title);
        formData.append('justification', justification);
        formData.append('request_date', new Date().toISOString().slice(0, 10));
        if (neededByDate) formData.append('needed_by_date', neededByDate);
        if (relatedRequestId) formData.append('related_request_id', relatedRequestId);
        formData.append('estimated_total', String(estimatedTotal));

        items
            .filter((it) => it.item_name.trim() !== '')
            .forEach((it, idx) => {
                formData.append(`items[${idx}][item_name]`, it.item_name);
                formData.append(`items[${idx}][specification]`, it.specification);
                formData.append(`items[${idx}][unit]`, it.unit || 'unit');
                formData.append(`items[${idx}][quantity]`, it.quantity || '1');
                formData.append(`items[${idx}][estimated_unit_price]`, it.estimated_unit_price || '0');
            });

        if (attachment) {
            formData.append('attachment', attachment);
        }

        router.post('/procurement', formData, {
            forceFormData: true,
            onSuccess: () => {
                setShowCreateForm(false);
                setTitle('');
                setJustification('');
                setAttachment(null);
                setItems([{ item_name: '', specification: '', unit: 'unit', quantity: '1', estimated_unit_price: '' }]);
            },
        });
    };

    const handleApprove = (pr: PurchaseRequestRecord): void => {
        router.post(
            `/procurement/${pr.id}/approve`,
            { note: noteOrReason || undefined },
            { preserveScroll: true, onSuccess: () => setSelectedPr(null) },
        );
    };

    const handleReturnOrReject = (pr: PurchaseRequestRecord, type: 'return' | 'reject'): void => {
        if (!noteOrReason.trim()) return;
        router.post(
            `/procurement/${pr.id}/${type}`,
            { reason: noteOrReason },
            { preserveScroll: true, onSuccess: () => setSelectedPr(null) },
        );
    };

    const handleIssuePo = (e: FormEvent, pr: PurchaseRequestRecord): void => {
        e.preventDefault();
        router.post(
            `/procurement/${pr.id}/issue-po`,
            {
                supplier_name: supplierName,
                supplier_contact: supplierContact || undefined,
                po_date: poDate,
                payment_terms: paymentTerms,
                total_amount: pr.estimated_total,
            },
            { preserveScroll: true, onSuccess: () => setSelectedPr(null) },
        );
    };

    const handleRecordDelivery = (e: FormEvent, pr: PurchaseRequestRecord): void => {
        e.preventDefault();
        router.post(
            `/procurement/${pr.id}/deliveries`,
            {
                courier_name: courierName,
                tracking_number: trackingNumber || undefined,
                shipped_date: shippedDate,
            },
            { preserveScroll: true, onSuccess: () => setSelectedPr(null) },
        );
    };

    const handleRecordReceipt = (e: FormEvent, pr: PurchaseRequestRecord): void => {
        e.preventDefault();
        const formData = new FormData();
        formData.append('received_date', receivedDate);
        formData.append('condition_status', conditionStatus);
        formData.append('received_qty_total', receivedQtyTotal);
        formData.append('shortage_qty', shortageQty);
        formData.append('damaged_qty', damagedQty);
        if (discrepancyNotes) formData.append('discrepancy_notes', discrepancyNotes);
        if (receiptAttachment) formData.append('attachment', receiptAttachment);

        router.post(`/procurement/${pr.id}/receipts`, formData, {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => setSelectedPr(null),
        });
    };

    const handleComplete = (pr: PurchaseRequestRecord): void => {
        router.post(
            `/procurement/${pr.id}/complete`,
            { note: noteOrReason || undefined },
            { preserveScroll: true, onSuccess: () => setSelectedPr(null) },
        );
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Pembelian Terpusat (Procurement)" />

            <div className="mx-auto w-full max-w-7xl space-y-5 px-3 py-4 sm:px-6 sm:py-6">
                <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                    <div>
                        <h1 className="text-xl font-bold tracking-tight text-slate-900 sm:text-2xl">
                            Pembelian Terpusat (Procurement)
                        </h1>
                        <p className="text-xs text-slate-600 sm:text-sm">
                            Pengajuan kebutuhan departemen, persetujuan, penerbitan PO pemasok, pelacakan kirim, dan konfirmasi penerimaan barang.
                        </p>
                    </div>

                    <div className="flex flex-wrap gap-2">
                        <div className="inline-flex rounded-lg border border-slate-300 bg-white p-0.5 text-xs font-semibold">
                            <button
                                type="button"
                                onClick={() => setActiveTab('requests')}
                                className={`rounded-md px-3 py-1.5 ${activeTab === 'requests' ? 'bg-slate-900 text-white' : 'text-slate-700'}`}
                            >
                                Daftar Permintaan
                            </button>
                            <button
                                type="button"
                                onClick={() => setActiveTab('recap')}
                                className={`rounded-md px-3 py-1.5 ${activeTab === 'recap' ? 'bg-slate-900 text-white' : 'text-slate-700'}`}
                            >
                                Rekap Pembelian
                            </button>
                        </div>

                        {capabilities.canCreate && (
                            <button
                                type="button"
                                onClick={() => setShowCreateForm((prev) => !prev)}
                                className="inline-flex items-center gap-1.5 rounded-lg bg-slate-900 px-3.5 py-2 text-xs font-semibold text-white"
                            >
                                <Plus className="h-4 w-4" />
                                {showCreateForm ? 'Tutup Form' : 'Ajukan Pembelian'}
                            </button>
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

                {activeTab === 'requests' ? (
                    <>
                        {/* Visual Stage Summary Pills */}
                        <div className="grid grid-cols-2 gap-2 sm:grid-cols-4 lg:grid-cols-7">
                            {PIPELINE_STEPS.map((step) => (
                                <button
                                    key={step.key}
                                    type="button"
                                    onClick={() => {
                                        const next = filterStatus === step.key ? '' : step.key;
                                        setFilterStatus(next);
                                        applyFilter(next, filterType);
                                    }}
                                    className={`rounded-xl border border-slate-200 bg-white p-2.5 text-left transition ${
                                        filterStatus === step.key ? 'ring-2 ring-slate-900' : 'hover:bg-slate-50'
                                    }`}
                                >
                                    <div className="text-[11px] font-medium text-slate-500">{step.label}</div>
                                    <div className="mt-1 text-base font-bold text-slate-900">{statusCounts[step.key] ?? 0}</div>
                                </button>
                            ))}
                        </div>

                        {/* Create Form */}
                        {showCreateForm && (
                            <form
                                onSubmit={handleSubmitPr}
                                className="space-y-4 rounded-xl border border-slate-200 bg-white p-4 shadow-xs sm:p-6"
                            >
                                <h2 className="border-b border-slate-100 pb-2 text-base font-semibold text-slate-900">
                                    Formulir Permintaan Pembelian Terpusat
                                </h2>

                                <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3">
                                    <div>
                                        <label className="mb-1 block text-xs font-medium text-slate-700">Jenis Pengajuan</label>
                                        <select
                                            value={requestType}
                                            onChange={(e) => setRequestType(e.target.value)}
                                            className="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm"
                                        >
                                            {requestTypes.map((opt) => (
                                                <option key={opt.value} value={opt.value}>
                                                    {opt.label}
                                                </option>
                                            ))}
                                        </select>
                                    </div>
                                    <div>
                                        <label className="mb-1 block text-xs font-medium text-slate-700">Kategori Anggaran</label>
                                        <select
                                            value={budgetCategory}
                                            onChange={(e) => setBudgetCategory(e.target.value)}
                                            className="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm"
                                        >
                                            {budgetCategories.map((opt) => (
                                                <option key={opt.value} value={opt.value}>
                                                    {opt.label}
                                                </option>
                                            ))}
                                        </select>
                                    </div>
                                    <div>
                                        <label className="mb-1 block text-xs font-medium text-slate-700">Target Tanggal Dibutuhkan</label>
                                        <input
                                            type="date"
                                            value={neededByDate}
                                            onChange={(e) => setNeededByDate(e.target.value)}
                                            className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
                                        />
                                    </div>
                                    <div className="sm:col-span-2">
                                        <label className="mb-1 block text-xs font-medium text-slate-700">Judul Kebutuhan</label>
                                        <input
                                            type="text"
                                            required
                                            value={title}
                                            onChange={(e) => setTitle(e.target.value)}
                                            placeholder="Contoh: Pengadaan 5 Unit Laptop Engineering / Kertas A4 Gudang"
                                            className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
                                        />
                                    </div>
                                    {requestType === 'ORDER_MODIFICATION' && (
                                        <div>
                                            <label className="mb-1 block text-xs font-medium text-slate-700">
                                                Pesanan Terkait (Opsional)
                                            </label>
                                            <select
                                                value={relatedRequestId}
                                                onChange={(e) => setRelatedRequestId(e.target.value)}
                                                className="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm"
                                            >
                                                <option value="">-- Pilih PR --</option>
                                                {ownActiveOrders.map((ord) => (
                                                    <option key={ord.id} value={ord.id}>
                                                        {ord.request_number} - {ord.title}
                                                    </option>
                                                ))}
                                            </select>
                                        </div>
                                    )}
                                </div>

                                {/* Items */}
                                <div className="space-y-2">
                                    <div className="flex items-center justify-between">
                                        <label className="text-xs font-semibold text-slate-700">Daftar Barang / Jasa</label>
                                        <button
                                            type="button"
                                            onClick={() =>
                                                setItems((prev) => [
                                                    ...prev,
                                                    { item_name: '', specification: '', unit: 'unit', quantity: '1', estimated_unit_price: '' },
                                                ])
                                            }
                                            className="inline-flex items-center gap-1 rounded-md border border-slate-300 px-2.5 py-1 text-xs font-medium"
                                        >
                                            <Plus className="h-3.5 w-3.5" />
                                            Tambah Barang
                                        </button>
                                    </div>

                                    {items.map((item, idx) => (
                                        <div key={idx} className="grid grid-cols-12 gap-2 rounded-lg border border-slate-200 p-2.5">
                                            <input
                                                type="text"
                                                required={requestType !== 'ORDER_MODIFICATION'}
                                                value={item.item_name}
                                                onChange={(e) => {
                                                    const next = [...items];
                                                    next[idx].item_name = e.target.value;
                                                    setItems(next);
                                                }}
                                                placeholder="Nama barang / jasa"
                                                className="col-span-12 rounded-md border border-slate-300 px-2.5 py-1.5 text-sm sm:col-span-4"
                                            />
                                            <input
                                                type="text"
                                                value={item.specification}
                                                onChange={(e) => {
                                                    const next = [...items];
                                                    next[idx].specification = e.target.value;
                                                    setItems(next);
                                                }}
                                                placeholder="Spesifikasi / Merk"
                                                className="col-span-12 rounded-md border border-slate-300 px-2.5 py-1.5 text-sm sm:col-span-3"
                                            />
                                            <input
                                                type="number"
                                                min="1"
                                                value={item.quantity}
                                                onChange={(e) => {
                                                    const next = [...items];
                                                    next[idx].quantity = e.target.value;
                                                    setItems(next);
                                                }}
                                                placeholder="Qty"
                                                className="col-span-4 rounded-md border border-slate-300 px-2.5 py-1.5 text-sm sm:col-span-1"
                                            />
                                            <input
                                                type="text"
                                                value={item.unit}
                                                onChange={(e) => {
                                                    const next = [...items];
                                                    next[idx].unit = e.target.value;
                                                    setItems(next);
                                                }}
                                                placeholder="Satuan"
                                                className="col-span-4 rounded-md border border-slate-300 px-2.5 py-1.5 text-sm sm:col-span-1"
                                            />
                                            <input
                                                type="number"
                                                min="0"
                                                step="1000"
                                                value={item.estimated_unit_price}
                                                onChange={(e) => {
                                                    const next = [...items];
                                                    next[idx].estimated_unit_price = e.target.value;
                                                    setItems(next);
                                                }}
                                                placeholder="Estimasi Harga"
                                                className="col-span-10 rounded-md border border-slate-300 px-2.5 py-1.5 text-sm sm:col-span-2"
                                            />
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    setItems((prev) => (prev.length > 1 ? prev.filter((_, i) => i !== idx) : prev))
                                                }
                                                className="col-span-2 flex items-center justify-center rounded-md border border-rose-200 text-rose-600 sm:col-span-1"
                                            >
                                                <Trash2 className="h-4 w-4" />
                                            </button>
                                        </div>
                                    ))}
                                    <div className="rounded-lg bg-slate-50 px-3 py-2 text-xs font-semibold text-slate-800">
                                        Estimasi Total Pengadaan: {formatIdr(estimatedTotal)}
                                    </div>
                                </div>

                                <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                    <textarea
                                        rows={2}
                                        value={justification}
                                        onChange={(e) => setJustification(e.target.value)}
                                        placeholder="Alasan / justifikasi kebutuhan operasional"
                                        className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
                                    />
                                    <div>
                                        <label className="mb-1 block text-xs font-medium text-slate-700">
                                            Lampiran Penawaran / Brosur / Foto (Opsional)
                                        </label>
                                        <input
                                            type="file"
                                            accept="image/*,.pdf,.xlsx,.docx"
                                            onChange={(e) => setAttachment(e.target.files?.[0] ?? null)}
                                            className="block w-full text-xs text-slate-600"
                                        />
                                    </div>
                                </div>

                                <div className="flex justify-end gap-2">
                                    <button
                                        type="button"
                                        onClick={() => setShowCreateForm(false)}
                                        className="rounded-lg border border-slate-300 px-4 py-2 text-sm"
                                    >
                                        Batal
                                    </button>
                                    <button
                                        type="submit"
                                        className="rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white"
                                    >
                                        Kirim Permintaan
                                    </button>
                                </div>
                            </form>
                        )}

                        {/* Filters */}
                        <div className="flex flex-col gap-2 rounded-xl border border-slate-200 bg-white p-3 sm:flex-row">
                            <input
                                type="text"
                                value={search}
                                onChange={(e) => setSearch(e.target.value)}
                                placeholder="Cari nomor PR, judul, atau nama pemohon..."
                                className="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm sm:flex-1"
                            />
                            <select
                                value={filterType}
                                onChange={(e) => {
                                    setFilterType(e.target.value);
                                    applyFilter(filterStatus, e.target.value);
                                }}
                                className="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm"
                            >
                                <option value="">Semua Jenis</option>
                                {requestTypes.map((opt) => (
                                    <option key={opt.value} value={opt.value}>
                                        {opt.label}
                                    </option>
                                ))}
                            </select>
                            <button
                                type="button"
                                onClick={() => applyFilter(filterStatus, filterType)}
                                className="rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white"
                            >
                                Filter
                            </button>
                        </div>

                        {/* List */}
                        <div className="space-y-3">
                            {requests.data.length === 0 ? (
                                <div className="rounded-xl border border-slate-200 bg-white p-6 text-center text-sm text-slate-500">
                                    Belum ada permintaan pembelian.
                                </div>
                            ) : (
                                requests.data.map((pr) => {
                                    const badge = prStatusBadge(pr.status);
                                    const activeIndex = PIPELINE_STEPS.findIndex((s) => s.key === pr.status);

                                    return (
                                        <div key={pr.id} className="space-y-3 rounded-xl border border-slate-200 bg-white p-4 shadow-xs">
                                            <div className="flex flex-col gap-2 sm:flex-row sm:items-start sm:justify-between">
                                                <div>
                                                    <div className="flex flex-wrap items-center gap-2">
                                                        <span className="font-mono text-xs font-semibold text-slate-600">{pr.request_number}</span>
                                                        {pr.purchase_order && (
                                                            <span className="rounded-md bg-purple-50 px-2 py-0.5 font-mono text-[11px] font-semibold text-purple-700">
                                                                {pr.purchase_order.po_number} · {pr.purchase_order.supplier_name}
                                                            </span>
                                                        )}
                                                    </div>
                                                    <h3 className="mt-0.5 text-sm font-bold text-slate-900 sm:text-base">{pr.title}</h3>
                                                    <p className="text-xs text-slate-600">
                                                        {pr.employee?.full_name} ({pr.department?.name ?? '-'}) · {pr.budget_category} ·{' '}
                                                        <strong>{formatIdr(pr.estimated_total)}</strong>
                                                    </p>
                                                </div>

                                                <div className="flex items-center gap-2">
                                                    <span className={`rounded-full border px-2.5 py-0.5 text-xs font-semibold ${badge.className}`}>
                                                        {badge.label}
                                                    </span>
                                                    <button
                                                        type="button"
                                                        onClick={() => {
                                                            setSelectedPr(pr);
                                                            setNoteOrReason('');
                                                            setReceivedQtyTotal(String(pr.items?.reduce((s, i) => s + Number(i.quantity), 0) ?? 1));
                                                        }}
                                                        className="rounded-lg bg-slate-900 px-3 py-1.5 text-xs font-semibold text-white"
                                                    >
                                                        Detail & Proses
                                                    </button>
                                                </div>
                                            </div>

                                            {/* Visual 7-Stage Pipeline Bar */}
                                            {activeIndex >= 0 && (
                                                <div className="grid grid-cols-7 gap-1 pt-1">
                                                    {PIPELINE_STEPS.map((step, idx) => (
                                                        <div key={step.key} className="space-y-1 text-center">
                                                            <div
                                                                className={`h-1.5 rounded-full ${
                                                                    idx <= activeIndex ? 'bg-emerald-600' : 'bg-slate-200'
                                                                }`}
                                                            />
                                                            <div className="hidden text-[10px] font-medium text-slate-600 sm:block">
                                                                {step.label}
                                                            </div>
                                                        </div>
                                                    ))}
                                                </div>
                                            )}
                                        </div>
                                    );
                                })
                            )}
                        </div>
                    </>
                ) : (
                    /* Recap View: Per Department, Per Budget Category, Per Item */
                    <div className="grid grid-cols-1 gap-4 lg:grid-cols-3">
                        <div className="rounded-xl border border-slate-200 bg-white p-4">
                            <h3 className="mb-3 text-sm font-bold text-slate-900">Rekap Per Departemen</h3>
                            <div className="space-y-2 text-xs">
                                {recap.byDepartment.map((row, i) => (
                                    <div key={i} className="flex items-center justify-between rounded-lg bg-slate-50 px-3 py-2">
                                        <span>
                                            {row.department_name} ({row.request_count} PR)
                                        </span>
                                        <span className="font-mono font-semibold">{formatIdr(row.total_amount)}</span>
                                    </div>
                                ))}
                            </div>
                        </div>

                        <div className="rounded-xl border border-slate-200 bg-white p-4">
                            <h3 className="mb-3 text-sm font-bold text-slate-900">Rekap Kategori Anggaran</h3>
                            <div className="space-y-2 text-xs">
                                {recap.byBudgetCategory.map((row, i) => (
                                    <div key={i} className="flex items-center justify-between rounded-lg bg-slate-50 px-3 py-2">
                                        <span>
                                            {row.budget_category} ({row.request_count} PR)
                                        </span>
                                        <span className="font-mono font-semibold">{formatIdr(row.total_amount)}</span>
                                    </div>
                                ))}
                            </div>
                        </div>

                        <div className="rounded-xl border border-slate-200 bg-white p-4">
                            <h3 className="mb-3 text-sm font-bold text-slate-900">Rekap Item Teratas</h3>
                            <div className="space-y-2 text-xs">
                                {recap.topItems.map((row, i) => (
                                    <div key={i} className="flex items-center justify-between rounded-lg bg-slate-50 px-3 py-2">
                                        <span>
                                            {row.item_name} ({row.total_qty} {row.unit})
                                        </span>
                                        <span className="font-mono font-semibold">{formatIdr(row.total_amount)}</span>
                                    </div>
                                ))}
                            </div>
                        </div>
                    </div>
                )}

                {/* Detail & Lifecycle Action Modal */}
                {selectedPr && (
                    <div className="fixed inset-0 z-50 flex items-end justify-center bg-slate-900/50 p-0 sm:items-center sm:p-4">
                        <div className="max-h-[92vh] w-full max-w-3xl overflow-y-auto rounded-t-2xl bg-white p-4 shadow-xl sm:rounded-2xl sm:p-6">
                            <div className="flex items-start justify-between border-b border-slate-200 pb-3">
                                <div>
                                    <div className="font-mono text-xs font-semibold text-slate-500">{selectedPr.request_number}</div>
                                    <h2 className="text-lg font-bold text-slate-900">{selectedPr.title}</h2>
                                    <p className="text-xs text-slate-600">
                                        Pemohon: {selectedPr.employee?.full_name} · Total Estimasi: {formatIdr(selectedPr.estimated_total)}
                                    </p>
                                </div>
                                <button type="button" onClick={() => setSelectedPr(null)} className="rounded-lg p-1 text-slate-500">
                                    <XCircle className="h-5 w-5" />
                                </button>
                            </div>

                            <div className="mt-4 space-y-4 text-xs sm:text-sm">
                                {selectedPr.attachment_original_name && (
                                    <a
                                        href={`/procurement/${selectedPr.id}/attachment`}
                                        target="_blank"
                                        rel="noreferrer"
                                        className="inline-flex items-center gap-1.5 rounded-lg border border-slate-300 px-3 py-1.5 text-xs font-semibold text-sky-700"
                                    >
                                        <Download className="h-3.5 w-3.5" />
                                        Unduh Lampiran: {selectedPr.attachment_original_name}
                                    </a>
                                )}

                                {/* Items */}
                                <div className="divide-y divide-slate-100 rounded-lg border border-slate-200">
                                    {selectedPr.items?.map((it) => (
                                        <div key={it.id} className="flex items-center justify-between px-3 py-2 text-xs">
                                            <div>
                                                <div className="font-semibold text-slate-900">{it.item_name}</div>
                                                <div className="text-slate-500">
                                                    {it.quantity} {it.unit} × {formatIdr(it.estimated_unit_price)}
                                                    {it.specification ? ` · ${it.specification}` : ''}
                                                </div>
                                            </div>
                                            <div className="font-mono font-semibold">{formatIdr(it.estimated_subtotal)}</div>
                                        </div>
                                    ))}
                                </div>

                                {/* Stage 1 / 2 Approval Actions */}
                                {(selectedPr.status === 'SUBMITTED' || selectedPr.status === 'MANAGER_APPROVED') &&
                                    (capabilities.canApproveManager || capabilities.canManagePurchasing) && (
                                        <div className="space-y-2 rounded-xl border border-slate-200 bg-slate-50 p-3">
                                            <div className="text-xs font-semibold text-slate-800">Persetujuan Permintaan</div>
                                            <textarea
                                                rows={2}
                                                value={noteOrReason}
                                                onChange={(e) => setNoteOrReason(e.target.value)}
                                                placeholder="Catatan persetujuan / alasan revisi atau penolakan..."
                                                className="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs"
                                            />
                                            <div className="flex flex-wrap gap-2">
                                                <button
                                                    type="button"
                                                    onClick={() => handleApprove(selectedPr)}
                                                    className="inline-flex items-center gap-1 rounded-lg bg-emerald-600 px-3 py-1.5 text-xs font-semibold text-white"
                                                >
                                                    <CheckCircle2 className="h-4 w-4" />
                                                    Setujui
                                                </button>
                                                <button
                                                    type="button"
                                                    disabled={!noteOrReason.trim()}
                                                    onClick={() => handleReturnOrReject(selectedPr, 'return')}
                                                    className="inline-flex items-center gap-1 rounded-lg bg-amber-600 px-3 py-1.5 text-xs font-semibold text-white disabled:opacity-50"
                                                >
                                                    <RotateCcw className="h-4 w-4" />
                                                    Kembalikan (Revisi)
                                                </button>
                                                <button
                                                    type="button"
                                                    disabled={!noteOrReason.trim()}
                                                    onClick={() => handleReturnOrReject(selectedPr, 'reject')}
                                                    className="inline-flex items-center gap-1 rounded-lg bg-rose-600 px-3 py-1.5 text-xs font-semibold text-white disabled:opacity-50"
                                                >
                                                    <AlertTriangle className="h-4 w-4" />
                                                    Tolak
                                                </button>
                                            </div>
                                        </div>
                                    )}

                                {/* Stage 3: Issue PO (Purchasing) */}
                                {capabilities.canManagePurchasing && selectedPr.status === 'PURCHASING_APPROVED' && (
                                    <form
                                        onSubmit={(e) => handleIssuePo(e, selectedPr)}
                                        className="space-y-2.5 rounded-xl border border-purple-200 bg-purple-50/50 p-3.5"
                                    >
                                        <div className="flex items-center gap-1.5 text-xs font-bold text-purple-900">
                                            <ShoppingBag className="h-4 w-4" />
                                            Terbitkan Purchase Order (PO) ke Pemasok
                                        </div>
                                        <div className="grid grid-cols-1 gap-2 sm:grid-cols-2">
                                            <input
                                                type="text"
                                                required
                                                value={supplierName}
                                                onChange={(e) => setSupplierName(e.target.value)}
                                                placeholder="Nama Pemasok / Distributor"
                                                className="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs"
                                            />
                                            <input
                                                type="text"
                                                value={supplierContact}
                                                onChange={(e) => setSupplierContact(e.target.value)}
                                                placeholder="Kontak Pemasok / PIC"
                                                className="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs"
                                            />
                                            <input
                                                type="date"
                                                value={poDate}
                                                onChange={(e) => setPoDate(e.target.value)}
                                                className="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs"
                                            />
                                            <input
                                                type="text"
                                                value={paymentTerms}
                                                onChange={(e) => setPaymentTerms(e.target.value)}
                                                placeholder="Termin Pembayaran (mis. NET 30)"
                                                className="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs"
                                            />
                                        </div>
                                        <button type="submit" className="rounded-lg bg-purple-700 px-3.5 py-1.5 text-xs font-semibold text-white">
                                            Terbitkan PO
                                        </button>
                                    </form>
                                )}

                                {/* Stage 4: Record Delivery (Purchasing) */}
                                {capabilities.canManagePurchasing && selectedPr.status === 'PO_ISSUED' && (
                                    <form
                                        onSubmit={(e) => handleRecordDelivery(e, selectedPr)}
                                        className="space-y-2.5 rounded-xl border border-cyan-200 bg-cyan-50/50 p-3.5"
                                    >
                                        <div className="flex items-center gap-1.5 text-xs font-bold text-cyan-900">
                                            <Truck className="h-4 w-4" />
                                            Catat Pengiriman Pemasok
                                        </div>
                                        <div className="grid grid-cols-1 gap-2 sm:grid-cols-3">
                                            <input
                                                type="text"
                                                required
                                                value={courierName}
                                                onChange={(e) => setCourierName(e.target.value)}
                                                placeholder="Kurir / Ekspedisi"
                                                className="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs"
                                            />
                                            <input
                                                type="text"
                                                value={trackingNumber}
                                                onChange={(e) => setTrackingNumber(e.target.value)}
                                                placeholder="Nomor Resi / Surat Jalan"
                                                className="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs"
                                            />
                                            <input
                                                type="date"
                                                value={shippedDate}
                                                onChange={(e) => setShippedDate(e.target.value)}
                                                className="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs"
                                            />
                                        </div>
                                        <button type="submit" className="rounded-lg bg-cyan-700 px-3.5 py-1.5 text-xs font-semibold text-white">
                                            Tandai Dikirim
                                        </button>
                                    </form>
                                )}

                                {/* Stage 5: Goods Receipt & Shortage/Damaged Inspection */}
                                {(selectedPr.status === 'SHIPPED' || selectedPr.status === 'PO_ISSUED') &&
                                    (capabilities.canManagePurchasing || currentEmployeeId === selectedPr.employee_id) && (
                                        <form
                                            onSubmit={(e) => handleRecordReceipt(e, selectedPr)}
                                            className="space-y-2.5 rounded-xl border border-teal-200 bg-teal-50/50 p-3.5"
                                        >
                                            <div className="flex items-center gap-1.5 text-xs font-bold text-teal-900">
                                                <PackageCheck className="h-4 w-4" />
                                                Konfirmasi Penerimaan & Inspeksi Barang
                                            </div>
                                            <div className="grid grid-cols-1 gap-2 sm:grid-cols-2">
                                                <select
                                                    value={conditionStatus}
                                                    onChange={(e) => setConditionStatus(e.target.value)}
                                                    className="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs"
                                                >
                                                    {conditionStatuses.map((c) => (
                                                        <option key={c.value} value={c.value}>
                                                            {c.label}
                                                        </option>
                                                    ))}
                                                </select>
                                                <input
                                                    type="date"
                                                    value={receivedDate}
                                                    onChange={(e) => setReceivedDate(e.target.value)}
                                                    className="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs"
                                                />
                                                <input
                                                    type="number"
                                                    min="0"
                                                    value={receivedQtyTotal}
                                                    onChange={(e) => setReceivedQtyTotal(e.target.value)}
                                                    placeholder="Qty Diterima Baik"
                                                    className="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs"
                                                />
                                                <div className="grid grid-cols-2 gap-2">
                                                    <input
                                                        type="number"
                                                        min="0"
                                                        value={shortageQty}
                                                        onChange={(e) => setShortageQty(e.target.value)}
                                                        placeholder="Qty Kurang"
                                                        className="rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs"
                                                    />
                                                    <input
                                                        type="number"
                                                        min="0"
                                                        value={damagedQty}
                                                        onChange={(e) => setDamagedQty(e.target.value)}
                                                        placeholder="Qty Rusak"
                                                        className="rounded-lg border border-slate-300 bg-white px-2.5 py-1.5 text-xs"
                                                    />
                                                </div>
                                            </div>
                                            <input
                                                type="text"
                                                value={discrepancyNotes}
                                                onChange={(e) => setDiscrepancyNotes(e.target.value)}
                                                placeholder="Catatan selisih / kerusakan barang (jika ada)"
                                                className="w-full rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs"
                                            />
                                            <input
                                                type="file"
                                                accept="image/*,.pdf"
                                                onChange={(e) => setReceiptAttachment(e.target.files?.[0] ?? null)}
                                                className="block text-xs"
                                            />
                                            <button type="submit" className="rounded-lg bg-teal-700 px-3.5 py-1.5 text-xs font-semibold text-white">
                                                Konfirmasi Barang Diterima
                                            </button>
                                        </form>
                                    )}

                                {/* Stage 6: Close & Complete */}
                                {capabilities.canManagePurchasing && selectedPr.status === 'RECEIVED' && (
                                    <div className="flex items-center justify-between rounded-xl border border-emerald-200 bg-emerald-50 p-3">
                                        <span className="text-xs font-medium text-emerald-900">
                                            Barang sudah diterima. Selesaikan & tutup siklus pengadaan ini?
                                        </span>
                                        <button
                                            type="button"
                                            onClick={() => handleComplete(selectedPr)}
                                            className="rounded-lg bg-emerald-700 px-3.5 py-1.5 text-xs font-semibold text-white"
                                        >
                                            Tandai Selesai
                                        </button>
                                    </div>
                                )}

                                {/* Existing GRN list */}
                                {selectedPr.receipts && selectedPr.receipts.length > 0 && (
                                    <div className="space-y-1.5 rounded-lg border border-slate-200 p-3 text-xs">
                                        <div className="font-semibold text-slate-700">Berita Acara Penerimaan (GRN):</div>
                                        {selectedPr.receipts.map((grn) => (
                                            <div key={grn.id} className="flex flex-wrap items-center justify-between gap-2">
                                                <span>
                                                    <strong>{grn.receipt_number}</strong> ({grn.condition_status}) · Diterima: {grn.received_qty_total},
                                                    Kurang: {grn.shortage_qty}, Rusak: {grn.damaged_qty}
                                                </span>
                                                {grn.attachment_original_name && (
                                                    <a
                                                        href={`/procurement/receipts/${grn.id}/attachment`}
                                                        className="text-sky-700 hover:underline"
                                                    >
                                                        Unduh Bukti
                                                    </a>
                                                )}
                                            </div>
                                        ))}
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
