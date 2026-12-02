import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { Head, router, useForm, usePage } from '@inertiajs/react';
import {
    AlertCircle,
    AlertTriangle,
    Briefcase,
    Building2,
    CalendarCog,
    CheckCircle2,
    Download,
    Eye,
    FileSpreadsheet,
    Pencil,
    Phone,
    Upload,
    UserPlus,
    Users,
} from 'lucide-react';
import { type FormEvent, useState } from 'react';
import {
    type DepartmentSummary,
    type EmployeeDirectoryPageProps,
    type EmployeeSummary,
    type EmploymentStatus,
    type LeaveTypeMasterItem,
    type MaritalStatus,
    type PositionSummary,
    type WorkCategory,
} from '../../types';

const breadcrumbs: BreadcrumbItem[] = [
    {
        title: 'Dashboard',
        href: '/dashboard',
    },
    {
        title: 'Employee & Master Data',
        href: '/core-hr/employees',
    },
];

type ActiveTab = 'employees' | 'departments' | 'positions' | 'leave-types';

const MARITAL_STATUS_LABELS: Record<MaritalStatus, string> = {
    SINGLE: 'Belum Menikah (Single)',
    MARRIED: 'Menikah (Married)',
    DIVORCED: 'Cerai Hidup (Divorced)',
    WIDOWED: 'Cerai Mati (Widowed)',
};

function formatPtkpCode(status: MaritalStatus, dependentsCount: number): string {
    const capped = Math.max(0, Math.min(3, dependentsCount));
    const prefix = status === 'MARRIED' ? 'K' : 'TK';
    return `${prefix}/${capped}`;
}

function computeRetirementPreview(dateOfBirth: string): string {
    if (!dateOfBirth || !/^\d{4}-\d{2}-\d{2}$/.test(dateOfBirth)) {
        return '';
    }

    const [yearStr, monthStr, dayStr] = dateOfBirth.split('-');
    const year = Number(yearStr);
    const month = Number(monthStr);
    const day = Number(dayStr);

    if (Number.isNaN(year) || Number.isNaN(month) || Number.isNaN(day)) {
        return '';
    }

    const retirementYear = year + 55;
    const targetDate = new Date(Date.UTC(retirementYear, month - 1, day));
    if (Number.isNaN(targetDate.getTime())) {
        return '';
    }

    return targetDate.toISOString().slice(0, 10);
}

function isApproachingRetirement(employee: EmployeeSummary): boolean {
    if (employee.status === 'RETIRED' || employee.status === 'TERMINATED') {
        return false;
    }

    return (
        employee.days_until_retirement !== null &&
        employee.days_until_retirement >= 0 &&
        employee.days_until_retirement <= 180
    );
}

type EmployeeFormData = {
    employee_code: string;
    fingerprint_pin: string;
    full_name: string;
    email: string;
    password: string;
    date_of_birth: string;
    retirement_date: string;
    phone_number: string;
    address: string;
    marital_status: MaritalStatus;
    dependents_count: string;
    department_id: string;
    position_id: string;
    work_category: WorkCategory;
    join_date: string;
    status: EmploymentStatus;
    salary_grade: string;
    bank_name: string;
    national_id_number: string;
    tax_id_number: string;
    bpjs_kesehatan: string;
    bpjs_ketenagakerjaan: string;
    bank_account_number: string;
    initial_leave_balance: string;
};

type EditDepartmentFormData = {
    code: string;
    name: string;
    parent_id: string;
    description: string;
};

type EditPositionFormData = {
    department_id: string;
    code: string;
    title: string;
    level: string;
    base_salary_min: string;
    base_salary_max: string;
};

type EditLeaveTypeFormData = {
    code: string;
    name: string;
    default_quota_days: string;
    is_paid: boolean;
    requires_attachment: boolean;
};

interface ImportReportSummary {
    total_rows: number;
    created_count: number;
    updated_count: number;
    failed_count: number;
    default_password: string;
    failures: Array<{
        row: number;
        nik?: string;
        employee_no: string;
        name: string;
        reason: string;
    }>;
}

export default function EmployeeDirectoryIndex({
    employees,
    departments = [],
    positions = [],
    leaveTypes = [],
    canManage = false,
}: EmployeeDirectoryPageProps) {
    const page = usePage<SharedData>();
    const flash = page.props.flash as (SharedData['flash'] & { importReport?: ImportReportSummary | null }) | undefined;

    const [activeTab, setActiveTab] = useState<ActiveTab>('employees');
    const [isCreateModalOpen, setIsCreateModalOpen] = useState<boolean>(false);
    const [isImportModalOpen, setIsImportModalOpen] = useState<boolean>(false);
    const [importFile, setImportFile] = useState<File | null>(null);
    const [isImporting, setIsImporting] = useState<boolean>(false);
    const [viewingEmployee, setViewingEmployee] = useState<EmployeeSummary | null>(null);
    const [editingEmployee, setEditingEmployee] = useState<EmployeeSummary | null>(null);
    const [editingDepartment, setEditingDepartment] = useState<DepartmentSummary | null>(null);
    const [editingPosition, setEditingPosition] = useState<PositionSummary | null>(null);
    const [editingLeaveType, setEditingLeaveType] = useState<LeaveTypeMasterItem | null>(null);

    const createEmployeeForm = useForm<EmployeeFormData>({
        employee_code: '',
        fingerprint_pin: '',
        full_name: '',
        email: '',
        password: '',
        date_of_birth: '1995-05-15',
        retirement_date: '2050-05-15',
        phone_number: '',
        address: '',
        marital_status: 'SINGLE',
        dependents_count: '0',
        department_id: departments[0] ? String(departments[0].id) : '',
        position_id: positions[0] ? String(positions[0].id) : '',
        work_category: 'NON_SHIFT',
        join_date: new Date().toISOString().slice(0, 10),
        status: 'PROBATION',
        salary_grade: positions[0]?.level ?? 'S1',
        bank_name: 'BCA',
        national_id_number: '',
        tax_id_number: '',
        bpjs_kesehatan: '',
        bpjs_ketenagakerjaan: '',
        bank_account_number: '',
        initial_leave_balance: '12',
    });

    const employeeForm = useForm<EmployeeFormData>({
        employee_code: '',
        fingerprint_pin: '',
        full_name: '',
        email: '',
        password: '',
        date_of_birth: '',
        retirement_date: '',
        phone_number: '',
        address: '',
        marital_status: 'SINGLE',
        dependents_count: '0',
        department_id: '',
        position_id: '',
        work_category: 'NON_SHIFT',
        join_date: '',
        status: 'PERMANENT',
        salary_grade: '',
        bank_name: '',
        national_id_number: '',
        tax_id_number: '',
        bpjs_kesehatan: '',
        bpjs_ketenagakerjaan: '',
        bank_account_number: '',
        initial_leave_balance: '12',
    });

    const departmentForm = useForm<EditDepartmentFormData>({
        code: '',
        name: '',
        parent_id: 'none',
        description: '',
    });

    const positionForm = useForm<EditPositionFormData>({
        department_id: '',
        code: '',
        title: '',
        level: '',
        base_salary_min: '',
        base_salary_max: '',
    });

    const leaveTypeForm = useForm<EditLeaveTypeFormData>({
        code: '',
        name: '',
        default_quota_days: '12',
        is_paid: true,
        requires_attachment: false,
    });

    const openCreateEmployeeModal = (): void => {
        const defaultDeptId = departments[0] ? String(departments[0].id) : '';
        const defaultPos =
            positions.find((p) => !p.department_id || String(p.department_id) === defaultDeptId) ?? positions[0];
        const defaultDob = '1995-05-15';
        createEmployeeForm.setData({
            employee_code: '',
            fingerprint_pin: '',
            full_name: '',
            email: '',
            password: '',
            date_of_birth: defaultDob,
            retirement_date: computeRetirementPreview(defaultDob),
            phone_number: '',
            address: '',
            marital_status: 'SINGLE',
            dependents_count: '0',
            department_id: defaultDeptId,
            position_id: defaultPos ? String(defaultPos.id) : '',
            work_category: 'NON_SHIFT',
            join_date: new Date().toISOString().slice(0, 10),
            status: 'PROBATION',
            salary_grade: defaultPos?.level ?? 'S1',
            bank_name: 'BCA',
            national_id_number: '',
            tax_id_number: '',
            bpjs_kesehatan: '',
            bpjs_ketenagakerjaan: '',
            bank_account_number: '',
            initial_leave_balance: '12',
        });
        createEmployeeForm.clearErrors();
        setIsCreateModalOpen(true);
    };

    const handleEmployeeCreate = (event: FormEvent<HTMLFormElement>): void => {
        event.preventDefault();

        createEmployeeForm.transform((data) => ({
            ...data,
            nik: data.employee_code,
            fingerprint_pin: data.employee_code,
            retirement_date: data.retirement_date.trim() === '' ? null : data.retirement_date,
            dependents_count: Number(data.dependents_count || 0),
            department_id: Number(data.department_id),
            position_id: Number(data.position_id),
            password: data.password.trim() === '' ? undefined : data.password,
            initial_leave_balance: data.initial_leave_balance === '' ? 12 : Number(data.initial_leave_balance),
        }));
        createEmployeeForm.post('/core-hr/employees', {
            preserveScroll: true,
            onSuccess: () => setIsCreateModalOpen(false),
        });
    };

    const openEditEmployee = (emp: EmployeeSummary): void => {
        setEditingEmployee(emp);
        const dob = emp.date_of_birth ?? '1995-05-15';
        const nikValue = emp.nik ?? emp.employee_code;
        employeeForm.setData({
            employee_code: nikValue,
            fingerprint_pin: nikValue,
            full_name: emp.full_name,
            email: emp.user?.email ?? '',
            password: '',
            date_of_birth: dob,
            retirement_date: emp.retirement_date ?? computeRetirementPreview(dob),
            phone_number: emp.phone_number ?? '',
            address: emp.address ?? '',
            marital_status: emp.marital_status ?? 'SINGLE',
            dependents_count: String(emp.dependents_count ?? 0),
            department_id: emp.department ? String(emp.department.id) : '',
            position_id: emp.position ? String(emp.position.id) : '',
            work_category: emp.work_category ?? 'NON_SHIFT',
            join_date: emp.join_date ?? '',
            status: emp.status,
            salary_grade: emp.salary_grade ?? '',
            bank_name: emp.bank_name ?? '',
            national_id_number: emp.ktp_number ?? emp.national_id_number ?? '',
            tax_id_number: emp.tax_id_number ?? '',
            bpjs_kesehatan: emp.bpjs_kesehatan ?? '',
            bpjs_ketenagakerjaan: emp.bpjs_ketenagakerjaan ?? '',
            bank_account_number: emp.bank_account_number ?? '',
            initial_leave_balance: String(emp.annual_leave_quota ?? 12),
        });
        employeeForm.clearErrors();
    };

    const handleEmployeeUpdate = (event: FormEvent<HTMLFormElement>): void => {
        event.preventDefault();
        if (!editingEmployee) {
            return;
        }

        employeeForm.transform((data) => ({
            ...data,
            nik: data.employee_code,
            fingerprint_pin: data.employee_code,
            retirement_date: data.retirement_date.trim() === '' ? null : data.retirement_date,
            dependents_count: Number(data.dependents_count || 0),
            department_id: Number(data.department_id),
            position_id: Number(data.position_id),
            initial_leave_balance:
                data.initial_leave_balance === '' ? undefined : Number(data.initial_leave_balance),
        }));
        employeeForm.put(`/core-hr/employees/${editingEmployee.id}`, {
            preserveScroll: true,
            onSuccess: () => setEditingEmployee(null),
        });
    };

    const openEditDepartment = (dept: DepartmentSummary): void => {
        setEditingDepartment(dept);
        departmentForm.setData({
            code: dept.code,
            name: dept.name,
            parent_id: dept.parent_id ? String(dept.parent_id) : 'none',
            description: dept.description ?? '',
        });
        departmentForm.clearErrors();
    };

    const handleDepartmentUpdate = (event: FormEvent<HTMLFormElement>): void => {
        event.preventDefault();
        if (!editingDepartment) {
            return;
        }

        departmentForm.transform((data) => ({
            ...data,
            parent_id: data.parent_id === 'none' || data.parent_id === '' ? null : Number(data.parent_id),
        }));
        departmentForm.put(`/core-hr/departments/${editingDepartment.id}`, {
            preserveScroll: true,
            onSuccess: () => setEditingDepartment(null),
        });
    };

    const openEditPosition = (pos: PositionSummary): void => {
        setEditingPosition(pos);
        positionForm.setData({
            department_id: pos.department_id ? String(pos.department_id) : '',
            code: pos.code,
            title: pos.title,
            level: pos.level,
            base_salary_min: pos.base_salary_min ?? '',
            base_salary_max: pos.base_salary_max ?? '',
        });
        positionForm.clearErrors();
    };

    const handlePositionUpdate = (event: FormEvent<HTMLFormElement>): void => {
        event.preventDefault();
        if (!editingPosition) {
            return;
        }

        positionForm.transform((data) => ({
            ...data,
            department_id: data.department_id === '' ? null : Number(data.department_id),
            base_salary_min: data.base_salary_min === '' ? null : data.base_salary_min,
            base_salary_max: data.base_salary_max === '' ? null : data.base_salary_max,
        }));
        positionForm.put(`/core-hr/positions/${editingPosition.id}`, {
            preserveScroll: true,
            onSuccess: () => setEditingPosition(null),
        });
    };

    const openEditLeaveType = (leaveType: LeaveTypeMasterItem): void => {
        setEditingLeaveType(leaveType);
        leaveTypeForm.setData({
            code: leaveType.code,
            name: leaveType.name,
            default_quota_days: String(leaveType.default_quota_days),
            is_paid: leaveType.is_paid,
            requires_attachment: leaveType.requires_attachment,
        });
        leaveTypeForm.clearErrors();
    };

    const handleLeaveTypeUpdate = (event: FormEvent<HTMLFormElement>): void => {
        event.preventDefault();
        if (!editingLeaveType) {
            return;
        }

        leaveTypeForm.transform((data) => ({
            ...data,
            default_quota_days: Number(data.default_quota_days),
        }));
        leaveTypeForm.put(`/attendance/leave-types/${editingLeaveType.id}`, {
            preserveScroll: true,
            onSuccess: () => setEditingLeaveType(null),
        });
    };

    const filteredCreatePositions = positions.filter(
        (pos) =>
            !pos.department_id ||
            !createEmployeeForm.data.department_id ||
            String(pos.department_id) === createEmployeeForm.data.department_id,
    );

    const filteredPositions = positions.filter(
        (pos) =>
            !pos.department_id ||
            !employeeForm.data.department_id ||
            String(pos.department_id) === employeeForm.data.department_id,
    );

    const createEmpErrors = createEmployeeForm.errors as Record<string, string | undefined>;
    const empErrors = employeeForm.errors as Record<string, string | undefined>;
    const deptErrors = departmentForm.errors as Record<string, string | undefined>;
    const posErrors = positionForm.errors as Record<string, string | undefined>;
    const leaveErrors = leaveTypeForm.errors as Record<string, string | undefined>;

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Employee & Master Data" />

            <div className="flex flex-1 flex-col gap-6 p-6">
                <div className="flex flex-col justify-between gap-4 sm:flex-row sm:items-center">
                    <div>
                        <h1 className="text-2xl font-semibold tracking-tight">Organization &amp; Employee Master Data</h1>
                        <p className="text-muted-foreground text-sm">
                            Manage employee records, retirement age (55y) schedules, family tax status, and master data.
                        </p>
                    </div>

                    <div className="flex flex-wrap gap-2">
                        <Button
                            type="button"
                            size="sm"
                            variant={activeTab === 'employees' ? 'default' : 'outline'}
                            onClick={() => setActiveTab('employees')}
                        >
                            <Users className="size-4" />
                            Employees ({employees.data.length})
                        </Button>
                        <Button
                            type="button"
                            size="sm"
                            variant={activeTab === 'departments' ? 'default' : 'outline'}
                            onClick={() => setActiveTab('departments')}
                        >
                            <Building2 className="size-4" />
                            Departments ({departments.length})
                        </Button>
                        <Button
                            type="button"
                            size="sm"
                            variant={activeTab === 'positions' ? 'default' : 'outline'}
                            onClick={() => setActiveTab('positions')}
                        >
                            <Briefcase className="size-4" />
                            Positions ({positions.length})
                        </Button>
                        <Button
                            type="button"
                            size="sm"
                            variant={activeTab === 'leave-types' ? 'default' : 'outline'}
                            onClick={() => setActiveTab('leave-types')}
                        >
                            <CalendarCog className="size-4" />
                            Leave Types ({leaveTypes.length})
                        </Button>
                    </div>
                </div>

                {flash?.success && (
                    <Alert className="border-emerald-500/40 bg-emerald-500/10 text-emerald-800 dark:text-emerald-300">
                        <CheckCircle2 className="size-4 text-emerald-600 dark:text-emerald-400" />
                        <AlertTitle>Updated</AlertTitle>
                        <AlertDescription>{flash.success}</AlertDescription>
                    </Alert>
                )}

                {activeTab === 'employees' && (
                    <Card>
                        <CardHeader className="flex flex-col justify-between gap-3 sm:flex-row sm:items-center">
                            <div>
                                <CardTitle>Employee Directory</CardTitle>
                                <CardDescription>
                                    Organization master directory, retirement tracking (55 years), and PPh 21 family tax status.
                                </CardDescription>
                            </div>
                            {canManage && (
                                <div className="flex flex-wrap items-center gap-2">
                                    <Button type="button" variant="outline" size="sm" asChild>
                                        <a href="/core-hr/employees/import-template?format=xlsx">
                                            <Download className="size-4" />
                                            Download Template Excel/CSV
                                        </a>
                                    </Button>
                                    <Button type="button" variant="outline" size="sm" onClick={() => setIsImportModalOpen(true)}>
                                        <Upload className="size-4" />
                                        Import Excel / CSV
                                    </Button>
                                    <Button type="button" size="sm" onClick={openCreateEmployeeModal}>
                                        <UserPlus className="size-4" />
                                        Add Employee
                                    </Button>
                                </div>
                            )}
                        </CardHeader>
                        <CardContent className="p-0">
                            <div className="overflow-x-auto border-t">
                                <table className="w-full text-left text-sm">
                                    <thead className="bg-muted/50 border-b text-xs uppercase">
                                        <tr>
                                            <th className="px-4 py-3">NIK</th>
                                            <th className="px-4 py-3">Employee &amp; Contact</th>
                                            <th className="px-4 py-3">Department &amp; Position</th>
                                            <th className="px-4 py-3">Kategori Kerja</th>
                                            <th className="px-4 py-3">Age &amp; Retirement (55y)</th>
                                            <th className="px-4 py-3">Family / PTKP</th>
                                            <th className="px-4 py-3">Status</th>
                                            <th className="px-4 py-3 text-right">Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y">
                                        {employees.data.length === 0 ? (
                                            <tr>
                                                <td colSpan={8} className="text-muted-foreground px-4 py-8 text-center">
                                                    No employee records found.
                                                </td>
                                            </tr>
                                        ) : (
                                            employees.data.map((employee) => (
                                                <tr key={employee.id} className="hover:bg-muted/30 transition-colors">
                                                    <td className="px-4 py-3 font-mono text-xs">
                                                        <p className="font-semibold">{employee.nik ?? employee.employee_code}</p>
                                                        <p className="text-muted-foreground text-[11px]">
                                                            PIN: {employee.fingerprint_pin ?? employee.employee_code}
                                                        </p>
                                                    </td>
                                                    <td className="px-4 py-3">
                                                        <p className="font-medium">{employee.full_name}</p>
                                                        {employee.user?.email && (
                                                            <p className="text-muted-foreground text-xs">{employee.user.email}</p>
                                                        )}
                                                        {employee.phone_number && (
                                                            <p className="text-muted-foreground mt-0.5 inline-flex items-center gap-1 text-xs">
                                                                <Phone className="size-3" />
                                                                {employee.phone_number}
                                                            </p>
                                                        )}
                                                    </td>
                                                    <td className="px-4 py-3">
                                                        <p className="font-medium">{employee.department?.name ?? '-'}</p>
                                                        <p className="text-muted-foreground text-xs">
                                                            {employee.position?.title ?? '-'}
                                                            {employee.salary_grade ? ` (${employee.salary_grade})` : ''}
                                                        </p>
                                                    </td>
                                                    <td className="px-4 py-3">
                                                        <Badge
                                                            variant={employee.work_category === 'SHIFT' ? 'default' : 'secondary'}
                                                            className="font-medium"
                                                        >
                                                            {employee.work_category === 'SHIFT' ? 'Shift' : 'Non Shift'}
                                                        </Badge>
                                                    </td>
                                                    <td className="px-4 py-3">
                                                        <div className="flex flex-col gap-1">
                                                            <p className="font-medium">
                                                                {employee.age !== null ? `${employee.age} thn` : '-'}
                                                                {employee.retirement_date && (
                                                                    <span className="text-muted-foreground ml-1.5 font-mono text-xs">
                                                                        (Pensiun: {employee.retirement_date})
                                                                    </span>
                                                                )}
                                                            </p>
                                                            {isApproachingRetirement(employee) && (
                                                                <Badge
                                                                    variant="outline"
                                                                    className="w-fit gap-1 border-amber-500/40 bg-amber-500/10 text-amber-700 dark:text-amber-300"
                                                                >
                                                                    <AlertTriangle className="size-3" />
                                                                    Mendekati Pensiun ({employee.days_until_retirement} hari)
                                                                </Badge>
                                                            )}
                                                        </div>
                                                    </td>
                                                    <td className="px-4 py-3">
                                                        <div className="flex flex-col gap-1">
                                                            <Badge variant="secondary" className="w-fit font-mono text-xs">
                                                                {formatPtkpCode(employee.marital_status ?? 'SINGLE', employee.dependents_count ?? 0)}
                                                            </Badge>
                                                            <span className="text-muted-foreground text-xs">
                                                                {employee.marital_status ?? 'SINGLE'} • {employee.dependents_count ?? 0} anak
                                                            </span>
                                                        </div>
                                                    </td>
                                                    <td className="px-4 py-3">
                                                        <Badge variant="outline">{employee.status}</Badge>
                                                    </td>
                                                    <td className="px-4 py-3 text-right">
                                                        <div className="flex items-center justify-end gap-2">
                                                            <Button
                                                                type="button"
                                                                variant="ghost"
                                                                size="sm"
                                                                onClick={() => setViewingEmployee(employee)}
                                                            >
                                                                <Eye className="size-3.5" />
                                                                Profile
                                                            </Button>
                                                            {canManage && (
                                                                <Button
                                                                    type="button"
                                                                    variant="outline"
                                                                    size="sm"
                                                                    onClick={() => openEditEmployee(employee)}
                                                                >
                                                                    <Pencil className="size-3.5" />
                                                                    Edit
                                                                </Button>
                                                            )}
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

                {activeTab === 'departments' && (
                    <Card>
                        <CardHeader>
                            <CardTitle>Departments Master Data</CardTitle>
                            <CardDescription>
                                Hierarchical organizational units and reporting lines.
                            </CardDescription>
                        </CardHeader>
                        <CardContent className="p-0">
                            <div className="overflow-x-auto border-t">
                                <table className="w-full text-left text-sm">
                                    <thead className="bg-muted/50 border-b text-xs uppercase">
                                        <tr>
                                            <th className="px-4 py-3">Code</th>
                                            <th className="px-4 py-3">Department Name</th>
                                            <th className="px-4 py-3">Description</th>
                                            {canManage && <th className="px-4 py-3 text-right">Actions</th>}
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y">
                                        {departments.map((dept) => (
                                            <tr key={dept.id} className="hover:bg-muted/30 transition-colors">
                                                <td className="px-4 py-3 font-mono text-xs font-medium">{dept.code}</td>
                                                <td className="px-4 py-3 font-medium">{dept.name}</td>
                                                <td className="text-muted-foreground px-4 py-3">{dept.description ?? '-'}</td>
                                                {canManage && (
                                                    <td className="px-4 py-3 text-right">
                                                        <Button
                                                            type="button"
                                                            variant="outline"
                                                            size="sm"
                                                            onClick={() => openEditDepartment(dept)}
                                                        >
                                                            <Pencil className="size-3.5" />
                                                            Edit
                                                        </Button>
                                                    </td>
                                                )}
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        </CardContent>
                    </Card>
                )}

                {activeTab === 'positions' && (
                    <Card>
                        <CardHeader>
                            <CardTitle>Job Positions &amp; Grades</CardTitle>
                            <CardDescription>
                                Structural job titles, grade levels, and reference base salary bands.
                            </CardDescription>
                        </CardHeader>
                        <CardContent className="p-0">
                            <div className="overflow-x-auto border-t">
                                <table className="w-full text-left text-sm">
                                    <thead className="bg-muted/50 border-b text-xs uppercase">
                                        <tr>
                                            <th className="px-4 py-3">Code</th>
                                            <th className="px-4 py-3">Position Title</th>
                                            <th className="px-4 py-3">Level / Grade</th>
                                            <th className="px-4 py-3">Salary Range (IDR)</th>
                                            {canManage && <th className="px-4 py-3 text-right">Actions</th>}
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y">
                                        {positions.map((pos) => (
                                            <tr key={pos.id} className="hover:bg-muted/30 transition-colors">
                                                <td className="px-4 py-3 font-mono text-xs font-medium">{pos.code}</td>
                                                <td className="px-4 py-3 font-medium">{pos.title}</td>
                                                <td className="px-4 py-3">
                                                    <Badge variant="secondary">{pos.level}</Badge>
                                                </td>
                                                <td className="px-4 py-3 font-mono text-xs">
                                                    {pos.base_salary_min ?? '-'} – {pos.base_salary_max ?? '-'}
                                                </td>
                                                {canManage && (
                                                    <td className="px-4 py-3 text-right">
                                                        <Button
                                                            type="button"
                                                            variant="outline"
                                                            size="sm"
                                                            onClick={() => openEditPosition(pos)}
                                                        >
                                                            <Pencil className="size-3.5" />
                                                            Edit
                                                        </Button>
                                                    </td>
                                                )}
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        </CardContent>
                    </Card>
                )}

                {activeTab === 'leave-types' && (
                    <Card>
                        <CardHeader>
                            <CardTitle>Leave Types &amp; Default Quotas</CardTitle>
                            <CardDescription>
                                Master leave categories, default annual quota days, and attachment policies.
                            </CardDescription>
                        </CardHeader>
                        <CardContent className="p-0">
                            <div className="overflow-x-auto border-t">
                                <table className="w-full text-left text-sm">
                                    <thead className="bg-muted/50 border-b text-xs uppercase">
                                        <tr>
                                            <th className="px-4 py-3">Code</th>
                                            <th className="px-4 py-3">Leave Name</th>
                                            <th className="px-4 py-3">Default Quota</th>
                                            <th className="px-4 py-3">Paid Status</th>
                                            <th className="px-4 py-3">Attachment Policy</th>
                                            {canManage && <th className="px-4 py-3 text-right">Actions</th>}
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y">
                                        {leaveTypes.map((lt) => (
                                            <tr key={lt.id} className="hover:bg-muted/30 transition-colors">
                                                <td className="px-4 py-3 font-mono text-xs font-medium">{lt.code}</td>
                                                <td className="px-4 py-3 font-medium">{lt.name}</td>
                                                <td className="px-4 py-3">{lt.default_quota_days} days</td>
                                                <td className="px-4 py-3">
                                                    <Badge variant={lt.is_paid ? 'default' : 'secondary'}>
                                                        {lt.is_paid ? 'Paid' : 'Unpaid'}
                                                    </Badge>
                                                </td>
                                                <td className="px-4 py-3 text-xs">
                                                    {lt.requires_attachment ? 'Required' : 'Optional'}
                                                </td>
                                                {canManage && (
                                                    <td className="px-4 py-3 text-right">
                                                        <Button
                                                            type="button"
                                                            variant="outline"
                                                            size="sm"
                                                            onClick={() => openEditLeaveType(lt)}
                                                        >
                                                            <Pencil className="size-3.5" />
                                                            Edit
                                                        </Button>
                                                    </td>
                                                )}
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        </CardContent>
                    </Card>
                )}
            </div>

            {/* View Employee Profile & Contact/Family/Retirement Summary Modal */}
            <Dialog open={viewingEmployee !== null} onOpenChange={(open) => !open && setViewingEmployee(null)}>
                <DialogContent className="sm:max-w-lg">
                    {viewingEmployee && (
                        <div className="flex flex-col gap-4">
                            <DialogHeader>
                                <div className="flex items-center justify-between gap-2">
                                    <DialogTitle>{viewingEmployee.full_name}</DialogTitle>
                                    {isApproachingRetirement(viewingEmployee) && (
                                        <Badge
                                            variant="outline"
                                            className="border-amber-500/40 bg-amber-500/10 text-amber-700 dark:text-amber-300"
                                        >
                                            Mendekati Pensiun ({viewingEmployee.days_until_retirement} hari)
                                        </Badge>
                                    )}
                                </div>
                                <DialogDescription>
                                    NIK: {viewingEmployee.nik ?? viewingEmployee.employee_code} • {viewingEmployee.department?.name ?? '-'} ({viewingEmployee.position?.title ?? '-'})
                                </DialogDescription>
                            </DialogHeader>

                            <div className="grid gap-3 rounded-lg border p-4 text-sm">
                                <p className="text-muted-foreground text-xs font-semibold uppercase">
                                    Personal, Age &amp; Retirement Information (Usia Pensiun 55 Tahun)
                                </p>
                                <div className="grid grid-cols-2 gap-3">
                                    <div>
                                        <p className="text-muted-foreground text-xs">Date of Birth / Age</p>
                                        <p className="font-mono text-xs font-medium">
                                            {viewingEmployee.date_of_birth ?? '-'} ({viewingEmployee.age ?? '-'} tahun)
                                        </p>
                                    </div>
                                    <div>
                                        <p className="text-muted-foreground text-xs">Retirement Date (+55y)</p>
                                        <p className="font-mono text-xs font-semibold">
                                            {viewingEmployee.retirement_date ?? '-'}
                                            {viewingEmployee.days_until_retirement !== null
                                                ? ` (${viewingEmployee.days_until_retirement} hari)`
                                                : ''}
                                        </p>
                                    </div>
                                    <div>
                                        <p className="text-muted-foreground text-xs">Phone Number</p>
                                        <p className="font-medium">{viewingEmployee.phone_number || '-'}</p>
                                    </div>
                                    <div>
                                        <p className="text-muted-foreground text-xs">Email</p>
                                        <p className="font-medium">{viewingEmployee.user?.email || '-'}</p>
                                    </div>
                                    <div>
                                        <p className="text-muted-foreground text-xs">Marital Status</p>
                                        <p className="font-medium">
                                            {MARITAL_STATUS_LABELS[viewingEmployee.marital_status ?? 'SINGLE']}
                                        </p>
                                    </div>
                                    <div>
                                        <p className="text-muted-foreground text-xs">Dependents (Children) &amp; PTKP</p>
                                        <p className="font-medium">
                                            {viewingEmployee.dependents_count ?? 0} Anak ({formatPtkpCode(viewingEmployee.marital_status ?? 'SINGLE', viewingEmployee.dependents_count ?? 0)})
                                        </p>
                                    </div>
                                    <div className="col-span-2">
                                        <p className="text-muted-foreground text-xs">Residential Address</p>
                                        <p className="font-medium">{viewingEmployee.address || '-'}</p>
                                    </div>
                                </div>
                            </div>

                            <div className="grid grid-cols-2 gap-3 rounded-lg border p-4 text-sm">
                                <div>
                                    <p className="text-muted-foreground text-xs">NIK (Nomor Induk Karyawan)</p>
                                    <p className="font-mono text-xs font-semibold">
                                        {viewingEmployee.nik ?? viewingEmployee.employee_code}
                                    </p>
                                </div>
                                <div>
                                    <p className="text-muted-foreground text-xs">Fingerprint PIN</p>
                                    <p className="font-mono text-xs font-medium">
                                        {viewingEmployee.fingerprint_pin ?? viewingEmployee.employee_code}
                                    </p>
                                </div>
                                <div>
                                    <p className="text-muted-foreground text-xs">Kategori Kerja</p>
                                    <Badge
                                        variant={viewingEmployee.work_category === 'SHIFT' ? 'default' : 'secondary'}
                                        className="mt-0.5"
                                    >
                                        {viewingEmployee.work_category === 'SHIFT'
                                            ? 'Shift (Rotasi 2 Mingguan)'
                                            : 'Non Shift (Reguler)'}
                                    </Badge>
                                </div>
                                <div>
                                    <p className="text-muted-foreground text-xs">Join Date</p>
                                    <p className="font-mono text-xs font-medium">{viewingEmployee.join_date}</p>
                                </div>
                                <div>
                                    <p className="text-muted-foreground text-xs">No. KTP</p>
                                    <p className="font-mono text-xs font-medium">
                                        {viewingEmployee.ktp_number ?? viewingEmployee.national_id_number ?? '-'}
                                    </p>
                                </div>
                                <div>
                                    <p className="text-muted-foreground text-xs">NPWP</p>
                                    <p className="font-mono text-xs font-medium">{viewingEmployee.tax_id_number ?? '-'}</p>
                                </div>
                                <div>
                                    <p className="text-muted-foreground text-xs">BPJS Kesehatan</p>
                                    <p className="font-mono text-xs font-medium">{viewingEmployee.bpjs_kesehatan ?? '-'}</p>
                                </div>
                                <div>
                                    <p className="text-muted-foreground text-xs">BPJS Ketenagakerjaan</p>
                                    <p className="font-mono text-xs font-medium">{viewingEmployee.bpjs_ketenagakerjaan ?? '-'}</p>
                                </div>
                                <div>
                                    <p className="text-muted-foreground text-xs">Bank Name</p>
                                    <p className="font-medium">{viewingEmployee.bank_name ?? '-'}</p>
                                </div>
                                <div>
                                    <p className="text-muted-foreground text-xs">Salary Grade</p>
                                    <p className="font-medium">{viewingEmployee.salary_grade ?? '-'}</p>
                                </div>
                                <div className="col-span-2 border-t pt-2">
                                    <p className="text-muted-foreground text-xs">Saldo Cuti Tahunan (Tahun Berjalan)</p>
                                    <p className="font-mono text-xs font-semibold text-emerald-600 dark:text-emerald-400">
                                        Sisa: {viewingEmployee.annual_leave_remaining ?? viewingEmployee.annual_leave_quota ?? 12} hari (Jatah Awal:{' '}
                                        {viewingEmployee.annual_leave_quota ?? 12} hari • Terpakai: {viewingEmployee.annual_leave_used ?? 0} hari)
                                    </p>
                                </div>
                            </div>

                            <DialogFooter>
                                <Button type="button" variant="outline" onClick={() => setViewingEmployee(null)}>
                                    Close
                                </Button>
                                {canManage && (
                                    <Button
                                        type="button"
                                        onClick={() => {
                                            const target = viewingEmployee;
                                            setViewingEmployee(null);
                                            openEditEmployee(target);
                                        }}
                                    >
                                        <Pencil className="size-3.5" />
                                        Edit Employee
                                    </Button>
                                )}
                            </DialogFooter>
                        </div>
                    )}
                </DialogContent>
            </Dialog>

            {/* Create New Employee Modal */}
            <Dialog open={isCreateModalOpen} onOpenChange={setIsCreateModalOpen}>
                <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-2xl">
                    <form onSubmit={handleEmployeeCreate} className="flex flex-col gap-4">
                        <DialogHeader>
                            <DialogTitle>Onboard New Employee</DialogTitle>
                            <DialogDescription>
                                Create a new employee profile. Retirement date is automatically calculated as Date of Birth + 55 years.
                            </DialogDescription>
                        </DialogHeader>

                        {createEmpErrors.domain && (
                            <Alert variant="destructive">
                                <AlertCircle className="size-4" />
                                <AlertTitle>Validation Error</AlertTitle>
                                <AlertDescription>{createEmpErrors.domain}</AlertDescription>
                            </Alert>
                        )}

                        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <div className="grid gap-2">
                                <Label htmlFor="new_emp_code">NIK (Nomor Induk Karyawan)</Label>
                                <Input
                                    id="new_emp_code"
                                    value={createEmployeeForm.data.employee_code}
                                    onChange={(e) => {
                                        const nikVal = e.target.value;
                                        createEmployeeForm.setData((prev) => ({
                                            ...prev,
                                            employee_code: nikVal,
                                            fingerprint_pin: nikVal,
                                        }));
                                    }}
                                    placeholder="Contoh: 20260011"
                                    required
                                />
                                {createEmpErrors.employee_code && (
                                    <p className="text-destructive text-xs">{createEmpErrors.employee_code}</p>
                                )}
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="new_emp_name">Full Name</Label>
                                <Input
                                    id="new_emp_name"
                                    value={createEmployeeForm.data.full_name}
                                    onChange={(e) => createEmployeeForm.setData('full_name', e.target.value)}
                                    required
                                />
                                {createEmpErrors.full_name && (
                                    <p className="text-destructive text-xs">{createEmpErrors.full_name}</p>
                                )}
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="new_fingerprint_pin">Fingerprint PIN (Otomatis = NIK)</Label>
                                <Input
                                    id="new_fingerprint_pin"
                                    value={createEmployeeForm.data.fingerprint_pin}
                                    readOnly
                                    className="bg-muted text-muted-foreground cursor-not-allowed font-mono"
                                    placeholder="Otomatis mengikuti NIK"
                                />
                                <p className="text-muted-foreground text-xs">
                                    Otomatis terisi sama persis dengan NIK untuk sinkronisasi mesin absensi.
                                </p>
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="new_emp_dob">Tanggal Lahir (Date of Birth)</Label>
                                <Input
                                    id="new_emp_dob"
                                    type="date"
                                    value={createEmployeeForm.data.date_of_birth}
                                    onChange={(e) => {
                                        const dob = e.target.value;
                                        createEmployeeForm.setData((prev) => ({
                                            ...prev,
                                            date_of_birth: dob,
                                            retirement_date: computeRetirementPreview(dob),
                                        }));
                                    }}
                                    required
                                />
                                {createEmpErrors.date_of_birth && (
                                    <p className="text-destructive text-xs">{createEmpErrors.date_of_birth}</p>
                                )}
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="new_emp_retirement">
                                    Tanggal Pensiun (+55 Tahun Auto / Override)
                                </Label>
                                <Input
                                    id="new_emp_retirement"
                                    type="date"
                                    value={createEmployeeForm.data.retirement_date}
                                    onChange={(e) => createEmployeeForm.setData('retirement_date', e.target.value)}
                                />
                                {createEmpErrors.retirement_date && (
                                    <p className="text-destructive text-xs">{createEmpErrors.retirement_date}</p>
                                )}
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="new_emp_email">Account Email</Label>
                                <Input
                                    id="new_emp_email"
                                    type="email"
                                    value={createEmployeeForm.data.email}
                                    onChange={(e) => createEmployeeForm.setData('email', e.target.value)}
                                    required
                                />
                                {createEmpErrors.email && <p className="text-destructive text-xs">{createEmpErrors.email}</p>}
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="new_emp_phone">Nomor Telepon (Phone Number)</Label>
                                <Input
                                    id="new_emp_phone"
                                    value={createEmployeeForm.data.phone_number}
                                    onChange={(e) => createEmployeeForm.setData('phone_number', e.target.value)}
                                    placeholder="0812xxxxxxxx"
                                />
                                {createEmpErrors.phone_number && (
                                    <p className="text-destructive text-xs">{createEmpErrors.phone_number}</p>
                                )}
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="new_emp_marital">Status Pernikahan (Marital Status)</Label>
                                <Select
                                    value={createEmployeeForm.data.marital_status}
                                    onValueChange={(value) => createEmployeeForm.setData('marital_status', value as MaritalStatus)}
                                >
                                    <SelectTrigger id="new_emp_marital">
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="SINGLE">Belum Menikah (SINGLE)</SelectItem>
                                        <SelectItem value="MARRIED">Menikah (MARRIED)</SelectItem>
                                        <SelectItem value="DIVORCED">Cerai Hidup (DIVORCED)</SelectItem>
                                        <SelectItem value="WIDOWED">Cerai Mati (WIDOWED)</SelectItem>
                                    </SelectContent>
                                </Select>
                                {createEmpErrors.marital_status && (
                                    <p className="text-destructive text-xs">{createEmpErrors.marital_status}</p>
                                )}
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="new_emp_dependents">Jumlah Anak / Tanggungan (Dependents)</Label>
                                <Input
                                    id="new_emp_dependents"
                                    type="number"
                                    min={0}
                                    max={20}
                                    value={createEmployeeForm.data.dependents_count}
                                    onChange={(e) => createEmployeeForm.setData('dependents_count', e.target.value)}
                                    required
                                />
                                {createEmpErrors.dependents_count && (
                                    <p className="text-destructive text-xs">{createEmpErrors.dependents_count}</p>
                                )}
                            </div>

                            <div className="grid gap-2 sm:col-span-2">
                                <Label htmlFor="new_emp_address">Alamat Lengkap (Address)</Label>
                                <textarea
                                    id="new_emp_address"
                                    rows={2}
                                    value={createEmployeeForm.data.address}
                                    onChange={(e) => createEmployeeForm.setData('address', e.target.value)}
                                    placeholder="Jl. Jenderal Sudirman No. ..."
                                    className="border-input placeholder:text-muted-foreground focus-visible:border-ring focus-visible:ring-ring/50 flex w-full rounded-md border bg-transparent px-3 py-2 text-sm shadow-xs outline-none focus-visible:ring-[3px]"
                                />
                                {createEmpErrors.address && <p className="text-destructive text-xs">{createEmpErrors.address}</p>}
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="new_emp_department">Department</Label>
                                <Select
                                    value={createEmployeeForm.data.department_id}
                                    onValueChange={(value) => {
                                        createEmployeeForm.setData('department_id', value);
                                        const firstDeptPos = positions.find(
                                            (p) => !p.department_id || String(p.department_id) === value,
                                        );
                                        if (firstDeptPos) {
                                            createEmployeeForm.setData('position_id', String(firstDeptPos.id));
                                        }
                                    }}
                                >
                                    <SelectTrigger id="new_emp_department">
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {departments.map((dept) => (
                                            <SelectItem key={dept.id} value={String(dept.id)}>
                                                {dept.name} ({dept.code})
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="new_emp_position">Position / Title</Label>
                                <Select
                                    value={createEmployeeForm.data.position_id}
                                    onValueChange={(value) => createEmployeeForm.setData('position_id', value)}
                                >
                                    <SelectTrigger id="new_emp_position">
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {filteredCreatePositions.map((pos) => (
                                            <SelectItem key={pos.id} value={String(pos.id)}>
                                                {pos.title} ({pos.level})
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="new_emp_work_category">Kategori Kerja (Wajib)</Label>
                                <Select
                                    value={createEmployeeForm.data.work_category}
                                    onValueChange={(value) =>
                                        createEmployeeForm.setData('work_category', value as WorkCategory)
                                    }
                                    required
                                >
                                    <SelectTrigger id="new_emp_work_category">
                                        <SelectValue placeholder="Pilih Kategori Kerja" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="NON_SHIFT">Non Shift (Jadwal Reguler)</SelectItem>
                                        <SelectItem value="SHIFT">Shift (Rotasi 2 Mingguan)</SelectItem>
                                    </SelectContent>
                                </Select>
                                {createEmpErrors.work_category && (
                                    <p className="text-destructive text-xs">{createEmpErrors.work_category}</p>
                                )}
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="new_emp_join_date">Join Date</Label>
                                <Input
                                    id="new_emp_join_date"
                                    type="date"
                                    value={createEmployeeForm.data.join_date}
                                    onChange={(e) => createEmployeeForm.setData('join_date', e.target.value)}
                                    required
                                />
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="new_emp_status">Employment Status</Label>
                                <Select
                                    value={createEmployeeForm.data.status}
                                    onValueChange={(value) => createEmployeeForm.setData('status', value as EmploymentStatus)}
                                >
                                    <SelectTrigger id="new_emp_status">
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="PROBATION">PROBATION</SelectItem>
                                        <SelectItem value="PERMANENT">PERMANENT (PKWTT)</SelectItem>
                                        <SelectItem value="CONTRACT">CONTRACT (PKWT)</SelectItem>
                                        <SelectItem value="RETIRED">RETIRED</SelectItem>
                                    </SelectContent>
                                </Select>
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="new_emp_ktp">No. KTP (16 Digit)</Label>
                                <Input
                                    id="new_emp_ktp"
                                    value={createEmployeeForm.data.national_id_number}
                                    onChange={(e) => createEmployeeForm.setData('national_id_number', e.target.value)}
                                    placeholder="3174xxxxxxxxxxxx"
                                />
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="new_emp_npwp">No. NPWP</Label>
                                <Input
                                    id="new_emp_npwp"
                                    value={createEmployeeForm.data.tax_id_number}
                                    onChange={(e) => createEmployeeForm.setData('tax_id_number', e.target.value)}
                                />
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="new_emp_bpjs_kes">No. BPJS Kesehatan</Label>
                                <Input
                                    id="new_emp_bpjs_kes"
                                    value={createEmployeeForm.data.bpjs_kesehatan}
                                    onChange={(e) => createEmployeeForm.setData('bpjs_kesehatan', e.target.value)}
                                />
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="new_emp_bpjs_tk">No. BPJS Ketenagakerjaan</Label>
                                <Input
                                    id="new_emp_bpjs_tk"
                                    value={createEmployeeForm.data.bpjs_ketenagakerjaan}
                                    onChange={(e) => createEmployeeForm.setData('bpjs_ketenagakerjaan', e.target.value)}
                                />
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="new_emp_bank_name">Nama Bank</Label>
                                <Input
                                    id="new_emp_bank_name"
                                    value={createEmployeeForm.data.bank_name}
                                    onChange={(e) => createEmployeeForm.setData('bank_name', e.target.value)}
                                />
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="new_emp_bank_acc">No. Rekening</Label>
                                <Input
                                    id="new_emp_bank_acc"
                                    value={createEmployeeForm.data.bank_account_number}
                                    onChange={(e) => createEmployeeForm.setData('bank_account_number', e.target.value)}
                                />
                            </div>

                            <div className="grid gap-2 sm:col-span-2">
                                <Label htmlFor="new_emp_leave_balance">
                                    Saldo Awal Cuti Tahunan (Initial Annual Leave Quota — Hari)
                                </Label>
                                <Input
                                    id="new_emp_leave_balance"
                                    type="number"
                                    step="0.5"
                                    min={0}
                                    max={365}
                                    value={createEmployeeForm.data.initial_leave_balance}
                                    onChange={(e) =>
                                        createEmployeeForm.setData('initial_leave_balance', e.target.value)
                                    }
                                    required
                                />
                                <p className="text-muted-foreground text-xs">
                                    Default 12 hari (mendukung desimal 0.5 hari). Otomatis tercatat ke tabel saldo cuti tahun berjalan.
                                </p>
                                {createEmpErrors.initial_leave_balance && (
                                    <p className="text-destructive text-xs">
                                        {createEmpErrors.initial_leave_balance}
                                    </p>
                                )}
                            </div>
                        </div>

                        <DialogFooter className="pt-2">
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setIsCreateModalOpen(false)}
                                disabled={createEmployeeForm.processing}
                            >
                                Cancel
                            </Button>
                            <Button type="submit" disabled={createEmployeeForm.processing}>
                                {createEmployeeForm.processing ? 'Saving...' : 'Create Employee'}
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            {/* Edit Employee Modal */}
            <Dialog open={editingEmployee !== null} onOpenChange={(open) => !open && setEditingEmployee(null)}>
                <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-2xl">
                    <form onSubmit={handleEmployeeUpdate} className="flex flex-col gap-4">
                        <DialogHeader>
                            <DialogTitle>Edit Employee — {editingEmployee?.full_name}</DialogTitle>
                            <DialogDescription>
                                Update organization placement, date of birth (+55y retirement preview), contact address, and encrypted PII.
                            </DialogDescription>
                        </DialogHeader>

                        {empErrors.domain && (
                            <Alert variant="destructive">
                                <AlertCircle className="size-4" />
                                <AlertTitle>Validation Error</AlertTitle>
                                <AlertDescription>{empErrors.domain}</AlertDescription>
                            </Alert>
                        )}

                        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <div className="grid gap-2">
                                <Label htmlFor="emp_code">NIK (Nomor Induk Karyawan)</Label>
                                <Input
                                    id="emp_code"
                                    value={employeeForm.data.employee_code}
                                    onChange={(e) => {
                                        const nikVal = e.target.value;
                                        employeeForm.setData((prev) => ({
                                            ...prev,
                                            employee_code: nikVal,
                                            fingerprint_pin: nikVal,
                                        }));
                                    }}
                                    required
                                />
                                {empErrors.employee_code && <p className="text-destructive text-xs">{empErrors.employee_code}</p>}
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="emp_full_name">Full Name</Label>
                                <Input
                                    id="emp_full_name"
                                    value={employeeForm.data.full_name}
                                    onChange={(e) => employeeForm.setData('full_name', e.target.value)}
                                    required
                                />
                                {empErrors.full_name && <p className="text-destructive text-xs">{empErrors.full_name}</p>}
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="emp_fingerprint_pin">Fingerprint PIN (Otomatis = NIK)</Label>
                                <Input
                                    id="emp_fingerprint_pin"
                                    value={employeeForm.data.fingerprint_pin}
                                    readOnly
                                    className="bg-muted text-muted-foreground cursor-not-allowed font-mono"
                                    placeholder="Otomatis mengikuti NIK"
                                />
                                <p className="text-muted-foreground text-xs">
                                    Otomatis disinkronkan sama dengan NIK saat disimpan.
                                </p>
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="emp_dob">Tanggal Lahir (Date of Birth)</Label>
                                <Input
                                    id="emp_dob"
                                    type="date"
                                    value={employeeForm.data.date_of_birth}
                                    onChange={(e) => {
                                        const dob = e.target.value;
                                        employeeForm.setData((prev) => ({
                                            ...prev,
                                            date_of_birth: dob,
                                            retirement_date: computeRetirementPreview(dob),
                                        }));
                                    }}
                                    required
                                />
                                {empErrors.date_of_birth && <p className="text-destructive text-xs">{empErrors.date_of_birth}</p>}
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="emp_retirement">Tanggal Pensiun (+55 Tahun Auto / Override)</Label>
                                <Input
                                    id="emp_retirement"
                                    type="date"
                                    value={employeeForm.data.retirement_date}
                                    onChange={(e) => employeeForm.setData('retirement_date', e.target.value)}
                                />
                                {empErrors.retirement_date && (
                                    <p className="text-destructive text-xs">{empErrors.retirement_date}</p>
                                )}
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="emp_email">Account Email</Label>
                                <Input
                                    id="emp_email"
                                    type="email"
                                    value={employeeForm.data.email}
                                    onChange={(e) => employeeForm.setData('email', e.target.value)}
                                    required
                                />
                                {empErrors.email && <p className="text-destructive text-xs">{empErrors.email}</p>}
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="emp_phone">Nomor Telepon (Phone Number)</Label>
                                <Input
                                    id="emp_phone"
                                    value={employeeForm.data.phone_number}
                                    onChange={(e) => employeeForm.setData('phone_number', e.target.value)}
                                    placeholder="0812xxxxxxxx"
                                />
                                {empErrors.phone_number && <p className="text-destructive text-xs">{empErrors.phone_number}</p>}
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="emp_marital">Status Pernikahan (Marital Status)</Label>
                                <Select
                                    value={employeeForm.data.marital_status}
                                    onValueChange={(value) => employeeForm.setData('marital_status', value as MaritalStatus)}
                                >
                                    <SelectTrigger id="emp_marital">
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="SINGLE">Belum Menikah (SINGLE)</SelectItem>
                                        <SelectItem value="MARRIED">Menikah (MARRIED)</SelectItem>
                                        <SelectItem value="DIVORCED">Cerai Hidup (DIVORCED)</SelectItem>
                                        <SelectItem value="WIDOWED">Cerai Mati (WIDOWED)</SelectItem>
                                    </SelectContent>
                                </Select>
                                {empErrors.marital_status && <p className="text-destructive text-xs">{empErrors.marital_status}</p>}
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="emp_dependents">Jumlah Anak / Tanggungan (Dependents)</Label>
                                <Input
                                    id="emp_dependents"
                                    type="number"
                                    min={0}
                                    max={20}
                                    value={employeeForm.data.dependents_count}
                                    onChange={(e) => employeeForm.setData('dependents_count', e.target.value)}
                                    required
                                />
                                {empErrors.dependents_count && (
                                    <p className="text-destructive text-xs">{empErrors.dependents_count}</p>
                                )}
                            </div>

                            <div className="grid gap-2 sm:col-span-2">
                                <Label htmlFor="emp_address">Alamat Lengkap (Address)</Label>
                                <textarea
                                    id="emp_address"
                                    rows={2}
                                    value={employeeForm.data.address}
                                    onChange={(e) => employeeForm.setData('address', e.target.value)}
                                    placeholder="Alamat tempat tinggal lengkap..."
                                    className="border-input placeholder:text-muted-foreground focus-visible:border-ring focus-visible:ring-ring/50 flex w-full rounded-md border bg-transparent px-3 py-2 text-sm shadow-xs outline-none focus-visible:ring-[3px]"
                                />
                                {empErrors.address && <p className="text-destructive text-xs">{empErrors.address}</p>}
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="emp_status">Employment Status</Label>
                                <Select
                                    value={employeeForm.data.status}
                                    onValueChange={(value) => employeeForm.setData('status', value as EmploymentStatus)}
                                >
                                    <SelectTrigger id="emp_status">
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="PROBATION">PROBATION</SelectItem>
                                        <SelectItem value="PERMANENT">PERMANENT</SelectItem>
                                        <SelectItem value="CONTRACT">CONTRACT</SelectItem>
                                        <SelectItem value="RETIRED">RETIRED</SelectItem>
                                        <SelectItem value="TERMINATED">TERMINATED</SelectItem>
                                    </SelectContent>
                                </Select>
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="emp_department">Department</Label>
                                <Select
                                    value={employeeForm.data.department_id}
                                    onValueChange={(value) => {
                                        employeeForm.setData('department_id', value);
                                        const firstDeptPos = positions.find(
                                            (p) => !p.department_id || String(p.department_id) === value,
                                        );
                                        if (firstDeptPos) {
                                            employeeForm.setData('position_id', String(firstDeptPos.id));
                                        }
                                    }}
                                >
                                    <SelectTrigger id="emp_department">
                                        <SelectValue placeholder="Select department" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {departments.map((dept) => (
                                            <SelectItem key={dept.id} value={String(dept.id)}>
                                                {dept.name} ({dept.code})
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                                {empErrors.department_id && <p className="text-destructive text-xs">{empErrors.department_id}</p>}
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="emp_position">Position / Title</Label>
                                <Select
                                    value={employeeForm.data.position_id}
                                    onValueChange={(value) => employeeForm.setData('position_id', value)}
                                >
                                    <SelectTrigger id="emp_position">
                                        <SelectValue placeholder="Select position" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {filteredPositions.map((pos) => (
                                            <SelectItem key={pos.id} value={String(pos.id)}>
                                                {pos.title} ({pos.level})
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                                {empErrors.position_id && <p className="text-destructive text-xs">{empErrors.position_id}</p>}
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="emp_work_category">Kategori Kerja (Wajib)</Label>
                                <Select
                                    value={employeeForm.data.work_category}
                                    onValueChange={(value) =>
                                        employeeForm.setData('work_category', value as WorkCategory)
                                    }
                                    required
                                >
                                    <SelectTrigger id="emp_work_category">
                                        <SelectValue placeholder="Pilih Kategori Kerja" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="NON_SHIFT">Non Shift (Jadwal Reguler)</SelectItem>
                                        <SelectItem value="SHIFT">Shift (Rotasi 2 Mingguan)</SelectItem>
                                    </SelectContent>
                                </Select>
                                {empErrors.work_category && (
                                    <p className="text-destructive text-xs">{empErrors.work_category}</p>
                                )}
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="emp_join_date">Join Date</Label>
                                <Input
                                    id="emp_join_date"
                                    type="date"
                                    value={employeeForm.data.join_date}
                                    onChange={(e) => employeeForm.setData('join_date', e.target.value)}
                                    required
                                />
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="emp_grade">Salary Grade</Label>
                                <Input
                                    id="emp_grade"
                                    value={employeeForm.data.salary_grade}
                                    onChange={(e) => employeeForm.setData('salary_grade', e.target.value)}
                                    placeholder="e.g. M1, S3, S2, OP"
                                />
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="emp_bank_name">Bank Name</Label>
                                <Input
                                    id="emp_bank_name"
                                    value={employeeForm.data.bank_name}
                                    onChange={(e) => employeeForm.setData('bank_name', e.target.value)}
                                    placeholder="Leave blank to keep existing"
                                />
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="emp_nik">No. KTP (16 Digit - Encrypted)</Label>
                                <Input
                                    id="emp_nik"
                                    value={employeeForm.data.national_id_number}
                                    onChange={(e) => employeeForm.setData('national_id_number', e.target.value)}
                                    placeholder="Leave blank to keep existing"
                                />
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="emp_npwp">No. NPWP (Encrypted)</Label>
                                <Input
                                    id="emp_npwp"
                                    value={employeeForm.data.tax_id_number}
                                    onChange={(e) => employeeForm.setData('tax_id_number', e.target.value)}
                                    placeholder="Leave blank to keep existing"
                                />
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="emp_bpjs_kes">No. BPJS Kesehatan</Label>
                                <Input
                                    id="emp_bpjs_kes"
                                    value={employeeForm.data.bpjs_kesehatan}
                                    onChange={(e) => employeeForm.setData('bpjs_kesehatan', e.target.value)}
                                    placeholder="Nomor kartu BPJS Kesehatan"
                                />
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="emp_bpjs_tk">No. BPJS Ketenagakerjaan</Label>
                                <Input
                                    id="emp_bpjs_tk"
                                    value={employeeForm.data.bpjs_ketenagakerjaan}
                                    onChange={(e) => employeeForm.setData('bpjs_ketenagakerjaan', e.target.value)}
                                    placeholder="Nomor KPJ BPJS Ketenagakerjaan"
                                />
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="emp_bank_acc">Bank Account Number (Encrypted)</Label>
                                <Input
                                    id="emp_bank_acc"
                                    value={employeeForm.data.bank_account_number}
                                    onChange={(e) => employeeForm.setData('bank_account_number', e.target.value)}
                                    placeholder="Leave blank to keep existing"
                                />
                            </div>

                            <div className="grid gap-2 sm:col-span-2">
                                <Label htmlFor="emp_leave_balance">
                                    Saldo Awal / Jatah Cuti Tahunan (Annual Leave Quota — Hari)
                                </Label>
                                <Input
                                    id="emp_leave_balance"
                                    type="number"
                                    step="0.5"
                                    min={0}
                                    max={365}
                                    value={employeeForm.data.initial_leave_balance}
                                    onChange={(e) =>
                                        employeeForm.setData('initial_leave_balance', e.target.value)
                                    }
                                />
                                <p className="text-muted-foreground text-xs">
                                    Terpakai saat ini: {editingEmployee?.annual_leave_used ?? 0} hari • Pending:{' '}
                                    {editingEmployee?.annual_leave_pending ?? 0} hari • Mendukung angka desimal 0.5 hari.
                                </p>
                                {empErrors.initial_leave_balance && (
                                    <p className="text-destructive text-xs">{empErrors.initial_leave_balance}</p>
                                )}
                            </div>
                        </div>

                        <DialogFooter className="pt-2">
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setEditingEmployee(null)}
                                disabled={employeeForm.processing}
                            >
                                Cancel
                            </Button>
                            <Button type="submit" disabled={employeeForm.processing}>
                                {employeeForm.processing ? 'Saving...' : 'Save Changes'}
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            {/* Edit Department Modal */}
            <Dialog open={editingDepartment !== null} onOpenChange={(open) => !open && setEditingDepartment(null)}>
                <DialogContent className="sm:max-w-md">
                    <form onSubmit={handleDepartmentUpdate} className="flex flex-col gap-4">
                        <DialogHeader>
                            <DialogTitle>Edit Department — {editingDepartment?.name}</DialogTitle>
                            <DialogDescription>
                                Update department code, display name, or parent hierarchy.
                            </DialogDescription>
                        </DialogHeader>

                        <div className="grid gap-3">
                            <div className="grid gap-2">
                                <Label htmlFor="dept_code">Department Code</Label>
                                <Input
                                    id="dept_code"
                                    value={departmentForm.data.code}
                                    onChange={(e) => departmentForm.setData('code', e.target.value)}
                                    required
                                />
                                {deptErrors.code && <p className="text-destructive text-xs">{deptErrors.code}</p>}
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="dept_name">Department Name</Label>
                                <Input
                                    id="dept_name"
                                    value={departmentForm.data.name}
                                    onChange={(e) => departmentForm.setData('name', e.target.value)}
                                    required
                                />
                                {deptErrors.name && <p className="text-destructive text-xs">{deptErrors.name}</p>}
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="dept_desc">Description</Label>
                                <Input
                                    id="dept_desc"
                                    value={departmentForm.data.description}
                                    onChange={(e) => departmentForm.setData('description', e.target.value)}
                                />
                            </div>
                        </div>

                        <DialogFooter>
                            <Button type="button" variant="outline" onClick={() => setEditingDepartment(null)}>
                                Cancel
                            </Button>
                            <Button type="submit" disabled={departmentForm.processing}>
                                {departmentForm.processing ? 'Saving...' : 'Update Department'}
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            {/* Edit Position Modal */}
            <Dialog open={editingPosition !== null} onOpenChange={(open) => !open && setEditingPosition(null)}>
                <DialogContent className="sm:max-w-md">
                    <form onSubmit={handlePositionUpdate} className="flex flex-col gap-4">
                        <DialogHeader>
                            <DialogTitle>Edit Position — {editingPosition?.title}</DialogTitle>
                            <DialogDescription>
                                Update job code, title, level grade, and reference salary range.
                            </DialogDescription>
                        </DialogHeader>

                        <div className="grid gap-3">
                            <div className="grid gap-2">
                                <Label htmlFor="pos_code">Position Code</Label>
                                <Input
                                    id="pos_code"
                                    value={positionForm.data.code}
                                    onChange={(e) => positionForm.setData('code', e.target.value)}
                                    required
                                />
                                {posErrors.code && <p className="text-destructive text-xs">{posErrors.code}</p>}
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="pos_title">Position Title</Label>
                                <Input
                                    id="pos_title"
                                    value={positionForm.data.title}
                                    onChange={(e) => positionForm.setData('title', e.target.value)}
                                    required
                                />
                                {posErrors.title && <p className="text-destructive text-xs">{posErrors.title}</p>}
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="pos_level">Grade Level</Label>
                                <Input
                                    id="pos_level"
                                    value={positionForm.data.level}
                                    onChange={(e) => positionForm.setData('level', e.target.value)}
                                    required
                                />
                            </div>

                            <div className="grid grid-cols-2 gap-3">
                                <div className="grid gap-2">
                                    <Label htmlFor="pos_min">Min Base Salary</Label>
                                    <Input
                                        id="pos_min"
                                        type="number"
                                        step="0.01"
                                        value={positionForm.data.base_salary_min}
                                        onChange={(e) => positionForm.setData('base_salary_min', e.target.value)}
                                    />
                                </div>
                                <div className="grid gap-2">
                                    <Label htmlFor="pos_max">Max Base Salary</Label>
                                    <Input
                                        id="pos_max"
                                        type="number"
                                        step="0.01"
                                        value={positionForm.data.base_salary_max}
                                        onChange={(e) => positionForm.setData('base_salary_max', e.target.value)}
                                    />
                                </div>
                            </div>
                        </div>

                        <DialogFooter>
                            <Button type="button" variant="outline" onClick={() => setEditingPosition(null)}>
                                Cancel
                            </Button>
                            <Button type="submit" disabled={positionForm.processing}>
                                {positionForm.processing ? 'Saving...' : 'Update Position'}
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            {/* Edit Leave Type Modal */}
            <Dialog open={editingLeaveType !== null} onOpenChange={(open) => !open && setEditingLeaveType(null)}>
                <DialogContent className="sm:max-w-md">
                    <form onSubmit={handleLeaveTypeUpdate} className="flex flex-col gap-4">
                        <DialogHeader>
                            <DialogTitle>Edit Leave Type — {editingLeaveType?.name}</DialogTitle>
                            <DialogDescription>
                                Update leave code, display name, and default annual quota days.
                            </DialogDescription>
                        </DialogHeader>

                        <div className="grid gap-3">
                            <div className="grid gap-2">
                                <Label htmlFor="lt_code">Leave Code</Label>
                                <Input
                                    id="lt_code"
                                    value={leaveTypeForm.data.code}
                                    onChange={(e) => leaveTypeForm.setData('code', e.target.value)}
                                    required
                                />
                                {leaveErrors.code && <p className="text-destructive text-xs">{leaveErrors.code}</p>}
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="lt_name">Leave Name</Label>
                                <Input
                                    id="lt_name"
                                    value={leaveTypeForm.data.name}
                                    onChange={(e) => leaveTypeForm.setData('name', e.target.value)}
                                    required
                                />
                                {leaveErrors.name && <p className="text-destructive text-xs">{leaveErrors.name}</p>}
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="lt_quota">Default Annual Quota (Days)</Label>
                                <Input
                                    id="lt_quota"
                                    type="number"
                                    min={0}
                                    max={365}
                                    value={leaveTypeForm.data.default_quota_days}
                                    onChange={(e) => leaveTypeForm.setData('default_quota_days', e.target.value)}
                                    required
                                />
                                {leaveErrors.default_quota_days && (
                                    <p className="text-destructive text-xs">{leaveErrors.default_quota_days}</p>
                                )}
                            </div>
                        </div>

                        <DialogFooter>
                            <Button type="button" variant="outline" onClick={() => setEditingLeaveType(null)}>
                                Cancel
                            </Button>
                            <Button type="submit" disabled={leaveTypeForm.processing}>
                                {leaveTypeForm.processing ? 'Saving...' : 'Update Leave Type'}
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            {/* Bulk Employee Import Modal (.xlsx / .csv) */}
            <Dialog open={isImportModalOpen} onOpenChange={setIsImportModalOpen}>
                <DialogContent className="max-h-[90vh] max-w-2xl overflow-y-auto">
                    <DialogHeader>
                        <DialogTitle className="flex items-center gap-2">
                            <FileSpreadsheet className="size-5 text-emerald-600" />
                            Import Master Karyawan (Excel .xlsx / CSV)
                        </DialogTitle>
                        <DialogDescription>
                            Unggah file Excel atau CSV (hingga 200+ karyawan). Sistem otomatis mengenkripsi NIK/NPWP/Rekening, menghitung tanggal pensiun 55 tahun, membuat akun user &amp; role, serta menginisialisasi saldo cuti.
                        </DialogDescription>
                    </DialogHeader>

                    <div className="space-y-4">
                        <div className="flex flex-wrap items-center gap-2 rounded-lg border bg-slate-50 p-3 dark:bg-slate-900">
                            <span className="text-xs font-medium text-slate-700 dark:text-slate-200">
                                Unduh Template Resmi:
                            </span>
                            <Button type="button" size="sm" variant="outline" asChild>
                                <a href="/core-hr/employees/import-template?format=xlsx">
                                    <Download className="size-3.5" />
                                    Template Excel (.xlsx)
                                </a>
                            </Button>
                            <Button type="button" size="sm" variant="outline" asChild>
                                <a href="/core-hr/employees/import-template?format=csv">
                                    <Download className="size-3.5" />
                                    Template CSV (.csv)
                                </a>
                            </Button>
                        </div>

                        <div className="rounded-lg border p-3 text-xs text-slate-600 dark:text-slate-300 space-y-1">
                            <p className="font-semibold text-slate-800 dark:text-slate-100">Kolom lengkap template:</p>
                            <p className="font-mono text-[11px] leading-relaxed">
                                nik, name, email, phone, gender, birth_date, join_date, department, position, work_category,
                                employment_status, ktp_number, npwp, bpjs_kesehatan, bpjs_ketenagakerjaan, bank_name,
                                bank_account_number, basic_salary, initial_leave_balance, role
                            </p>
                            <p>
                                <strong>Fingerprint PIN</strong> diisi otomatis sama persis dengan kolom <code>nik</code>.
                                Password awal otomatis akun baru: <code className="font-semibold">Hris@2026!</code> (karyawan ditandai wajib ganti password pada login pertama).
                            </p>
                        </div>

                        <form
                            onSubmit={(e) => {
                                e.preventDefault();
                                if (!importFile) return;
                                setIsImporting(true);
                                const formData = new FormData();
                                formData.append('file', importFile);
                                router.post('/core-hr/employees/import', formData, {
                                    forceFormData: true,
                                    preserveScroll: true,
                                    onFinish: () => setIsImporting(false),
                                    onSuccess: () => setImportFile(null),
                                });
                            }}
                            className="space-y-3"
                        >
                            <div className="grid gap-2">
                                <Label htmlFor="employee_import_file">Pilih Berkas (.xlsx atau .csv)</Label>
                                <Input
                                    id="employee_import_file"
                                    type="file"
                                    accept=".xlsx,.csv,.txt"
                                    onChange={(e) => setImportFile(e.target.files?.[0] ?? null)}
                                    required
                                />
                            </div>

                            <div className="flex justify-end gap-2">
                                <Button type="button" variant="outline" onClick={() => setIsImportModalOpen(false)}>
                                    Tutup
                                </Button>
                                <Button type="submit" disabled={!importFile || isImporting}>
                                    <Upload className="size-4" />
                                    {isImporting ? 'Memproses Import...' : 'Mulai Import Karyawan'}
                                </Button>
                            </div>
                        </form>

                        {flash?.importReport && (
                            <div className="space-y-3 rounded-xl border border-emerald-200 bg-emerald-50/50 p-3.5 text-xs">
                                <div className="font-bold text-emerald-900">
                                    Laporan Hasil Import ({flash.importReport.total_rows} Baris Diproses)
                                </div>
                                <div className="grid grid-cols-3 gap-2">
                                    <div className="rounded-lg bg-white p-2 border">
                                        <div className="text-[11px] text-slate-500">Karyawan Baru</div>
                                        <div className="text-base font-bold text-emerald-700">
                                            {flash.importReport.created_count}
                                        </div>
                                    </div>
                                    <div className="rounded-lg bg-white p-2 border">
                                        <div className="text-[11px] text-slate-500">Diperbarui (Upsert)</div>
                                        <div className="text-base font-bold text-sky-700">
                                            {flash.importReport.updated_count}
                                        </div>
                                    </div>
                                    <div className="rounded-lg bg-white p-2 border">
                                        <div className="text-[11px] text-slate-500">Gagal Validasi</div>
                                        <div className="text-base font-bold text-rose-700">
                                            {flash.importReport.failed_count}
                                        </div>
                                    </div>
                                </div>

                                {flash.importReport.failures.length > 0 && (
                                    <div className="max-h-48 overflow-y-auto rounded-lg border bg-white p-2 space-y-1">
                                        <div className="font-semibold text-rose-700">Daftar Baris Gagal:</div>
                                        {flash.importReport.failures.map((f, idx) => (
                                            <div key={idx} className="border-b pb-1 text-[11px] text-slate-700 last:border-b-0">
                                                <strong>Baris #{f.row}</strong> ({f.employee_no} · {f.name}): {f.reason}
                                            </div>
                                        ))}
                                    </div>
                                )}
                            </div>
                        )}
                    </div>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
