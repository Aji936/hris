import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { Head, router, useForm, usePage } from '@inertiajs/react';
import {
    AlertTriangle,
    CheckCircle2,
    ClipboardCheck,
    Download,
    Fingerprint,
    Lock,
    Upload,
} from 'lucide-react';
import { type FormEvent, useState } from 'react';

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Dashboard', href: '/dashboard' },
    { title: 'Admin Kehadiran & Sidik Jari', href: '/attendance/admin' },
];

interface AdminRow {
    employee_id: number;
    employee_code: string;
    full_name: string;
    department_name: string;
    work_category: string;
    work_pattern_name: string;
    date: string;
    clock_in: string | null;
    clock_out: string | null;
    break_start_at: string | null;
    break_end_at: string | null;
    late_minutes: number;
    early_leave_minutes: number;
    work_duration_minutes: number;
    overtime_minutes: number;
    late_night_overtime_minutes: number;
    status: string;
    source: string;
    is_unstamped: boolean;
    is_abnormal: boolean;
    abnormal_reason: string | null;
    is_confirmed_by_employee: boolean;
    is_locked: boolean;
}

interface DeviceRow {
    id: number;
    code: string;
    name: string;
    location: string;
    ip_address: string | null;
    port: number;
    connection_status: string;
    last_synced_at: string | null;
}

interface ClosingRow {
    id: number;
    period: string;
    status: string;
    closed_by_name: string;
    closed_at: string | null;
    total_employees: number;
    total_work_hours: number;
    total_overtime_hours: number;
    total_late_night_overtime_hours: number;
}

interface AdminPageProps {
    overview: {
        date: string;
        filter: string;
        summary: {
            total_employees: number;
            present: number;
            unstamped: number;
            abnormal: number;
            late_or_early: number;
        };
        rows: AdminRow[];
    };
    devices: DeviceRow[];
    recentLogs: Array<{
        id: number;
        employee_code: string;
        employee_name: string;
        device_name: string;
        punch_type_label: string;
        punched_at: string;
        source: string;
        is_abnormal: boolean;
        abnormal_reason: string | null;
    }>;
    closings: ClosingRow[];
    employees: Array<{ id: number; employee_code: string; full_name: string; fingerprint_pin: string | null }>;
    currentPeriod: string;
}

export default function AttendanceAdminIndex({
    overview,
    devices,
    recentLogs,
    closings,
    employees,
    currentPeriod,
}: AdminPageProps) {
    const { flash } = usePage<SharedData>().props;
    const [activeTab, setActiveTab] = useState<'directory' | 'devices' | 'closing'>('directory');
    const [filterDate, setFilterDate] = useState<string>(overview.date);
    const [filterType, setFilterType] = useState<string>(overview.filter);

    const deviceForm = useForm({
        code: '',
        name: '',
        location: '',
        ip_address: '192.168.1.201',
        port: '4370',
        connection_status: 'ONLINE',
    });

    const importForm = useForm<{
        fingerprint_device_id: string;
        file: File | null;
        csv_content: string;
    }>({
        fingerprint_device_id: devices[0] ? String(devices[0].id) : '',
        file: null,
        csv_content: '',
    });

    const manualPunchForm = useForm({
        employee_id: employees[0] ? String(employees[0].id) : '',
        punch_type: 'CLOCK_IN',
        punched_at: `${overview.date}T07:30`,
    });

    const closingForm = useForm({
        period: currentPeriod,
        notes: '',
    });

    const applyFilter = (nextDate: string, nextFilter: string): void => {
        setFilterDate(nextDate);
        setFilterType(nextFilter);
        router.get('/attendance/admin', { date: nextDate, filter: nextFilter }, { preserveState: true, preserveScroll: true });
    };

    const handleDeviceSubmit = (e: FormEvent): void => {
        e.preventDefault();
        deviceForm.transform((d) => ({ ...d, port: Number(d.port || 4370) }));
        deviceForm.post('/attendance/admin/devices', {
            preserveScroll: true,
            onSuccess: () => deviceForm.reset('code', 'name', 'location'),
        });
    };

    const handleImportSubmit = (e: FormEvent): void => {
        e.preventDefault();
        importForm.post('/attendance/admin/import-logs', {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => importForm.reset('file', 'csv_content'),
        });
    };

    const handleManualPunchSubmit = (e: FormEvent): void => {
        e.preventDefault();
        manualPunchForm.transform((d) => ({ ...d, employee_id: Number(d.employee_id) }));
        manualPunchForm.post('/attendance/admin/manual-punch', { preserveScroll: true });
    };

    const handleCloseMonth = (e: FormEvent): void => {
        e.preventDefault();
        closingForm.post('/attendance/admin/monthly-closing', { preserveScroll: true });
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Admin Kehadiran & Terminal Sidik Jari" />

            <div className="flex flex-1 flex-col gap-4 overflow-x-hidden p-3.5 sm:gap-6 sm:p-6">
                <div className="flex flex-col justify-between gap-3 sm:flex-row sm:items-center">
                    <div>
                        <h1 className="flex items-center gap-2 text-lg font-semibold tracking-tight sm:text-2xl">
                            <ClipboardCheck className="text-primary size-6 shrink-0" />
                            Admin Kehadiran, Terminal Sidik Jari &amp; Closing
                        </h1>
                        <p className="text-muted-foreground text-xs sm:text-sm">
                            Pemantauan kehadiran harian, deteksi stempel abnormal, impor log sidik jari, dan penutupan bulanan untuk Payroll.
                        </p>
                    </div>
                    <div className="flex flex-wrap gap-2">
                        <Button
                            type="button"
                            size="sm"
                            variant={activeTab === 'directory' ? 'default' : 'outline'}
                            className="min-h-9 flex-1 sm:flex-none"
                            onClick={() => setActiveTab('directory')}
                        >
                            Daftar Kehadiran
                        </Button>
                        <Button
                            type="button"
                            size="sm"
                            variant={activeTab === 'devices' ? 'default' : 'outline'}
                            className="min-h-9 flex-1 sm:flex-none"
                            onClick={() => setActiveTab('devices')}
                        >
                            <Fingerprint className="size-4" />
                            Sidik Jari &amp; Impor Log
                        </Button>
                        <Button
                            type="button"
                            size="sm"
                            variant={activeTab === 'closing' ? 'default' : 'outline'}
                            className="min-h-9 flex-1 sm:flex-none"
                            onClick={() => setActiveTab('closing')}
                        >
                            <Lock className="size-4" />
                            Closing &amp; CSV Payroll
                        </Button>
                    </div>
                </div>

                {flash?.success && (
                    <Alert className="border-emerald-500/40 bg-emerald-500/10 text-emerald-800 dark:text-emerald-300">
                        <CheckCircle2 className="size-4 text-emerald-600 dark:text-emerald-400" />
                        <AlertTitle>Berhasil</AlertTitle>
                        <AlertDescription>{flash.success}</AlertDescription>
                    </Alert>
                )}

                <div className="grid grid-cols-2 gap-2.5 sm:grid-cols-5 sm:gap-3">
                    <button
                        type="button"
                        onClick={() => applyFilter(filterDate, 'ALL')}
                        className={`rounded-xl border p-3 text-left transition-colors ${filterType === 'ALL' ? 'border-primary bg-primary/5' : ''}`}
                    >
                        <p className="text-muted-foreground text-xs">Total Karyawan</p>
                        <p className="text-xl font-bold">{overview.summary.total_employees}</p>
                    </button>
                    <div className="rounded-xl border p-3">
                        <p className="text-muted-foreground text-xs">Sudah Hadir</p>
                        <p className="text-xl font-bold text-emerald-600">{overview.summary.present}</p>
                    </div>
                    <button
                        type="button"
                        onClick={() => applyFilter(filterDate, 'UNSTAMPED')}
                        className={`rounded-xl border p-3 text-left transition-colors ${filterType === 'UNSTAMPED' ? 'border-amber-500 bg-amber-500/10' : ''}`}
                    >
                        <p className="text-muted-foreground text-xs">Belum Clock-In</p>
                        <p className="text-xl font-bold text-amber-600">{overview.summary.unstamped}</p>
                    </button>
                    <button
                        type="button"
                        onClick={() => applyFilter(filterDate, 'ABNORMAL')}
                        className={`rounded-xl border p-3 text-left transition-colors ${filterType === 'ABNORMAL' ? 'border-rose-500 bg-rose-500/10' : ''}`}
                    >
                        <p className="text-muted-foreground text-xs">Stempel Abnormal</p>
                        <p className="text-xl font-bold text-rose-600">{overview.summary.abnormal}</p>
                    </button>
                    <button
                        type="button"
                        onClick={() => applyFilter(filterDate, 'LATE_OR_EARLY')}
                        className={`rounded-xl border p-3 text-left transition-colors ${filterType === 'LATE_OR_EARLY' ? 'border-indigo-500 bg-indigo-500/10' : ''}`}
                    >
                        <p className="text-muted-foreground text-xs">Telat / Pulang Awal</p>
                        <p className="text-xl font-bold text-indigo-600">{overview.summary.late_or_early}</p>
                    </button>
                </div>

                {activeTab === 'directory' && (
                    <Card>
                        <CardHeader className="flex flex-col justify-between gap-3 p-4 sm:flex-row sm:items-center">
                            <div>
                                <CardTitle className="text-base">Daftar Kehadiran Karyawan ({filterDate})</CardTitle>
                                <CardDescription className="text-xs">
                                    Menampilkan status stempel masuk, istirahat, keluar, lembur, dan konfirmasi pribadi.
                                </CardDescription>
                            </div>
                            <div className="flex flex-wrap items-center gap-2">
                                <Input
                                    type="date"
                                    value={filterDate}
                                    onChange={(e) => applyFilter(e.target.value, filterType)}
                                    className="w-auto text-sm"
                                />
                            </div>
                        </CardHeader>
                        <CardContent className="p-0">
                            <div className="divide-y border-t sm:hidden">
                                {overview.rows.map((r) => (
                                    <div key={`mob-${r.employee_id}`} className="space-y-1.5 p-3.5 text-xs">
                                        <div className="flex items-start justify-between gap-2">
                                            <div>
                                                <p className="font-semibold">{r.full_name}</p>
                                                <p className="text-muted-foreground font-mono">{r.employee_code} • {r.department_name}</p>
                                            </div>
                                            <Badge variant={r.is_abnormal ? 'destructive' : 'outline'}>{r.status}</Badge>
                                        </div>
                                        <p className="font-mono">
                                            In: {r.clock_in ?? '-'} • Out: {r.clock_out ?? '-'} • OT: {r.overtime_minutes}m
                                        </p>
                                    </div>
                                ))}
                            </div>

                            <div className="hidden overflow-x-auto border-t sm:block">
                                <table className="w-full text-left text-xs sm:text-sm">
                                    <thead className="bg-muted/50 border-b text-[11px] uppercase">
                                        <tr>
                                            <th className="px-4 py-3">Karyawan</th>
                                            <th className="px-4 py-3">Pola Kerja</th>
                                            <th className="px-4 py-3">Masuk / Istirahat / Keluar</th>
                                            <th className="px-4 py-3">Telat / Lembur</th>
                                            <th className="px-4 py-3">Status &amp; Audit</th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y">
                                        {overview.rows.map((r) => (
                                            <tr key={r.employee_id} className="hover:bg-muted/20">
                                                <td className="px-4 py-3">
                                                    <div className="font-medium">{r.full_name}</div>
                                                    <div className="text-muted-foreground font-mono text-xs">{r.employee_code} • {r.department_name}</div>
                                                </td>
                                                <td className="px-4 py-3 text-xs">{r.work_pattern_name}</td>
                                                <td className="px-4 py-3 font-mono text-xs">
                                                    <div>In: <strong>{r.clock_in ?? '-'}</strong> • Out: <strong>{r.clock_out ?? '-'}</strong></div>
                                                    {(r.break_start_at || r.break_end_at) && (
                                                        <div className="text-muted-foreground">
                                                            Break: {r.break_start_at ?? '-'} – {r.break_end_at ?? '-'}
                                                        </div>
                                                    )}
                                                </td>
                                                <td className="px-4 py-3 font-mono text-xs">
                                                    <div>Telat: {r.late_minutes}m • Awal: {r.early_leave_minutes}m</div>
                                                    <div>Lembur: {r.overtime_minutes}m (Malam: {r.late_night_overtime_minutes}m)</div>
                                                </td>
                                                <td className="px-4 py-3">
                                                    <div className="flex flex-wrap gap-1">
                                                        <Badge variant={r.is_abnormal ? 'destructive' : 'outline'}>{r.status}</Badge>
                                                        {r.is_confirmed_by_employee && (
                                                            <Badge variant="secondary">Terkonfirmasi</Badge>
                                                        )}
                                                        {r.is_locked && <Badge variant="secondary">Locked</Badge>}
                                                    </div>
                                                    {r.abnormal_reason && (
                                                        <p className="text-destructive mt-1 flex items-center gap-1 text-[11px]">
                                                            <AlertTriangle className="size-3" />
                                                            {r.abnormal_reason}
                                                        </p>
                                                    )}
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        </CardContent>
                    </Card>
                )}

                {activeTab === 'devices' && (
                    <div className="grid grid-cols-1 gap-4 lg:grid-cols-12">
                        <div className="flex flex-col gap-4 lg:col-span-5">
                            <Card>
                                <CardHeader className="p-4">
                                    <CardTitle className="text-base">Impor Log Sidik Jari (CSV / Batch)</CardTitle>
                                    <CardDescription className="text-xs">
                                        Format kolom: employee_code/pin, punched_at (YYYY-MM-DD HH:MM:SS), punch_type (CLOCK_IN/CLOCK_OUT/BREAK_START/BREAK_END).
                                    </CardDescription>
                                </CardHeader>
                                <CardContent className="p-4 pt-0">
                                    <form onSubmit={handleImportSubmit} className="flex flex-col gap-3">
                                        <div className="grid gap-1.5">
                                            <Label className="text-xs">Terminal Sidik Jari</Label>
                                            <select
                                                value={importForm.data.fingerprint_device_id}
                                                onChange={(e) => importForm.setData('fingerprint_device_id', e.target.value)}
                                                className="border-input bg-background flex h-9 w-full rounded-md border px-3 py-1 text-sm"
                                            >
                                                <option value="">-- Tanpa Perangkat Spesifik --</option>
                                                {devices.map((d) => (
                                                    <option key={d.id} value={d.id}>
                                                        {d.code} — {d.name} ({d.location})
                                                    </option>
                                                ))}
                                            </select>
                                        </div>
                                        <div className="grid gap-1.5">
                                            <Label className="text-xs">Unggah File CSV/TXT</Label>
                                            <Input
                                                type="file"
                                                accept=".csv,.txt"
                                                onChange={(e) => importForm.setData('file', e.target.files?.[0] ?? null)}
                                            />
                                        </div>
                                        <div className="grid gap-1.5">
                                            <Label className="text-xs">Atau Paste Batch CSV</Label>
                                            <textarea
                                                rows={4}
                                                value={importForm.data.csv_content}
                                                onChange={(e) => importForm.setData('csv_content', e.target.value)}
                                                placeholder="EMP-2026-001,2026-11-30 07:28:00,CLOCK_IN"
                                                className="border-input flex w-full rounded-md border bg-transparent px-3 py-2 font-mono text-xs"
                                            />
                                        </div>
                                        <Button type="submit" disabled={importForm.processing} className="min-h-10">
                                            <Upload className="size-4" />
                                            {importForm.processing ? 'Mengimpor...' : 'Impor & Sinkronkan Kehadiran'}
                                        </Button>
                                    </form>
                                </CardContent>
                            </Card>

                            <Card>
                                <CardHeader className="p-4">
                                    <CardTitle className="text-base">Catat Waktu Manual (Admin)</CardTitle>
                                </CardHeader>
                                <CardContent className="p-4 pt-0">
                                    <form onSubmit={handleManualPunchSubmit} className="flex flex-col gap-3">
                                        <select
                                            value={manualPunchForm.data.employee_id}
                                            onChange={(e) => manualPunchForm.setData('employee_id', e.target.value)}
                                            className="border-input bg-background flex h-9 w-full rounded-md border px-3 py-1 text-sm"
                                        >
                                            {employees.map((emp) => (
                                                <option key={emp.id} value={emp.id}>
                                                    {emp.employee_code} — {emp.full_name}
                                                </option>
                                            ))}
                                        </select>
                                        <select
                                            value={manualPunchForm.data.punch_type}
                                            onChange={(e) => manualPunchForm.setData('punch_type', e.target.value)}
                                            className="border-input bg-background flex h-9 w-full rounded-md border px-3 py-1 text-sm"
                                        >
                                            <option value="CLOCK_IN">Masuk (Clock In)</option>
                                            <option value="BREAK_START">Mulai Istirahat</option>
                                            <option value="BREAK_END">Selesai Istirahat</option>
                                            <option value="CLOCK_OUT">Keluar (Clock Out)</option>
                                        </select>
                                        <Input
                                            type="datetime-local"
                                            value={manualPunchForm.data.punched_at}
                                            onChange={(e) => manualPunchForm.setData('punched_at', e.target.value)}
                                            required
                                        />
                                        <Button type="submit" variant="outline" disabled={manualPunchForm.processing}>
                                            Simpan Catatan Waktu
                                        </Button>
                                    </form>
                                </CardContent>
                            </Card>
                        </div>

                        <div className="flex flex-col gap-4 lg:col-span-7">
                            <Card>
                                <CardHeader className="p-4">
                                    <CardTitle className="text-base">Manajemen Terminal Sidik Jari</CardTitle>
                                </CardHeader>
                                <CardContent className="space-y-4 p-4 pt-0">
                                    <form onSubmit={handleDeviceSubmit} className="grid grid-cols-1 gap-2 sm:grid-cols-3">
                                        <Input
                                            placeholder="Kode (FP-01)"
                                            value={deviceForm.data.code}
                                            onChange={(e) => deviceForm.setData('code', e.target.value)}
                                            required
                                        />
                                        <Input
                                            placeholder="Nama Terminal"
                                            value={deviceForm.data.name}
                                            onChange={(e) => deviceForm.setData('name', e.target.value)}
                                            required
                                        />
                                        <Input
                                            placeholder="Lokasi (Lobby / Gudang)"
                                            value={deviceForm.data.location}
                                            onChange={(e) => deviceForm.setData('location', e.target.value)}
                                            required
                                        />
                                        <Input
                                            placeholder="IP Address"
                                            value={deviceForm.data.ip_address}
                                            onChange={(e) => deviceForm.setData('ip_address', e.target.value)}
                                        />
                                        <select
                                            value={deviceForm.data.connection_status}
                                            onChange={(e) => deviceForm.setData('connection_status', e.target.value)}
                                            className="border-input bg-background flex h-9 w-full rounded-md border px-3 py-1 text-sm"
                                        >
                                            <option value="ONLINE">ONLINE</option>
                                            <option value="OFFLINE">OFFLINE</option>
                                            <option value="MAINTENANCE">MAINTENANCE</option>
                                        </select>
                                        <Button type="submit" disabled={deviceForm.processing}>Tambah / Update Mesin</Button>
                                    </form>

                                    <div className="divide-y rounded-lg border">
                                        {devices.length === 0 ? (
                                            <p className="text-muted-foreground p-4 text-center text-xs">Belum ada terminal terdaftar.</p>
                                        ) : (
                                            devices.map((d) => (
                                                <div key={d.id} className="flex items-center justify-between gap-2 p-3 text-xs">
                                                    <div>
                                                        <p className="font-semibold">{d.code} — {d.name}</p>
                                                        <p className="text-muted-foreground">{d.location} • {d.ip_address ?? '-'}:{d.port}</p>
                                                    </div>
                                                    <Badge variant={d.connection_status === 'ONLINE' ? 'default' : 'secondary'}>
                                                        {d.connection_status}
                                                    </Badge>
                                                </div>
                                            ))
                                        )}
                                    </div>
                                </CardContent>
                            </Card>

                            <Card>
                                <CardHeader className="p-4">
                                    <CardTitle className="text-base">Log Stempel Terbaru (50 Terakhir)</CardTitle>
                                </CardHeader>
                                <CardContent className="p-0">
                                    <div className="max-h-72 divide-y overflow-y-auto border-t">
                                        {recentLogs.map((l) => (
                                            <div key={l.id} className="flex items-center justify-between gap-2 p-3 text-xs">
                                                <div>
                                                    <p className="font-medium">{l.employee_code} — {l.employee_name}</p>
                                                    <p className="text-muted-foreground">{l.punch_type_label} • {l.device_name} ({l.source})</p>
                                                </div>
                                                <div className="text-right font-mono">
                                                    <p>{l.punched_at}</p>
                                                    {l.is_abnormal && <Badge variant="destructive">Abnormal</Badge>}
                                                </div>
                                            </div>
                                        ))}
                                    </div>
                                </CardContent>
                            </Card>
                        </div>
                    </div>
                )}

                {activeTab === 'closing' && (
                    <div className="grid grid-cols-1 gap-4 lg:grid-cols-12">
                        <Card className="lg:col-span-5">
                            <CardHeader className="p-4">
                                <CardTitle className="text-base">Penutupan Bulanan &amp; Ekspor Payroll</CardTitle>
                                <CardDescription className="text-xs">
                                    Kunci data kehadiran periode bulanan agar siap diproses di modul Payroll.
                                </CardDescription>
                            </CardHeader>
                            <CardContent className="space-y-4 p-4 pt-0">
                                <form onSubmit={handleCloseMonth} className="flex flex-col gap-3">
                                    <div className="grid gap-1.5">
                                        <Label className="text-xs">Periode (YYYY-MM)</Label>
                                        <Input
                                            type="month"
                                            value={closingForm.data.period}
                                            onChange={(e) => closingForm.setData('period', e.target.value)}
                                            required
                                        />
                                    </div>
                                    <div className="grid gap-1.5">
                                        <Label className="text-xs">Catatan Closing</Label>
                                        <Input
                                            value={closingForm.data.notes}
                                            onChange={(e) => closingForm.setData('notes', e.target.value)}
                                            placeholder="Rekap kehadiran final untuk payroll"
                                        />
                                    </div>
                                    <Button type="submit" disabled={closingForm.processing} className="min-h-10">
                                        <Lock className="size-4" />
                                        Tutup &amp; Kunci Periode Bulan Ini
                                    </Button>
                                </form>

                                <Button asChild variant="outline" className="min-h-10 w-full">
                                    <a href={`/attendance/admin/export-csv?period=${closingForm.data.period}`}>
                                        <Download className="size-4" />
                                        Ekspor CSV Kehadiran ({closingForm.data.period})
                                    </a>
                                </Button>
                            </CardContent>
                        </Card>

                        <Card className="lg:col-span-7">
                            <CardHeader className="p-4">
                                <CardTitle className="text-base">Riwayat Penutupan Bulanan</CardTitle>
                            </CardHeader>
                            <CardContent className="p-0">
                                <div className="divide-y border-t">
                                    {closings.length === 0 ? (
                                        <p className="text-muted-foreground p-4 text-center text-xs">Belum ada periode yang ditutup.</p>
                                    ) : (
                                        closings.map((c) => (
                                            <div key={c.id} className="flex flex-wrap items-center justify-between gap-2 p-3.5 text-xs sm:text-sm">
                                                <div>
                                                    <p className="font-semibold">Periode {c.period} • <Badge>{c.status}</Badge></p>
                                                    <p className="text-muted-foreground text-xs">
                                                        Ditutup oleh {c.closed_by_name} pada {c.closed_at}
                                                    </p>
                                                </div>
                                                <div className="text-right font-mono text-xs">
                                                    <p>{c.total_employees} Karyawan • {c.total_work_hours} Jam Kerja</p>
                                                    <p className="text-muted-foreground">
                                                        Lembur: {c.total_overtime_hours}j (Malam: {c.total_late_night_overtime_hours}j)
                                                    </p>
                                                </div>
                                            </div>
                                        ))
                                    )}
                                </div>
                            </CardContent>
                        </Card>
                    </div>
                )}
            </div>
        </AppLayout>
    );
}
