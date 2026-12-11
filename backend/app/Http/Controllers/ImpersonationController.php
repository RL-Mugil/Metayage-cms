<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

/**
 * A super admin signs in as another (active, non-super-admin) login inside the same browser session and returns with one click.
 * The real actor is kept in the session (impersonator_id) so every audit row written meanwhile names them (see AuditLog).
 */
class ImpersonationController extends Controller
{
    private function log(Request $request, string $action, User $actor, User $target): void
    {
        AuditLog::create(['user_id' => $actor->id, 'action' => $action, 'subject_type' => 'User', 'subject_id' => $target->id,
            'metadata' => ['target_name' => $target->name, 'target_role' => $target->role], 'ip_address' => $request->ip(), 'user_agent' => $request->userAgent()]);
    }

    /**
     * Sanctum's AuthenticateSession middleware keeps a hash of the signed-in user's password in the session and signs the session
     * out when it no longer matches. After swapping users the hash must be forgotten so it is stored again for the new user.
     */
    private function forgetPasswordHash(Request $request): void
    {
        $request->session()->forget('password_hash_'.Auth::getDefaultDriver());
    }

    public function start(Request $request, int $user): RedirectResponse|JsonResponse
    {
        $admin = $request->user();
        Gate::authorize('impersonate-users');
        abort_if($request->session()->has('impersonator_id'), 422, 'Return to your own account before signing in as someone else.');
        $target = User::findOrFail($user);
        abort_if($target->id === $admin->id, 422, 'That is your own account.');
        abort_if($target->role === 'super_admin', 403, 'You cannot sign in as another super admin.');
        abort_if($target->status !== 'Active', 422, 'That account is not active.');

        $this->log($request, 'impersonate_start', $admin, $target);
        $request->session()->put('impersonator_id', $admin->id);
        $request->session()->put('impersonation_return_url', $request->input('return_to') && str_starts_with((string) $request->input('return_to'), '/') && ! str_starts_with((string) $request->input('return_to'), '//') ? $request->input('return_to') : '/staff-users');
        Auth::guard('web')->loginUsingId($target->id);
        $this->forgetPasswordHash($request);
        $request->session()->regenerate();

        return $request->wantsJson() && ! $request->header('X-Inertia') ? response()->json(['ok' => true]) : redirect('/');
    }

    public function stop(Request $request): RedirectResponse|JsonResponse
    {
        $adminId = $request->session()->get('impersonator_id');
        abort_unless($adminId, 422, 'You are not signed in as someone else.');
        $admin = User::find($adminId);
        $target = $request->user();
        if (! $admin || $admin->role !== 'super_admin' || $admin->status !== 'Active') {
            $request->session()->forget(['impersonator_id', 'impersonation_return_url']);
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect('/login');
        }
        $back = $request->session()->pull('impersonation_return_url', '/staff-users');
        $request->session()->forget('impersonator_id');
        Auth::guard('web')->loginUsingId($admin->id);
        $this->forgetPasswordHash($request);
        $request->session()->regenerate();
        $this->log($request, 'impersonate_stop', $admin, $target);

        return redirect($back);
    }

    /** Find a login to sign in as: active, not a super admin. Used by the search box in the top bar. */
    public function search(Request $request): JsonResponse
    {
        Gate::authorize('impersonate-users');
        $q = trim((string) $request->query('q', ''));
        if (strlen($q) < 2) {
            return response()->json([]);
        }
        $rows = User::where('status', 'Active')->where('role', '!=', 'super_admin')->where('id', '!=', $request->user()->id)
            ->where(fn ($w) => $w->where('name', 'ilike', "%{$q}%")->orWhere('email', 'ilike', "%{$q}%"))
            ->orderBy('name')->limit(15)->get(['id', 'name', 'email', 'role']);

        return response()->json($rows);
    }
}
