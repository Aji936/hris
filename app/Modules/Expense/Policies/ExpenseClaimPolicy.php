<?php

declare(strict_types=1);

namespace App\Modules\Expense\Policies;

use App\Models\User;
use App\Modules\Expense\Models\ExpenseClaim;
use App\Modules\RBAC\Enums\PermissionName;

class ExpenseClaimPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->can(PermissionName::EXPENSE_VIEW->value)
            || $actor->can(PermissionName::EXPENSE_VIEW_SELF->value)
            || $actor->can(PermissionName::EXPENSE_APPROVE_MANAGER->value)
            || $actor->can(PermissionName::EXPENSE_VERIFY_ACCOUNTING->value);
    }

    public function view(User $actor, ExpenseClaim $claim): bool
    {
        if (
            ($actor->can(PermissionName::EXPENSE_VIEW_SELF->value) || $actor->can(PermissionName::EXPENSE_VIEW->value))
            && $claim->employee?->user_id !== null
            && (int) $claim->employee->user_id === (int) $actor->id
        ) {
            return true;
        }

        if ($actor->can(PermissionName::EXPENSE_VERIFY_ACCOUNTING->value)) {
            return true;
        }

        if (
            $actor->can(PermissionName::EXPENSE_APPROVE_MANAGER->value)
            && $claim->employee?->manager?->user_id !== null
            && (int) $claim->employee->manager->user_id === (int) $actor->id
        ) {
            return true;
        }

        return false;
    }

    public function create(User $actor): bool
    {
        return $actor->can(PermissionName::EXPENSE_CREATE->value);
    }

    public function approveAsManager(User $actor, ExpenseClaim $claim): bool
    {
        if (! $actor->can(PermissionName::EXPENSE_APPROVE_MANAGER->value)) {
            return false;
        }

        if ($claim->employee?->user_id !== null && (int) $claim->employee->user_id === (int) $actor->id) {
            return false;
        }

        return $claim->employee?->manager?->user_id !== null
            && (int) $claim->employee->manager->user_id === (int) $actor->id;
    }

    public function verifyAsAccounting(User $actor, ExpenseClaim $claim): bool
    {
        if (! $actor->can(PermissionName::EXPENSE_VERIFY_ACCOUNTING->value)) {
            return false;
        }

        return $claim->employee?->user_id === null
            || (int) $claim->employee->user_id !== (int) $actor->id;
    }

    public function cancel(User $actor, ExpenseClaim $claim): bool
    {
        if ($claim->employee?->user_id !== null && (int) $claim->employee->user_id === (int) $actor->id) {
            return true;
        }

        return $actor->can(PermissionName::EXPENSE_VERIFY_ACCOUNTING->value);
    }

    public function resubmit(User $actor, ExpenseClaim $claim): bool
    {
        return $claim->employee?->user_id !== null
            && (int) $claim->employee->user_id === (int) $actor->id;
    }

    public function uploadReceipt(User $actor, ExpenseClaim $claim): bool
    {
        return $this->resubmit($actor, $claim)
            || $actor->can(PermissionName::EXPENSE_VERIFY_ACCOUNTING->value);
    }
}
