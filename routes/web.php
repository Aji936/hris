<?php

use App\Modules\CoreHR\Controllers\AnnouncementController;
use App\Modules\CoreHR\Enums\EmploymentStatus;
use App\Modules\CoreHR\Models\Announcement;
use App\Modules\CoreHR\Models\Employee;
use App\Modules\CoreHR\Resources\AnnouncementResource;
use App\Modules\RBAC\Enums\PermissionName;
use App\Modules\Workflow\Services\WorkflowHubService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;

Route::get('/', function () {
    return Inertia::render('welcome');
})->name('home');

Route::middleware(['auth'])->group(function () {
    Route::get('dashboard', function (Request $request) {
        $actor = $request->user();
        $canViewDirectory = (bool) $actor?->can(PermissionName::EMPLOYEE_VIEW->value);
        $canManageAnnouncements = (bool) $actor?->can('create', Announcement::class);

        $approachingRetirements = [];

        if ($canViewDirectory) {
            $today = CarbonImmutable::now()->startOfDay()->toDateString();
            $sixMonthsAhead = CarbonImmutable::now()->startOfDay()->addDays(180)->toDateString();

            $approachingRetirements = Employee::query()
                ->with(['department:id,code,name', 'position:id,code,title'])
                ->whereIn('status', [
                    EmploymentStatus::PERMANENT->value,
                    EmploymentStatus::PROBATION->value,
                    EmploymentStatus::CONTRACT->value,
                ])
                ->whereNotNull('retirement_date')
                ->whereDate('retirement_date', '>=', $today)
                ->whereDate('retirement_date', '<=', $sixMonthsAhead)
                ->orderBy('retirement_date')
                ->get()
                ->map(static fn (Employee $employee): array => [
                    'id' => $employee->id,
                    'employee_code' => $employee->employee_code,
                    'full_name' => $employee->full_name,
                    'department_name' => $employee->department?->name,
                    'position_title' => $employee->position?->title,
                    'date_of_birth' => $employee->date_of_birth?->toDateString(),
                    'retirement_date' => $employee->retirement_date?->toDateString(),
                    'age' => $employee->age,
                    'days_until_retirement' => $employee->days_until_retirement,
                ])
                ->values()
                ->all();
        }

        $announcements = [];
        if (Schema::hasTable('announcements')) {
            $announcementQuery = Announcement::query()
                ->with('creator:id,name')
                ->visible()
                ->limit(5);

            if ($actor !== null && Schema::hasTable('announcement_reads')) {
                $announcementQuery->with(['reads' => static fn ($q) => $q->where('user_id', $actor->id)]);
            }

            $announcements = AnnouncementResource::collection(
                $announcementQuery->get()
            )->resolve();
        }

        $dashboardSummary = $actor !== null
            ? app(WorkflowHubService::class)->getDashboardSummary($actor)
            : null;

        return Inertia::render('dashboard', [
            'approachingRetirements' => $approachingRetirements,
            'announcements' => $announcements,
            'canManageAnnouncements' => $canManageAnnouncements,
            'dashboardSummary' => $dashboardSummary,
        ]);
    })->name('dashboard');

    Route::get('/announcements', [AnnouncementController::class, 'index'])
        ->name('announcements.index');

    Route::post('/announcements', [AnnouncementController::class, 'store'])
        ->name('announcements.store');

    Route::match(['put', 'patch'], '/announcements/{announcement}', [AnnouncementController::class, 'update'])
        ->whereNumber('announcement')
        ->name('announcements.update');

    Route::delete('/announcements/{announcement}', [AnnouncementController::class, 'destroy'])
        ->whereNumber('announcement')
        ->name('announcements.destroy');

    Route::get('/announcements/{announcement}/attachment', [AnnouncementController::class, 'downloadAttachment'])
        ->whereNumber('announcement')
        ->name('announcements.attachment');

    Route::post('/announcements/{announcement}/read', [AnnouncementController::class, 'markAsRead'])
        ->whereNumber('announcement')
        ->name('announcements.read');

    Route::post('/announcements/{announcement}/acknowledge', [AnnouncementController::class, 'acknowledge'])
        ->whereNumber('announcement')
        ->name('announcements.acknowledge');
});

require __DIR__.'/workflow.php';
require __DIR__.'/procurement.php';
require __DIR__.'/expense.php';
require __DIR__.'/payroll.php';
require __DIR__.'/attendance.php';
require __DIR__.'/core_hr.php';
require __DIR__.'/rbac.php';
require __DIR__.'/settings.php';
require __DIR__.'/auth.php';
