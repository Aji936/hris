<?php

declare(strict_types=1);

namespace App\Modules\Procurement\Policies;

use App\Models\User;
use App\Modules\Procurement\Models\PurchaseRequest;
use App\Modules\RBAC\Enums\PermissionName;

class PurchaseRequestPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->can(PermissionName::PROCUREMENT_VIEW->value)
            || $actor->can(PermissionName::PROCUREMENT_VIEW_SELF->value)
            || $actor->can(PermissionName::PROCUREMENT_APPROVE_MANAGER->value)
            || $actor->can(PermissionName::PROCUREMENT_MANAGE->value);
    }

    public function view(User $actor, PurchaseRequest $purchaseRequest): bool
    {
        if (
            ($actor->can(PermissionName::PROCUREMENT_VIEW_SELF->value) || $actor->can(PermissionName::PROCUREMENT_VIEW->value))
            && $purchaseRequest->employee?->user_id !== null
            && (int) $purchaseRequest->employee->user_id === (int) $actor->id
        ) {
            return true;
        }

        if ($actor->can(PermissionName::PROCUREMENT_MANAGE->value)) {
            return true;
        }

        if ($actor->can(PermissionName::PROCUREMENT_VIEW->value) && ! $actor->can(PermissionName::PROCUREMENT_APPROVE_MANAGER->value)) {
            return true;
        }

        return $actor->can(PermissionName::PROCUREMENT_APPROVE_MANAGER->value)
            && $purchaseRequest->employee?->manager?->user_id !== null
            && (int) $purchaseRequest->employee->manager->user_id === (int) $actor->id;
    }

    public function create(User $actor): bool
    {
        return $actor->can(PermissionName::PROCUREMENT_CREATE->value);
    }

    public function approveAsManager(User $actor, PurchaseRequest $purchaseRequest): bool
    {
        if (! $actor->can(PermissionName::PROCUREMENT_APPROVE_MANAGER->value)) {
            return false;
        }

        if ($purchaseRequest->employee?->user_id !== null && (int) $purchaseRequest->employee->user_id === (int) $actor->id) {
            return false;
        }

        return $purchaseRequest->employee?->manager?->user_id !== null
            && (int) $purchaseRequest->employee->manager->user_id === (int) $actor->id;
    }

    public function managePurchasing(User $actor, PurchaseRequest $purchaseRequest): bool
    {
        return $actor->can(PermissionName::PROCUREMENT_MANAGE->value);
    }

    public function confirmReceipt(User $actor, PurchaseRequest $purchaseRequest): bool
    {
        if ($actor->can(PermissionName::PROCUREMENT_MANAGE->value)) {
            return true;
        }

        return $purchaseRequest->employee?->user_id !== null
            && (int) $purchaseRequest->employee->user_id === (int) $actor->id;
    }

    public function cancelOrResubmit(User $actor, PurchaseRequest $purchaseRequest): bool
    {
        if ($purchaseRequest->employee?->user_id !== null && (int) $purchaseRequest->employee->user_id === (int) $actor->id) {
            return true;
        }

        return $actor->can(PermissionName::PROCUREMENT_MANAGE->value);
    }
}
