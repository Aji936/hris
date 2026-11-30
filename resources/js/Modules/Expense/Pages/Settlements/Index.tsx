import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { Head, router, usePage } from '@inertiajs/react';
import { Banknote, CheckCircle2, Download, FileSpreadsheet, Wallet, XCircle } from 'lucide-react';
import { useState, type FormEvent } from 'react';
import {
    type DisbursementTypeValue,
    type OptionItem,
    type PaginatedResponse,
    type PaymentDisbursementRecord,
    type SettlementRecord,
    type SettlementStatusValue,
    formatIdr,
} from '../../types';

interface Props {
    settlements: PaginatedResponse<SettlementRecord>;
    statusCounts: Record<string, { count: number; outstanding: string }>;
    departments: Array<{ id: number; name: string }>;
    expenseAccounts: OptionItem[];
    disbursementTypes: OptionItem[];
    filters: {
        status?: string;
        month?: string;
        department_id?: string;
        expense_account?: string;
        search?: string;
    };
}

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Dashboard', href: '/dashboard' },
    { title: 'Klaim Pengeluaran', href: '/expenses' },
    { title: 'Settlement & Pembayaran', href: '/settlements' },
];

function settlementBadge(status: SettlementStatusValue): { label: string; className: string } {
    switch (status) {
        case 'UNPAID':
            return { label: 'Belum Lunas', className: 'bg-amber-100 text-amber-800 border-amber-200' };
        case 'PROCESSING':
            return { label: 'Sedang Diproses', className: 'bg-sky-100 text-sky-800 border-sky-200' };
        case 'SETTLED':
            return { label: 'Selesai', className: 'bg-emerald-100 text-emerald-800 border-emerald-200' };
        case 'DIFFERENCE':
            return { label: 'Selisih Uang Muka', className: 'bg-purple-100 text-purple-800 border-purple-200' };
    }
}

export default function SettlementsIndex({
    settlements,
    statusCounts,
    departments,
    expenseAccounts,
    disbursementTypes,
    filters,
}: Props) {
    const page = usePage<SharedData>();
    const flash = (page.props.flash ?? {}) as { success?: string; error?: string };

    const [status, setStatus] = useState(filters.status ?? '');
    const [month, setMonth] = useState(filters.month ?? '');
    const [departmentId, setDepartmentId] = useState(filters.department_id ?? '');
    const [expenseAccount, setExpenseAccount] = useState(filters.expense_account ?? '');
    const [search, setSearch] = useState(filters.search ?? '');

    const [activeSettlement, setActiveSettlement] = useState<SettlementRecord | null>(null);
    const [disbursementType, setDisbursementType] = useState<DisbursementTypeValue>('BANK_TRANSFER_COMPLETED');
    const [amount, setAmount] = useState('');
    const [scheduledDate, setScheduledDate] = useState(new Date().toISOString().slice(0, 10));
    const [bankName, setBankName] = useState('');
    const [bankAccountNumber, setBankAccountNumber] = useState('');
    const [bankAccountHolder, setBankAccountHolder] = useState('');
    const [referenceNo, setReferenceNo] = useState('');
    const [notes, setNotes] = useState('');

    const applyFilters = (nextStatus = status): void => {
        router.get(
            '/settlements',
            {
                status: nextStatus || undefined,
                month: month || undefined,
                department_id: departmentId || undefined,
                expense_account: expenseAccount || undefined,
                search: search || undefined,
            },
            { preserveState: true, preserveScroll: true },
        );
    };

    const buildCsvExportUrl = (): string => {
        const params = new URLSearchParams();
        if (status) params.set('status', status);
        if (month) params.set('month', month);
        if (departmentId) params.set('department_id', departmentId);
        if (expenseAccount) params.set('expense_account', expenseAccount);
        if (search) params.set('search', search);
        const qs = params.toString();
        return qs ? `/settlements/export-csv?${qs}` : '/settlements/export-csv';
    };

    const openSettlementModal = (item: SettlementRecord): void => {
        setActiveSettlement(item);
        const diff = Number(item.difference_amount);
        if (diff < 0 && item.claim?.claim_type === 'ADVANCE_SETTLEMENT') {
            setDisbursementType('ADVANCE_REFUND');
            const remainingRefund = Math.abs(diff) - Number(item.refunded_amount);
            setAmount(String(Math.max(remainingRefund, 0)));
        } else {
            setDisbursementType('BANK_TRANSFER_COMPLETED');
            const remainingPayable = Number(item.payable_amount) - Number(item.paid_amount);
            setAmount(String(Math.max(remainingPayable, 0)));
        }
        setBankName('');
        setBankAccountNumber('');
        setBankAccountHolder(item.employee?.full_name ?? '');
        setReferenceNo('');
        setNotes('');
    };

    const handleSubmitDisbursement = (e: FormEvent): void => {
        e.preventDefault();
        if (!activeSettlement) return;

        router.post(
            `/settlements/${activeSettlement.id}/disburse`,
            {
                disbursement_type: disbursementType,
                amount,
                scheduled_date: scheduledDate,
                bank_name: bankName || undefined,
                bank_account_number: bankAccountNumber || undefined,
                bank_account_holder: bankAccountHolder || undefined,
                reference_no: referenceNo || undefined,
                notes: notes || undefined,
            },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setActiveSettlement(null);
                },
            },
        );
    };

    const handleCompleteScheduled = (disb: PaymentDisbursementRecord): void => {
        router.patch(
            `/settlements/disbursements/${disb.id}/complete`,
            {},
            {
                preserveScroll: true,
                onSuccess: () => setActiveSettlement(null),
            },
        );
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Settlement & Pembayaran Accounting" />

            <div className="mx-auto w-full max-w-7xl space-y-5 px-3 py-4 sm:px-6 sm:py-6">
                {/* Header */}
                <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                    <div>
                        <h1 className="text-xl font-bold tracking-tight text-slate-900 sm:text-2xl">
                            Settlement & Pembayaran Accounting
                        </h1>
                        <p className="text-xs text-slate-600 sm:text-sm">
                            Kelola pembayaran klaim disetujui, transfer bank terjadwal, kas tunai, selisih uang muka, dan ekspor CSV.
                        </p>
                    </div>

                    <div className="flex flex-wrap gap-2">
                        <button
                            type="button"
                            onClick={() => router.get('/expenses')}
                            className="inline-flex items-center gap-1.5 rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs font-semibold text-slate-700"
                        >
                            <Wallet className="h-4 w-4" />
                            Daftar Klaim
                        </button>
                        <a
                            href={buildCsvExportUrl()}
                            className="inline-flex items-center gap-1.5 rounded-lg bg-emerald-700 px-3.5 py-2 text-xs font-semibold text-white shadow-xs hover:bg-emerald-800 sm:text-sm"
                        >
                            <FileSpreadsheet className="h-4 w-4" />
                            Ekspor CSV Accounting
                        </a>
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

                {/* Grouping Status Cards */}
                <div className="grid grid-cols-2 gap-2.5 sm:grid-cols-4">
                    {[
                        { key: 'UNPAID', label: 'Belum Lunas', tone: 'bg-amber-50 border-amber-200 text-amber-800' },
                        { key: 'PROCESSING', label: 'Sedang Diproses', tone: 'bg-sky-50 border-sky-200 text-sky-800' },
                        { key: 'DIFFERENCE', label: 'Selisih Uang Muka', tone: 'bg-purple-50 border-purple-200 text-purple-800' },
                        { key: 'SETTLED', label: 'Selesai (Lunas)', tone: 'bg-emerald-50 border-emerald-200 text-emerald-800' },
                    ].map((group) => (
                        <button
                            key={group.key}
                            type="button"
                            onClick={() => {
                                const next = status === group.key ? '' : group.key;
                                setStatus(next);
                                applyFilters(next);
                            }}
                            className={`rounded-xl border p-3 text-left transition ${group.tone} ${
                                status === group.key ? 'ring-2 ring-slate-900' : ''
                            }`}
                        >
                            <div className="text-[11px] font-medium opacity-85">{group.label}</div>
                            <div className="mt-1 text-lg font-bold">{statusCounts[group.key]?.count ?? 0}</div>
                            <div className="text-[11px] font-mono opacity-80">
                                Sisa: {formatIdr(statusCounts[group.key]?.outstanding ?? 0)}
                            </div>
                        </button>
                    ))}
                </div>

                {/* Filters for Table & CSV Export */}
                <div className="grid grid-cols-1 gap-2 rounded-xl border border-slate-200 bg-white p-3 sm:grid-cols-2 lg:grid-cols-5">
                    <input
                        type="month"
                        value={month}
                        onChange={(e) => setMonth(e.target.value)}
                        aria-label="Filter Bulan"
                        className="rounded-lg border border-slate-300 px-3 py-2 text-sm"
                    />
                    <select
                        value={departmentId}
                        onChange={(e) => setDepartmentId(e.target.value)}
                        className="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm"
                    >
                        <option value="">Semua Departemen</option>
                        {departments.map((dept) => (
                            <option key={dept.id} value={dept.id}>
                                {dept.name}
                            </option>
                        ))}
                    </select>
                    <select
                        value={expenseAccount}
                        onChange={(e) => setExpenseAccount(e.target.value)}
                        className="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm"
                    >
                        <option value="">Semua Akun Biaya</option>
                        {expenseAccounts.map((acc) => (
                            <option key={acc.value} value={acc.value}>
                                {acc.label}
                            </option>
                        ))}
                    </select>
                    <input
                        type="text"
                        value={search}
                        onChange={(e) => setSearch(e.target.value)}
                        placeholder="Cari No. Settlement / Karyawan..."
                        className="rounded-lg border border-slate-300 px-3 py-2 text-sm"
                    />
                    <button
                        type="button"
                        onClick={() => applyFilters(status)}
                        className="rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white"
                    >
                        Terapkan Filter
                    </button>
                </div>

                {/* Mobile Cards */}
                <div className="space-y-3 lg:hidden">
                    {settlements.data.length === 0 ? (
                        <div className="rounded-xl border border-slate-200 bg-white p-6 text-center text-sm text-slate-500">
                            Belum ada data settlement pengeluaran.
                        </div>
                    ) : (
                        settlements.data.map((item) => {
                            const badge = settlementBadge(item.status);
                            return (
                                <div key={item.id} className="space-y-2.5 rounded-xl border border-slate-200 bg-white p-4 shadow-xs">
                                    <div className="flex items-start justify-between gap-2">
                                        <div>
                                            <span className="font-mono text-xs font-semibold text-slate-500">
                                                {item.settlement_number} · {item.claim?.claim_number}
                                            </span>
                                            <h3 className="text-sm font-semibold text-slate-900">{item.employee?.full_name}</h3>
                                            <p className="text-xs text-slate-500">
                                                {item.employee?.department?.name ?? '-'} · {item.claim?.expense_account}
                                            </p>
                                        </div>
                                        <span className={`rounded-full border px-2 py-0.5 text-[11px] font-semibold ${badge.className}`}>
                                            {badge.label}
                                        </span>
                                    </div>

                                    <div className="grid grid-cols-3 gap-2 rounded-lg bg-slate-50 p-2 text-xs">
                                        <div>
                                            <div className="text-[10px] text-slate-500">Tagihan</div>
                                            <div className="font-semibold">{formatIdr(item.payable_amount)}</div>
                                        </div>
                                        <div>
                                            <div className="text-[10px] text-slate-500">Dibayar</div>
                                            <div className="font-semibold text-emerald-700">{formatIdr(item.paid_amount)}</div>
                                        </div>
                                        <div>
                                            <div className="text-[10px] text-slate-500">Selisih</div>
                                            <div className="font-semibold">{formatIdr(item.difference_amount)}</div>
                                        </div>
                                    </div>

                                    <div className="flex justify-end">
                                        <button
                                            type="button"
                                            onClick={() => openSettlementModal(item)}
                                            className="inline-flex items-center gap-1 rounded-lg bg-slate-900 px-3 py-1.5 text-xs font-semibold text-white"
                                        >
                                            <Banknote className="h-3.5 w-3.5" />
                                            Proses Pembayaran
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
                                <th className="px-4 py-3">Settlement / Klaim</th>
                                <th className="px-4 py-3">Karyawan & Dept</th>
                                <th className="px-4 py-3">Akun Biaya</th>
                                <th className="px-4 py-3 text-right">Uang Muka / Aktual</th>
                                <th className="px-4 py-3 text-right">Selisih / Tagihan</th>
                                <th className="px-4 py-3 text-right">Terbayar / Refund</th>
                                <th className="px-4 py-3">Status</th>
                                <th className="px-4 py-3 text-right">Aksi</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-slate-100">
                            {settlements.data.map((item) => {
                                const badge = settlementBadge(item.status);
                                return (
                                    <tr key={item.id} className="hover:bg-slate-50/60">
                                        <td className="px-4 py-3">
                                            <div className="font-mono text-xs font-semibold text-slate-900">{item.settlement_number}</div>
                                            <div className="font-mono text-xs text-slate-500">{item.claim?.claim_number}</div>
                                        </td>
                                        <td className="px-4 py-3">
                                            <div className="font-medium text-slate-900">{item.employee?.full_name}</div>
                                            <div className="text-xs text-slate-500">{item.employee?.department?.name ?? '-'}</div>
                                        </td>
                                        <td className="px-4 py-3 text-xs text-slate-700">
                                            <div>{item.claim?.expense_account}</div>
                                            <div className="text-slate-500">{item.claim?.title}</div>
                                        </td>
                                        <td className="px-4 py-3 text-right font-mono text-xs">
                                            <div>UM: {formatIdr(item.cash_advance_amount)}</div>
                                            <div>Akt: {formatIdr(item.actual_expense_amount)}</div>
                                        </td>
                                        <td className="px-4 py-3 text-right font-mono text-xs">
                                            <div className="font-semibold">{formatIdr(item.difference_amount)}</div>
                                            <div className="text-slate-500">Tagih: {formatIdr(item.payable_amount)}</div>
                                        </td>
                                        <td className="px-4 py-3 text-right font-mono text-xs">
                                            <div className="text-emerald-700">Bayar: {formatIdr(item.paid_amount)}</div>
                                            <div className="text-sky-700">Refund: {formatIdr(item.refunded_amount)}</div>
                                        </td>
                                        <td className="px-4 py-3">
                                            <span className={`inline-block rounded-full border px-2 py-0.5 text-[11px] font-semibold ${badge.className}`}>
                                                {badge.label}
                                            </span>
                                        </td>
                                        <td className="px-4 py-3 text-right">
                                            <button
                                                type="button"
                                                onClick={() => openSettlementModal(item)}
                                                className="rounded-lg border border-slate-300 bg-white px-3 py-1.5 text-xs font-semibold text-slate-800 hover:bg-slate-50"
                                            >
                                                Kelola
                                            </button>
                                        </td>
                                    </tr>
                                );
                            })}
                        </tbody>
                    </table>
                </div>

                {/* Settlement Payment Modal */}
                {activeSettlement && (
                    <div className="fixed inset-0 z-50 flex items-end justify-center bg-slate-900/50 p-0 sm:items-center sm:p-4">
                        <div className="max-h-[92vh] w-full max-w-2xl overflow-y-auto rounded-t-2xl bg-white p-4 shadow-xl sm:rounded-2xl sm:p-6">
                            <div className="flex items-start justify-between border-b border-slate-200 pb-3">
                                <div>
                                    <div className="font-mono text-xs font-semibold text-slate-500">
                                        {activeSettlement.settlement_number} · {activeSettlement.claim?.claim_number}
                                    </div>
                                    <h2 className="text-lg font-bold text-slate-900">
                                        Pembayaran & Penyelesaian - {activeSettlement.employee?.full_name}
                                    </h2>
                                </div>
                                <button
                                    type="button"
                                    onClick={() => setActiveSettlement(null)}
                                    className="rounded-lg p-1 text-slate-500 hover:bg-slate-100"
                                >
                                    <XCircle className="h-5 w-5" />
                                </button>
                            </div>

                            <div className="mt-4 space-y-4">
                                {/* Existing Disbursements */}
                                <div>
                                    <h3 className="mb-2 text-xs font-semibold uppercase text-slate-500">Riwayat Pencairan / Refund</h3>
                                    {(activeSettlement.disbursements ?? []).length === 0 ? (
                                        <p className="text-xs text-slate-500">Belum ada transaksi pembayaran tercatat.</p>
                                    ) : (
                                        <div className="space-y-2">
                                            {activeSettlement.disbursements?.map((disb) => (
                                                <div
                                                    key={disb.id}
                                                    className="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-slate-200 p-2.5 text-xs"
                                                >
                                                    <div>
                                                        <div className="font-mono font-semibold text-slate-900">
                                                            {disb.disbursement_number} · {formatIdr(disb.amount)}
                                                        </div>
                                                        <div className="text-slate-600">
                                                            {disb.disbursement_type} ({disb.status})
                                                            {disb.bank_name ? ` · ${disb.bank_name}` : ''}
                                                            {disb.reference_no ? ` · Ref: ${disb.reference_no}` : ''}
                                                        </div>
                                                    </div>
                                                    {disb.status === 'SCHEDULED' && (
                                                        <button
                                                            type="button"
                                                            onClick={() => handleCompleteScheduled(disb)}
                                                            className="inline-flex items-center gap-1 rounded-md bg-emerald-600 px-2.5 py-1 text-[11px] font-semibold text-white"
                                                        >
                                                            <CheckCircle2 className="h-3.5 w-3.5" />
                                                            Tandai Transfer Selesai
                                                        </button>
                                                    )}
                                                </div>
                                            ))}
                                        </div>
                                    )}
                                </div>

                                {/* New Disbursement Form */}
                                {activeSettlement.status !== 'SETTLED' && (
                                    <form onSubmit={handleSubmitDisbursement} className="space-y-3 rounded-xl border border-slate-200 bg-slate-50 p-3.5">
                                        <h3 className="text-xs font-semibold uppercase text-slate-700">Catat Transaksi Pembayaran Baru</h3>

                                        <div className="grid grid-cols-1 gap-2.5 sm:grid-cols-2">
                                            <div>
                                                <label className="mb-1 block text-xs font-medium text-slate-700">Metode / Jenis Transaksi</label>
                                                <select
                                                    value={disbursementType}
                                                    onChange={(e) => setDisbursementType(e.target.value as DisbursementTypeValue)}
                                                    className="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs"
                                                >
                                                    {disbursementTypes.map((opt) => (
                                                        <option key={opt.value} value={opt.value}>
                                                            {opt.label}
                                                        </option>
                                                    ))}
                                                </select>
                                            </div>
                                            <div>
                                                <label className="mb-1 block text-xs font-medium text-slate-700">Nominal (IDR)</label>
                                                <input
                                                    type="number"
                                                    required
                                                    min="1"
                                                    step="100"
                                                    value={amount}
                                                    onChange={(e) => setAmount(e.target.value)}
                                                    className="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs"
                                                />
                                            </div>
                                            <div>
                                                <label className="mb-1 block text-xs font-medium text-slate-700">Tanggal Jadwal / Bayar</label>
                                                <input
                                                    type="date"
                                                    value={scheduledDate}
                                                    onChange={(e) => setScheduledDate(e.target.value)}
                                                    className="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs"
                                                />
                                            </div>
                                            <div>
                                                <label className="mb-1 block text-xs font-medium text-slate-700">Nomor Referensi Transfer</label>
                                                <input
                                                    type="text"
                                                    value={referenceNo}
                                                    onChange={(e) => setReferenceNo(e.target.value)}
                                                    placeholder="Contoh: TRF-BCA-001"
                                                    className="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs"
                                                />
                                            </div>
                                            <div>
                                                <label className="mb-1 block text-xs font-medium text-slate-700">Nama Bank</label>
                                                <input
                                                    type="text"
                                                    value={bankName}
                                                    onChange={(e) => setBankName(e.target.value)}
                                                    placeholder="BCA / Mandiri / BNI"
                                                    className="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs"
                                                />
                                            </div>
                                            <div>
                                                <label className="mb-1 block text-xs font-medium text-slate-700">No. Rekening</label>
                                                <input
                                                    type="text"
                                                    value={bankAccountNumber}
                                                    onChange={(e) => setBankAccountNumber(e.target.value)}
                                                    className="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs"
                                                />
                                            </div>
                                        </div>

                                        <input
                                            type="text"
                                            value={notes}
                                            onChange={(e) => setNotes(e.target.value)}
                                            placeholder="Catatan akuntansi"
                                            className="w-full rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs"
                                        />

                                        <div className="flex justify-end gap-2">
                                            <button
                                                type="button"
                                                onClick={() => setActiveSettlement(null)}
                                                className="rounded-lg border border-slate-300 bg-white px-3 py-2 text-xs font-medium"
                                            >
                                                Tutup
                                            </button>
                                            <button
                                                type="submit"
                                                className="inline-flex items-center gap-1 rounded-lg bg-slate-900 px-4 py-2 text-xs font-semibold text-white"
                                            >
                                                <Download className="h-3.5 w-3.5" />
                                                Simpan Transaksi
                                            </button>
                                        </div>
                                    </form>
                                )}
                            </div>
                        </div>
                    </div>
                )}
            </div>
        </AppLayout>
    );
}
