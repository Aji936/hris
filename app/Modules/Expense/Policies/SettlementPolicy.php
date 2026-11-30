<?php

declare(strict_types=1);

namespace App\Modules\Expense\Policies;

use App\Models\User;
use App\Modules\Expense\Models\Settlement;
use App\Modules\RBAC\Enums\PermissionName;

class SettlementPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->can(PermissionName::SETTLEMENT_MANAGE->value)
            || $actor->can(PermissionName::SETTLEMENT_EXPORT->value);
    }

    public function manage(User $actor, ?Settlement $settlement = null): bool
    {
        return $actor->can(PermissionName::SETTLEMENT_MANAGE->value);
    }

    public function export(User $actor): bool
    {
        return $actor->can(PermissionName::SETTLEMENT_EXPORT->value)
            || $actor->can(PermissionName::SETTLEMENT_MANAGE->value);
    }
}
