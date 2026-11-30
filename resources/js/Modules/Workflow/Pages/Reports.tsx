import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';
import { Head, router } from '@inertiajs/react';
import { BarChart3, Download, FileSpreadsheet } from 'lucide-react';
import { useState } from 'react';
import { formatIdr } from '../../Expense/types';

interface RecapRow {
    department_id: number;
    department_code: string;
    department_name: string;
    employees_count: number;
    present_days: number;
    late_days: number;
    absent_days: number;
    overtime_hours: number;
    paid_leave_days: number;
    expense_claims_count: number;
    expense_claimed_total: number;
    settlement_paid_total: number;
}

interface Props {
    recap: {
        month: string;
        department_id: number | null;
        rows: RecapRow[];
        totals: {
            employees_count: number;
            present_days: number;
            late_days: number;
            absent_days: number;
            overtime_hours: number;
            paid_leave_days: number;
            expense_claimed: number;
            settlement_paid: number;
        };
    };
    departments: Array<{ id: number; name: string }>;
    filters: {
        month: string;
        department_id: string;
    };
    exportCapabilities: {
        attendance: boolean;
        payroll: boolean;
        expense: boolean;
        accounting: boolean;
    };
}

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Dashboard', href: '/dashboard' },
    { title: 'Rekapitulasi & Ekspor CSV', href: '/workflow/reports' },
];

export default function WorkflowReports({ recap, departments, filters, exportCapabilities }: Props) {
    const [month, setMonth] = useState(filters.month);
    const [departmentId, setDepartmentId] = useState(filters.department_id);

    const applyFilter = (): void => {
        router.get(
            '/workflow/reports',
            {
                month: month || undefined,
                department_id: departmentId || undefined,
            },
            { preserveState: true, preserveScroll: true },
        );
    };

    const buildExportUrl = (type: string): string => {
        const params = new URLSearchParams();
        if (month) params.set('month', month);
        if (departmentId) params.set('department_id', departmentId);
        return `/workflow/exports/${type}?${params.toString()}`;
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Rekapitulasi Bulanan & Pusat Ekspor CSV" />

            <div className="mx-auto w-full max-w-7xl space-y-5 px-3 py-4 sm:px-6 sm:py-6">
                <div>
                    <h1 className="flex items-center gap-2 text-xl font-bold text-slate-900 sm:text-2xl">
                        <BarChart3 className="h-6 w-6 text-slate-800" />
                        Rekapitulasi Bulanan &amp; Pusat Ekspor CSV Terpadu
                    </h1>
                    <p className="text-xs text-slate-600 sm:text-sm">
                        Agregasi kehadiran, lembur, cuti berbayar, serta pengeluaran/penyelesaian per bulan dan departemen beserta ekspor CSV siap olah.
                    </p>
                </div>

                {/* Period & Department Filter */}
                <div className="grid grid-cols-1 gap-2 rounded-xl border border-slate-200 bg-white p-3.5 sm:grid-cols-3">
                    <input
                        type="month"
                        value={month}
                        onChange={(e) => setMonth(e.target.value)}
                        aria-label="Periode Bulan"
                        className="rounded-lg border border-slate-300 px-3 py-2 text-sm"
                    />
                    <select
                        value={departmentId}
                        onChange={(e) => setDepartmentId(e.target.value)}
                        className="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm"
                    >
                        <option value="">Semua Departemen</option>
                        {departments.map((d) => (
                            <option key={d.id} value={d.id}>
                                {d.name}
                            </option>
                        ))}
                    </select>
                    <button
                        type="button"
                        onClick={applyFilter}
                        className="rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white"
                    >
                        Tampilkan Rekap
                    </button>
                </div>

                {/* Unified CSV Export Hub */}
                <div className="rounded-xl border border-emerald-200 bg-emerald-50/50 p-4">
                    <div className="mb-3 flex items-center gap-2 text-sm font-bold text-emerald-950">
                        <FileSpreadsheet className="h-4 w-4 text-emerald-700" />
                        Pusat Ekspor CSV / Excel (Periode {month})
                    </div>
                    <div className="grid grid-cols-1 gap-2.5 sm:grid-cols-2 lg:grid-cols-4">
                        {exportCapabilities.attendance && (
                            <a
                                href={buildExportUrl('attendance')}
                                className="inline-flex items-center justify-between rounded-lg border border-emerald-300 bg-white px-3.5 py-2.5 text-xs font-semibold text-slate-800 hover:bg-emerald-50"
                            >
                                <span>CSV Kehadiran &amp; Lembur</span>
                                <Download className="h-4 w-4 text-emerald-700" />
                            </a>
                        )}
                        {exportCapabilities.payroll && (
                            <a
                                href={buildExportUrl('payroll')}
                                className="inline-flex items-center justify-between rounded-lg border border-emerald-300 bg-white px-3.5 py-2.5 text-xs font-semibold text-slate-800 hover:bg-emerald-50"
                            >
                                <span>CSV Integrasi Penggajian (Payroll)</span>
                                <Download className="h-4 w-4 text-emerald-700" />
                            </a>
                        )}
                        {exportCapabilities.expense && (
                            <a
                                href={buildExportUrl('expense')}
                                className="inline-flex items-center justify-between rounded-lg border border-emerald-300 bg-white px-3.5 py-2.5 text-xs font-semibold text-slate-800 hover:bg-emerald-50"
                            >
                                <span>CSV Pengeluaran &amp; Settlement</span>
                                <Download className="h-4 w-4 text-emerald-700" />
                            </a>
                        )}
                        {exportCapabilities.accounting && (
                            <a
                                href={buildExportUrl('accounting')}
                                className="inline-flex items-center justify-between rounded-lg border border-emerald-300 bg-white px-3.5 py-2.5 text-xs font-semibold text-slate-800 hover:bg-emerald-50"
                            >
                                <span>CSV Integrasi Akuntansi (COA)</span>
                                <Download className="h-4 w-4 text-emerald-700" />
                            </a>
                        )}
                    </div>
                </div>

                {/* Summary KPI Totals */}
                <div className="grid grid-cols-2 gap-2.5 sm:grid-cols-4 lg:grid-cols-7">
                    <div className="rounded-xl border border-slate-200 bg-white p-3">
                        <div className="text-[11px] text-slate-500">Total Karyawan</div>
                        <div className="mt-1 text-lg font-bold">{recap.totals.employees_count}</div>
                    </div>
                    <div className="rounded-xl border border-slate-200 bg-white p-3">
                        <div className="text-[11px] text-slate-500">Hari Hadir</div>
                        <div className="mt-1 text-lg font-bold text-emerald-700">{recap.totals.present_days}</div>
                    </div>
                    <div className="rounded-xl border border-slate-200 bg-white p-3">
                        <div className="text-[11px] text-slate-500">Terlambat</div>
                        <div className="mt-1 text-lg font-bold text-amber-700">{recap.totals.late_days}</div>
                    </div>
                    <div className="rounded-xl border border-slate-200 bg-white p-3">
                        <div className="text-[11px] text-slate-500">Jam Lembur</div>
                        <div className="mt-1 text-lg font-bold">{recap.totals.overtime_hours} jam</div>
                    </div>
                    <div className="rounded-xl border border-slate-200 bg-white p-3">
                        <div className="text-[11px] text-slate-500">Cuti Berbayar</div>
                        <div className="mt-1 text-lg font-bold">{recap.totals.paid_leave_days} hari</div>
                    </div>
                    <div className="rounded-xl border border-slate-200 bg-white p-3">
                        <div className="text-[11px] text-slate-500">Klaim Disetujui</div>
                        <div className="mt-1 text-sm font-bold">{formatIdr(recap.totals.expense_claimed)}</div>
                    </div>
                    <div className="rounded-xl border border-slate-200 bg-white p-3">
                        <div className="text-[11px] text-slate-500">Settlement Dibayar</div>
                        <div className="mt-1 text-sm font-bold text-emerald-700">{formatIdr(recap.totals.settlement_paid)}</div>
                    </div>
                </div>

                {/* Department Breakdown Table */}
                <div className="overflow-x-auto rounded-xl border border-slate-200 bg-white shadow-xs">
                    <table className="w-full text-left text-xs sm:text-sm">
                        <thead className="border-b border-slate-200 bg-slate-50 text-[11px] uppercase text-slate-600">
                            <tr>
                                <th className="px-4 py-3">Departemen</th>
                                <th className="px-4 py-3 text-right">Karyawan</th>
                                <th className="px-4 py-3 text-right">Hadir</th>
                                <th className="px-4 py-3 text-right">Terlambat</th>
                                <th className="px-4 py-3 text-right">Mangkir</th>
                                <th className="px-4 py-3 text-right">Lembur (Jam)</th>
                                <th className="px-4 py-3 text-right">Cuti (Hari)</th>
                                <th className="px-4 py-3 text-right">Biaya Disetujui</th>
                                <th className="px-4 py-3 text-right">Settlement Dibayar</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-slate-100">
                            {recap.rows.map((row) => (
                                <tr key={row.department_id} className="hover:bg-slate-50/70">
                                    <td className="px-4 py-3 font-medium text-slate-900">
                                        {row.department_name} ({row.department_code})
                                    </td>
                                    <td className="px-4 py-3 text-right">{row.employees_count}</td>
                                    <td className="px-4 py-3 text-right text-emerald-700 font-semibold">{row.present_days}</td>
                                    <td className="px-4 py-3 text-right text-amber-700">{row.late_days}</td>
                                    <td className="px-4 py-3 text-right text-rose-700">{row.absent_days}</td>
                                    <td className="px-4 py-3 text-right font-mono">{row.overtime_hours}</td>
                                    <td className="px-4 py-3 text-right font-mono">{row.paid_leave_days}</td>
                                    <td className="px-4 py-3 text-right font-mono">{formatIdr(row.expense_claimed_total)}</td>
                                    <td className="px-4 py-3 text-right font-mono text-emerald-700">
                                        {formatIdr(row.settlement_paid_total)}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            </div>
        </AppLayout>
    );
}
