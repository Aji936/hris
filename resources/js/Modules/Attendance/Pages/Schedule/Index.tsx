import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { Head, router, useForm, usePage } from '@inertiajs/react';
import {
    CalendarClock,
    CalendarDays,
    CheckCircle2,
    Clock,
    History,
    RefreshCw,
    Trash2,
} from 'lucide-react';
import { type FormEvent, useState } from 'react';

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Dashboard', href: '/dashboard' },
    { title: 'Pola Kerja & Jadwal Shift', href: '/attendance/schedules' },
];

interface WorkPatternRow {
    id: number;
    code: string;
    name: string;
    category: string;
    is_overnight: boolean;
    start_time: string;
    end_time: string;
    break_start_time: string | null;
    break_end_time: string | null;
    friday_start_time: string | null;
    friday_end_time: string | null;
    friday_break_start_time: string | null;
    friday_break_end_time: string | null;
    late_grace_period_minutes: number;
    rotation_order: number | null;
}

interface CalendarRow {
    id: number;
    calendar_date: string;
    year: number;
    day_type: string;
    day_type_label: string;
    title: string;
    description: string | null;
    is_working_day: boolean;
    is_paid: boolean;
}

interface ChangeLogRow {
    id: number;
    calendar_date: string;
    action: string;
    reason: string | null;
    actor_name: string;
    created_at: string | null;
}

interface ScheduleRow {
    id: number;
    employee_id: number;
    employee_code: string;
    employee_name: string;
    work_pattern_id: number;
    work_pattern_code: string;
    work_pattern_name: string;
    schedule_date: string;
    is_off_day: boolean;
    is_holiday_override: boolean;
    source: string;
    notes: string | null;
}

interface EmployeeOption {
    id: number;
    employee_code: string;
    full_name: string;
    work_category: string;
}

interface SchedulePageProps {
    year: number;
    startDate: string;
    endDate: string;
    workPatterns: WorkPatternRow[];
    calendars: CalendarRow[];
    changeLogs: ChangeLogRow[];
    schedules: ScheduleRow[];
    employees: EmployeeOption[];
}

export default function WorkPatternScheduleIndex({
    year,
    startDate,
    endDate,
    workPatterns,
    calendars,
    changeLogs,
    schedules,
    employees,
}: SchedulePageProps) {
    const { flash } = usePage<SharedData>().props;
    const [activeTab, setActiveTab] = useState<'patterns' | 'calendar' | 'rotation'>('patterns');

    const calendarForm = useForm<{
        calendar_date: string;
        day_type: string;
        title: string;
        description: string;
        is_working_day: boolean;
        change_reason: string;
    }>({
        calendar_date: new Date().toISOString().slice(0, 10),
        day_type: 'NATIONAL_HOLIDAY',
        title: '',
        description: '',
        is_working_day: false,
        change_reason: '',
    });

    const rotationForm = useForm<{
        start_date: string;
        end_date: string;
        initial_shift_code: string;
        respect_calendar: boolean;
    }>({
        start_date: startDate,
        end_date: endDate,
        initial_shift_code: 'SHIFT_1',
        respect_calendar: true,
    });

    const overrideForm = useForm<{
        employee_id: string;
        schedule_date: string;
        work_pattern_id: string;
        is_off_day: boolean;
        notes: string;
    }>({
        employee_id: employees[0] ? String(employees[0].id) : '',
        schedule_date: startDate,
        work_pattern_id: workPatterns[0] ? String(workPatterns[0].id) : '',
        is_off_day: false,
        notes: '',
    });

    const handleSaveCalendar = (e: FormEvent): void => {
        e.preventDefault();
        calendarForm.post('/attendance/schedules/calendars', {
            preserveScroll: true,
            onSuccess: () => calendarForm.reset('title', 'description', 'change_reason'),
        });
    };

    const handleGenerateRotation = (e: FormEvent): void => {
        e.preventDefault();
        rotationForm.post('/attendance/schedules/generate-rotation', { preserveScroll: true });
    };

    const handleOverrideSubmit = (e: FormEvent): void => {
        e.preventDefault();
        overrideForm.transform((d) => ({
            ...d,
            employee_id: Number(d.employee_id),
            work_pattern_id: Number(d.work_pattern_id),
        }));
        overrideForm.post('/attendance/schedules/override', { preserveScroll: true });
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Pola Kerja, Kalender & Rotasi Shift" />

            <div className="flex flex-1 flex-col gap-4 overflow-x-hidden p-3.5 sm:gap-6 sm:p-6">
                <div className="flex flex-col justify-between gap-3 sm:flex-row sm:items-center">
                    <div>
                        <h1 className="flex items-center gap-2 text-lg font-semibold tracking-tight sm:text-2xl">
                            <CalendarClock className="text-primary size-6 shrink-0" />
                            Pola Kerja, Kalender Tahunan &amp; Rotasi Shift
                        </h1>
                        <p className="text-muted-foreground text-xs sm:text-sm">
                            Master Non-Shift &amp; Shift 1–3, Kalender Hari Libur Nasional/Cuti Bersama ({year}), dan Generator Rotasi 2 Mingguan.
                        </p>
                    </div>
                    <div className="flex flex-wrap gap-2">
                        <Button
                            type="button"
                            size="sm"
                            variant={activeTab === 'patterns' ? 'default' : 'outline'}
                            className="min-h-9 flex-1 sm:flex-none"
                            onClick={() => setActiveTab('patterns')}
                        >
                            <Clock className="size-4" />
                            Pola Kerja ({workPatterns.length})
                        </Button>
                        <Button
                            type="button"
                            size="sm"
                            variant={activeTab === 'calendar' ? 'default' : 'outline'}
                            className="min-h-9 flex-1 sm:flex-none"
                            onClick={() => setActiveTab('calendar')}
                        >
                            <CalendarDays className="size-4" />
                            Kalender ({calendars.length})
                        </Button>
                        <Button
                            type="button"
                            size="sm"
                            variant={activeTab === 'rotation' ? 'default' : 'outline'}
                            className="min-h-9 flex-1 sm:flex-none"
                            onClick={() => setActiveTab('rotation')}
                        >
                            <RefreshCw className="size-4" />
                            Rotasi 2 Mingguan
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

                {activeTab === 'patterns' && (
                    <div className="grid grid-cols-1 gap-3.5 md:grid-cols-2">
                        {workPatterns.map((p) => (
                            <Card key={p.id}>
                                <CardHeader className="p-4">
                                    <div className="flex items-center justify-between gap-2">
                                        <CardTitle className="text-base">{p.name}</CardTitle>
                                        <Badge variant={p.category === 'SHIFT' ? 'default' : 'secondary'}>
                                            {p.code}
                                        </Badge>
                                    </div>
                                    <CardDescription className="text-xs">
                                        {p.is_overnight ? 'Lintas Hari (Overnight)' : 'Reguler'} • Toleransi telat {p.late_grace_period_minutes} mnt
                                    </CardDescription>
                                </CardHeader>
                                <CardContent className="space-y-2 p-4 pt-0 text-xs sm:text-sm">
                                    <div className="bg-muted/30 grid grid-cols-2 gap-2 rounded-lg border p-2.5 font-mono">
                                        <div>
                                            <span className="text-muted-foreground block font-sans text-[11px]">Jam Kerja</span>
                                            <strong>{p.start_time.slice(0, 5)} – {p.end_time.slice(0, 5)}</strong>
                                        </div>
                                        <div>
                                            <span className="text-muted-foreground block font-sans text-[11px]">Istirahat</span>
                                            <strong>
                                                {p.break_start_time?.slice(0, 5) ?? '-'} – {p.break_end_time?.slice(0, 5) ?? '-'}
                                            </strong>
                                        </div>
                                    </div>
                                    {p.friday_start_time && (
                                        <div className="rounded-lg border border-amber-500/30 bg-amber-500/[0.04] p-2.5 text-xs">
                                            <strong>Khusus Hari Jumat:</strong> Kerja{' '}
                                            <span className="font-mono">
                                                {p.friday_start_time.slice(0, 5)} – {p.friday_end_time?.slice(0, 5)}
                                            </span>{' '}
                                            • Istirahat{' '}
                                            <span className="font-mono">
                                                {p.friday_break_start_time?.slice(0, 5)} – {p.friday_break_end_time?.slice(0, 5)}
                                            </span>
                                        </div>
                                    )}
                                </CardContent>
                            </Card>
                        ))}
                    </div>
                )}

                {activeTab === 'calendar' && (
                    <div className="grid grid-cols-1 gap-4 lg:grid-cols-12">
                        <Card className="lg:col-span-5">
                            <CardHeader className="p-4">
                                <CardTitle className="text-base">Tambah / Ubah Kalender Tahunan</CardTitle>
                                <CardDescription className="text-xs">
                                    Setiap perubahan otomatis dicatat di tabel Riwayat Perubahan Kalender.
                                </CardDescription>
                            </CardHeader>
                            <CardContent className="p-4 pt-0">
                                <form onSubmit={handleSaveCalendar} className="flex flex-col gap-3">
                                    <div className="grid gap-1.5">
                                        <Label htmlFor="cal_date" className="text-xs">Tanggal</Label>
                                        <Input
                                            id="cal_date"
                                            type="date"
                                            value={calendarForm.data.calendar_date}
                                            onChange={(e) => calendarForm.setData('calendar_date', e.target.value)}
                                            required
                                        />
                                    </div>
                                    <div className="grid gap-1.5">
                                        <Label htmlFor="cal_type" className="text-xs">Jenis Hari</Label>
                                        <select
                                            id="cal_type"
                                            value={calendarForm.data.day_type}
                                            onChange={(e) => {
                                                const val = e.target.value;
                                                calendarForm.setData((s) => ({
                                                    ...s,
                                                    day_type: val,
                                                    is_working_day: val === 'SPECIAL_WORKING_DAY',
                                                }));
                                            }}
                                            className="border-input bg-background flex h-9 w-full rounded-md border px-3 py-1 text-sm"
                                        >
                                            <option value="NATIONAL_HOLIDAY">Hari Libur Nasional</option>
                                            <option value="JOINT_LEAVE">Cuti Bersama Indonesia</option>
                                            <option value="COMPANY_HOLIDAY">Hari Libur Perusahaan</option>
                                            <option value="SPECIAL_WORKING_DAY">Hari Kerja Acara Khusus (Masuk Akhir Pekan)</option>
                                        </select>
                                    </div>
                                    <div className="grid gap-1.5">
                                        <Label htmlFor="cal_title" className="text-xs">Nama Hari / Acara</Label>
                                        <Input
                                            id="cal_title"
                                            value={calendarForm.data.title}
                                            onChange={(e) => calendarForm.setData('title', e.target.value)}
                                            placeholder="Contoh: Hari Raya Idul Fitri / Stock Opname"
                                            required
                                        />
                                    </div>
                                    <div className="grid gap-1.5">
                                        <Label htmlFor="cal_reason" className="text-xs">Catatan Perubahan</Label>
                                        <Input
                                            id="cal_reason"
                                            value={calendarForm.data.change_reason}
                                            onChange={(e) => calendarForm.setData('change_reason', e.target.value)}
                                            placeholder="SKB 3 Menteri / Memo Internal HRD"
                                        />
                                    </div>
                                    <Button type="submit" disabled={calendarForm.processing} className="min-h-10">
                                        {calendarForm.processing ? 'Menyimpan...' : 'Simpan ke Kalender'}
                                    </Button>
                                </form>
                            </CardContent>
                        </Card>

                        <div className="flex flex-col gap-4 lg:col-span-7">
                            <Card>
                                <CardHeader className="p-4">
                                    <CardTitle className="text-base">Daftar Kalender Tahun {year}</CardTitle>
                                </CardHeader>
                                <CardContent className="p-0">
                                    <div className="divide-y border-t">
                                        {calendars.length === 0 ? (
                                            <p className="text-muted-foreground p-4 text-center text-xs">
                                                Belum ada entri kalender untuk tahun {year}.
                                            </p>
                                        ) : (
                                            calendars.map((c) => (
                                                <div key={c.id} className="flex items-center justify-between gap-2 p-3 text-xs sm:text-sm">
                                                    <div>
                                                        <p className="font-semibold">
                                                            <span className="font-mono">{c.calendar_date}</span> — {c.title}
                                                        </p>
                                                        <p className="text-muted-foreground text-xs">
                                                            {c.day_type_label} • {c.is_working_day ? 'Hari Kerja Khusus' : 'Hari Libur'}
                                                        </p>
                                                    </div>
                                                    <Button
                                                        type="button"
                                                        variant="ghost"
                                                        size="sm"
                                                        className="text-destructive"
                                                        onClick={() => router.delete(`/attendance/schedules/calendars/${c.id}`, { preserveScroll: true })}
                                                    >
                                                        <Trash2 className="size-4" />
                                                    </Button>
                                                </div>
                                            ))
                                        )}
                                    </div>
                                </CardContent>
                            </Card>

                            <Card>
                                <CardHeader className="p-4">
                                    <CardTitle className="flex items-center gap-2 text-base">
                                        <History className="size-4" />
                                        Riwayat Perubahan Kalender
                                    </CardTitle>
                                </CardHeader>
                                <CardContent className="p-0">
                                    <div className="max-h-60 divide-y overflow-y-auto border-t">
                                        {changeLogs.length === 0 ? (
                                            <p className="text-muted-foreground p-4 text-center text-xs">Belum ada riwayat perubahan.</p>
                                        ) : (
                                            changeLogs.map((log) => (
                                                <div key={log.id} className="p-3 text-xs">
                                                    <div className="flex items-center justify-between">
                                                        <Badge variant="outline">{log.action}</Badge>
                                                        <span className="text-muted-foreground font-mono">{log.created_at}</span>
                                                    </div>
                                                    <p className="mt-1 font-medium">
                                                        Tgl {log.calendar_date} oleh {log.actor_name}
                                                    </p>
                                                    {log.reason && <p className="text-muted-foreground">{log.reason}</p>}
                                                </div>
                                            ))
                                        )}
                                    </div>
                                </CardContent>
                            </Card>
                        </div>
                    </div>
                )}

                {activeTab === 'rotation' && (
                    <div className="grid grid-cols-1 gap-4 lg:grid-cols-12">
                        <div className="flex flex-col gap-4 lg:col-span-4">
                            <Card>
                                <CardHeader className="p-4">
                                    <CardTitle className="text-base">Generator Rotasi 2 Mingguan</CardTitle>
                                    <CardDescription className="text-xs">
                                        Rotasi seragam Shift 1 → Shift 2 → Shift 3 setiap 14 hari.
                                    </CardDescription>
                                </CardHeader>
                                <CardContent className="p-4 pt-0">
                                    <form onSubmit={handleGenerateRotation} className="flex flex-col gap-3">
                                        <div className="grid gap-1.5">
                                            <Label className="text-xs">Tanggal Mulai</Label>
                                            <Input
                                                type="date"
                                                value={rotationForm.data.start_date}
                                                onChange={(e) => rotationForm.setData('start_date', e.target.value)}
                                                required
                                            />
                                        </div>
                                        <div className="grid gap-1.5">
                                            <Label className="text-xs">Tanggal Selesai</Label>
                                            <Input
                                                type="date"
                                                value={rotationForm.data.end_date}
                                                onChange={(e) => rotationForm.setData('end_date', e.target.value)}
                                                required
                                            />
                                        </div>
                                        <div className="grid gap-1.5">
                                            <Label className="text-xs">Shift Awal Blok 1</Label>
                                            <select
                                                value={rotationForm.data.initial_shift_code}
                                                onChange={(e) => rotationForm.setData('initial_shift_code', e.target.value)}
                                                className="border-input bg-background flex h-9 w-full rounded-md border px-3 py-1 text-sm"
                                            >
                                                <option value="SHIFT_1">Shift 1 (07:30 - 15:30)</option>
                                                <option value="SHIFT_2">Shift 2 (15:30 - 23:30)</option>
                                                <option value="SHIFT_3">Shift 3 (23:30 - 07:30)</option>
                                            </select>
                                        </div>
                                        <div className="flex items-center space-x-2 text-xs">
                                            <Checkbox
                                                id="respect_cal"
                                                checked={rotationForm.data.respect_calendar}
                                                onCheckedChange={(chk) => rotationForm.setData('respect_calendar', Boolean(chk))}
                                            />
                                            <Label htmlFor="respect_cal">Sinkronkan dengan Kalender Tahunan</Label>
                                        </div>
                                        <Button type="submit" disabled={rotationForm.processing} className="min-h-10">
                                            {rotationForm.processing ? 'Membuat Jadwal...' : 'Generate Jadwal Shift'}
                                        </Button>
                                    </form>
                                </CardContent>
                            </Card>

                            <Card>
                                <CardHeader className="p-4">
                                    <CardTitle className="text-base">Pengecualian / Tukar Hari Kerja</CardTitle>
                                </CardHeader>
                                <CardContent className="p-4 pt-0">
                                    <form onSubmit={handleOverrideSubmit} className="flex flex-col gap-3">
                                        <div className="grid gap-1.5">
                                            <Label className="text-xs">Karyawan</Label>
                                            <select
                                                value={overrideForm.data.employee_id}
                                                onChange={(e) => overrideForm.setData('employee_id', e.target.value)}
                                                className="border-input bg-background flex h-9 w-full rounded-md border px-3 py-1 text-sm"
                                            >
                                                {employees.map((emp) => (
                                                    <option key={emp.id} value={emp.id}>
                                                        {emp.employee_code} — {emp.full_name}
                                                    </option>
                                                ))}
                                            </select>
                                        </div>
                                        <div className="grid gap-1.5">
                                            <Label className="text-xs">Tanggal</Label>
                                            <Input
                                                type="date"
                                                value={overrideForm.data.schedule_date}
                                                onChange={(e) => overrideForm.setData('schedule_date', e.target.value)}
                                                required
                                            />
                                        </div>
                                        <div className="grid gap-1.5">
                                            <Label className="text-xs">Pola Kerja Pengganti</Label>
                                            <select
                                                value={overrideForm.data.work_pattern_id}
                                                onChange={(e) => overrideForm.setData('work_pattern_id', e.target.value)}
                                                className="border-input bg-background flex h-9 w-full rounded-md border px-3 py-1 text-sm"
                                            >
                                                {workPatterns.map((wp) => (
                                                    <option key={wp.id} value={wp.id}>
                                                        {wp.code} — {wp.name}
                                                    </option>
                                                ))}
                                            </select>
                                        </div>
                                        <Button type="submit" variant="outline" disabled={overrideForm.processing} className="min-h-10">
                                            Simpan Pengecualian
                                        </Button>
                                    </form>
                                </CardContent>
                            </Card>
                        </div>

                        <Card className="lg:col-span-8">
                            <CardHeader className="p-4">
                                <CardTitle className="text-base">Jadwal Shift Terdaftar ({startDate} s/d {endDate})</CardTitle>
                            </CardHeader>
                            <CardContent className="p-0">
                                <div className="overflow-x-auto border-t">
                                    <table className="w-full text-left text-xs sm:text-sm">
                                        <thead className="bg-muted/50 border-b text-[11px] uppercase">
                                            <tr>
                                                <th className="px-3 py-2.5">Tanggal</th>
                                                <th className="px-3 py-2.5">Karyawan</th>
                                                <th className="px-3 py-2.5">Shift / Pola Kerja</th>
                                                <th className="px-3 py-2.5">Sumber</th>
                                            </tr>
                                        </thead>
                                        <tbody className="divide-y">
                                            {schedules.length === 0 ? (
                                                <tr>
                                                    <td colSpan={4} className="text-muted-foreground px-4 py-6 text-center">
                                                        Belum ada jadwal shift tergenerate pada rentang tanggal ini.
                                                    </td>
                                                </tr>
                                            ) : (
                                                schedules.map((s) => (
                                                    <tr key={s.id} className="hover:bg-muted/20">
                                                        <td className="px-3 py-2 font-mono">{s.schedule_date}</td>
                                                        <td className="px-3 py-2">
                                                            <div className="font-medium">{s.employee_name}</div>
                                                            <div className="text-muted-foreground font-mono text-[11px]">{s.employee_code}</div>
                                                        </td>
                                                        <td className="px-3 py-2">
                                                            <Badge variant={s.is_off_day ? 'secondary' : 'outline'}>
                                                                {s.is_off_day ? 'LIBUR / OFF' : s.work_pattern_code}
                                                            </Badge>
                                                            {s.notes && <p className="text-muted-foreground mt-0.5 text-[11px]">{s.notes}</p>}
                                                        </td>
                                                        <td className="px-3 py-2 font-mono text-[11px]">{s.source}</td>
                                                    </tr>
                                                ))
                                            )}
                                        </tbody>
                                    </table>
                                </div>
                            </CardContent>
                        </Card>
                    </div>
                )}
            </div>
        </AppLayout>
    );
}
