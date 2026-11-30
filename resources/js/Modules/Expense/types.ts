export type ExpenseClaimTypeValue =
    | 'REIMBURSEMENT'
    | 'CASH_ADVANCE'
    | 'ADVANCE_SETTLEMENT'
    | 'TRAVEL_TRANSPORT'
    | 'ADDITIONAL_RECEIPT';

export type ExpenseClaimStatusValue =
    | 'PENDING_MANAGER'
    | 'PENDING_ACCOUNTING'
    | 'RETURNED'
    | 'APPROVED'
    | 'REJECTED'
    | 'CANCELLED';

export type ReceiptVerificationStatusValue =
    | 'PENDING'
    | 'COMPLETE'
    | 'BLURRY_DAMAGED'
    | 'RESUBMIT_REQUIRED';

export type SettlementStatusValue = 'UNPAID' | 'PROCESSING' | 'SETTLED' | 'DIFFERENCE';

export type DisbursementTypeValue =
    | 'BANK_TRANSFER_SCHEDULED'
    | 'BANK_TRANSFER_COMPLETED'
    | 'CASH_PAYMENT'
    | 'ADVANCE_REFUND';

export interface OptionItem {
    value: string;
    label: string;
}

export interface ExpenseClaimItemRecord {
    id: number;
    expense_claim_id: number;
    item_date: string;
    category: string;
    expense_account: string;
    description: string;
    quantity: string;
    unit_price: string;
    amount: string;
    notes?: string | null;
}

export interface ExpenseReceiptRecord {
    id: number;
    expense_claim_id: number;
    original_name: string;
    mime_type?: string | null;
    file_size: number;
    receipt_number?: string | null;
    receipt_date?: string | null;
    amount: string;
    verification_status: ReceiptVerificationStatusValue;
    verification_note?: string | null;
    verified_at?: string | null;
    verifier?: { id: number; name: string } | null;
}

export interface PaymentDisbursementRecord {
    id: number;
    disbursement_number: string;
    settlement_id: number;
    disbursement_type: DisbursementTypeValue;
    status: 'SCHEDULED' | 'COMPLETED' | 'CANCELLED' | string;
    amount: string;
    scheduled_date?: string | null;
    paid_at?: string | null;
    bank_name?: string | null;
    bank_account_number?: string | null;
    bank_account_holder?: string | null;
    reference_no?: string | null;
    notes?: string | null;
    processor?: { id: number; name: string } | null;
}

export interface SettlementRecord {
    id: number;
    settlement_number: string;
    expense_claim_id: number;
    employee_id: number;
    status: SettlementStatusValue;
    cash_advance_amount: string;
    actual_expense_amount: string;
    difference_amount: string;
    payable_amount: string;
    paid_amount: string;
    refunded_amount: string;
    last_payment_method?: string | null;
    accounting_notes?: string | null;
    settled_at?: string | null;
    claim?: ExpenseClaimRecord;
    employee?: {
        id: number;
        employee_code: string;
        full_name: string;
        department?: { id: number; name: string } | null;
    };
    disbursements?: PaymentDisbursementRecord[];
}

export interface RevisionHistoryEntry {
    action: string;
    actor_id: number;
    actor_name: string;
    status: string;
    note?: string | null;
    timestamp: string;
}

export interface ExpenseClaimRecord {
    id: number;
    claim_number: string;
    employee_id: number;
    department_id?: number | null;
    related_advance_id?: number | null;
    claim_type: ExpenseClaimTypeValue;
    category: string;
    expense_account: string;
    title: string;
    description?: string | null;
    claim_date: string;
    period_start?: string | null;
    period_end?: string | null;
    destination?: string | null;
    currency: string;
    cash_advance_amount: string;
    actual_amount: string;
    difference_amount: string;
    status: ExpenseClaimStatusValue;
    receipt_status: ReceiptVerificationStatusValue;
    revision_count: number;
    revision_history?: RevisionHistoryEntry[] | null;
    returned_reason?: string | null;
    rejection_reason?: string | null;
    accounting_notes?: string | null;
    submitted_at?: string | null;
    cancelled_at?: string | null;
    employee?: {
        id: number;
        user_id?: number | null;
        employee_code: string;
        full_name: string;
        department?: { id: number; name: string } | null;
        manager?: { user_id?: number | null } | null;
    };
    department?: { id: number; name: string } | null;
    related_advance?: {
        id: number;
        claim_number: string;
        title: string;
        cash_advance_amount: string;
    } | null;
    items?: ExpenseClaimItemRecord[];
    receipts?: ExpenseReceiptRecord[];
    settlement?: SettlementRecord | null;
    manager_approver?: { id: number; name: string } | null;
    accounting_approver?: { id: number; name: string } | null;
}

export interface ApprovedAdvanceOption {
    id: number;
    claim_number: string;
    title: string;
    cash_advance_amount: string;
    claim_date: string;
}

export interface PaginatedResponse<T> {
    data: T[];
    current_page: number;
    last_page: number;
    total: number;
    links: Array<{ url: string | null; label: string; active: boolean }>;
}

export function formatIdr(value: string | number | null | undefined): string {
    const num = Number(value ?? 0);
    return new Intl.NumberFormat('id-ID', {
        style: 'currency',
        currency: 'IDR',
        maximumFractionDigits: 0,
    }).format(Number.isNaN(num) ? 0 : num);
}
