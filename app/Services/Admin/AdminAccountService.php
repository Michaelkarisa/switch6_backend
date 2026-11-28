<?php

namespace App\Services\Admin;

use App\Models\User;
use App\Services\AuditLogService;
use App\Services\NotificationService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Super-admin management of the other admins.
 *   superadmin     everything, incl. this
 *   admin_finance  subscriptions, ads, payments, revenue, advertiser vetting
 *   admin_content  matches, clubs, leagues, players, referees
 * Any number of admins can share a role.
 */
class AdminAccountService
{
    public const ROLE_LABELS = [
        'admin_finance' => ['label' => 'Finance admin', 'description' => 'Plans, subscriptions, advertisements, payments, revenue and advertiser vetting.'],
        'admin_content' => ['label' => 'Content admin', 'description' => 'Matches, clubs, leagues, players and referees.'],
        'superadmin'    => ['label' => 'Super admin',   'description' => 'Full access, including managing other admins.'],
    ];

    public function __construct(private AuditLogService $audit, private NotificationService $notifications) {}

    public function paginate(?string $role, ?string $search, int $perPage): LengthAwarePaginator
    {
        $query = User::query()->role(User::ADMIN_ROLES)->with('roles:id,name')->latest();

        if ($role) {
            $query->role($role);
        }
        if ($search = trim((string) $search)) {
            $query->where(fn ($w) => $w->where('name', 'like', "%{$search}%")->orWhere('email', 'like', "%{$search}%"));
        }

        return $query->paginate($perPage)->through(fn (User $u) => $this->payload($u));
    }

    public function roles(): array
    {
        $out = [];
        foreach (self::ROLE_LABELS as $key => $meta) {
            $out[] = ['value' => $key] + $meta;
        }

        return $out;
    }

    /** @return array{admin: array, temporary_password: ?string} */
    public function create(array $data, User $by): array
    {
        $plain = $data['password'] ?? Str::password(12, symbols: false);

        $admin = DB::transaction(function () use ($data, $plain) {
            $admin = User::create([
                'name' => $data['name'], 'email' => $data['email'], 'phone' => $data['phone'],
                'password' => Hash::make($plain), 'role' => $data['role'], 'status' => 'active',
                'email_verified_at' => now(), 'isverified' => true,
            ]);
            $admin->assignRole($data['role']);

            return $admin;
        });

        $this->audit->log('admin_created', 'admins', "Admin {$admin->email} created as {$data['role']}", ['admin_id' => $admin->id, 'role' => $data['role']], $admin, userId: $by->id);
        $this->notifications->notifyUser($admin, ['type' => 'admin.welcome', 'kind' => 'info', 'title' => 'Welcome', 'message' => 'Your admin account is ready. Role: ' . self::ROLE_LABELS[$data['role']]['label'] . '.']);

        // A generated password is shown once so the super admin can hand it over.
        return ['admin' => $this->payload($admin), 'temporary_password' => isset($data['password']) ? null : $plain];
    }

    public function update(string $id, array $data, User $by): array
    {
        $target = $this->find($id);

        if (isset($data['role']) && $data['role'] !== 'superadmin' && $this->isLastSuperAdmin($target)) {
            throw ValidationException::withMessages(['role' => ['There must always be at least one super admin.']]);
        }

        DB::transaction(function () use ($target, $data) {
            if (isset($data['role'])) {
                $target->syncRoles([$data['role']]);
            }
            $target->update($data);
        });

        $this->audit->log('admin_updated', 'admins', "Admin {$target->email} updated", $data, $target, userId: $by->id);

        return $this->payload($target->fresh());
    }

    public function suspend(string $id, User $by): array
    {
        $target = $this->find($id);

        if ($target->id === $by->id) {
            throw ValidationException::withMessages(['admin' => ['You cannot suspend yourself.']]);
        }
        if ($this->isLastSuperAdmin($target)) {
            throw ValidationException::withMessages(['admin' => ['There must always be at least one active super admin.']]);
        }

        $target->update(['status' => 'suspended']);
        $target->tokens()->delete();
        $this->audit->log('admin_suspended', 'admins', "Admin {$target->email} suspended", [], $target, userId: $by->id);

        return $this->payload($target->fresh());
    }

    public function activate(string $id, User $by): array
    {
        $target = $this->find($id);
        $target->update(['status' => 'active']);
        $this->audit->log('admin_activated', 'admins', "Admin {$target->email} activated", [], $target, userId: $by->id);

        return $this->payload($target->fresh());
    }

    /** @return array{admin: array, temporary_password: string} */
    public function resetPassword(string $id, User $by): array
    {
        $target = $this->find($id);
        $plain  = Str::password(12, symbols: false);

        $target->update(['password' => Hash::make($plain)]);
        $target->tokens()->delete();
        $this->audit->log('admin_password_reset', 'admins', "Password reset for {$target->email}", [], $target, userId: $by->id);

        return ['admin' => $this->payload($target), 'temporary_password' => $plain];
    }

    public function delete(string $id, User $by): void
    {
        $target = $this->find($id);

        if ($target->id === $by->id) {
            throw ValidationException::withMessages(['admin' => ['You cannot remove yourself.']]);
        }
        if ($this->isLastSuperAdmin($target)) {
            throw ValidationException::withMessages(['admin' => ['There must always be at least one super admin.']]);
        }

        $target->tokens()->delete();
        $target->syncRoles([]);
        $target->delete();
        $this->audit->log('admin_deleted', 'admins', "Admin {$target->email} removed", [], null, userId: $by->id);
    }

    private function find(string $id): User
    {
        return User::query()->role(User::ADMIN_ROLES)->findOrFail($id);
    }

    private function isLastSuperAdmin(User $target): bool
    {
        return $target->hasRole('superadmin')
            && User::query()->role('superadmin')->where('status', 'active')->where('id', '!=', $target->id)->doesntExist();
    }

    private function payload(User $u): array
    {
        $role = $u->getRoleNames()->first() ?? $u->role;

        return [
            'id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'phone' => $u->phone, 'role' => $role,
            'role_label' => self::ROLE_LABELS[$role]['label'] ?? $role, 'status' => $u->status, 'created_at' => $u->created_at,
        ];
    }
}
