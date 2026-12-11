<?php

namespace App\Modules\User\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Payment\Services\PaymentService;
use App\Modules\Student\Models\Student;
use App\Modules\User\Models\User;
use App\Modules\User\Requests\StoreAdminUserRequest;
use App\Modules\User\Requests\UpdateAdminUserRequest;
use App\Modules\User\Resources\UserResource;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use OpenApi\Attributes as OA;
use Spatie\Permission\Models\Role;

class AdminUserController extends Controller
{
    /**
     * List all users (pending/unapproved users placed on top first, then sorted by created_at desc)
     */
    public function index(Request $request)
    {
        $search = $request->input('search');
        $status = $request->input('status'); // 'pending', 'approved', or null (all)

        $users = User::with(['student.grade', 'student.city'])
            ->when($search, function ($q) use ($search) {
                $q->where(function ($sub) use ($search) {
                    $sub->where('name', 'like', "%{$search}%")
                        ->orWhere('surname', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%")
                        ->orWhere('phone', 'like', "%{$search}%");
                });
            })
            ->when($status === 'pending', fn($q) => $q->where('is_approved', false))
            ->when($status === 'approved', fn($q) => $q->where('is_approved', true))
            ->orderBy('is_approved', 'asc') // is_approved = false (0) comes BEFORE true (1)!
            ->orderBy('created_at', 'desc')
            ->paginate(20)
            ->withQueryString();

        return apiPaginated($users, transform: fn($user) => new UserResource($user));
    }

    /**
     * Get user details
     */
    public function show(User $user)
    {
        $user->load(['student.grade', 'student.city', 'userStars.star']);

        $detail = (new UserResource($user))->resolve();
        $detail['payment'] = app(PaymentService::class)->userDetail($user);

        return apiResponse(data: $detail, message: __('crud.read_success'));
    }

    /**
     * Create a user (and a student profile for students) together with the
     * optional payment configuration from the same admin form.
     */
    public function store(StoreAdminUserRequest $request)
    {
        $data = $request->validated();
        $payment = $data['payment'] ?? null;
        unset($data['payment']);

        $user = DB::transaction(function () use ($data, $payment, $request) {
            $user = User::create([
                'name' => $data['name'],
                'surname' => $data['surname'] ?? null,
                'phone' => $data['phone'],
                'email' => $data['email'],
                'password' => Hash::make($data['password']),
                'type' => $data['type'],
                'is_approved' => $data['is_approved'] ?? true,
            ]);

            $role = $data['type'] === 'admin' ? 'admin' : 'student';
            $user->assignRole(Role::findOrCreate($role, 'api'));

            if ($data['type'] === 'student') {
                Student::firstOrCreate(['user_id' => $user->id]);
            }

            if ($payment) {
                app(PaymentService::class)->saveSettings($user, $payment, $request->user());
            }

            return $user;
        });

        $user->load(['student.grade', 'student.city', 'paymentSetting']);

        return apiResponse(
            data: new UserResource($user),
            statusCode: 201,
            message: 'İstifadəçi uğurla yaradıldı.',
        );
    }

    public function update(UpdateAdminUserRequest $request, User $user)
    {
        $data = $request->validated();
        $payment = $data['payment'] ?? null;
        unset($data['payment']);

        DB::transaction(function () use ($user, $data, $payment, $request) {
            $attributes = [
                'name' => $data['name'],
                'surname' => $data['surname'] ?? null,
                'phone' => $data['phone'],
                'email' => $data['email'],
                'type' => $data['type'],
            ];

            if (array_key_exists('is_approved', $data)) {
                $attributes['is_approved'] = $data['is_approved'];
            }

            if (! empty($data['password'])) {
                $attributes['password'] = Hash::make($data['password']);
            }

            $user->update($attributes);

            if ($data['type'] === 'student') {
                Student::firstOrCreate(['user_id' => $user->id]);
            }

            if ($payment) {
                app(PaymentService::class)->saveSettings($user, $payment, $request->user());
            }
        });

        $user->load(['student.grade', 'student.city', 'paymentSetting']);

        return apiResponse(
            data: new UserResource($user),
            message: 'İstifadəçi məlumatları yeniləndi.',
        );
    }

    /**
     * List pending users (backward compatibility)
     */
    public function pending()
    {
        $users = User::with(['student.grade', 'student.city'])
            ->where('is_approved', false)
            ->orderBy('created_at', 'desc')
            ->paginate(20);

        return apiPaginated($users, transform: fn($user) => new UserResource($user));
    }

    /**
     * Approve user
     */
    public function approve(User $user)
    {
        $user->update(['is_approved' => true]);

        return apiResponse(data: new UserResource($user), message: __('auth.account_approved'));
    }

    /**
     * Change user password as admin
     */
    public function changePassword(Request $request, User $user)
    {
        $request->validate([
            'password' => ['required', 'string', 'min:6'],
        ]);

        $user->update([
            'password' => \Illuminate\Support\Facades\Hash::make($request->password),
        ]);

        return apiResponse(data: new UserResource($user), message: 'Şifrə uğurla yeniləndi');
    }
}
