import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/app-layout';
import {
    type BreadcrumbItem,
    type EmployeeLeaveBalanceRow,
    type LeaveBalanceProps,
    type LeavePermitTypeValue,
    type LeaveRequestItem,
    type LeaveRequestStatusValue,
    type SharedData,
} from '@/types';
import { Head, router, useForm, usePage } from '@inertiajs/react';
import {
    AlertCircle,
    CalendarPlus,
    CheckCircle2,
    ChevronDown,
    ChevronUp,
    Eye,
    FileCheck,
    Info,
    Paperclip,
    Pencil,
    Printer,
    RotateCcw,
    Sparkles,
    Users,
    XCircle,
} from 'lucide-react';
import { type FormEvent, useState } from 'react';

const LEAVE_PERMIT_NOTES: Array<{ id: number; idText: string; enText: string }> = [
    {
        id: 1,
        idText: 'Jumlah hari berdasarkan pada hari kerja yang sebenarnya.',
        enText: 'Total of the days is base on the actual working days.',
    },
    {
        id: 2,
        idText: 'Untuk ijin khusus harap perhatikan peraturan perusahaan dan harus sudah diajukan 1 (satu) hari sebelumnya',
        enText: 'For Special Permission, please refer to company regulation and must be submitted 1 (one) day before',
    },
    {
        id: 3,
        idText: 'Untuk keterlambatan atau pulang awal dapat mengambil cuti tahunan selama 0,5 (setengah) hari',
        enText: 'For late-coming or early leaving could be taken by half day annual leave',
    },
    {
        id: 4,
        idText: 'Pengajuan cuti tahunan harus sudah diajukan tidak kurang dari 5 (lima) hari sebelumnya dan akan disesuaikan dengan kebutuhan perusahaan.',
        enText: 'Proposal for taking annual leave must be submitted minimum 5 (five) days before and it will be adjusted according to office business',
    },
    {
        id: 5,
        idText: 'Karyawan harus terlebih dahulu mendapatkan copy persetujuan aplikasi dari HRD',
        enText: 'The employee must get the copy of application approval first from HRD',
    },
];

function LeavePermitNotesBlock({ collapsibleOnMobile = false }: { collapsibleOnMobile?: boolean }) {
    const [isOpenMobile, setIsOpenMobile] = useState<boolean>(!collapsibleOnMobile);

    return (
        <div className="bg-muted/30 rounded-lg border p-3 text-xs sm:p-3.5">
            {collapsibleOnMobile && (
                <button
                    type="button"
                    onClick={() => setIsOpenMobile((prev) => !prev)}
                    className="flex w-full items-center justify-between text-left font-semibold sm:hidden"
                >
                    <span className="inline-flex items-center gap-1.5">
                        <Info className="text-primary size-3.5 shrink-0" />
                        <span>Catatan :</span>
                        <em className="text-muted-foreground font-normal">Note :</em>
                    </span>
                    {isOpenMobile ? <ChevronUp className="size-4" /> : <ChevronDown className="size-4" />}
                </button>
            )}

            <div
                className={`${
                    collapsibleOnMobile && !isOpenMobile ? 'hidden sm:grid' : 'grid'
                } ${collapsibleOnMobile && isOpenMobile ? 'mt-2 sm:mt-0' : ''} grid-cols-1 gap-2 sm:grid-cols-[110px_1fr] sm:gap-3`}
            >
                <div className={`${collapsibleOnMobile ? 'hidden sm:block' : 'block'} font-semibold leading-snug`}>
                    <div>Catatan :</div>
                    <div className="text-muted-foreground font-normal italic">Note :</div>
                </div>

                <ol className="list-decimal space-y-1.5 pl-4 leading-relaxed">
                    {LEAVE_PERMIT_NOTES.map((note) => (
                        <li key={note.id} className="pl-0.5">
                            <p className="text-foreground font-medium">{note.idText}</p>
                            <p className="text-muted-foreground italic">{note.enText}</p>
                        </li>
                    ))}
                </ol>
            </div>
        </div>
    );
}

const breadcrumbs: BreadcrumbItem[] = [
    {
        title: 'Dashboard',
        href: '/dashboard',
    },
    {
        title: 'Leave & Permit Application',
        href: '/attendance/leave-requests',
    },
];

const APPLICATION_TYPES: Array<{
    value: LeavePermitTypeValue;
    label: string;
    sublabel: string;
    usesTime: boolean;
}> = [
    { value: 'SICK', label: '1. Sick', sublabel: 'Sakit (Surat Dokter)', usesTime: false },
    { value: 'SPECIAL_PERMISSION', label: '2. Special Permission', sublabel: 'Cuti / Izin Khusus', usesTime: false },
    { value: 'ANNUAL_LEAVE', label: '3. Annual Leave', sublabel: 'Cuti Tahunan / Berbayar', usesTime: false },
    { value: 'LATE_COMING', label: '4. Late Coming', sublabel: 'Datang Terlambat', usesTime: true },
    { value: 'EARLY_LEAVING', label: '5. Early Leaving', sublabel: 'Pulang Awal', usesTime: true },
    { value: 'NO_ABSENT_RECORD', label: '6. No Absent Record', sublabel: 'Lupa Absen', usesTime: true },
    { value: 'OVERTIME', label: '7. Overtime', sublabel: 'Permintaan Lembur', usesTime: true },
    { value: 'TIMESTAMP_CORRECTION', label: '8. Time Correction', sublabel: 'Koreksi Cap Waktu', usesTime: false },
    { value: 'SHIFT_CHANGE', label: '9. Shift Change', sublabel: 'Perubahan / Tukar Shift', usesTime: false },
    { value: 'ABSENCE_PERMIT', label: '10. Absence Permit', sublabel: 'Izin Tidak Hadir', usesTime: false },
    { value: 'HOLIDAY_WORK', label: '11. Holiday Work', sublabel: 'Kerja di Hari Libur', usesTime: true },
    { value: 'COMPENSATORY_LEAVE', label: '12. Compensatory', sublabel: 'Cuti Kompensasi (Day-Off)', usesTime: false },
];

type LeaveFormState = {
    leave_type_id: string;
    application_type: LeavePermitTypeValue;
    start_date: string;
    end_date: string;
    start_time: string;
    end_time: string;
    use_half_day: boolean;
    leave_duration_unit: 'FULL_DAY' | 'HALF_DAY' | 'HOURLY';
    requested_hours: string;
    overtime_mode: 'PRE_APPLICATION' | 'POST_APPLICATION';
    correction_punch_type: 'CLOCK_IN' | 'CLOCK_OUT' | 'BREAK_START' | 'BREAK_END';
    original_timestamp: string;
    corrected_timestamp: string;
    original_work_pattern_id: string;
    requested_work_pattern_id: string;
    target_employee_id: string;
    is_special_event_day: boolean;
    reason: string;
    attachment: File | null;
};

type ApprovalReviewFormState = {
    level: number;
    previous_leave_balance: string;
    current_leave_taken: string;
    remaining_leave_balance: string;
    is_rejected: boolean;
    rejection_reason: string;
    return_reason: string;
    hrd_other_notes: string;
};

type AdjustBalanceFormState = {
    total_quota: string;
    used_quota: string;
    adjustment_reason: string;
};

type BulkInitBalanceFormState = {
    default_quota: string;
    overwrite_existing: boolean;
    adjustment_reason: string;
};

function getLeaveStatusBadgeClass(status: LeaveRequestStatusValue): string {
    switch (status) {
        case 'APPROVED':
        case 'APPROVED_HRD':
            return 'border-emerald-500/30 bg-emerald-500/10 text-emerald-700 dark:text-emerald-400';
        case 'APPROVED_L1':
        case 'APPROVED_L2':
            return 'border-sky-500/30 bg-sky-500/10 text-sky-700 dark:text-sky-400';
        case 'PENDING':
        case 'RETURNED':
            return 'border-amber-500/30 bg-amber-500/10 text-amber-700 dark:text-amber-400';
        case 'REJECTED':
            return 'border-rose-500/30 bg-rose-500/10 text-rose-700 dark:text-rose-400';
        case 'DRAFT':
        case 'CANCELLED':
            return 'border-slate-500/30 bg-slate-500/10 text-slate-700 dark:text-slate-400';
    }
}

function formatDateRange(startDate: string | null, endDate: string | null): string {
    if (!startDate) {
        return '-';
    }

    if (!endDate || startDate === endDate) {
        return startDate;
    }

    return `${startDate} → ${endDate}`;
}

export default function LeaveIndex({
    currentYear,
    hasEmployeeProfile,
    employeeProfile = null,
    canApprove = false,
    isHrd = false,
    initialTab = 'requests',
    leaveBalances,
    employeeLeaveBalances = [],
    leaveTypes,
    workPatterns = [],
    colleagueOptions = [],
    leaveRequests,
}: LeaveBalanceProps) {
    const page = usePage<SharedData>();
    const flash = page.props.flash;
    const todayDate = new Date().toISOString().slice(0, 10);

    const [activeTab, setActiveTab] = useState<'requests' | 'balances'>(
        isHrd && initialTab === 'balances' ? 'balances' : 'requests',
    );
    const [isDialogOpen, setIsDialogOpen] = useState<boolean>(false);
    const [selectedRequest, setSelectedRequest] = useState<LeaveRequestItem | null>(null);
    const [editingBalanceRow, setEditingBalanceRow] = useState<EmployeeLeaveBalanceRow | null>(null);
    const [isBulkModalOpen, setIsBulkModalOpen] = useState<boolean>(false);
    const [resubmitReason, setResubmitReason] = useState<string>('');

    const findMatchingLeaveTypeId = (appType: LeavePermitTypeValue): string => {
        const preferredCode = appType === 'ANNUAL_LEAVE' ? 'ANNUAL' : appType;
        const matched = leaveTypes.find(
            (t) => t.code.toUpperCase() === preferredCode || t.code.toUpperCase() === appType,
        );
        return matched ? String(matched.id) : leaveTypes[0] ? String(leaveTypes[0].id) : '';
    };

    const form = useForm<LeaveFormState>({
        leave_type_id: findMatchingLeaveTypeId('ANNUAL_LEAVE'),
        application_type: 'ANNUAL_LEAVE',
        start_date: todayDate,
        end_date: todayDate,
        start_time: '',
        end_time: '',
        use_half_day: false,
        leave_duration_unit: 'FULL_DAY',
        requested_hours: '2',
        overtime_mode: 'PRE_APPLICATION',
        correction_punch_type: 'CLOCK_IN',
        original_timestamp: `${todayDate}T07:30`,
        corrected_timestamp: `${todayDate}T07:25`,
        original_work_pattern_id: workPatterns[0] ? String(workPatterns[0].id) : '',
        requested_work_pattern_id: workPatterns[1] ? String(workPatterns[1].id) : workPatterns[0] ? String(workPatterns[0].id) : '',
        target_employee_id: '',
        is_special_event_day: false,
        reason: '',
        attachment: null,
    });

    const reviewForm = useForm<ApprovalReviewFormState>({
        level: 1,
        previous_leave_balance: '12',
        current_leave_taken: '1',
        remaining_leave_balance: '11',
        is_rejected: false,
        rejection_reason: '',
        return_reason: '',
        hrd_other_notes: '',
    });

    const adjustBalanceForm = useForm<AdjustBalanceFormState>({
        total_quota: '12',
        used_quota: '0',
        adjustment_reason: '',
    });

    const bulkBalanceForm = useForm<BulkInitBalanceFormState>({
        default_quota: '12',
        overwrite_existing: false,
        adjustment_reason: `Inisialisasi saldo awal cuti tahunan periode ${currentYear}`,
    });

    const formErrors = form.errors as Record<string, string | undefined>;
    const reviewErrors = reviewForm.errors as Record<string, string | undefined>;
    const adjustErrors = adjustBalanceForm.errors as Record<string, string | undefined>;
    const bulkErrors = bulkBalanceForm.errors as Record<string, string | undefined>;

    const annualBalanceRecord =
        leaveBalances.find((b) =>
            ['ANNUAL', 'ANNUAL_LEAVE'].includes((b.leave_type?.code ?? '').toUpperCase()),
        ) ??
        leaveBalances[0] ??
        null;

    const selectedLeaveType = leaveTypes.find((type) => String(type.id) === form.data.leave_type_id) ?? null;
    const selectedPermitMeta = APPLICATION_TYPES.find((item) => item.value === form.data.application_type);

    const aggregateTotals = leaveBalances.reduce(
        (acc, item) => ({
            total: acc.total + item.total_quota,
            used: acc.used + item.used_quota,
            pending: acc.pending + item.pending_quota,
            remaining: acc.remaining + item.remaining_quota,
        }),
        { total: 0, used: 0, pending: 0, remaining: 0 },
    );

    const handleSubmit = (event: FormEvent<HTMLFormElement>): void => {
        event.preventDefault();

        const supportsHalfDay = ['LATE_COMING', 'EARLY_LEAVING', 'ANNUAL_LEAVE'].includes(
            form.data.application_type,
        );

        form.transform((data) => {
            const payload: Record<string, unknown> = {
                ...data,
                original_work_pattern_id: data.original_work_pattern_id ? Number(data.original_work_pattern_id) : null,
                requested_work_pattern_id: data.requested_work_pattern_id ? Number(data.requested_work_pattern_id) : null,
                target_employee_id: data.target_employee_id ? Number(data.target_employee_id) : null,
                requested_hours: data.leave_duration_unit === 'HOURLY' ? Number(data.requested_hours || 1) : null,
            };

            if (data.application_type === 'ANNUAL_LEAVE' && data.leave_duration_unit === 'HOURLY') {
                payload.total_days = Number((Number(data.requested_hours || 1) / 8).toFixed(2));
            } else if (
                (supportsHalfDay && data.use_half_day && data.start_date === data.end_date) ||
                (data.application_type === 'ANNUAL_LEAVE' && data.leave_duration_unit === 'HALF_DAY')
            ) {
                payload.total_days = 0.5;
                payload.leave_duration_unit = 'HALF_DAY';
            }

            return payload;
        });

        form.post('/attendance/leave-requests', {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => {
                setIsDialogOpen(false);
                form.reset('start_time', 'end_time', 'use_half_day', 'reason', 'attachment');
            },
        });
    };

    const openReviewModal = (reqItem: LeaveRequestItem): void => {
        setSelectedRequest(reqItem);
        setResubmitReason(reqItem.reason);
        const liveEmpRow = employeeLeaveBalances.find((row) => row.employee_id === reqItem.employee_id);
        const liveAvailableBeforeRequest = liveEmpRow
            ? Math.max(0, liveEmpRow.total_quota - liveEmpRow.used_quota)
            : (annualBalanceRecord?.remaining_quota ?? aggregateTotals.remaining);

        const prevBal = reqItem.previous_leave_balance ?? liveAvailableBeforeRequest;
        const currTaken = reqItem.current_leave_taken ?? reqItem.total_days;
        const remBal = reqItem.remaining_leave_balance ?? Math.max(0, prevBal - currTaken);

        const nextSuggestedLevel =
            reqItem.status === 'PENDING' ? 1 : reqItem.status === 'APPROVED_L1' ? 2 : 3;

        reviewForm.setData({
            level: isHrd && reqItem.status === 'APPROVED_L2' ? 3 : nextSuggestedLevel,
            previous_leave_balance: String(prevBal),
            current_leave_taken: String(currTaken),
            remaining_leave_balance: String(remBal),
            is_rejected: Boolean(reqItem.is_rejected),
            rejection_reason: reqItem.rejection_reason ?? '',
            return_reason: reqItem.return_reason ?? '',
            hrd_other_notes: reqItem.hrd_other_notes ?? '',
        });
        reviewForm.clearErrors();
    };

    const openAdjustBalanceModal = (row: EmployeeLeaveBalanceRow): void => {
        setEditingBalanceRow(row);
        adjustBalanceForm.setData({
            total_quota: String(row.has_balance_record ? row.total_quota : 12),
            used_quota: String(row.used_quota ?? 0),
            adjustment_reason: row.has_balance_record
                ? ''
                : `Input saldo awal cuti tahunan periode ${currentYear}`,
        });
        adjustBalanceForm.clearErrors();
    };

    const handleAdjustBalanceSubmit = (event: FormEvent<HTMLFormElement>): void => {
        event.preventDefault();
        if (!editingBalanceRow) {
            return;
        }

        adjustBalanceForm.transform((data) => ({
            total_quota: Number(data.total_quota || 0),
            used_quota: Number(data.used_quota || 0),
            adjustment_reason: data.adjustment_reason,
        }));

        adjustBalanceForm.put(`/attendance/leave-balances/${editingBalanceRow.employee_id}`, {
            preserveScroll: true,
            onSuccess: () => setEditingBalanceRow(null),
        });
    };

    const handleBulkInitSubmit = (event: FormEvent<HTMLFormElement>): void => {
        event.preventDefault();

        bulkBalanceForm.transform((data) => ({
            default_quota: Number(data.default_quota || 12),
            overwrite_existing: data.overwrite_existing,
            adjustment_reason: data.adjustment_reason,
        }));

        bulkBalanceForm.post('/attendance/leave-balances/bulk-initialize', {
            preserveScroll: true,
            onSuccess: () => setIsBulkModalOpen(false),
        });
    };

    const submitApprovalLevel = (level: number): void => {
        if (!selectedRequest) {
            return;
        }

        reviewForm.transform((data) => ({
            ...data,
            level,
            previous_leave_balance: Number(data.previous_leave_balance || 0),
            current_leave_taken: Number(data.current_leave_taken || 0),
            remaining_leave_balance: Number(data.remaining_leave_balance || 0),
        }));

        reviewForm.post(`/attendance/leave-requests/${selectedRequest.id}/approve`, {
            preserveScroll: true,
            onSuccess: () => setSelectedRequest(null),
        });
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Leave & Permit Application" />

            <div className="flex flex-1 flex-col gap-4 overflow-x-hidden p-3.5 sm:gap-6 sm:p-6">
                <div className="flex flex-col justify-between gap-3 sm:flex-row sm:items-center">
                    <div>
                        <h1 className="text-lg font-semibold tracking-tight sm:text-2xl">
                            Leave &amp; Permit Application ({currentYear})
                        </h1>
                        <p className="text-muted-foreground text-xs sm:text-sm">
                            Official leave &amp; permit submission, HRD leave calculation, 3-level approval workflow, and printable PDF form.
                        </p>
                    </div>

                    {hasEmployeeProfile && (
                        <Dialog open={isDialogOpen} onOpenChange={setIsDialogOpen}>
                            <DialogTrigger asChild>
                                <Button type="button" size="lg" className="min-h-11 w-full sm:w-auto">
                                    <CalendarPlus className="size-4" />
                                    New Leave / Permit Application
                                </Button>
                            </DialogTrigger>

                            <DialogContent className="max-h-[88vh] w-[95vw] max-w-full overflow-y-auto p-3.5 sm:max-w-2xl sm:p-6">
                                <form onSubmit={handleSubmit} className="flex flex-col gap-3.5 sm:gap-4">
                                    <DialogHeader className="sticky top-0 z-10 border-b bg-white pb-2.5 dark:bg-slate-950">
                                        <DialogTitle className="text-base sm:text-lg">
                                            LEAVE &amp; PERMIT APPLICATION
                                        </DialogTitle>
                                        <DialogDescription className="text-xs sm:text-sm">
                                            Formulir Permohonan Cuti &amp; Izin Karyawan. Identitas pemohon terisi otomatis.
                                        </DialogDescription>
                                    </DialogHeader>

                                    {formErrors.leave && (
                                        <Alert variant="destructive">
                                            <AlertCircle className="size-4" />
                                            <AlertTitle>Cannot Submit Application</AlertTitle>
                                            <AlertDescription>{formErrors.leave}</AlertDescription>
                                        </Alert>
                                    )}

                                    {/* Read-Only Applicant Identity Header */}
                                    <div className="bg-muted/40 grid grid-cols-1 gap-2 rounded-lg border p-2.5 text-xs sm:grid-cols-2 sm:gap-4 sm:text-sm">
                                        <div className="flex items-center justify-between sm:block">
                                            <p className="text-muted-foreground">Date / Tanggal</p>
                                            <p className="font-mono font-semibold sm:mt-0.5">{todayDate}</p>
                                        </div>
                                        <div className="flex items-center justify-between sm:block">
                                            <p className="text-muted-foreground">Name / Nama</p>
                                            <p className="truncate font-semibold sm:mt-0.5">
                                                {employeeProfile?.full_name ?? page.props.auth.user.name}
                                            </p>
                                        </div>
                                        <div className="flex items-center justify-between sm:block">
                                            <p className="text-muted-foreground">Employee No / NIK</p>
                                            <p className="font-mono font-semibold sm:mt-0.5">
                                                {employeeProfile?.employee_code ?? '-'}
                                            </p>
                                        </div>
                                        <div className="flex items-center justify-between sm:block">
                                            <p className="text-muted-foreground">Join Date / Tgl Masuk</p>
                                            <p className="font-mono font-semibold sm:mt-0.5">
                                                {employeeProfile?.join_date ?? '-'}
                                            </p>
                                        </div>
                                        <div className="flex items-center justify-between border-t pt-2 sm:col-span-2">
                                            <p className="text-muted-foreground">
                                                Previous Leave Balance (Sisa Cuti Tahunan Tersedia)
                                            </p>
                                            <p className="font-mono font-bold text-emerald-600 dark:text-emerald-400">
                                                {annualBalanceRecord?.remaining_quota ?? aggregateTotals.remaining} hari{' '}
                                                <span className="text-muted-foreground font-normal">
                                                    (Jatah Awal: {annualBalanceRecord?.total_quota ?? aggregateTotals.total} hari)
                                                </span>
                                            </p>
                                        </div>
                                    </div>

                                    {/* 6 Application Types Checkboxes / Radio Cards */}
                                    <div className="grid gap-1.5">
                                        <Label className="text-xs sm:text-sm">
                                            Application Type / Jenis Permohonan
                                        </Label>
                                        <div className="grid grid-cols-2 gap-2 sm:grid-cols-3">
                                            {APPLICATION_TYPES.map((item) => {
                                                const isChecked = form.data.application_type === item.value;
                                                return (
                                                    <label
                                                        key={item.value}
                                                        className={`flex cursor-pointer items-start gap-2 rounded-lg border px-2.5 py-2 text-xs transition-colors sm:text-sm ${
                                                            isChecked
                                                                ? 'border-primary bg-primary/5 ring-primary/30 ring-1'
                                                                : 'hover:bg-muted/40'
                                                        }`}
                                                    >
                                                        <input
                                                            type="radio"
                                                            name="application_type"
                                                            value={item.value}
                                                            checked={isChecked}
                                                            onChange={() => {
                                                                form.setData((prev) => ({
                                                                    ...prev,
                                                                    application_type: item.value,
                                                                    leave_type_id: findMatchingLeaveTypeId(item.value),
                                                                }));
                                                            }}
                                                            className="mt-0.5 shrink-0"
                                                        />
                                                        <div className="min-w-0">
                                                            <p className="truncate font-medium leading-tight">{item.label}</p>
                                                            <p className="text-muted-foreground mt-0.5 truncate text-[11px] sm:text-xs">
                                                                {item.sublabel}
                                                            </p>
                                                        </div>
                                                    </label>
                                                );
                                            })}
                                        </div>
                                    </div>

                                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                        <div className="grid gap-1.5">
                                            <Label htmlFor="start_date" className="text-xs sm:text-sm">
                                                Start Date / Tanggal Mulai
                                            </Label>
                                            <Input
                                                id="start_date"
                                                type="date"
                                                className="w-full max-w-full text-sm sm:text-base"
                                                value={form.data.start_date}
                                                onChange={(e) => form.setData('start_date', e.target.value)}
                                                required
                                            />
                                            {formErrors.start_date && (
                                                <p className="text-destructive text-xs">{formErrors.start_date}</p>
                                            )}
                                        </div>

                                        <div className="grid gap-1.5">
                                            <Label htmlFor="end_date" className="text-xs sm:text-sm">
                                                End Date / Tanggal Selesai
                                            </Label>
                                            <Input
                                                id="end_date"
                                                type="date"
                                                className="w-full max-w-full text-sm sm:text-base"
                                                min={form.data.start_date || undefined}
                                                value={form.data.end_date}
                                                onChange={(e) => form.setData('end_date', e.target.value)}
                                                required
                                            />
                                            {formErrors.end_date && (
                                                <p className="text-destructive text-xs">{formErrors.end_date}</p>
                                            )}
                                        </div>
                                    </div>

                                    {selectedPermitMeta?.usesTime && (
                                        <div className="grid grid-cols-2 gap-2.5 sm:gap-4">
                                            <div className="grid gap-1.5">
                                                <Label htmlFor="start_time" className="text-xs sm:text-sm">
                                                    Start Time / Jam Mulai
                                                </Label>
                                                <Input
                                                    id="start_time"
                                                    type="time"
                                                    className="w-full max-w-full text-sm sm:text-base"
                                                    value={form.data.start_time}
                                                    onChange={(e) => form.setData('start_time', e.target.value)}
                                                />
                                            </div>
                                            <div className="grid gap-1.5">
                                                <Label htmlFor="end_time" className="text-xs sm:text-sm">
                                                    End Time / Jam Selesai
                                                </Label>
                                                <Input
                                                    id="end_time"
                                                    type="time"
                                                    className="w-full max-w-full text-sm sm:text-base"
                                                    value={form.data.end_time}
                                                    onChange={(e) => form.setData('end_time', e.target.value)}
                                                />
                                            </div>
                                        </div>
                                    )}

                                    {form.data.application_type === 'ANNUAL_LEAVE' && (
                                        <div className="bg-muted/30 grid grid-cols-1 gap-2.5 rounded-lg border p-2.5 text-xs sm:grid-cols-2">
                                            <div className="grid gap-1">
                                                <Label className="text-xs">Mode Durasi Cuti Tahunan</Label>
                                                <select
                                                    value={form.data.leave_duration_unit}
                                                    onChange={(e) => {
                                                        const unit = e.target.value as 'FULL_DAY' | 'HALF_DAY' | 'HOURLY';
                                                        form.setData((s) => ({
                                                            ...s,
                                                            leave_duration_unit: unit,
                                                            use_half_day: unit === 'HALF_DAY',
                                                        }));
                                                    }}
                                                    className="border-input bg-background flex h-9 w-full rounded-md border px-2.5 text-xs sm:text-sm"
                                                >
                                                    <option value="FULL_DAY">Penuh (1+ Hari)</option>
                                                    <option value="HALF_DAY">Setengah Hari (0,5 Hari)</option>
                                                    <option value="HOURLY">Per Jam (Hourly)</option>
                                                </select>
                                            </div>
                                            {form.data.leave_duration_unit === 'HOURLY' && (
                                                <div className="grid gap-1">
                                                    <Label className="text-xs">Jumlah Jam (8 jam = 1 hari)</Label>
                                                    <Input
                                                        type="number"
                                                        step="0.5"
                                                        min="0.5"
                                                        max="8"
                                                        value={form.data.requested_hours}
                                                        onChange={(e) => form.setData('requested_hours', e.target.value)}
                                                    />
                                                </div>
                                            )}
                                        </div>
                                    )}

                                    {form.data.application_type === 'OVERTIME' && (
                                        <div className="grid gap-1.5 rounded-lg border border-indigo-500/30 bg-indigo-500/[0.04] p-2.5 text-xs">
                                            <Label className="text-xs font-semibold">Mode Pengajuan Lembur</Label>
                                            <select
                                                value={form.data.overtime_mode}
                                                onChange={(e) =>
                                                    form.setData('overtime_mode', e.target.value as 'PRE_APPLICATION' | 'POST_APPLICATION')
                                                }
                                                className="border-input bg-background flex h-9 w-full rounded-md border px-2.5 text-xs sm:text-sm"
                                            >
                                                <option value="PRE_APPLICATION">Pra-Aplikasi (Diajukan Sebelum Kerja Lembur)</option>
                                                <option value="POST_APPLICATION">Pasca-Aplikasi (Diajukan Setelah Kerja Lembur)</option>
                                            </select>
                                        </div>
                                    )}

                                    {form.data.application_type === 'TIMESTAMP_CORRECTION' && (
                                        <div className="grid grid-cols-1 gap-2.5 rounded-lg border border-amber-500/30 bg-amber-500/[0.04] p-2.5 text-xs sm:grid-cols-3">
                                            <div className="grid gap-1">
                                                <Label className="text-xs">Jenis Stempel</Label>
                                                <select
                                                    value={form.data.correction_punch_type}
                                                    onChange={(e) =>
                                                        form.setData(
                                                            'correction_punch_type',
                                                            e.target.value as 'CLOCK_IN' | 'CLOCK_OUT' | 'BREAK_START' | 'BREAK_END',
                                                        )
                                                    }
                                                    className="border-input bg-background flex h-9 w-full rounded-md border px-2 text-xs"
                                                >
                                                    <option value="CLOCK_IN">Masuk (Clock In)</option>
                                                    <option value="CLOCK_OUT">Keluar (Clock Out)</option>
                                                    <option value="BREAK_START">Mulai Istirahat</option>
                                                    <option value="BREAK_END">Selesai Istirahat</option>
                                                </select>
                                            </div>
                                            <div className="grid gap-1">
                                                <Label className="text-xs">Waktu Sebelum Koreksi</Label>
                                                <Input
                                                    type="datetime-local"
                                                    value={form.data.original_timestamp}
                                                    onChange={(e) => form.setData('original_timestamp', e.target.value)}
                                                />
                                            </div>
                                            <div className="grid gap-1">
                                                <Label className="text-xs">Waktu Sesudah Koreksi</Label>
                                                <Input
                                                    type="datetime-local"
                                                    value={form.data.corrected_timestamp}
                                                    onChange={(e) => form.setData('corrected_timestamp', e.target.value)}
                                                />
                                            </div>
                                        </div>
                                    )}

                                    {form.data.application_type === 'SHIFT_CHANGE' && (
                                        <div className="grid grid-cols-1 gap-2.5 rounded-lg border border-sky-500/30 bg-sky-500/[0.04] p-2.5 text-xs sm:grid-cols-2">
                                            <div className="grid gap-1">
                                                <Label className="text-xs">Jadwal Shift Semula</Label>
                                                <select
                                                    value={form.data.original_work_pattern_id}
                                                    onChange={(e) => form.setData('original_work_pattern_id', e.target.value)}
                                                    className="border-input bg-background flex h-9 w-full rounded-md border px-2 text-xs"
                                                >
                                                    {workPatterns.map((wp) => (
                                                        <option key={wp.id} value={wp.id}>
                                                            {wp.code} — {wp.name}
                                                        </option>
                                                    ))}
                                                </select>
                                            </div>
                                            <div className="grid gap-1">
                                                <Label className="text-xs">Jadwal Shift Baru / Tujuan</Label>
                                                <select
                                                    value={form.data.requested_work_pattern_id}
                                                    onChange={(e) => form.setData('requested_work_pattern_id', e.target.value)}
                                                    className="border-input bg-background flex h-9 w-full rounded-md border px-2 text-xs"
                                                >
                                                    {workPatterns.map((wp) => (
                                                        <option key={wp.id} value={wp.id}>
                                                            {wp.code} — {wp.name}
                                                        </option>
                                                    ))}
                                                </select>
                                            </div>
                                            <div className="grid gap-1">
                                                <Label className="text-xs">Tukar Dengan Rekan (Opsional)</Label>
                                                <select
                                                    value={form.data.target_employee_id}
                                                    onChange={(e) => form.setData('target_employee_id', e.target.value)}
                                                    className="border-input bg-background flex h-9 w-full rounded-md border px-2 text-xs"
                                                >
                                                    <option value="">-- Perubahan Shift Pribadi --</option>
                                                    {colleagueOptions.map((c) => (
                                                        <option key={c.id} value={c.id}>
                                                            {c.employee_code} — {c.full_name}
                                                        </option>
                                                    ))}
                                                </select>
                                            </div>
                                            <div className="flex items-center space-x-2 pt-4">
                                                <Checkbox
                                                    id="special_event_day"
                                                    checked={form.data.is_special_event_day}
                                                    onCheckedChange={(chk) => form.setData('is_special_event_day', Boolean(chk))}
                                                />
                                                <Label htmlFor="special_event_day" className="text-xs">
                                                    Hari Kerja Acara Khusus (Event)
                                                </Label>
                                            </div>
                                        </div>
                                    )}

                                    {['LATE_COMING', 'EARLY_LEAVING'].includes(
                                        form.data.application_type,
                                    ) &&
                                        form.data.start_date === form.data.end_date && (
                                            <div className="bg-muted/30 flex items-start space-x-2.5 rounded-lg border p-2.5 text-xs">
                                                <Checkbox
                                                    id="use_half_day_chk"
                                                    checked={form.data.use_half_day}
                                                    onCheckedChange={(checked) =>
                                                        form.setData('use_half_day', Boolean(checked))
                                                    }
                                                />
                                                <Label
                                                    htmlFor="use_half_day_chk"
                                                    className="cursor-pointer leading-snug font-medium"
                                                >
                                                    Ambil Cuti Tahunan 0,5 (Setengah) Hari
                                                    <span className="text-muted-foreground block font-normal italic">
                                                        Take 0.5 (half-day) annual leave deduction
                                                    </span>
                                                </Label>
                                            </div>
                                        )}

                                    <div className="grid gap-1.5">
                                        <Label htmlFor="reason" className="text-xs sm:text-sm">
                                            Reason / Contents (Alasan Permohonan)
                                        </Label>
                                        <textarea
                                            id="reason"
                                            rows={3}
                                            value={form.data.reason}
                                            onChange={(e) => form.setData('reason', e.target.value)}
                                            placeholder="Tuliskan alasan lengkap pengajuan cuti / izin..."
                                            required
                                            className="border-input placeholder:text-muted-foreground focus-visible:border-ring focus-visible:ring-ring/50 flex w-full max-w-full rounded-md border bg-transparent px-3 py-2 text-sm shadow-xs outline-none focus-visible:ring-[3px] sm:text-base"
                                        />
                                        {formErrors.reason && (
                                            <p className="text-destructive text-xs">{formErrors.reason}</p>
                                        )}
                                    </div>

                                    <div className="grid gap-1.5">
                                        <Label htmlFor="attachment" className="text-xs sm:text-sm">
                                            Supporting Attachment{' '}
                                            {selectedLeaveType?.requires_attachment && form.data.application_type === 'SICK' ? (
                                                <span className="text-destructive font-medium">(Required — Surat Dokter)</span>
                                            ) : (
                                                <span className="text-muted-foreground font-normal">(Optional — PDF/JPG/PNG)</span>
                                            )}
                                        </Label>
                                        <Input
                                            id="attachment"
                                            type="file"
                                            accept=".pdf,.jpg,.jpeg,.png"
                                            className="w-full max-w-full text-sm sm:text-base"
                                            onChange={(e) => {
                                                const selectedFile = e.target.files?.[0] ?? null;
                                                form.setData('attachment', selectedFile);
                                            }}
                                        />
                                        {formErrors.attachment && (
                                            <p className="text-destructive text-xs">{formErrors.attachment}</p>
                                        )}
                                    </div>

                                    <LeavePermitNotesBlock collapsibleOnMobile />

                                    <DialogFooter className="sticky bottom-0 z-10 border-t bg-white pt-2.5 dark:bg-slate-950">
                                        <Button
                                            type="button"
                                            variant="outline"
                                            className="min-h-10 w-full sm:w-auto"
                                            onClick={() => setIsDialogOpen(false)}
                                            disabled={form.processing}
                                        >
                                            Cancel
                                        </Button>
                                        <Button
                                            type="submit"
                                            className="min-h-10 w-full sm:w-auto"
                                            disabled={form.processing}
                                        >
                                            {form.processing ? 'Submitting...' : 'Sign & Submit Application'}
                                        </Button>
                                    </DialogFooter>
                                </form>
                            </DialogContent>
                        </Dialog>
                    )}
                </div>

                {flash?.success && (
                    <Alert className="border-emerald-500/40 bg-emerald-500/10 text-emerald-800 dark:text-emerald-300">
                        <CheckCircle2 className="size-4 text-emerald-600 dark:text-emerald-400" />
                        <AlertTitle>Success</AlertTitle>
                        <AlertDescription>{flash.success}</AlertDescription>
                    </Alert>
                )}

                {!hasEmployeeProfile && (
                    <Alert variant="destructive">
                        <AlertCircle className="size-4" />
                        <AlertTitle>No Linked Employee Profile</AlertTitle>
                        <AlertDescription>
                            Your account is not linked to an employee profile yet. Please contact HR Administration to initialize your leave quota.
                        </AlertDescription>
                    </Alert>
                )}

                <div className="grid grid-cols-2 gap-2.5 sm:gap-4 lg:grid-cols-4">
                    <Card className="p-3 sm:p-0">
                        <CardHeader className="p-0 pb-1.5 sm:p-6 sm:pb-2">
                            <CardDescription className="text-xs">Total Quota ({currentYear})</CardDescription>
                            <CardTitle className="text-xl tabular-nums sm:text-3xl">{aggregateTotals.total} days</CardTitle>
                        </CardHeader>
                        <CardContent className="hidden sm:block">
                            <p className="text-muted-foreground text-xs">Combined entitlement across active leave types</p>
                        </CardContent>
                    </Card>

                    <Card className="p-3 sm:p-0">
                        <CardHeader className="p-0 pb-1.5 sm:p-6 sm:pb-2">
                            <CardDescription className="text-xs">Used Quota</CardDescription>
                            <CardTitle className="text-xl tabular-nums sm:text-3xl">{aggregateTotals.used} days</CardTitle>
                        </CardHeader>
                        <CardContent className="hidden sm:block">
                            <p className="text-muted-foreground text-xs">Approved leave days deducted this year</p>
                        </CardContent>
                    </Card>

                    <Card className="p-3 sm:p-0">
                        <CardHeader className="p-0 pb-1.5 sm:p-6 sm:pb-2">
                            <CardDescription className="text-xs">Pending / Reserved</CardDescription>
                            <CardTitle className="text-xl text-amber-600 tabular-nums sm:text-3xl dark:text-amber-400">
                                {aggregateTotals.pending} days
                            </CardTitle>
                        </CardHeader>
                        <CardContent className="hidden sm:block">
                            <p className="text-muted-foreground text-xs">Locked while awaiting approval</p>
                        </CardContent>
                    </Card>

                    <Card className="p-3 sm:p-0">
                        <CardHeader className="p-0 pb-1.5 sm:p-6 sm:pb-2">
                            <CardDescription className="text-xs">Remaining Quota</CardDescription>
                            <CardTitle className="text-xl text-emerald-600 tabular-nums sm:text-3xl dark:text-emerald-400">
                                {aggregateTotals.remaining} days
                            </CardTitle>
                        </CardHeader>
                        <CardContent className="hidden sm:block">
                            <p className="text-muted-foreground text-xs">Available to request right now</p>
                        </CardContent>
                    </Card>
                </div>

                {isHrd && (
                    <div className="flex flex-wrap items-center justify-between gap-2 border-b pb-3">
                        <div className="flex flex-wrap gap-2">
                            <Button
                                type="button"
                                size="sm"
                                variant={activeTab === 'requests' ? 'default' : 'outline'}
                                className="min-h-9"
                                onClick={() => setActiveTab('requests')}
                            >
                                <FileCheck className="size-4" />
                                Daftar Permohonan Cuti &amp; Izin ({leaveRequests.length})
                            </Button>
                            <Button
                                type="button"
                                size="sm"
                                variant={activeTab === 'balances' ? 'default' : 'outline'}
                                className="min-h-9"
                                onClick={() => setActiveTab('balances')}
                            >
                                <Users className="size-4" />
                                Kelola Saldo Cuti Karyawan ({employeeLeaveBalances.length})
                            </Button>
                        </div>

                        {activeTab === 'balances' && (
                            <Button
                                type="button"
                                size="sm"
                                className="min-h-9 w-full sm:w-auto"
                                onClick={() => setIsBulkModalOpen(true)}
                            >
                                <Sparkles className="size-4" />
                                Set Saldo Awal Massal (Bulk Initialize)
                            </Button>
                        )}
                    </div>
                )}

                {activeTab === 'balances' && isHrd && (
                    <Card>
                        <CardHeader className="p-3.5 sm:p-6">
                            <CardTitle className="text-base sm:text-lg">
                                Kelola Saldo Awal &amp; Sisa Cuti Tahunan Karyawan ({currentYear})
                            </CardTitle>
                            <CardDescription className="text-xs sm:text-sm">
                                Atur atau sesuaikan saldo awal cuti tahunan karyawan aktif (mendukung 0.5 hari). Nilai Sisa Saldo Cuti akan otomatis menjadi Previous Leave Balance saat pengajuan cuti.
                            </CardDescription>
                        </CardHeader>
                        <CardContent className="p-0">
                            {/* Mobile Card List View */}
                            <div className="divide-y border-t sm:hidden">
                                {employeeLeaveBalances.length === 0 ? (
                                    <div className="text-muted-foreground px-3.5 py-6 text-center text-xs">
                                        Belum ada data karyawan aktif.
                                    </div>
                                ) : (
                                    employeeLeaveBalances.map((row) => (
                                        <div key={`bal-mob-${row.employee_id}`} className="flex flex-col gap-2.5 p-3.5 text-xs">
                                            <div className="flex items-start justify-between gap-2">
                                                <div>
                                                    <p className="text-sm font-semibold">{row.full_name}</p>
                                                    <p className="text-muted-foreground font-mono text-[11px]">
                                                        {row.employee_code} • {row.department_name}
                                                    </p>
                                                </div>
                                                {row.has_balance_record ? (
                                                    <Badge variant="outline" className="border-emerald-500/40 bg-emerald-500/10 text-emerald-700 dark:text-emerald-300">
                                                        Aktif ({row.year})
                                                    </Badge>
                                                ) : (
                                                    <Badge variant="outline" className="border-amber-500/40 bg-amber-500/10 text-amber-700 dark:text-amber-300">
                                                        Belum Diisi
                                                    </Badge>
                                                )}
                                            </div>
                                            <div className="bg-muted/30 grid grid-cols-3 gap-2 rounded-md border p-2 text-center font-mono">
                                                <div>
                                                    <span className="text-muted-foreground block font-sans text-[10px]">Jatah Awal</span>
                                                    <span className="font-semibold">{row.total_quota} hr</span>
                                                </div>
                                                <div>
                                                    <span className="text-muted-foreground block font-sans text-[10px]">Terpakai</span>
                                                    <span>{row.used_quota} hr</span>
                                                </div>
                                                <div>
                                                    <span className="text-muted-foreground block font-sans text-[10px]">Sisa Saldo</span>
                                                    <strong className="text-emerald-600 dark:text-emerald-400">
                                                        {row.remaining_quota} hr
                                                    </strong>
                                                </div>
                                            </div>
                                            <Button
                                                type="button"
                                                variant="outline"
                                                size="sm"
                                                className="min-h-9 w-full text-xs"
                                                onClick={() => openAdjustBalanceModal(row)}
                                            >
                                                <Pencil className="size-3.5" />
                                                Edit / Sesuaikan Saldo Cuti
                                            </Button>
                                        </div>
                                    ))
                                )}
                            </div>

                            {/* Desktop Table View */}
                            <div className="hidden overflow-x-auto border-t sm:block">
                                <table className="w-full text-left text-sm">
                                    <thead className="bg-muted/50 border-b text-xs uppercase">
                                        <tr>
                                            <th className="px-4 py-3">NIK / Karyawan</th>
                                            <th className="px-4 py-3">Departemen &amp; Jabatan</th>
                                            <th className="px-4 py-3 text-center">Jatah Cuti Awal</th>
                                            <th className="px-4 py-3 text-center">Cuti Terpakai</th>
                                            <th className="px-4 py-3 text-center">Pending</th>
                                            <th className="px-4 py-3 text-center">Sisa Saldo Cuti (Remaining)</th>
                                            <th className="px-4 py-3 text-right">Aksi</th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y">
                                        {employeeLeaveBalances.map((row) => (
                                            <tr key={`bal-row-${row.employee_id}`} className="hover:bg-muted/30 transition-colors">
                                                <td className="px-4 py-3">
                                                    <p className="font-medium">{row.full_name}</p>
                                                    <p className="text-muted-foreground font-mono text-xs">{row.employee_code}</p>
                                                </td>
                                                <td className="px-4 py-3 text-xs">
                                                    <p className="font-medium">{row.department_name}</p>
                                                    <p className="text-muted-foreground">{row.position_title}</p>
                                                </td>
                                                <td className="px-4 py-3 text-center font-mono font-semibold">
                                                    {row.total_quota} hari
                                                </td>
                                                <td className="px-4 py-3 text-center font-mono">
                                                    {row.used_quota} hari
                                                </td>
                                                <td className="px-4 py-3 text-center font-mono text-amber-600 dark:text-amber-400">
                                                    {row.pending_quota} hari
                                                </td>
                                                <td className="px-4 py-3 text-center">
                                                    <Badge
                                                        variant="outline"
                                                        className={
                                                            row.has_balance_record
                                                                ? 'border-emerald-500/40 bg-emerald-500/10 font-mono text-emerald-700 dark:text-emerald-300'
                                                                : 'border-amber-500/40 bg-amber-500/10 font-mono text-amber-700 dark:text-amber-300'
                                                        }
                                                    >
                                                        {row.remaining_quota} hari {!row.has_balance_record && '(Belum Diisi)'}
                                                    </Badge>
                                                </td>
                                                <td className="px-4 py-3 text-right">
                                                    <Button
                                                        type="button"
                                                        variant="outline"
                                                        size="sm"
                                                        className="min-h-9"
                                                        onClick={() => openAdjustBalanceModal(row)}
                                                    >
                                                        <Pencil className="size-3.5" />
                                                        Edit Saldo
                                                    </Button>
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        </CardContent>
                    </Card>
                )}

                {activeTab === 'requests' && (
                <Card>
                    <CardHeader className="p-3.5 sm:p-6">
                        <CardTitle className="text-base sm:text-lg">Leave &amp; Permit Applications</CardTitle>
                        <CardDescription className="text-xs sm:text-sm">
                            Track 3-level approval signatures (Assistant Head → Dept. Manager → HRD) and print official PDF forms.
                        </CardDescription>
                    </CardHeader>
                    <CardContent className="p-0">
                        {/* Mobile Card List View (< 640px) */}
                        <div className="divide-y border-t sm:hidden">
                            {leaveRequests.length === 0 ? (
                                <div className="text-muted-foreground px-3.5 py-6 text-center text-xs">
                                    No leave or permit applications submitted yet.
                                </div>
                            ) : (
                                leaveRequests.map((requestItem) => (
                                    <div key={`mobile-${requestItem.id}`} className="flex flex-col gap-2.5 p-3.5 text-xs">
                                        <div className="flex items-start justify-between gap-2">
                                            <div className="min-w-0">
                                                <p className="truncate text-sm font-semibold">
                                                    {requestItem.application_type_label ?? requestItem.leave_type?.name ?? 'Annual Leave'}
                                                </p>
                                                <p className="text-muted-foreground truncate">
                                                    {requestItem.employee?.full_name ?? employeeProfile?.full_name ?? `Emp #${requestItem.employee_id}`}
                                                    {' • '}
                                                    <span className="font-mono">
                                                        {requestItem.applicant_employee_code ?? requestItem.employee?.employee_code ?? '-'}
                                                    </span>
                                                </p>
                                            </div>
                                            <Badge variant="outline" className={getLeaveStatusBadgeClass(requestItem.status)}>
                                                {requestItem.status}
                                            </Badge>
                                        </div>

                                        <div className="bg-muted/30 grid grid-cols-2 gap-2 rounded-md border p-2 font-mono text-[11px]">
                                            <div>
                                                <span className="text-muted-foreground block font-sans">Date / Time</span>
                                                <span>{formatDateRange(requestItem.start_date, requestItem.end_date)} ({requestItem.total_days}d)</span>
                                                {(requestItem.start_time || requestItem.end_time) && (
                                                    <span className="text-muted-foreground block">
                                                        {requestItem.start_time ?? '-'} - {requestItem.end_time ?? '-'}
                                                    </span>
                                                )}
                                            </div>
                                            <div>
                                                <span className="text-muted-foreground block font-sans">HRD Balance</span>
                                                <span>
                                                    {requestItem.previous_leave_balance ?? '-'} /{' '}
                                                    {requestItem.current_leave_taken ?? requestItem.total_days} /{' '}
                                                    <strong className="text-emerald-600 dark:text-emerald-400">
                                                        {requestItem.remaining_leave_balance ?? '-'}
                                                    </strong>
                                                </span>
                                            </div>
                                        </div>

                                        <p className="text-muted-foreground line-clamp-2">{requestItem.reason}</p>

                                        {requestItem.rejection_reason && (
                                            <p className="text-destructive text-xs font-medium">
                                                Rejected: {requestItem.rejection_reason}
                                            </p>
                                        )}

                                        <div className="flex items-center gap-2 pt-1">
                                            <Button
                                                type="button"
                                                variant="outline"
                                                size="sm"
                                                className="min-h-9 flex-1 text-xs"
                                                onClick={() => openReviewModal(requestItem)}
                                            >
                                                <Eye className="size-3.5" />
                                                {canApprove ? 'Verify / Sign' : 'Details'}
                                            </Button>
                                            <Button asChild variant="outline" size="sm" className="min-h-9 flex-1 text-xs">
                                                <a
                                                    href={`/attendance/leave-permits/${requestItem.id}/print`}
                                                    target="_blank"
                                                    rel="noopener noreferrer"
                                                >
                                                    <Printer className="size-3.5" />
                                                    Print PDF
                                                </a>
                                            </Button>
                                        </div>
                                    </div>
                                ))
                            )}
                        </div>

                        {/* Desktop / Tablet Table View (>= 640px) wrapped in overflow-x-auto */}
                        <div className="hidden overflow-x-auto border-t sm:block">
                            <table className="w-full text-left text-sm">
                                <thead className="bg-muted/50 border-b text-xs uppercase">
                                    <tr>
                                        <th className="px-4 py-3">Applicant</th>
                                        <th className="px-4 py-3">Application Type</th>
                                        <th className="px-4 py-3">Date / Time</th>
                                        <th className="px-4 py-3">HRD Calc (Prev / Taken / Rem)</th>
                                        <th className="px-4 py-3">Reason</th>
                                        <th className="px-4 py-3">Status</th>
                                        <th className="px-4 py-3 text-right">Actions</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y">
                                    {leaveRequests.length === 0 ? (
                                        <tr>
                                            <td colSpan={7} className="text-muted-foreground px-4 py-8 text-center">
                                                No leave or permit applications submitted yet.
                                            </td>
                                        </tr>
                                    ) : (
                                        leaveRequests.map((requestItem) => (
                                            <tr key={requestItem.id} className="hover:bg-muted/30 transition-colors">
                                                <td className="px-4 py-3">
                                                    <p className="font-medium">
                                                        {requestItem.employee?.full_name ?? employeeProfile?.full_name ?? `Emp #${requestItem.employee_id}`}
                                                    </p>
                                                    <p className="text-muted-foreground font-mono text-xs">
                                                        {requestItem.applicant_employee_code ?? requestItem.employee?.employee_code ?? '-'}
                                                    </p>
                                                </td>
                                                <td className="px-4 py-3">
                                                    <p className="font-medium">
                                                        {requestItem.application_type_label ?? requestItem.leave_type?.name ?? 'Annual Leave'}
                                                    </p>
                                                    {requestItem.attachment_path && (
                                                        <span className="text-muted-foreground inline-flex items-center gap-1 text-xs">
                                                            <Paperclip className="size-3" />
                                                            Attachment
                                                        </span>
                                                    )}
                                                </td>
                                                <td className="px-4 py-3 font-mono text-xs">
                                                    <p>{formatDateRange(requestItem.start_date, requestItem.end_date)} ({requestItem.total_days}d)</p>
                                                    {(requestItem.start_time || requestItem.end_time) && (
                                                        <p className="text-muted-foreground">
                                                            Jam: {requestItem.start_time ?? '-'} - {requestItem.end_time ?? '-'}
                                                        </p>
                                                    )}
                                                </td>
                                                <td className="px-4 py-3 font-mono text-xs">
                                                    {requestItem.previous_leave_balance ?? '-'} /{' '}
                                                    {requestItem.current_leave_taken ?? requestItem.total_days} /{' '}
                                                    <span className="font-semibold text-emerald-600 dark:text-emerald-400">
                                                        {requestItem.remaining_leave_balance ?? '-'}
                                                    </span>
                                                </td>
                                                <td className="max-w-xs px-4 py-3">
                                                    <p className="truncate">{requestItem.reason}</p>
                                                    {requestItem.rejection_reason && (
                                                        <p className="text-destructive mt-0.5 text-xs">
                                                            Rejected: {requestItem.rejection_reason}
                                                        </p>
                                                    )}
                                                </td>
                                                <td className="px-4 py-3">
                                                    <Badge variant="outline" className={getLeaveStatusBadgeClass(requestItem.status)}>
                                                        {requestItem.status}
                                                    </Badge>
                                                </td>
                                                <td className="px-4 py-3 text-right">
                                                    <div className="flex items-center justify-end gap-2">
                                                        <Button
                                                            type="button"
                                                            variant="ghost"
                                                            size="sm"
                                                            className="min-h-10"
                                                            onClick={() => openReviewModal(requestItem)}
                                                        >
                                                            <Eye className="size-4" />
                                                            {canApprove ? 'Verify / Sign' : 'Details'}
                                                        </Button>
                                                        <Button asChild variant="outline" size="sm" className="min-h-10">
                                                            <a
                                                                href={`/attendance/leave-permits/${requestItem.id}/print`}
                                                                target="_blank"
                                                                rel="noopener noreferrer"
                                                            >
                                                                <Printer className="size-4" />
                                                                Print PDF
                                                            </a>
                                                        </Button>
                                                    </div>
                                                </td>
                                            </tr>
                                        ))
                                    )}
                                </tbody>
                            </table>
                        </div>
                    </CardContent>
                </Card>
                )}

                <LeavePermitNotesBlock />
            </div>

            {/* Modal Edit / Penyesuaian Saldo Cuti Satuan (HR Admin / Superadmin) */}
            <Dialog open={editingBalanceRow !== null} onOpenChange={(open) => !open && setEditingBalanceRow(null)}>
                <DialogContent className="max-h-[88vh] w-[95vw] max-w-full overflow-y-auto p-3.5 sm:max-w-md sm:p-6">
                    {editingBalanceRow && (
                        <form onSubmit={handleAdjustBalanceSubmit} className="flex flex-col gap-3.5">
                            <DialogHeader>
                                <DialogTitle className="text-base sm:text-lg">
                                    Penyesuaian Saldo Cuti — {editingBalanceRow.full_name}
                                </DialogTitle>
                                <DialogDescription className="text-xs sm:text-sm">
                                    {editingBalanceRow.employee_code} • Periode Tahun {currentYear}
                                </DialogDescription>
                            </DialogHeader>

                            <div className="grid grid-cols-2 gap-3">
                                <div className="grid gap-1.5">
                                    <Label htmlFor="adj_total_quota" className="text-xs sm:text-sm">
                                        Jatah Cuti Awal (Hari)
                                    </Label>
                                    <Input
                                        id="adj_total_quota"
                                        type="number"
                                        step="0.5"
                                        min={0}
                                        max={365}
                                        value={adjustBalanceForm.data.total_quota}
                                        onChange={(e) => adjustBalanceForm.setData('total_quota', e.target.value)}
                                        required
                                    />
                                    {adjustErrors.total_quota && (
                                        <p className="text-destructive text-xs">{adjustErrors.total_quota}</p>
                                    )}
                                </div>

                                <div className="grid gap-1.5">
                                    <Label htmlFor="adj_used_quota" className="text-xs sm:text-sm">
                                        Cuti Terpakai (Hari)
                                    </Label>
                                    <Input
                                        id="adj_used_quota"
                                        type="number"
                                        step="0.5"
                                        min={0}
                                        max={365}
                                        value={adjustBalanceForm.data.used_quota}
                                        onChange={(e) => adjustBalanceForm.setData('used_quota', e.target.value)}
                                        required
                                    />
                                    {adjustErrors.used_quota && (
                                        <p className="text-destructive text-xs">{adjustErrors.used_quota}</p>
                                    )}
                                </div>
                            </div>

                            <div className="bg-muted/30 flex items-center justify-between rounded-lg border p-3 text-xs sm:text-sm">
                                <span className="text-muted-foreground">Estimasi Sisa Saldo Cuti (Remaining):</span>
                                <strong className="font-mono text-emerald-600 dark:text-emerald-400">
                                    {Math.max(
                                        0,
                                        Number(adjustBalanceForm.data.total_quota || 0) -
                                            Number(adjustBalanceForm.data.used_quota || 0) -
                                            (editingBalanceRow.pending_quota ?? 0),
                                    )}{' '}
                                    hari
                                </strong>
                            </div>

                            <div className="grid gap-1.5">
                                <Label htmlFor="adj_reason" className="text-xs sm:text-sm">
                                    Alasan Penyesuaian (Adjustment Reason)
                                </Label>
                                <Input
                                    id="adj_reason"
                                    value={adjustBalanceForm.data.adjustment_reason}
                                    onChange={(e) => adjustBalanceForm.setData('adjustment_reason', e.target.value)}
                                    placeholder="Contoh: Penyesuaian sisa cuti tahunan hasil migrasi HRIS"
                                    required
                                />
                                {adjustErrors.adjustment_reason && (
                                    <p className="text-destructive text-xs">{adjustErrors.adjustment_reason}</p>
                                )}
                            </div>

                            <DialogFooter className="gap-2 pt-2">
                                <Button
                                    type="button"
                                    variant="outline"
                                    onClick={() => setEditingBalanceRow(null)}
                                    disabled={adjustBalanceForm.processing}
                                >
                                    Batal
                                </Button>
                                <Button type="submit" disabled={adjustBalanceForm.processing}>
                                    {adjustBalanceForm.processing ? 'Menyimpan...' : 'Simpan Saldo Cuti'}
                                </Button>
                            </DialogFooter>
                        </form>
                    )}
                </DialogContent>
            </Dialog>

            {/* Modal Set Saldo Awal Massal / Bulk Initialize (HR Admin / Superadmin) */}
            <Dialog open={isBulkModalOpen} onOpenChange={setIsBulkModalOpen}>
                <DialogContent className="max-h-[88vh] w-[95vw] max-w-full overflow-y-auto p-3.5 sm:max-w-md sm:p-6">
                    <form onSubmit={handleBulkInitSubmit} className="flex flex-col gap-3.5">
                        <DialogHeader>
                            <DialogTitle className="text-base sm:text-lg">
                                Set Saldo Awal Cuti Tahunan Massal ({currentYear})
                            </DialogTitle>
                            <DialogDescription className="text-xs sm:text-sm">
                                Inisialisasi jatah cuti tahunan sekaligus bagi seluruh karyawan aktif yang belum memiliki saldo cuti di tahun berjalan.
                            </DialogDescription>
                        </DialogHeader>

                        <div className="grid gap-1.5">
                            <Label htmlFor="bulk_default_quota" className="text-xs sm:text-sm">
                                Jatah Cuti Tahunan Default (Hari)
                            </Label>
                            <Input
                                id="bulk_default_quota"
                                type="number"
                                step="0.5"
                                min={0}
                                max={365}
                                value={bulkBalanceForm.data.default_quota}
                                onChange={(e) => bulkBalanceForm.setData('default_quota', e.target.value)}
                                required
                            />
                            {bulkErrors.default_quota && (
                                <p className="text-destructive text-xs">{bulkErrors.default_quota}</p>
                            )}
                        </div>

                        <div className="flex items-start space-x-2 rounded-lg border p-3 text-xs">
                            <Checkbox
                                id="bulk_overwrite"
                                checked={bulkBalanceForm.data.overwrite_existing}
                                onCheckedChange={(checked) =>
                                    bulkBalanceForm.setData('overwrite_existing', Boolean(checked))
                                }
                            />
                            <Label htmlFor="bulk_overwrite" className="cursor-pointer leading-snug">
                                Timpa juga jatah awal karyawan yang sudah memiliki saldo cuti tahun {currentYear}
                            </Label>
                        </div>

                        <div className="grid gap-1.5">
                            <Label htmlFor="bulk_reason" className="text-xs sm:text-sm">
                                Catatan Audit (Adjustment Reason)
                            </Label>
                            <Input
                                id="bulk_reason"
                                value={bulkBalanceForm.data.adjustment_reason}
                                onChange={(e) => bulkBalanceForm.setData('adjustment_reason', e.target.value)}
                                required
                            />
                        </div>

                        <DialogFooter className="gap-2 pt-2">
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setIsBulkModalOpen(false)}
                                disabled={bulkBalanceForm.processing}
                            >
                                Batal
                            </Button>
                            <Button type="submit" disabled={bulkBalanceForm.processing}>
                                {bulkBalanceForm.processing ? 'Memproses...' : 'Inisialisasi Saldo Massal'}
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            {/* Multi-Level Approval, HRD Leave Calculation & 4-Signature Form Modal */}
            <Dialog open={selectedRequest !== null} onOpenChange={(open) => !open && setSelectedRequest(null)}>
                <DialogContent className="max-h-[88vh] w-[95vw] max-w-full overflow-y-auto p-3.5 sm:max-w-2xl sm:p-6">
                    {selectedRequest && (
                        <div className="flex flex-col gap-3.5 sm:gap-4">
                            <DialogHeader className="sticky top-0 z-10 border-b bg-white pb-2.5 dark:bg-slate-950">
                                <div className="flex flex-wrap items-center justify-between gap-2 pr-6">
                                    <DialogTitle className="text-base sm:text-lg">
                                        Leave &amp; Permit Application #{selectedRequest.id}
                                    </DialogTitle>
                                    <Badge variant="outline" className={getLeaveStatusBadgeClass(selectedRequest.status)}>
                                        {selectedRequest.status}
                                    </Badge>
                                </div>
                                <DialogDescription className="text-xs sm:text-sm">
                                    {selectedRequest.application_type_label} •{' '}
                                    {formatDateRange(selectedRequest.start_date, selectedRequest.end_date)} ({selectedRequest.total_days} day(s))
                                </DialogDescription>
                            </DialogHeader>

                            {reviewErrors.leave && (
                                <Alert variant="destructive">
                                    <AlertCircle className="size-4" />
                                    <AlertTitle>Action Failed</AlertTitle>
                                    <AlertDescription>{reviewErrors.leave}</AlertDescription>
                                </Alert>
                            )}

                            {/* Applicant Identity & Reason Summary */}
                            <div className="bg-muted/30 grid grid-cols-1 gap-2 rounded-lg border p-2.5 text-xs sm:grid-cols-2 sm:gap-4 sm:text-sm">
                                <div className="flex items-center justify-between sm:block">
                                    <p className="text-muted-foreground">Date / Tanggal</p>
                                    <p className="font-mono font-semibold sm:mt-0.5">{selectedRequest.application_date ?? '-'}</p>
                                </div>
                                <div className="flex items-center justify-between sm:block">
                                    <p className="text-muted-foreground">Name / Nama</p>
                                    <p className="truncate font-semibold sm:mt-0.5">
                                        {selectedRequest.employee?.full_name ?? employeeProfile?.full_name ?? '-'}
                                    </p>
                                </div>
                                <div className="flex items-center justify-between sm:block">
                                    <p className="text-muted-foreground">Employee No</p>
                                    <p className="font-mono font-semibold sm:mt-0.5">
                                        {selectedRequest.applicant_employee_code ?? selectedRequest.employee?.employee_code ?? '-'}
                                    </p>
                                </div>
                                <div className="flex items-center justify-between sm:block">
                                    <p className="text-muted-foreground">Join Date</p>
                                    <p className="font-mono font-semibold sm:mt-0.5">
                                        {selectedRequest.applicant_hire_date ?? selectedRequest.employee?.join_date ?? '-'}
                                    </p>
                                </div>
                                <div className="border-t pt-2 sm:col-span-2">
                                    <p className="text-muted-foreground">Reason / Contents</p>
                                    <p className="mt-0.5 text-xs font-medium sm:text-sm">{selectedRequest.reason}</p>
                                </div>

                                {selectedRequest.application_type === 'OVERTIME' && (
                                    <div className="border-t pt-2 text-xs sm:col-span-2">
                                        <p className="font-semibold text-indigo-700 dark:text-indigo-300">
                                            Lembur ({selectedRequest.overtime_mode === 'POST_APPLICATION' ? 'Pasca-Aplikasi' : 'Pra-Aplikasi'}):{' '}
                                            {selectedRequest.overtime_minutes ?? 0} menit (Larut Malam 22:00–05:00:{' '}
                                            {selectedRequest.late_night_overtime_minutes ?? 0} menit)
                                        </p>
                                    </div>
                                )}

                                {selectedRequest.application_type === 'TIMESTAMP_CORRECTION' && (
                                    <div className="border-t pt-2 text-xs sm:col-span-2">
                                        <p className="font-semibold text-amber-700 dark:text-amber-300">
                                            Koreksi Stempel ({selectedRequest.correction_punch_type}): Sebelum{' '}
                                            <span className="font-mono">{selectedRequest.original_timestamp ?? '-'}</span> → Sesudah{' '}
                                            <span className="font-mono">{selectedRequest.corrected_timestamp ?? '-'}</span>
                                        </p>
                                    </div>
                                )}

                                {selectedRequest.application_type === 'SHIFT_CHANGE' && (
                                    <div className="border-t pt-2 text-xs sm:col-span-2">
                                        <p className="font-semibold text-sky-700 dark:text-sky-300">
                                            Perubahan Shift: {selectedRequest.original_work_pattern?.name ?? '-'} →{' '}
                                            {selectedRequest.requested_work_pattern?.name ?? '-'}
                                            {selectedRequest.target_employee && ` (Tukar dengan ${selectedRequest.target_employee.full_name})`}
                                        </p>
                                    </div>
                                )}

                                {selectedRequest.return_reason && (
                                    <div className="rounded-md border border-amber-500/40 bg-amber-500/10 p-2.5 text-xs sm:col-span-2">
                                        <p className="font-semibold text-amber-800 dark:text-amber-300">
                                            Dikembalikan untuk Revisi:
                                        </p>
                                        <p>{selectedRequest.return_reason}</p>
                                    </div>
                                )}
                            </div>

                            {selectedRequest.status === 'RETURNED' && (
                                <div className="rounded-lg border border-amber-500/40 bg-amber-500/[0.04] p-3 text-xs space-y-2">
                                    <Label className="font-semibold">Revisi Alasan &amp; Kirim Ulang</Label>
                                    <Input
                                        value={resubmitReason}
                                        onChange={(e) => setResubmitReason(e.target.value)}
                                        placeholder="Perbarui keterangan revisi..."
                                    />
                                    <Button
                                        type="button"
                                        size="sm"
                                        onClick={() =>
                                            router.post(
                                                `/attendance/leave-requests/${selectedRequest.id}/resubmit`,
                                                { reason: resubmitReason },
                                                { preserveScroll: true, onSuccess: () => setSelectedRequest(null) },
                                            )
                                        }
                                    >
                                        Kirim Ulang Revisi
                                    </Button>
                                </div>
                            )}

                            {/* Calculation of Leave (Fill by HRD) */}
                            <div className="rounded-lg border p-3 sm:p-4">
                                <p className="mb-2.5 text-xs font-semibold uppercase tracking-wider">
                                    Calculation of Leave (Fill by HRD) / Perhitungan Cuti
                                </p>
                                <div className="grid grid-cols-1 gap-2.5 sm:grid-cols-3">
                                    <div className="grid gap-1">
                                        <Label htmlFor="calc_prev" className="text-xs">
                                            Previous Balance (Sisa Awal)
                                        </Label>
                                        <Input
                                            id="calc_prev"
                                            type="number"
                                            step="0.5"
                                            disabled={!isHrd}
                                            className="w-full max-w-full text-sm sm:text-base"
                                            value={reviewForm.data.previous_leave_balance}
                                            onChange={(e) => {
                                                const prev = Number(e.target.value || 0);
                                                const taken = Number(reviewForm.data.current_leave_taken || 0);
                                                reviewForm.setData((s) => ({
                                                    ...s,
                                                    previous_leave_balance: e.target.value,
                                                    remaining_leave_balance: String(prev - taken),
                                                }));
                                            }}
                                        />
                                    </div>
                                    <div className="grid gap-1">
                                        <Label htmlFor="calc_taken" className="text-xs">
                                            Current Leave Taken (Diambil)
                                        </Label>
                                        <Input
                                            id="calc_taken"
                                            type="number"
                                            step="0.5"
                                            disabled={!isHrd}
                                            className="w-full max-w-full text-sm sm:text-base"
                                            value={reviewForm.data.current_leave_taken}
                                            onChange={(e) => {
                                                const prev = Number(reviewForm.data.previous_leave_balance || 0);
                                                const taken = Number(e.target.value || 0);
                                                reviewForm.setData((s) => ({
                                                    ...s,
                                                    current_leave_taken: e.target.value,
                                                    remaining_leave_balance: String(prev - taken),
                                                }));
                                            }}
                                        />
                                    </div>
                                    <div className="grid gap-1">
                                        <Label htmlFor="calc_rem" className="text-xs">
                                            Remaining Balance (Sisa Akhir)
                                        </Label>
                                        <Input
                                            id="calc_rem"
                                            type="number"
                                            step="0.5"
                                            disabled={!isHrd}
                                            className="w-full max-w-full text-sm sm:text-base"
                                            value={reviewForm.data.remaining_leave_balance}
                                            onChange={(e) => reviewForm.setData('remaining_leave_balance', e.target.value)}
                                        />
                                    </div>
                                </div>

                                <div className="mt-3 grid gap-2.5 border-t pt-3">
                                    <div className="flex items-center space-x-2">
                                        <Checkbox
                                            id="is_rejected_chk"
                                            disabled={!canApprove}
                                            checked={reviewForm.data.is_rejected}
                                            onCheckedChange={(checked) =>
                                                reviewForm.setData('is_rejected', Boolean(checked))
                                            }
                                        />
                                        <Label htmlFor="is_rejected_chk" className="text-destructive text-xs font-semibold sm:text-sm">
                                            REJECTED / Ditolak
                                        </Label>
                                    </div>

                                    {reviewForm.data.is_rejected && (
                                        <div className="grid gap-1">
                                            <Label htmlFor="rej_reason" className="text-xs">
                                                Rejection Reason / Alasan Penolakan
                                            </Label>
                                            <Input
                                                id="rej_reason"
                                                disabled={!canApprove}
                                                className="w-full max-w-full text-sm sm:text-base"
                                                value={reviewForm.data.rejection_reason}
                                                onChange={(e) => reviewForm.setData('rejection_reason', e.target.value)}
                                                placeholder="Tuliskan alasan penolakan..."
                                            />
                                        </div>
                                    )}

                                    <div className="grid gap-1">
                                        <Label htmlFor="hrd_notes" className="text-xs">
                                            Others / Lain-lain (HRD Notes)
                                        </Label>
                                        <Input
                                            id="hrd_notes"
                                            disabled={!canApprove}
                                            className="w-full max-w-full text-sm sm:text-base"
                                            value={reviewForm.data.hrd_other_notes}
                                            onChange={(e) => reviewForm.setData('hrd_other_notes', e.target.value)}
                                            placeholder="Catatan tambahan HRD / Lain-lain..."
                                        />
                                    </div>

                                    {canApprove && ['PENDING', 'APPROVED_L1', 'APPROVED_L2'].includes(selectedRequest.status) && (
                                        <div className="grid gap-1 border-t pt-2">
                                            <Label htmlFor="return_reason_inp" className="text-xs">
                                                Komentar Pengembalian Revisi (Send Back — Opsional jika Return)
                                            </Label>
                                            <div className="flex flex-col gap-2 sm:flex-row">
                                                <Input
                                                    id="return_reason_inp"
                                                    value={reviewForm.data.return_reason}
                                                    onChange={(e) => reviewForm.setData('return_reason', e.target.value)}
                                                    placeholder="Tuliskan catatan revisi untuk pemohon..."
                                                    className="text-sm"
                                                />
                                                <Button
                                                    type="button"
                                                    size="sm"
                                                    variant="outline"
                                                    disabled={reviewForm.processing || !reviewForm.data.return_reason.trim()}
                                                    onClick={() =>
                                                        router.post(
                                                            `/attendance/leave-requests/${selectedRequest.id}/return`,
                                                            { return_reason: reviewForm.data.return_reason },
                                                            { preserveScroll: true, onSuccess: () => setSelectedRequest(null) },
                                                        )
                                                    }
                                                >
                                                    <RotateCcw className="size-3.5" />
                                                    Kembalikan Revisi
                                                </Button>
                                            </div>
                                        </div>
                                    )}
                                </div>
                            </div>

                            {/* 4 Aligned Digital Signature Boxes */}
                            <div className="grid grid-cols-2 gap-2 sm:grid-cols-4">
                                <div className="flex h-20 flex-col justify-between rounded-lg border p-2 text-center text-xs sm:h-24 sm:p-2.5">
                                    <div>
                                        <p className="text-muted-foreground font-semibold leading-tight">Yang Mengajukan</p>
                                        <p className="text-muted-foreground text-[10px]">Applicant</p>
                                    </div>
                                    <div>
                                        <p className="truncate font-semibold">
                                            {selectedRequest.employee?.full_name ?? employeeProfile?.full_name ?? 'Applicant'}
                                        </p>
                                        <p className="text-muted-foreground font-mono text-[10px]">
                                            {selectedRequest.applicant_signed_at
                                                ? selectedRequest.applicant_signed_at.slice(0, 10)
                                                : 'Signed'}
                                        </p>
                                    </div>
                                </div>

                                <div className="flex h-20 flex-col justify-between rounded-lg border p-2 text-center text-xs sm:h-24 sm:p-2.5">
                                    <div>
                                        <p className="text-muted-foreground font-semibold leading-tight">Approved I</p>
                                        <p className="text-muted-foreground text-[10px]">Asst. Head of Dept</p>
                                    </div>
                                    <div>
                                        <p className="truncate font-semibold">
                                            {selectedRequest.approver1?.name ?? 'Pending'}
                                        </p>
                                        <p className="text-muted-foreground font-mono text-[10px]">
                                            {selectedRequest.approved_1_at ? selectedRequest.approved_1_at.slice(0, 10) : '-'}
                                        </p>
                                    </div>
                                </div>

                                <div className="flex h-20 flex-col justify-between rounded-lg border p-2 text-center text-xs sm:h-24 sm:p-2.5">
                                    <div>
                                        <p className="text-muted-foreground font-semibold leading-tight">Approved II</p>
                                        <p className="text-muted-foreground text-[10px]">Dept. Manager</p>
                                    </div>
                                    <div>
                                        <p className="truncate font-semibold">
                                            {selectedRequest.approver2?.name ?? 'Pending'}
                                        </p>
                                        <p className="text-muted-foreground font-mono text-[10px]">
                                            {selectedRequest.approved_2_at ? selectedRequest.approved_2_at.slice(0, 10) : '-'}
                                        </p>
                                    </div>
                                </div>

                                <div className="flex h-20 flex-col justify-between rounded-lg border p-2 text-center text-xs sm:h-24 sm:p-2.5">
                                    <div>
                                        <p className="text-muted-foreground font-semibold leading-tight">Approve III</p>
                                        <p className="text-muted-foreground text-[10px]">HRD Verification</p>
                                    </div>
                                    <div>
                                        <p className="truncate font-semibold">
                                            {selectedRequest.approver3?.name ?? selectedRequest.approver?.name ?? 'Pending'}
                                        </p>
                                        <p className="text-muted-foreground font-mono text-[10px]">
                                            {selectedRequest.approved_3_at ? selectedRequest.approved_3_at.slice(0, 10) : '-'}
                                        </p>
                                    </div>
                                </div>
                            </div>

                            {/* Bilingual Catatan / Note Block below Signatures */}
                            <LeavePermitNotesBlock />

                            <DialogFooter className="sticky bottom-0 z-10 flex flex-col gap-2 border-t bg-white pt-2.5 sm:flex-row sm:flex-wrap sm:items-center sm:justify-between dark:bg-slate-950">
                                <div className="flex flex-wrap gap-2">
                                    <Button asChild variant="outline" size="sm" className="min-h-9 w-full sm:w-auto">
                                        <a
                                            href={`/attendance/leave-permits/${selectedRequest.id}/print`}
                                            target="_blank"
                                            rel="noopener noreferrer"
                                        >
                                            <Printer className="size-4" />
                                            Cetak / Unduh Formulir PDF
                                        </a>
                                    </Button>

                                    {['PENDING', 'RETURNED', 'APPROVED_L1', 'APPROVED_L2'].includes(selectedRequest.status) && (
                                        <Button
                                            type="button"
                                            variant="ghost"
                                            size="sm"
                                            className="text-destructive min-h-9"
                                            onClick={() =>
                                                router.post(
                                                    `/attendance/leave-requests/${selectedRequest.id}/cancel`,
                                                    { reason: 'Dibatalkan oleh pemohon/HRD' },
                                                    { preserveScroll: true, onSuccess: () => setSelectedRequest(null) },
                                                )
                                            }
                                        >
                                            <XCircle className="size-4" />
                                            Batalkan Pengajuan
                                        </Button>
                                    )}
                                </div>

                                {canApprove &&
                                    ['PENDING', 'APPROVED_L1', 'APPROVED_L2'].includes(selectedRequest.status) && (
                                        <div className="grid grid-cols-1 gap-2 sm:flex sm:flex-wrap">
                                            <Button
                                                type="button"
                                                size="sm"
                                                variant="outline"
                                                className="min-h-9 w-full sm:w-auto"
                                                disabled={reviewForm.processing}
                                                onClick={() => submitApprovalLevel(1)}
                                            >
                                                <FileCheck className="size-4" />
                                                Approve I (Asst. Head)
                                            </Button>
                                            <Button
                                                type="button"
                                                size="sm"
                                                variant="outline"
                                                className="min-h-9 w-full sm:w-auto"
                                                disabled={reviewForm.processing}
                                                onClick={() => submitApprovalLevel(2)}
                                            >
                                                <FileCheck className="size-4" />
                                                Approve II (Manager)
                                            </Button>
                                            {isHrd && (
                                                <Button
                                                    type="button"
                                                    size="sm"
                                                    className="min-h-9 w-full sm:w-auto"
                                                    variant={reviewForm.data.is_rejected ? 'destructive' : 'default'}
                                                    disabled={reviewForm.processing}
                                                    onClick={() => submitApprovalLevel(3)}
                                                >
                                                    <FileCheck className="size-4" />
                                                    {reviewForm.data.is_rejected
                                                        ? 'Submit Rejection (HRD)'
                                                        : 'Approve III (Finalize HRD)'}
                                                </Button>
                                            )}
                                        </div>
                                    )}
                            </DialogFooter>
                        </div>
                    )}
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
