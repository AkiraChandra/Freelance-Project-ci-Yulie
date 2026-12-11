<?php

namespace App\Http\Controllers;

use App\Models\User;
use Spatie\Permission\Models\Role;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class UserManagementController extends Controller
{
    private const ASSIGNABLE_ROLES = ['staff', 'staff-accounting'];

    public function index()
    {
        $pendingUsers = User::where('status', 'pending')->get();
        $approvedUsers = User::with('roleModel')->where('status', 'approved')->get();
        $otherUsers = User::whereNotIn('status', ['pending', 'approved'])->get();
        $roles = Role::whereIn('name', self::ASSIGNABLE_ROLES)->where('guard_name', 'web')->get();

        return view('users.manage', compact('pendingUsers', 'approvedUsers', 'otherUsers', 'roles'));
    }

    public function approve($id)
    {
        $user = User::findOrFail($id);
        $approved = User::whereKey($user->id)->where('status', 'pending')
            ->where(fn ($query) => $query->where('self_registered', false)->orWhereNotNull('email_verified_at'))
            ->update(['status' => 'approved', 'approved_at' => now()]);

        abort_if(! $approved, 422, 'Akun harus menunggu persetujuan dan sudah memverifikasi email.');

        return back()->with('success', "User {$user->name} berhasil di-approve!");
    }

    public function reject($id)
    {
        $user = User::findOrFail($id);
        abort_if($user->hasRole('owner'), 403);
        $userName = $user->name;

        $user->delete();

        return back()->with('success', "User {$userName} berhasil di-reject dan akun dihapus. User dapat mendaftar ulang dengan email yang sama.");
    }

    public function assignRole(Request $request, $id)
    {
        $data = $request->validate([
            'role_id' => ['required', 'integer', Rule::exists('roles', 'id')
                ->whereIn('name', self::ASSIGNABLE_ROLES)->where('guard_name', 'web')],
        ]);

        $user = User::findOrFail($id);
        abort_if($user->hasRole('owner'), 403);

        $role = Role::findOrFail($data['role_id']);
        DB::transaction(function () use ($user, $role) {
            $user->update(['role_id' => $role->id]);
            $user->syncRoles([$role]);
        });

        $roleName = $role->name;
        return back()->with('success', "Role {$roleName} berhasil di-assign ke {$user->name}!");
    }

    public function removeRole($id)
    {
        $user = User::findOrFail($id);
        abort_if($user->hasRole('owner'), 403);
        DB::transaction(function () use ($user) {
            $user->update(['role_id' => null]);
            $user->syncRoles([]);
        });

        return back()->with('success', "Role berhasil dihapus dari {$user->name}!");
    }
}
