<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable, HasRoles;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'role_id',
        'status',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'session_version',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'email_verified_at' => 'datetime',
        'self_registered' => 'boolean',
        'approved_at' => 'datetime',
        'last_login_at' => 'datetime',
        'last_activity_at' => 'datetime',
        'password' => 'hashed',
    ];

    public function registrationBlock(): ?string
    {
        if ($this->status === 'rejected') {
            return 'Akun Anda tidak disetujui.';
        }

        if ($this->self_registered && ! $this->hasVerifiedEmail()) {
            return 'Email Anda belum diverifikasi.';
        }

        if ($this->status === 'pending' || ($this->self_registered && ! $this->approved_at)) {
            return 'Akun Anda menunggu persetujuan Owner.';
        }

        return null;
    }

    /**
     * Get the role associated with the user
     */
    public function roleModel()
    {
        return $this->belongsTo(\Spatie\Permission\Models\Role::class, 'role_id');
    }

    /**
     * Get role name
     */
    public function getRoleNameAttribute()
    {
        return $this->roleModel?->name ?? 'No Role';
    }
}
