<?php

namespace App\Http\Controllers\Admin;

use App\Enums\StaffPermission;
use App\Enums\UserRole;
use App\Exceptions\BusinessException;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\StaffService;
use App\Support\Search;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

/** Trang "Nhân viên" (chỉ quản trị viên): danh sách, tạo tài khoản, cấp nhóm quyền, khóa / mở, đặt lại mật khẩu. */
class StaffController extends Controller
{
    public function __construct(private StaffService $staff) {}

    public function index(Request $request): View
    {
        $q = Search::clean($request->query('q'));                           // 01/12: tìm theo tên / email
        $people = User::whereIn('role', [UserRole::Staff->value, UserRole::Warehouse->value, UserRole::Admin->value])
            ->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('name', 'like', Search::contains($q))->orWhere('email', 'like', Search::contains($q))))
            ->orderByRaw("role = 'admin' DESC")->orderBy('role')->orderBy('name')->get();

        return view('admin.staff.index', compact('people'));
    }

    public function create(): View
    {
        $member = new User(['permissions' => StaffPermission::values()]);
        $member->role = UserRole::Staff;

        return view('admin.staff.create', ['member' => $member]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email', 'max:191', Rule::unique('users', 'email')],
            'password' => ['required', 'confirmed', Password::min(10)->letters()->numbers()],
            'role' => ['nullable', Rule::in([UserRole::Staff->value, UserRole::Warehouse->value])],
            'permissions' => ['nullable', 'array'], 'permissions.*' => [Rule::in(StaffPermission::values())],
        ], [], ['name' => 'họ tên', 'role' => 'vai trò', 'permissions' => 'quyền']);
        $member = $this->staff->create($data['name'], $data['email'], $data['password'], $data['permissions'] ?? [],
            UserRole::from($data['role'] ?? UserRole::Staff->value));

        return redirect()->route('admin.staff.index')->with('success', "Đã tạo tài khoản nhân viên {$member->email}.");
    }

    public function edit(User $staff): View|RedirectResponse
    {
        if (! $staff->role->isEmployee()) {
            return redirect()->route('admin.staff.index')->with('error', 'Chỉ sửa được tài khoản nhân viên ở đây.');
        }

        return view('admin.staff.edit', ['member' => $staff]);
    }

    public function update(Request $request, User $staff): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'password' => ['nullable', 'confirmed', Password::min(10)->letters()->numbers()],
            'role' => ['nullable', Rule::in([UserRole::Staff->value, UserRole::Warehouse->value])],
            'permissions' => ['nullable', 'array'], 'permissions.*' => [Rule::in(StaffPermission::values())],
        ], [], ['name' => 'họ tên', 'role' => 'vai trò', 'permissions' => 'quyền']);
        try {
            $this->staff->update($staff, $data['name'], $data['permissions'] ?? [], $request->boolean('is_active'), $data['password'] ?? null,
                isset($data['role']) ? UserRole::from($data['role']) : null);
        } catch (BusinessException $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('admin.staff.index')->with('success', "Đã cập nhật nhân viên {$staff->email}.");
    }
}
