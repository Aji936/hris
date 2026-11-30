<?php

declare(strict_types=1);

namespace App\Modules\Workflow\Models;

use App\Modules\CoreHR\Models\Department;
use App\Shared\Traits\HasAuditColumns;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class ApprovalRoute extends Model
{
    use HasAuditColumns;
    use HasFactory;
    use SoftDeletes;

    protected $table = 'approval_routes';

    protected $fillable = [
        'module_key',
        'department_id',
        'route_name',
        'tier_1_role',
        'tier_2_role',
        'tier_3_role',
        'require_direct_manager',
        'auto_escalate_hours',
        'is_active',
        'notes',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'require_direct_manager' => 'boolean',
            'auto_escalate_hours' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'department_id');
    }
}
