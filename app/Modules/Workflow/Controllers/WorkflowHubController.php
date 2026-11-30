<?php

declare(strict_types=1);

namespace App\Modules\Workflow\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Attendance\Models\LeaveRequest;
use App\Modules\Workflow\Services\WorkflowHubService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class WorkflowHubController extends Controller
{
    public function __construct(
        private readonly WorkflowHubService $workflowHubService,
    ) {}

    public function approvals(Request $request): JsonResponse|InertiaResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        $filters = $request->only(['module', 'search']);
        $items = $this->workflowHubService->getPendingApprovals($actor, $filters);

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['data' => $items]);
        }

        return Inertia::render('Workflow/Approvals', [
            'items' => $items,
            'filters' => $filters,
        ]);
    }

    public function notifications(Request $request): JsonResponse|InertiaResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        $notifications = $this->workflowHubService->getNotifications($actor);

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['data' => $notifications]);
        }

        return Inertia::render('Workflow/Notifications', [
            'notifications' => $notifications,
        ]);
    }

    public function attachments(Request $request): JsonResponse|InertiaResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        $filters = $request->only(['module']);
        $attachments = $this->workflowHubService->getAttachments($actor, $filters);

        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['data' => $attachments]);
        }

        return Inertia::render('Workflow/Attachments', [
            'attachments' => $attachments,
            'filters' => $filters,
        ]);
    }

    public function downloadLeaveAttachment(LeaveRequest $leaveRequest): StreamedResponse
    {
        Gate::authorize('view', $leaveRequest);

        $path = $leaveRequest->attachment_path;
        if (! $path) {
            abort(404);
        }

        foreach (['local', 'public'] as $disk) {
            if (Storage::disk($disk)->exists($path)) {
                return Storage::disk($disk)->response($path, basename($path));
            }
        }

        abort(404, 'Lampiran tidak ditemukan.');
    }
}
