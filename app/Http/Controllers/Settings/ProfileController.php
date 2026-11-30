<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\ProfileUpdateRequest;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

class ProfileController extends Controller
{
    /**
     * Show the user's profile settings page.
     */
    public function edit(Request $request): Response
    {
        $user = $request->user();
        $employee = $user?->employee()->with(['department:id,name', 'position:id,title', 'shift:id,name,start_time,end_time'])->first();

        return Inertia::render('settings/profile', [
            'mustVerifyEmail' => $user instanceof MustVerifyEmail,
            'status' => $request->session()->get('status'),
            'employeeProfile' => $employee === null ? null : [
                'employee_code' => $employee->employee_code,
                'full_name' => $employee->full_name,
                'phone_number' => $employee->phone_number,
                'address' => $employee->address,
                'work_category' => $employee->work_category?->value ?? (string) $employee->work_category,
                'department_name' => $employee->department?->name,
                'position_title' => $employee->position?->title,
                'shift_name' => $employee->shift?->name,
                'shift_window' => $employee->shift ? "{$employee->shift->start_time} - {$employee->shift->end_time}" : null,
            ],
            'notificationPreferences' => $user?->resolvedNotificationPreferences(),
        ]);
    }

    /**
     * Update the user's profile settings.
     */
    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        $request->user()->fill($request->validated());

        if ($request->user()->isDirty('email')) {
            $request->user()->email_verified_at = null;
        }

        $request->user()->save();

        return to_route('profile.edit');
    }

    /**
     * Delete the user's account.
     */
    public function destroy(Request $request): RedirectResponse
    {
        $request->validate([
            'password' => ['required', 'current_password'],
        ]);

        $user = $request->user();

        Auth::logout();

        $user->delete();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/');
    }
}
