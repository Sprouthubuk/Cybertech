<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\AdminPermissions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Owner only: staff accounts and roles, and the audit log. */
class StaffController extends Controller
{
    public function index()
    {
        $last = DB::table('admin_audit')->groupBy('user_id')->selectRaw('user_id, max(created_at) at')->pluck('at', 'user_id');
        return [
            'roles' => collect(AdminPermissions::ROLES)->map(fn ($l, $k) => ['key' => $k, 'label' => $l, 'help' => AdminPermissions::ROLE_HELP[$k]])->values(),
            'staff' => User::query()->where('is_admin', true)->orderBy('created_at')->get()->map(fn (User $u) => [
                'id' => $u->id, 'name' => trim($u->first_name.' '.$u->last_name) ?: $u->name, 'email' => $u->email,
                'role' => AdminPermissions::role($u), 'two_factor' => \App\Support\TwoFactor::enabled($u), 'added' => $u->created_at?->toIso8601String(), 'last_action' => $last[$u->id] ?? null,
            ]),
        ];
    }

    public function store(Request $r)
    {
        $data = $r->validate([
            'email' => 'required|email|max:190',
            'first_name' => 'required|string|max:60',
            'last_name' => 'required|string|max:60',
            'role' => ['required', Rule::in(array_keys(AdminPermissions::ROLES))],
        ]);
        $email = strtolower(trim($data['email']));
        $u = User::query()->where('email', $email)->first();
        $new = ! $u;
        if ($new) {
            // A random password nobody knows: they choose their own from the email link.
            $u = User::create(['name' => $data['first_name'].' '.$data['last_name'], 'first_name' => $data['first_name'], 'last_name' => $data['last_name'],
                'email' => $email, 'password' => Str::random(48), 'username' => $this->username($data['first_name'])]);
        }
        $u->forceFill(['is_admin' => true, 'admin_role' => $data['role']])->save();
        if ($new) $this->invite($u, $r->user());
        return ['ok' => true, 'invited' => $new];
    }

    /** Send (or re-send) the set-your-password email. */
    public function resend(Request $r, User $user)
    {
        abort_unless($user->is_admin, 404);
        $this->invite($user, $r->user());
        return ['ok' => true];
    }

    private function invite(User $u, User $by): void
    {
        $token = Password::broker('staff_invites')->createToken($u);
        $role = \App\Support\AdminPermissions::ROLES[\App\Support\AdminPermissions::role($u)] ?? 'staff';
        \App\Support\Mail::safely(fn () => $u->notify(new \App\Notifications\StaffInvite($token, strtolower($role), trim($by->first_name.' '.$by->last_name) ?: 'An owner')));
    }

    public function update(Request $r, User $user)
    {
        $data = $r->validate(['role' => ['required', Rule::in(array_keys(AdminPermissions::ROLES))]]);
        abort_unless($user->is_admin, 404);
        if ($user->id === $r->user()->id) throw ValidationException::withMessages(['role' => 'You can\'t change your own role.']);
        if (AdminPermissions::role($user) === 'owner' && $data['role'] !== 'owner') $this->keepAnOwner($user);
        $user->forceFill(['admin_role' => $data['role']])->save();
        return ['ok' => true];
    }

    public function destroy(Request $r, User $user)
    {
        abort_unless($user->is_admin, 404);
        if ($user->id === $r->user()->id) throw ValidationException::withMessages(['staff' => 'You can\'t remove yourself.']);
        if (AdminPermissions::role($user) === 'owner') $this->keepAnOwner($user);
        $user->forceFill(['is_admin' => false, 'admin_role' => null])->save();
        $user->tokens()->delete(); // signed out of admin straight away
        return ['ok' => true];
    }

    /** For a staff member who has lost their phone: they set two-factor up again at their next sign-in. */
    public function resetTwoFactor(Request $r, User $user)
    {
        abort_unless($user->is_admin, 404);
        if ($user->id === $r->user()->id) throw ValidationException::withMessages(['staff' => 'Use your own recovery codes instead.']);
        \App\Http\Controllers\Api\TwoFactorController::clear($user);
        $user->tokens()->delete();
        return ['ok' => true];
    }

        public function audit(Request $r)
    {
        $q = DB::table('admin_audit')->leftJoin('users', 'users.id', '=', 'admin_audit.user_id')
            ->select('admin_audit.*', 'users.email', 'users.first_name', 'users.last_name')
            ->when($r->query('user'), fn ($w, $u) => $w->where('admin_audit.user_id', (int) $u))
            ->when($r->query('q'), fn ($w, $s) => $w->where(fn ($x) => $x->where('admin_audit.action', 'like', "%$s%")->orWhere('admin_audit.subject', 'like', "%$s%")))
            ->orderByDesc('admin_audit.id');
        $page = $q->paginate(50);
        return [
            'entries' => collect($page->items())->map(fn ($e) => ['id' => $e->id, 'at' => \Illuminate\Support\Carbon::parse($e->created_at, 'UTC')->toIso8601String(),
                'who' => trim(($e->first_name ?? '').' '.($e->last_name ?? '')) ?: ($e->email ?? 'Removed user'), 'email' => $e->email,
                'action' => $e->action, 'subject' => $e->subject, 'details' => $e->details ? json_decode($e->details, true) : null, 'ip' => $e->ip]),
            'page' => $page->currentPage(), 'pages' => $page->lastPage(),
        ];
    }

    private function keepAnOwner(User $except): void
    {
        $owners = User::query()->where('is_admin', true)->where('id', '!=', $except->id)->get()->filter(fn ($u) => AdminPermissions::role($u) === 'owner')->count();
        if ($owners === 0) throw ValidationException::withMessages(['role' => 'There must always be at least one owner.']);
    }

    private function username(string $first): string
    {
        $base = Str::of($first)->lower()->replaceMatches('/[^a-z0-9]/', '')->limit(14, '')->value() ?: 'staff';
        do { $u = $base.random_int(100, 9999); } while (User::query()->where('username', $u)->exists());
        return $u;
    }
}
