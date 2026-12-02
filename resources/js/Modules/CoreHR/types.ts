import { PaginatedResponse } from '@/types/common';

export type EmploymentStatus = 'PROBATION' | 'PERMANENT' | 'CONTRACT' | 'RETIRED' | 'TERMINATED';

export type MaritalStatus = 'SINGLE' | 'MARRIED' | 'DIVORCED' | 'WIDOWED';

export type WorkCategory = 'SHIFT' | 'NON_SHIFT';

export interface DepartmentSummary {
    id: number;
    code: string;
    name: string;
    description?: string | null;
    parent_id?: number | null;
    is_active?: boolean;
}

export interface PositionSummary {
    id: number;
    department_id?: number | null;
    code: string;
    title: string;
    level: string;
    description?: string | null;
    base_salary_min?: string | null;
    base_salary_max?: string | null;
    is_active?: boolean;
}

export interface LeaveTypeMasterItem {
    id: number;
    code: string;
    name: string;
    default_quota_days: number;
    is_paid: boolean;
    requires_attachment: boolean;
    is_active: boolean;
}

export interface EmployeeSummary {
    id: number;
    user_id: number;
    nik?: string;
    employee_code: string;
    fingerprint_pin?: string | null;
    full_name: string;
    gender?: string | null;
    date_of_birth: string | null;
    retirement_date: string | null;
    age: number | null;
    days_until_retirement: number | null;
    phone_number: string | null;
    address: string | null;
    marital_status: MaritalStatus;
    dependents_count: number;
    work_category: WorkCategory;
    work_category_label?: string;
    join_date: string;
    status: EmploymentStatus;
    salary_grade: string | null;
    bank_name: string | null;
    ktp_number?: string | null;
    national_id_number?: string | null;
    tax_id_number?: string | null;
    bpjs_kesehatan?: string | null;
    bpjs_ketenagakerjaan?: string | null;
    bank_account_number?: string | null;
    basic_salary?: string | null;
    annual_leave_quota?: number;
    annual_leave_used?: number;
    annual_leave_pending?: number;
    annual_leave_remaining?: number | null;
    has_annual_leave_balance?: boolean;
    user?: {
        id: number;
        name: string;
        email: string;
        is_active: boolean;
    };
    department?: DepartmentSummary;
    position?: PositionSummary;
}

export interface EmployeeDirectoryPageProps {
    employees: PaginatedResponse<EmployeeSummary>;
    departments: DepartmentSummary[];
    positions?: PositionSummary[];
    leaveTypes?: LeaveTypeMasterItem[];
    canManage?: boolean;
    filters: {
        department_id?: string;
        status?: EmploymentStatus;
        search?: string;
    };
}
