<?php

namespace App\Http\Controllers\Api\Master;

use App\Http\Controllers\Controller;
use App\Models\Menu;
use App\Models\MenuSection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use App\Support\OtherPaymentDisbursementGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\Schema;

class MenuController extends Controller
{
    /*
    |--------------------------------------------------------------------------
    | Sidebar Menu User Login
    |--------------------------------------------------------------------------
    */
    public function navigation(Request $request): JsonResponse
    {
        $user = $request->user();

        if (!$user) {
            return response()->json([]);
        }

        $roleIds = DB::table('user_roles')
            ->where('user_id', $user->id)
            ->pluck('role_id');

        if ($roleIds->isEmpty()) {
            return response()->json([]);
        }

        /*
        |--------------------------------------------------------------------------
        | Ambil menu yang:
        | - dimiliki role user
        | - aktif
        | - tampil di sidebar
        |--------------------------------------------------------------------------
        */
        $rows = DB::table('menus as m')
            ->join('role_menus as rm', 'rm.menu_id', '=', 'm.id')
            ->whereIn('rm.role_id', $roleIds)
            ->where('m.is_active', true)
            ->where(function ($query) {
                $query
                    ->where('m.show_in_sidebar', true)
                    ->orWhereNull('m.show_in_sidebar');
            })
            ->select(
                'm.id',
                'm.parent_id',
                'm.menu_section_id',
                'm.name',
                'm.path',
                'm.route_name',
                'm.icon',
                'm.order_no'
            )
            ->orderBy('m.parent_id')
            ->orderBy('m.order_no')
            ->orderBy('m.name')
            ->get()
            ->unique('id')
            ->values();

        if ($rows->isEmpty()) {
            return response()->json([]);
        }

        /*
        |--------------------------------------------------------------------------
        | Pastikan parent dari menu yang tampil ikut terbawa
        |--------------------------------------------------------------------------
        | Ini jaga-jaga kalau role punya child menu tapi parent-nya belum ikut
        | tercatat di role_menus.
        |--------------------------------------------------------------------------
        */
        $rows = $this->appendMissingActiveParents($rows);

        $byId = [];

        foreach ($rows as $row) {
            $to = null;

            if (!empty($row->path)) {
                $to = [
                    'path' => $row->path,
                ];
            } elseif (!empty($row->route_name)) {
                $to = [
                    'name' => $row->route_name,
                ];
            }

            $byId[(int) $row->id] = [
                'id' => (int) $row->id,
                'parent_id' => $row->parent_id !== null
                    ? (int) $row->parent_id
                    : null,
                'menu_section_id' => $row->menu_section_id !== null
                    ? (int) $row->menu_section_id
                    : null,
                'title' => $row->name,
                'icon' => !empty($row->icon)
                    ? ['icon' => $row->icon]
                    : null,
                'to' => $to,
                'order_no' => (int) ($row->order_no ?? 0),
                'children' => [],
            ];
        }

        $tree = [];

        foreach ($byId as $id => &$node) {
            $parentId = $node['parent_id'];

            if (
                $parentId !== null
                && isset($byId[$parentId])
            ) {
                $byId[$parentId]['children'][] = &$node;
            } else {
                $tree[] = &$node;
            }
        }

        unset($node);

        /*
        |--------------------------------------------------------------------------
        | Sisipkan judul section
        |--------------------------------------------------------------------------
        | Dikerjakan SEBELUM cleanMaterioMenu, selagi menu_section_id masih
        | melekat pada tiap simpul -- pembersih itulah yang membuangnya.
        |--------------------------------------------------------------------------
        */
        $tree = $this->applyMenuSections($tree);

        $result = $this->cleanMaterioMenu($tree);

        /*
        |--------------------------------------------------------------------------
        | Badge sidebar
        |--------------------------------------------------------------------------
        | Badge dihitung setelah menu selesai dibentuk.
        | Jadi tidak akan error undefined variable.
        |--------------------------------------------------------------------------
        */
        $badges = $this->buildApprovalBadges($user);

        $result = $this->injectNavigationBadges($result, $badges);

        return response()->json($result);
    }

    /*
    |--------------------------------------------------------------------------
    | Menu Management Index
    |--------------------------------------------------------------------------
    */
    public function index(Request $request): JsonResponse
    {
        $this->ensurePermission(
            request: $request,
            permission: 'auth_menu.view',
            message: 'Anda tidak memiliki akses melihat Menu Management.',
        );

        $menus = Menu::query()
            ->orderByRaw('parent_id NULLS FIRST')
            ->orderBy('order_no')
            ->orderBy('name')
            ->get([
                'id',
                'parent_id',
                'menu_section_id',
                'name',
                'path',
                'route_name',
                'icon',
                'order_no',
                'permission_key',
                'show_in_sidebar',
                'is_active',
                'created_at',
                'updated_at',
            ]);

        return response()->json([
            'success' => true,
            'message' => 'Data menu berhasil dimuat.',
            'data' => [
                'flat' => $menus->values(),
                'tree' => $this->buildTree($menus),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->ensurePermission(
            request: $request,
            permission: 'auth_menu.create',
            message: 'Anda tidak memiliki akses membuat menu.',
        );

        $validated = $this->validatePayload($request);

        $nextIsActive = (bool) ($validated['is_active'] ?? true);

        if ($nextIsActive) {
            $this->validateParentChainIsActive($validated['parent_id'] ?? null);
        }

        $this->validateOrderNoIsUnique(
            null,
            $validated['parent_id'] ?? null,
            (int) ($validated['order_no'] ?? 0),
        );

        $menu = DB::transaction(function () use ($validated) {
            $menu = Menu::create([
                'parent_id' => $validated['parent_id'] ?? null,
                'menu_section_id' => ($validated['parent_id'] ?? null) === null
                    ? ($validated['menu_section_id'] ?? null)
                    : null,
                'name' => $validated['name'],
                'path' => $validated['path'] ?? null,
                'route_name' => $validated['route_name'] ?? null,
                'icon' => $validated['icon'] ?? null,
                'order_no' => (int) ($validated['order_no'] ?? 0),
                'permission_key' => null,
                'show_in_sidebar' => (bool) ($validated['show_in_sidebar'] ?? true),
                'is_active' => (bool) ($validated['is_active'] ?? true),
            ]);

            /*
            |--------------------------------------------------------------------------
            | Auto assign ke role SA
            |--------------------------------------------------------------------------
            */
            $superAdminRoleId = DB::table('roles')
                ->where('kode', 'SA')
                ->value('id');

            if ($superAdminRoleId) {
                DB::table('role_menus')->updateOrInsert([
                    'role_id' => $superAdminRoleId,
                    'menu_id' => $menu->id,
                ], []);
            }

            return $menu;
        });

        return response()->json([
            'success' => true,
            'message' => 'Menu berhasil dibuat.',
            'data' => $menu,
        ], 201);
    }

    public function show(Request $request, Menu $menu): JsonResponse
    {
        $this->ensurePermission(
            request: $request,
            permission: 'auth_menu.view',
            message: 'Anda tidak memiliki akses melihat detail menu.',
        );

        return response()->json([
            'success' => true,
            'message' => 'Detail menu berhasil dimuat.',
            'data' => $menu,
        ]);
    }

    public function update(Request $request, Menu $menu): JsonResponse
    {
        $this->ensurePermission(
            request: $request,
            permission: 'auth_menu.update',
            message: 'Anda tidak memiliki akses memperbarui menu.',
        );

        $validated = $this->validatePayload($request, $menu);

        $this->validateOrderNoIsUnique(
            (int) $menu->id,
            $validated['parent_id'] ?? null,
            (int) ($validated['order_no'] ?? 0),
        );

        $this->validateParentIsNotDescendant(
            (int) $menu->id,
            $validated['parent_id'] ?? null,
        );

        $nextIsActive = (bool) ($validated['is_active'] ?? true);
        $nextParentId = $validated['parent_id'] ?? null;

        if (!$nextIsActive && $menu->is_active) {
            $this->validateCanDeactivateMenu($menu);
        }

        if ($nextIsActive) {
            $this->validateParentChainIsActive($nextParentId);
        }

        $menu->update([
            'parent_id' => $validated['parent_id'] ?? null,
            'menu_section_id' => ($validated['parent_id'] ?? null) === null
                ? ($validated['menu_section_id'] ?? null)
                : null,
            'name' => $validated['name'],
            'path' => $validated['path'] ?? null,
            'route_name' => $validated['route_name'] ?? null,
            'icon' => $validated['icon'] ?? null,
            'order_no' => (int) ($validated['order_no'] ?? 0),
            'permission_key' => null,
            'show_in_sidebar' => (bool) ($validated['show_in_sidebar'] ?? true),
            'is_active' => (bool) ($validated['is_active'] ?? true),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Menu berhasil diperbarui.',
            'data' => $menu->fresh(),
        ]);
    }

    public function toggleActive(Request $request, Menu $menu): JsonResponse
    {
        $this->ensurePermission(
            request: $request,
            permission: 'auth_menu.update',
            message: 'Anda tidak memiliki akses mengubah status menu.',
        );

        $nextStatus = !$menu->is_active;

        /*
        |--------------------------------------------------------------------------
        | Jika mau dinonaktifkan, pastikan tidak punya child aktif.
        |--------------------------------------------------------------------------
        */
        if (!$nextStatus) {
            $this->validateCanDeactivateMenu($menu);
        }

        /*
        |--------------------------------------------------------------------------
        | Jika mau diaktifkan, pastikan parent/ancestor aktif.
        |--------------------------------------------------------------------------
        */
        if ($nextStatus) {
            $this->validateParentChainIsActive($menu->parent_id);
        }

        $menu->update([
            'is_active' => $nextStatus,
        ]);

        return response()->json([
            'success' => true,
            'message' => $menu->is_active
                ? 'Menu berhasil diaktifkan.'
                : 'Menu berhasil dinonaktifkan.',
            'data' => $menu->fresh(),
        ]);
    }

    public function destroy(Request $request, Menu $menu): JsonResponse
    {
        $this->ensurePermission(
            request: $request,
            permission: 'auth_menu.delete',
            message: 'Anda tidak memiliki akses menghapus menu.',
        );

        $hasChildren = Menu::query()
            ->where('parent_id', $menu->id)
            ->exists();

        if ($hasChildren) {
            throw ValidationException::withMessages([
                'menu' => [
                    'Menu masih memiliki child. Pindahkan atau nonaktifkan child terlebih dahulu.',
                ],
            ]);
        }

        $usedByRoles = DB::table('role_menus')
            ->where('menu_id', $menu->id)
            ->exists();

        if ($usedByRoles) {
            $menu->update([
                'is_active' => false,
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Menu sudah digunakan role, sehingga menu dinonaktifkan bukan dihapus.',
                'data' => $menu->fresh(),
            ]);
        }

        $menu->delete();

        return response()->json([
            'success' => true,
            'message' => 'Menu berhasil dihapus.',
        ]);
    }

    private function ensurePermission(
        Request $request,
        string $permission,
        string $message,
    ): void {
        $user = $request->user();

        if (
            !$user
            || !$user->hasPermission($permission)
        ) {
            abort(403, $message);
        }
    }

    private function validatePayload(
        Request $request,
        ?Menu $menu = null,
    ): array {
        $validated = $request->validate([
            'parent_id' => [
                'nullable',
                'integer',
                'exists:menus,id',
            ],

            /*
            | Section hanya berlaku bagi menu induk; submenu mengikuti
            | induknya. Nilainya tetap diterima apa adanya di sini dan
            | dikosongkan belakangan bila menunya ternyata punya induk --
            | menolaknya mentah-mentah akan menggagalkan penyimpanan hanya
            | karena layar mengirim medan yang tidak relevan.
            */
            'menu_section_id' => [
                'nullable',
                'integer',
                'exists:menu_sections,id',
            ],

            'name' => [
                'required',
                'string',
                'max:150',
            ],

            'path' => [
                'nullable',
                'string',
                'max:255',
            ],

            'route_name' => [
                'nullable',
                'string',
                'max:150',
            ],

            'icon' => [
                'nullable',
                'string',
                'max:150',
            ],

            'order_no' => [
                'nullable',
                'integer',
                'min:0',
            ],

            'permission_key' => [
                'nullable',
                'string',
                'max:150',
            ],

            'show_in_sidebar' => [
                'nullable',
                'boolean',
            ],

            'is_active' => [
                'nullable',
                'boolean',
            ],
        ]);

        $path = trim((string) ($validated['path'] ?? ''));
        $routeName = trim((string) ($validated['route_name'] ?? ''));
        $showInSidebar = (bool) ($validated['show_in_sidebar'] ?? true);

        if ($path === '') {
            $validated['path'] = null;
        }

        if ($routeName === '') {
            $validated['route_name'] = null;
        }

        /*
        |--------------------------------------------------------------------------
        | Hidden page wajib punya path
        |--------------------------------------------------------------------------
        */
        if (!$showInSidebar && empty($validated['path'])) {
            throw ValidationException::withMessages([
                'path' => [
                    'Hidden page wajib memiliki path.',
                ],
            ]);
        }

        /*
        |--------------------------------------------------------------------------
        | Unique path jika path diisi
        |--------------------------------------------------------------------------
        */
        if (!empty($validated['path'])) {
            $exists = Menu::query()
                ->where('path', $validated['path'])
                ->when($menu, function ($query) use ($menu) {
                    $query->where('id', '!=', $menu->id);
                })
                ->exists();

            if ($exists) {
                throw ValidationException::withMessages([
                    'path' => [
                        'Path sudah digunakan menu lain.',
                    ],
                ]);
            }
        }

        /*
        |--------------------------------------------------------------------------
        | Unique route_name jika route_name diisi
        |--------------------------------------------------------------------------
        */
        if (!empty($validated['route_name'])) {
            $exists = Menu::query()
                ->where('route_name', $validated['route_name'])
                ->when($menu, function ($query) use ($menu) {
                    $query->where('id', '!=', $menu->id);
                })
                ->exists();

            if ($exists) {
                throw ValidationException::withMessages([
                    'route_name' => [
                        'Route name sudah digunakan menu lain.',
                    ],
                ]);
            }
        }

        return $validated;
    }

    private function validateParentIsNotDescendant(
        ?int $menuId,
        ?int $parentId,
    ): void {
        if (!$menuId || !$parentId) {
            return;
        }

        if ((int) $menuId === (int) $parentId) {
            throw ValidationException::withMessages([
                'parent_id' => [
                    'Menu tidak boleh menjadi parent untuk dirinya sendiri.',
                ],
            ]);
        }

        $currentParentId = $parentId;

        while ($currentParentId) {
            if ((int) $currentParentId === (int) $menuId) {
                throw ValidationException::withMessages([
                    'parent_id' => [
                        'Menu tidak boleh dipindahkan ke child turunannya sendiri.',
                    ],
                ]);
            }

            $currentParentId = Menu::query()
                ->where('id', $currentParentId)
                ->value('parent_id');
        }
    }

    private function appendMissingActiveParents($rows)
    {
        $allRows = collect($rows);
        $loadedIds = $allRows
            ->pluck('id')
            ->map(fn($id): int => (int) $id)
            ->unique()
            ->values();

        $parentIds = $allRows
            ->pluck('parent_id')
            ->filter(fn($id) => $id !== null)
            ->map(fn($id): int => (int) $id)
            ->unique()
            ->values();

        while ($parentIds->diff($loadedIds)->isNotEmpty()) {
            $missingParentIds = $parentIds
                ->diff($loadedIds)
                ->values();

            $parents = DB::table('menus as m')
                ->whereIn('m.id', $missingParentIds->all())
                ->where('m.is_active', true)
                ->where(function ($query) {
                    $query
                        ->where('m.show_in_sidebar', true)
                        ->orWhereNull('m.show_in_sidebar');
                })
                ->select(
                    'm.id',
                    'm.parent_id',
                    'm.name',
                    'm.path',
                    'm.route_name',
                    'm.icon',
                    'm.order_no'
                )
                ->get();

            if ($parents->isEmpty()) {
                break;
            }

            $allRows = $allRows->merge($parents);

            $loadedIds = $allRows
                ->pluck('id')
                ->map(fn($id): int => (int) $id)
                ->unique()
                ->values();

            $parentIds = $allRows
                ->pluck('parent_id')
                ->filter(fn($id) => $id !== null)
                ->map(fn($id): int => (int) $id)
                ->unique()
                ->values();
        }

        return $allRows
            ->unique('id')
            ->sortBy([
                ['parent_id', 'asc'],
                ['order_no', 'asc'],
                ['name', 'asc'],
            ])
            ->values();
    }

    /*
    |--------------------------------------------------------------------------
    | Menyisipkan judul section di antara menu teratas
    |--------------------------------------------------------------------------
    | Tema menggambar sebuah item sebagai judul kelompok begitu ia punya
    | properti 'heading' -- lihat VerticalNav.vue. Jadi yang dikerjakan di sini
    | hanya menyusun ulang deretnya:
    |
    |   [menu tanpa section]       <- Dashboard dan sejenisnya, di paling atas
    |   { heading: 'FINANCE' }
    |   [menu-menu Finance]
    |   { heading: 'PROCUREMENT' }
    |   [menu-menu Procurement]
    |
    | TIGA ATURAN, DAN KETIGANYA PENTING:
    |
    | 1. Menu tanpa section digambar LEBIH DULU, sebelum heading mana pun.
    |    Dashboard memang pantas berdiri sendiri di puncak, dan menu yang
    |    sectionnya belum diisi tidak boleh lenyap hanya karena itu.
    |
    | 2. Section yang KOSONG tidak digambar. Sidebar disaring per role, jadi
    |    sebuah section bisa saja tidak menyisakan satu pun menu bagi
    |    seseorang -- dan judul yang menggantung tanpa isi terbaca seperti
    |    menu yang rusak atau hak akses yang hilang.
    |
    | 3. Section NONAKTIF atau TERHAPUS diperlakukan seperti tanpa section.
    |    Menunya naik ke bagian teratas, bukan ikut hilang: yang dinonaktifkan
    |    pengelompokannya, bukan menunya.
    |--------------------------------------------------------------------------
    */
    private function applyMenuSections(array $roots): array
    {
        $sections = MenuSection::query()
            ->where('is_active', true)
            ->orderBy('order_no')
            ->orderBy('name')
            ->get(['id', 'name']);

        if ($sections->isEmpty()) {
            return $roots;
        }

        $dikenal = $sections->keyBy('id');

        $tanpaSection = [];
        $perSection = [];

        foreach ($roots as $root) {
            $sectionId = $root['menu_section_id'] ?? null;

            if ($sectionId === null || !$dikenal->has($sectionId)) {
                $tanpaSection[] = $root;

                continue;
            }

            $perSection[$sectionId][] = $root;
        }

        $hasil = $tanpaSection;

        foreach ($sections as $section) {
            $isi = $perSection[$section->id] ?? [];

            if ($isi === []) {
                continue;
            }

            $hasil[] = ['heading' => $section->name];

            foreach ($isi as $menu) {
                $hasil[] = $menu;
            }
        }

        return $hasil;
    }

    private function cleanMaterioMenu(array $items): array
    {
        return array_values(array_map(function (array $item): array {
            /*
            | Judul section dibiarkan apa adanya.
            |
            | Ia bukan menu: tidak punya tujuan, tidak punya anak, dan tidak
            | boleh diberi 'to' => '#' seperti perlakuan simpul tanpa anak di
            | bawah -- itu akan membuatnya tergambar sebagai tautan mati.
            */
            if (array_key_exists('heading', $item)) {
                return ['heading' => $item['heading']];
            }

            unset($item['id'], $item['parent_id'], $item['menu_section_id'], $item['order_no']);

            if (empty($item['icon'])) {
                unset($item['icon']);
            }

            if (!empty($item['children'])) {
                $item['children'] = $this->cleanMaterioMenu($item['children']);

                /*
                |--------------------------------------------------------------------------
                | Parent group tidak boleh punya to
                |--------------------------------------------------------------------------
                */
                unset($item['to']);
            } else {
                unset($item['children']);

                if (empty($item['to'])) {
                    $item['to'] = [
                        'path' => '#',
                    ];
                }
            }

            return $item;
        }, $items));
    }

    private function buildTree($menus, ?int $parentId = null): array
    {
        return $menus
            ->where('parent_id', $parentId)
            ->sortBy([
                ['order_no', 'asc'],
                ['name', 'asc'],
            ])
            ->map(function (Menu $menu) use ($menus): array {
                return [
                    'id' => $menu->id,
                    'parent_id' => $menu->parent_id,
                    'menu_section_id' => $menu->menu_section_id,
                    'name' => $menu->name,
                    'path' => $menu->path,
                    'route_name' => $menu->route_name,
                    'icon' => $menu->icon,
                    'order_no' => $menu->order_no,
                    'permission_key' => $menu->permission_key,
                    'show_in_sidebar' => (bool) $menu->show_in_sidebar,
                    'is_active' => (bool) $menu->is_active,
                    'type' => $this->resolveMenuType($menu),
                    'children' => $this->buildTree($menus, (int) $menu->id),
                ];
            })
            ->values()
            ->all();
    }

    private function resolveMenuType(Menu $menu): string
    {
        if (!$menu->path) {
            return 'GROUP';
        }

        if (!$menu->show_in_sidebar) {
            return 'HIDDEN_PAGE';
        }

        return 'SIDEBAR_PAGE';
    }

    private function validateOrderNoIsUnique(
        ?int $menuId,
        ?int $parentId,
        int $orderNo,
    ): void {
        $query = Menu::query()
            ->where('order_no', $orderNo);

        if ($parentId === null) {
            $query->whereNull('parent_id');
        } else {
            $query->where('parent_id', $parentId);
        }

        if ($menuId) {
            $query->where('id', '!=', $menuId);
        }

        if ($query->exists()) {
            throw ValidationException::withMessages([
                'order_no' => [
                    'Order sudah digunakan pada parent menu yang sama.',
                ],
            ]);
        }
    }

    private function validateCanDeactivateMenu(Menu $menu): void
    {
        $activeChildCount = Menu::query()
            ->where('parent_id', $menu->id)
            ->where('is_active', true)
            ->count();

        if ($activeChildCount > 0) {
            throw ValidationException::withMessages([
                'menu' => [
                    'Menu tidak dapat dinonaktifkan karena masih memiliki child menu yang aktif. Nonaktifkan atau pindahkan child menu terlebih dahulu.',
                ],
            ]);
        }
    }

    private function validateParentChainIsActive(?int $parentId): void
    {
        $currentParentId = $parentId;

        while ($currentParentId) {
            $parent = Menu::query()
                ->where('id', $currentParentId)
                ->first();

            if (!$parent) {
                return;
            }

            if (!$parent->is_active) {
                throw ValidationException::withMessages([
                    'parent_id' => [
                        'Menu tidak dapat diaktifkan karena parent menu atau salah satu parent di atasnya masih nonaktif.',
                    ],
                ]);
            }

            $currentParentId = $parent->parent_id;
        }
    }

    private function getUserRoleIds($user): \Illuminate\Support\Collection
    {
        $userRoleIds = collect();

        if (
            isset($user->role_id)
            && $user->role_id
        ) {
            $userRoleIds->push((int) $user->role_id);
        }

        if (\Illuminate\Support\Facades\Schema::hasTable('role_user')) {
            $userRoleIds = $userRoleIds->merge(
                \Illuminate\Support\Facades\DB::table('role_user')
                    ->where('user_id', $user->id)
                    ->pluck('role_id')
                    ->map(fn($id) => (int) $id)
            );
        }

        if (\Illuminate\Support\Facades\Schema::hasTable('user_roles')) {
            $userRoleIds = $userRoleIds->merge(
                \Illuminate\Support\Facades\DB::table('user_roles')
                    ->where('user_id', $user->id)
                    ->pluck('role_id')
                    ->map(fn($id) => (int) $id)
            );
        }

        return $userRoleIds
            ->filter(fn($id) => (int) $id > 0)
            ->map(fn($id) => (int) $id)
            ->unique()
            ->values();
    }

    private function countWaitingMyPurchaseRequests($user): int
    {
        $userRoleIds = $this->getUserRoleIds($user);

        return \App\Models\PurchaseRequest::query()
            ->whereRaw(
                'UPPER(TRIM(purchase_requests.status)) = ?',
                ['IN PROGRESS'],
            )
            ->whereHas('approvals', function ($approvalQuery) use ($user, $userRoleIds) {
                $approvalQuery
                    ->whereRaw(
                        'UPPER(TRIM(purchase_request_approvals.status)) = ?',
                        ['WAITING'],
                    )
                    ->whereRaw(
                        'purchase_request_approvals.step_order = (
                        SELECT MIN(pra_min.step_order)
                        FROM purchase_request_approvals AS pra_min
                        WHERE pra_min.purchase_request_id = purchase_request_approvals.purchase_request_id
                          AND UPPER(TRIM(pra_min.status)) = ?
                    )',
                        ['WAITING'],
                    )
                    ->where(function ($approverQuery) use ($user, $userRoleIds) {
                        $approverQuery->where(function ($userQuery) use ($user) {
                            $userQuery
                                ->whereRaw(
                                    'UPPER(TRIM(purchase_request_approvals.approver_type)) = ?',
                                    ['USER'],
                                )
                                ->where(
                                    'purchase_request_approvals.approver_id',
                                    $user->id,
                                );
                        });

                        if ($userRoleIds->isNotEmpty()) {
                            $approverQuery->orWhere(function ($roleQuery) use ($userRoleIds) {
                                $roleQuery
                                    ->whereRaw(
                                        'UPPER(TRIM(purchase_request_approvals.approver_type)) = ?',
                                        ['ROLE'],
                                    )
                                    ->whereIn(
                                        'purchase_request_approvals.approver_id',
                                        $userRoleIds->all(),
                                    );
                            });
                        }
                    });
            })
            ->count();
    }

    private function countWaitingMyPurchaseOrders($user): int
    {
        $userRoleIds = $this->getUserRoleIds($user);

        return \App\Models\PurchaseOrder::query()
            ->whereRaw(
                'UPPER(TRIM(purchase_orders.status)) = ?',
                ['IN PROGRESS'],
            )
            ->whereHas('approvals', function ($approvalQuery) use ($user, $userRoleIds) {
                $approvalQuery
                    ->whereRaw(
                        'UPPER(TRIM(purchase_order_approvals.status)) = ?',
                        ['WAITING'],
                    )
                    ->whereRaw(
                        'purchase_order_approvals.step_order = (
                        SELECT MIN(poa_min.step_order)
                        FROM purchase_order_approvals AS poa_min
                        WHERE poa_min.purchase_order_id = purchase_order_approvals.purchase_order_id
                          AND UPPER(TRIM(poa_min.status)) = ?
                    )',
                        ['WAITING'],
                    )
                    ->where(function ($approverQuery) use ($user, $userRoleIds) {
                        $approverQuery->where(function ($userQuery) use ($user) {
                            $userQuery
                                ->whereRaw(
                                    'UPPER(TRIM(purchase_order_approvals.approver_type)) = ?',
                                    ['USER'],
                                )
                                ->where(
                                    'purchase_order_approvals.approver_id',
                                    $user->id,
                                );
                        });

                        if ($userRoleIds->isNotEmpty()) {
                            $approverQuery->orWhere(function ($roleQuery) use ($userRoleIds) {
                                $roleQuery
                                    ->whereRaw(
                                        'UPPER(TRIM(purchase_order_approvals.approver_type)) = ?',
                                        ['ROLE'],
                                    )
                                    ->whereIn(
                                        'purchase_order_approvals.approver_id',
                                        $userRoleIds->all(),
                                    );
                            });
                        }
                    });
            })
            ->count();
    }

    private function injectNavigationBadges(array $menus, array $badges): array
    {
        $approvalModules = $this->approvalBadgeModules();

        return collect($menus)
            ->map(function (array $menu) use ($badges, $approvalModules) {
                if (!empty($menu['children']) && is_array($menu['children'])) {
                    $menu['children'] = $this->injectNavigationBadges($menu['children'], $badges);
                }

                $title = strtolower(trim((string) ($menu['title'] ?? $menu['name'] ?? '')));
                $path = strtolower(trim((string) ($menu['to']['path'] ?? $menu['path'] ?? '')));

                $ownBadgeCount = 0;

                foreach ($approvalModules as $moduleKey => $config) {
                    /*
                    | Jalur PERSIS lebih dulu, bila modulnya menyebutkannya.
                    |
                    | Pencocokan potongan kata tidak cukup untuk modul yang namanya
                    | saling mengandung: jalur Realisasi memuat 'cash_advance', dan
                    | judul "Realisasi FPU" memuat 'fpu'. Apa pun kata kunci yang
                    | dipilih, salah satu menu akan mencuri hitungan yang lain.
                    |
                    | Modul lama tidak menyebutkan menu_paths, jadi tetap memakai
                    | kata kunci seperti sebelumnya.
                    */
                    if (!empty($config['menu_paths'])) {
                        foreach ($config['menu_paths'] as $exactPath) {
                            if ($path === strtolower(trim((string) $exactPath))) {
                                $ownBadgeCount += (int) ($badges[$moduleKey] ?? 0);
                                break;
                            }
                        }

                        continue;
                    }

                    foreach (($config['menu_keywords'] ?? []) as $keyword) {
                        $normalizedKeyword = strtolower(trim((string) $keyword));

                        if ($normalizedKeyword === '') {
                            continue;
                        }

                        if (
                            str_contains($title, $normalizedKeyword)
                            || str_contains($path, $normalizedKeyword)
                        ) {
                            $ownBadgeCount += (int) ($badges[$moduleKey] ?? 0);
                            break;
                        }
                    }
                }

                $childrenBadgeCount = collect($menu['children'] ?? [])
                    ->sum(fn(array $child): int => (int) ($child['badge_count'] ?? 0));

                $totalBadgeCount = $ownBadgeCount + $childrenBadgeCount;

                if ($totalBadgeCount > 0) {
                    $menu['badge_count'] = $totalBadgeCount;
                    $menu['badge_color'] = 'error';
                    $menu['badgeContent'] = $totalBadgeCount > 99
                        ? '99+'
                        : (string) $totalBadgeCount;
                    $menu['badgeClass'] = 'bg-error';
                } else {
                    unset(
                        $menu['badge_count'],
                        $menu['badge_color'],
                        $menu['badgeContent'],
                        $menu['badgeClass']
                    );
                }

                return $menu;
            })
            ->values()
            ->all();
    }

    private function approvalBadgeModules(): array
    {
        return [
            'purchase_request' => [
                'document_table' => 'purchase_requests',
                'approval_table' => 'purchase_request_approvals',

                'document_primary_key' => 'id',
                'approval_foreign_key' => 'purchase_request_id',

                'document_status_column' => 'status',
                'document_in_progress_status' => 'IN PROGRESS',

                'approval_status_column' => 'status',
                'waiting_status' => 'WAITING',

                'step_order_column' => 'step_order',
                'approver_type_column' => 'approver_type',
                'approver_id_column' => 'approver_id',

                'menu_keywords' => [
                    'purchase requisition',
                    'purchase_request',
                    'purchase-requisition',
                    'purchase_requisition',
                ],
            ],

            'purchase_order' => [
                'document_table' => 'purchase_orders',
                'approval_table' => 'purchase_order_approvals',

                'document_primary_key' => 'id',
                'approval_foreign_key' => 'purchase_order_id',

                'document_status_column' => 'status',
                'document_in_progress_status' => 'IN PROGRESS',

                'approval_status_column' => 'status',
                'waiting_status' => 'WAITING',

                'step_order_column' => 'step_order',
                'approver_type_column' => 'approver_type',
                'approver_id_column' => 'approver_id',

                'menu_keywords' => [
                    'purchase order',
                    'purchase_order',
                    'purchase-order',
                ],
            ],

            'vendor' => [
                'document_table' => 'master_vendor',
                'approval_table' => 'master_vendor_approvals',

                'document_primary_key' => 'id',
                'approval_foreign_key' => 'vendor_id',

                'document_status_column' => 'status_approval',
                'document_in_progress_status' => 'PENDING REVIEW',

                'approval_status_column' => 'status',
                'waiting_status' => 'WAITING',

                'step_order_column' => 'step_order',
                'approver_type_column' => 'approver_type',
                'approver_id_column' => 'approver_id',

                'menu_keywords' => [
                    'vendor',
                    'master vendor',
                    'master_vendor',
                    'master-vendor',
                ],
            ],
            /*
            | Keluarga Pengajuan Dana dan Perjalanan Dinas.
            |
            | Keempatnya memakai menu_paths, bukan kata kunci -- lihat alasannya
            | pada injectNavigationBadges().
            */
            'cash_advance' => [
                'document_table' => 'cash_advances',
                'approval_table' => 'cash_advance_approvals',

                'document_primary_key' => 'id',
                'approval_foreign_key' => 'cash_advance_id',

                'document_status_column' => 'status',
                'document_in_progress_status' => 'IN PROGRESS',

                'approval_status_column' => 'status',
                'waiting_status' => 'WAITING',

                'step_order_column' => 'step_order',
                'approver_type_column' => 'approver_type',
                'approver_id_column' => 'approver_id',

                'menu_paths' => ['/fund_request/cash_advance'],
            ],

            'cash_advance_realization' => [
                'document_table' => 'cash_advance_realizations',
                'approval_table' => 'cash_advance_realization_approvals',

                'document_primary_key' => 'id',
                'approval_foreign_key' => 'cash_advance_realization_id',

                'document_status_column' => 'status',
                'document_in_progress_status' => 'IN PROGRESS',

                'approval_status_column' => 'status',
                'waiting_status' => 'WAITING',

                'step_order_column' => 'step_order',
                'approver_type_column' => 'approver_type',
                'approver_id_column' => 'approver_id',

                'menu_paths' => ['/fund_request/cash_advance_realization'],
            ],

            'claim' => [
                'document_table' => 'claims',
                'approval_table' => 'claim_approvals',

                'document_primary_key' => 'id',
                'approval_foreign_key' => 'claim_id',

                'document_status_column' => 'status',
                'document_in_progress_status' => 'IN PROGRESS',

                'approval_status_column' => 'status',
                'waiting_status' => 'WAITING',

                'step_order_column' => 'step_order',
                'approver_type_column' => 'approver_type',
                'approver_id_column' => 'approver_id',

                'menu_paths' => ['/fund_request/claim'],
            ],

            /*
            | Petty Cash.
            |
            | menu_paths, bukan menu_keywords: judulnya "Petty Cash" dan di
            | sebelahnya ada "Top Up Petty Cash" yang memuat kata yang sama
            | persis. Dicocokkan sebagai potongan kata, angka petty cash akan
            | ikut menempel pada menu top up yang antreannya lain sama sekali.
            */
            'petty_cash' => [
                'document_table' => 'petty_cashes',
                'approval_table' => 'petty_cash_approvals',

                'document_primary_key' => 'id',
                'approval_foreign_key' => 'petty_cash_id',

                'document_status_column' => 'status',
                'document_in_progress_status' => 'IN PROGRESS',

                'approval_status_column' => 'status',
                'waiting_status' => 'WAITING',

                'step_order_column' => 'step_order',
                'approver_type_column' => 'approver_type',
                'approver_id_column' => 'approver_id',

                'menu_paths' => ['/fund_request/petty_cash'],
            ],

            /*
            | Top Up Petty Cash.
            |
            | Modul ini punya alur approval sendiri sejak awal, tetapi tidak
            | pernah terdaftar di sini -- jadi dokumennya bisa menggantung di
            | meja seseorang tanpa satu angka pun di sidebar yang memberitahu.
            | Satu-satunya cara menemukannya adalah membuka halamannya.
            |
            | Jalurnya persis, bukan kata kunci: 'petty_cash' adalah awalan
            | dari 'petty_cash_topup', jadi pencocokan potongan kata akan
            | membuat kedua menu saling mencuri hitungan.
            */
            'petty_cash_topup' => [
                'document_table' => 'petty_cash_topups',
                'approval_table' => 'petty_cash_topup_approvals',

                'document_primary_key' => 'id',
                'approval_foreign_key' => 'petty_cash_topup_id',

                'document_status_column' => 'status',
                'document_in_progress_status' => 'IN PROGRESS',

                'approval_status_column' => 'status',
                'waiting_status' => 'WAITING',

                'step_order_column' => 'step_order',
                'approver_type_column' => 'approver_type',
                'approver_id_column' => 'approver_id',

                'menu_paths' => ['/fund_request/petty_cash_topup'],
            ],

            'business_trip' => [
                'document_table' => 'business_trips',
                'approval_table' => 'business_trip_approvals',

                'document_primary_key' => 'id',
                'approval_foreign_key' => 'business_trip_id',

                'document_status_column' => 'status',
                'document_in_progress_status' => 'IN PROGRESS',

                'approval_status_column' => 'status',
                'waiting_status' => 'WAITING',

                'step_order_column' => 'step_order',
                'approver_type_column' => 'approver_type',
                'approver_id_column' => 'approver_id',

                'menu_paths' => ['/business_trip/perdin'],
            ],

            /*
            | Other Payment.
            |
            | Memakai menu_paths dengan alasan yang sama seperti keluarga
            | Pengajuan Dana: jalurnya '/cash_bank/other_payment' sedangkan
            | judulnya 'Other Payment' -- kata "Payment" terlalu umum untuk
            | dicocokkan sebagai potongan kata tanpa menyerempet menu lain.
            |
            | Angkanya naik ke menu induk Cash & Bank dengan sendirinya:
            | injectNavigationBadges menjumlahkan badge anak ke induknya.
            */
            'other_payment' => [
                'document_table' => 'other_payments',
                'approval_table' => 'other_payment_approvals',

                'document_primary_key' => 'id',
                'approval_foreign_key' => 'other_payment_id',

                'document_status_column' => 'status',
                'document_in_progress_status' => 'IN PROGRESS',

                'approval_status_column' => 'status',
                'waiting_status' => 'WAITING',

                'step_order_column' => 'step_order',
                'approver_type_column' => 'approver_type',
                'approver_id_column' => 'approver_id',

                'menu_paths' => ['/cash_bank/other_payment'],
            ],

            /*
            | Journal Voucher.
            |
            | DIDAFTARKAN SEBELUM ALUR APPROVALNYA ADA, dan itu disengaja.
            |
            | Modulnya belum punya submit/approve, jadi untuk sekarang
            | hitungannya selalu nol -- tidak akan pernah ada baris WAITING.
            | Didaftarkan sejak sekarang supaya angkanya langsung muncul
            | begitu alurnya menyusul, bukan menunggu seseorang ingat bahwa
            | berkas ini juga perlu disentuh. Top Up Petty Cash sempat
            | menggantung justru karena terlewat di sini.
            */
            'journal_voucher' => [
                'document_table' => 'journal_vouchers',
                'approval_table' => 'journal_voucher_approvals',

                'document_primary_key' => 'id',
                'approval_foreign_key' => 'journal_voucher_id',

                'document_status_column' => 'status',
                'document_in_progress_status' => 'IN PROGRESS',

                'approval_status_column' => 'status',
                'waiting_status' => 'WAITING',

                'step_order_column' => 'step_order',
                'approver_type_column' => 'approver_type',
                'approver_id_column' => 'approver_id',

                'menu_paths' => ['/general_ledger/journal_voucher'],
            ],

            'inventory_po' => [
                'menu_keywords' => [
                    'inventory purchase order',
                    'inventory po',
                    'vendor po',
                    'PO Supplier',
                    'po-supplier',
                ],

            ],
        ];
    }

    private function buildApprovalBadges($user): array
    {
        $badges = [];

        foreach ($this->approvalBadgeModules() as $moduleKey => $config) {
            if ($moduleKey === 'inventory_po') {
                // Badge Inventory PO
                $badges[$moduleKey] = $this->countInventoryPOBadge($user);
            } else {
                $badges[$moduleKey] = $this->countWaitingMyApprovalByConfig($user, $config);
            }
            // $badges[$moduleKey] = $this->countWaitingMyApprovalByConfig($user, $config);

        }

        /*
        | Antrean operasional ditambahkan ke angka yang sama.
        |
        | Bukan badge kedua: yang membuka sidebar ingin tahu "ada berapa yang
        | menunggu saya di sini", bukan menjumlahkan dua angka sendiri. Satu
        | dokumen pun tidak mungkin terhitung dua kali -- menunggu approval
        | dan menunggu diterima adalah dua status yang saling meniadakan.
        */
        foreach ($this->operationalBadgeQueues() as $moduleKey => $config) {
            $badges[$moduleKey] = (int) ($badges[$moduleKey] ?? 0)
                + $this->countOperationalQueues($user, $config);
        }

        return $badges;
    }

    /*
    |--------------------------------------------------------------------------
    | Antrean operasional: sesudah disetujui, sebelum selesai
    |--------------------------------------------------------------------------
    | Tiap antrean = satu izin, satu keadaan dokumen. Ditulis sebagai daftar,
    | bukan sebagai rangkaian if: menambah meja baru kelak cukup menambah satu
    | baris, dan yang menambahkannya tidak perlu mengerti kueri di bawahnya.
    |
    | Perdin tidak punya antrean di sini. Sesudah disetujui ia memang tidak
    | berpindah meja -- yang berpindah dokumen turunannya.
    |--------------------------------------------------------------------------
    */
    private function operationalBadgeQueues(): array
    {
        return [
            'cash_advance' => [
                'table' => 'cash_advances',
                'view_permission' => 'cash_advance.view',
                'created_by_column' => 'created_by',
                'department_column' => 'department_id',
                'branch_column' => 'branch',
                'approval_table' => 'cash_advance_approvals',
                'approval_foreign_key' => 'cash_advance_id',

                'queues' => [
                    ['permission' => 'cash_advance.receive', 'status' => 'APPROVED'],
                    ['permission' => 'cash_advance.disburse', 'status' => 'RECEIVED'],
                ],
            ],

            'cash_advance_realization' => [
                'table' => 'cash_advance_realizations',
                'view_permission' => 'cash_advance_realization.view',
                'created_by_column' => 'created_by',
                'department_column' => 'department_id',
                'branch_column' => 'branch',
                'approval_table' => 'cash_advance_realization_approvals',
                'approval_foreign_key' => 'cash_advance_realization_id',

                'queues' => [
                    /*
                    |----------------------------------------------------
                    | Angkanya hanya menghitung yang MENGGANTUNG
                    |----------------------------------------------------
                    | Bagi pemegang izin terima, yang menggantung adalah
                    | dokumen yang belum ia terima. Yang sudah di mejanya
                    | -- menunggu disetujui atau diteruskan -- tidak ikut
                    | dihitung: ia sudah memegangnya, dan angka yang
                    | mengingatkan sesuatu yang sudah ada di tangan hanya
                    | membuat angkanya tidak pernah turun.
                    |
                    | Cabang pengembalian dipisah barisnya sendiri, dan
                    | menuntut buktinya sudah ada. Yang buktinya belum
                    | diunggah memang belum bisa diterima siapa pun --
                    | menghitungnya berarti menjanjikan pekerjaan yang
                    | tombolnya pun tidak muncul.
                    |----------------------------------------------------
                    */

                    /* Nilainya pas -- tidak ada syarat tambahan. */
                    [
                        'permission' => 'cash_advance_realization.receive',
                        'status' => 'APPROVED',
                        'finance_status' => 'WAITING APPROVAL',
                        'difference_type' => 'NONE',
                    ],

                    /* Kurang dana -- juga tanpa syarat tambahan. */
                    [
                        'permission' => 'cash_advance_realization.receive',
                        'status' => 'APPROVED',
                        'finance_status' => 'WAITING APPROVAL',
                        'difference_type' => 'REIMBURSE',
                    ],

                    /* Lebih dana -- hanya yang buktinya sudah diunggah pemohon. */
                    [
                        'permission' => 'cash_advance_realization.receive',
                        'status' => 'APPROVED',
                        'finance_status' => 'WAITING APPROVAL',
                        'difference_type' => 'RETURN',
                        'not_null_column' => 'return_declared_at',
                    ],

                    /*
                    | Menunggu DIKEMBALIKAN PEMOHON, bukan menunggu Finance.
                    |
                    | own_only bukan hiasan. Uang sisanya dipegang satu orang,
                    | dan hanya orang itu yang bisa mengembalikannya; tanpa
                    | saringan ini, siapa pun yang cakupan lihatnya seluruh
                    | cabang akan melihat angka berisi tagihan orang lain.
                    */
                    [
                        'permission' => 'cash_advance_realization.return',
                        'status' => 'APPROVED',
                        'finance_status' => 'WAITING APPROVAL',
                        'difference_type' => 'RETURN',
                        'null_column' => 'return_declared_at',
                        'own_only' => true,
                    ],

                    /*
                    | Meja pembayar. Tetap dihitung: bagi yang memegangnya,
                    | dokumen yang sudah diteruskan dan belum dibayar memang
                    | menggantung di mejanya sendiri.
                    */
                    [
                        'permission' => 'cash_advance_realization.reimburse',
                        'status' => 'APPROVED',
                        'finance_status' => 'APPROVED',
                        'difference_type' => 'REIMBURSE',
                        'not_null_column' => 'verified_at',
                        'null_column' => 'settled_at',
                    ],
                ],
            ],

            /*
            | Petty Cash: APPROVED berarti uangnya siap diambil pemohonnya.
            |
            | own_only, dan itu bukan sekadar penyempitan cakupan: menerima
            | uang petty cash TIDAK punya izin tersendiri -- yang boleh
            | hanyalah PEMOHON CLAIM-NYA, karena itu uangnya sendiri. Angka
            | ini harus mengikuti aturan yang sama, atau ia akan menghitung
            | dokumen yang tombolnya tidak akan pernah muncul bagi yang
            | melihat angkanya.
            |
            | own_columns menyebut DUA kolom, bukan submitted_by.
            |
            | Yang boleh menekan "Terima Uang" ada dua: pemohon claim-nya
            | (claim_requester_id) dan pembuat formulirnya (created_by) yang
            | mewakilkannya saat pemohon tidak masuk. Angka ini harus menyebut
            | keduanya, atau ia akan muncul di sidebar orang yang tidak punya
            | tombolnya -- atau, lebih buruk, tidak muncul di sidebar orang
            | yang punya. Lihat PettyCashController::bolehTerimaUang().
            |
            | Izin yang disebut petty_cash.view: satu-satunya yang menjawab
            | "modul ini ada baginya". Tanpa penjaga itu, angka akan muncul di
            | menu yang tidak dimiliki orangnya.
            |
            | requires_other_payment SEJAK 22 DESEMBER 2026.
            |
            | Uangnya baru bisa diambil setelah PIC menerbitkan Other Payment
            | atas dokumennya. Tanpa syarat ini angkanya menghitung dokumen
            | yang tombolnya memang belum ada -- pemiliknya membuka Petty Cash
            | karena sidebar menjanjikan satu dokumen siap diambil, lalu tidak
            | menemukan tombolnya. Syarat yang sama persis dengan
            | PettyCashController::menungguVoucher().
            */
            'petty_cash' => [
                'table' => 'petty_cashes',
                'view_permission' => 'petty_cash.view',
                'created_by_column' => 'created_by',
                'department_column' => 'department_id',
                'branch_column' => 'branch',
                'approval_table' => 'petty_cash_approvals',
                'approval_foreign_key' => 'petty_cash_id',

                'queues' => [
                    [
                        'permission' => 'petty_cash.view',
                        'status' => 'APPROVED',
                        'own_only' => true,
                        'own_columns' => ['claim_requester_id', 'created_by'],
                        'requires_other_payment' => [
                            'document_type' => 'PETTY_CASH',
                            'switch' => 'other_payment.require_voucher_before_petty_cash_receive',
                        ],
                    ],
                ],
            ],

            'claim' => [
                'table' => 'claims',
                'view_permission' => 'claim.view',
                'created_by_column' => 'created_by',
                'department_column' => 'department_id',
                'branch_column' => 'branch',
                'approval_table' => 'claim_approvals',
                'approval_foreign_key' => 'claim_id',

                'queues' => [
                    ['permission' => 'claim.receive', 'status' => 'APPROVED'],
                    ['permission' => 'claim.pay', 'status' => 'RECEIVED'],
                ],
            ],
        ];
    }

    /**
     * Menghitung seluruh antrean operasional sebuah modul bagi si pembuka.
     *
     * Antrean yang izinnya tidak dipegang DILEWATI SEBELUM dihitung, bukan
     * dihitung lalu dibuang: kueri yang hasilnya pasti tidak dipakai tetap
     * memakan waktu, dan sidebar dimuat di setiap halaman.
     */
    private function countOperationalQueues($user, array $config): int
    {
        $tabel = $config['table'];

        if (!$user || !Schema::hasTable($tabel)) {
            return 0;
        }

        $jumlah = 0;

        foreach ($config['queues'] as $antrean) {
            if (!$user->hasPermission($antrean['permission'])) {
                continue;
            }

            $jumlah += $this->countOneOperationalQueue($user, $config, $antrean);
        }

        return $jumlah;
    }

    private function countOneOperationalQueue($user, array $config, array $antrean): int
    {
        $tabel = $config['table'];

        $query = DB::table($tabel)
            ->when(
                Schema::hasColumn($tabel, 'deleted_at'),
                fn ($q) => $q->whereNull("{$tabel}.deleted_at"),
            )
            ->whereRaw(
                "UPPER(TRIM({$tabel}.status)) = ?",
                [strtoupper(trim((string) $antrean['status']))],
            );

        /*
        | Kolom waktu yang harus (atau tidak boleh) kosong.
        |
        | Dipakai membedakan dua meja yang duduk pada status yang sama:
        | "belum diteruskan" dan "sudah diteruskan tapi belum dibayar" sama-
        | sama berstatus Approved, dan yang membedakannya justru jejak
        | waktunya.
        */
        foreach (['null_column' => true, 'not_null_column' => false] as $kunci => $harusKosong) {
            if (!isset($antrean[$kunci])) {
                continue;
            }

            $kolom = (string) $antrean[$kunci];

            if (!Schema::hasColumn($tabel, $kolom)) {
                continue;
            }

            $harusKosong
                ? $query->whereNull("{$tabel}.{$kolom}")
                : $query->whereNotNull("{$tabel}.{$kolom}");
        }

        /*
        | Status proses Finance, bila antreannya menyebutnya. Hanya Realisasi
        | yang punya kolom ini: di sana perjalanan approval dan perjalanan
        | Finance tinggal di kolom yang berbeda.
        */
        if (isset($antrean['finance_status']) && Schema::hasColumn($tabel, 'finance_status')) {
            $query->whereRaw(
                "UPPER(TRIM({$tabel}.finance_status)) = ?",
                [strtoupper(trim((string) $antrean['finance_status']))],
            );
        }

        /*
        | Vouchernya harus sudah DISETUJUI, bila antreannya menuntutnya.
        |
        | Syaratnya dibaca dari OtherPaymentDisbursementGuard, satu rumah
        | dengan penahan dan bendera tombolnya. Sebelum 22 Des 2026 ia
        | disalin ke sini sebagai subkueri tersendiri, dan memperketatnya
        | menjadi APPROVED berarti dua tempat yang salah satunya cukup
        | terlewat untuk menghasilkan angka badge yang menghitung dokumen
        | yang tombolnya tidak ada.
        |
        | Sakelarnya ikut diperiksa di sini. Antrean yang menuntut voucher
        | sementara penahannya dimatikan harus menghitung apa adanya --
        | kalau tidak, angkanya menyembunyikan dokumen yang tombolnya justru
        | sudah hidup.
        */
        $voucher = $antrean['requires_other_payment'] ?? null;

        if (is_array($voucher) && config((string) ($voucher['switch'] ?? ''), true)) {
            $query->whereIn(
                "{$tabel}.id",
                OtherPaymentDisbursementGuard::liveVoucherSourceIds(
                    (string) ($voucher['document_type'] ?? ''),
                ),
            );
        }

        /*
        | Arah selisihnya, bila antreannya membedakannya. Hanya Realisasi yang
        | punya -- dua meja berbeda duduk pada status yang sama di sana.
        */
        if (isset($antrean['difference_type']) && Schema::hasColumn($tabel, 'difference_type')) {
            $query->whereRaw(
                "UPPER(TRIM({$tabel}.difference_type)) = ?",
                [strtoupper(trim((string) $antrean['difference_type']))],
            );
        }

        /*
        | Antrean yang hanya bisa dikerjakan pemohonnya sendiri disaring di
        | sini, SEBELUM cakupan lihat. Keduanya tidak saling menggantikan:
        | cakupan lihat menjawab "boleh melihat apa", antrean ini menjawab
        | "siapa yang bisa mengerjakannya", dan yang kedua jauh lebih sempit.
        */
        if (!empty($antrean['own_only'])) {
            /*
            | Kolom pemiliknya, bila antreannya menyebut yang lain.
            |
            | Ada modul yang pemilik PEKERJAANNYA bukan pengaju dokumennya,
            | dan bisa lebih dari satu orang: di Petty Cash, tombol "Terima
            | Uang" dipegang pemohon claim-nya DAN pembuat formulirnya yang
            | boleh mewakilkannya. Antrean seperti itu menyebut kolom-kolomnya
            | sendiri; cukup salah satunya cocok. Yang tidak menyebut tetap
            | memakai submitted_by seperti dulu.
            */
            $kolomPemilik = collect((array) ($antrean['own_columns'] ?? []))
                ->map(fn ($kolom): string => (string) $kolom)
                ->filter(fn (string $kolom): bool => $kolom !== '' && Schema::hasColumn($tabel, $kolom))
                ->values();

            if ($kolomPemilik->isNotEmpty()) {
                $query->where(function ($q) use ($tabel, $user, $kolomPemilik): void {
                    foreach ($kolomPemilik as $kolom) {
                        $q->orWhere("{$tabel}.{$kolom}", $user->id);
                    }
                });
            } elseif (Schema::hasColumn($tabel, 'submitted_by')) {
                $query->where(function ($q) use ($tabel, $user): void {
                    $q->where("{$tabel}.submitted_by", $user->id);

                    /*
                    | created_by hanya dipakai bila dokumennya tidak punya
                    | submitted_by -- sama seperti definisi pemohon di
                    | modulnya. Tanpa whereNull, dokumen yang disiapkan admin
                    | lalu diajukan orang lain akan terhitung pada keduanya.
                    */
                    if (Schema::hasColumn($tabel, 'created_by')) {
                        $q->orWhere(function ($sub) use ($tabel, $user): void {
                            $sub->whereNull("{$tabel}.submitted_by")
                                ->where("{$tabel}.created_by", $user->id);
                        });
                    }
                });
            }
        }

        $this->applyBadgeVisibilityScope($query, $user, $config);

        return (int) $query->count();
    }

    /**
     * Membatasi hitungan pada dokumen yang memang bisa dilihat si pembuka.
     *
     * Aturannya ditiru dari daftar modulnya, dan HARUS tetap sama dengannya:
     * angka di sidebar yang tidak cocok dengan isi daftarnya menyuruh orang
     * mencari sesuatu yang tidak ada di sana. Ujinya membandingkan keduanya,
     * bukan memeriksa kueri ini sendirian.
     *
     * Cabang approver ikut disertakan: yang pernah menyetujui sebuah dokumen
     * tetap bisa melihatnya walau di luar cabang atau departemennya, dan
     * daftarnya memang menampilkannya.
     */
    private function applyBadgeVisibilityScope($query, $user, array $config): void
    {
        $scope = strtoupper(trim((string) ($user->getPermissionScope($config['view_permission']) ?? 'NONE')));

        if ($scope === 'ALL') {
            return;
        }

        $tabel = $config['table'];

        $penugasan = DB::table('user_access_assignments')
            ->where('user_id', $user->id)
            ->where('is_active', true)
            ->get(['branch_id', 'department_id']);

        $cabangIds = collect([(int) ($user->cabang_id ?? 0)])
            ->merge($penugasan->pluck('branch_id')->map(fn ($id): int => (int) $id))
            ->filter(fn (int $id): bool => $id > 0)
            ->unique()
            ->values();

        $departemenIds = collect([(int) ($user->departemen_id ?? 0)])
            ->merge($penugasan->pluck('department_id')->map(fn ($id): int => (int) $id))
            ->filter(fn (int $id): bool => $id > 0)
            ->unique()
            ->values();

        $roleIds = DB::table('user_roles')
            ->where('user_id', $user->id)
            ->pluck('role_id')
            ->map(fn ($id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0)
            ->unique()
            ->values();

        $query->where(function ($pembatas) use (
            $scope,
            $user,
            $config,
            $tabel,
            $cabangIds,
            $departemenIds,
            $roleIds,
        ): void {
            $pembatas->where(function ($cakupan) use (
                $scope,
                $user,
                $config,
                $tabel,
                $cabangIds,
                $departemenIds,
            ): void {
                if ($scope === 'OWN_DATA') {
                    $cakupan->where("{$tabel}.{$config['created_by_column']}", $user->id);

                    return;
                }

                if ($scope === 'OWN_DEPARTMENT') {
                    $departemenIds->isEmpty()
                        ? $cakupan->whereRaw('1 = 0')
                        : $cakupan->whereIn("{$tabel}.{$config['department_column']}", $departemenIds->all());

                    return;
                }

                if ($scope === 'OWN_CABANG') {
                    $cakupan->whereIn(
                        "{$tabel}.{$config['branch_column']}",
                        $cabangIds->map(fn (int $id): string => (string) $id)->all(),
                    );

                    return;
                }

                /* NONE, atau cakupan yang tidak dikenali. */
                $cakupan->whereRaw('1 = 0');
            });

            $pembatas->orWhereExists(function ($approval) use ($config, $tabel, $user, $roleIds): void {
                $approval
                    ->selectRaw('1')
                    ->from($config['approval_table'])
                    ->whereColumn(
                        "{$config['approval_table']}.{$config['approval_foreign_key']}",
                        "{$tabel}.id",
                    )
                    ->where(function ($siapa) use ($config, $user, $roleIds): void {
                        $tabelApproval = $config['approval_table'];

                        $siapa->where(function ($perOrang) use ($tabelApproval, $user): void {
                            $perOrang
                                ->whereRaw("UPPER(TRIM({$tabelApproval}.approver_type)) = ?", ['USER'])
                                ->where("{$tabelApproval}.approver_id", $user->id);
                        });

                        if ($roleIds->isNotEmpty()) {
                            $siapa->orWhere(function ($perRole) use ($tabelApproval, $roleIds): void {
                                $perRole
                                    ->whereRaw("UPPER(TRIM({$tabelApproval}.approver_type)) = ?", ['ROLE'])
                                    ->whereIn("{$tabelApproval}.approver_id", $roleIds->all());
                            });
                        }
                    });
            });
        });
    }

    private function countWaitingMyApprovalByConfig($user, array $config): int
    {
        $documentTable = $config['document_table'];
        $approvalTable = $config['approval_table'];

        if (
            !Schema::hasTable($documentTable)
            || !Schema::hasTable($approvalTable)
        ) {
            return 0;
        }

        $requiredDocumentColumns = [
            $config['document_primary_key'],
            $config['document_status_column'],
        ];

        $requiredApprovalColumns = [
            $config['approval_foreign_key'],
            $config['approval_status_column'],
            $config['step_order_column'],
            $config['approver_type_column'],
            $config['approver_id_column'],
        ];

        foreach ($requiredDocumentColumns as $column) {
            if (!Schema::hasColumn($documentTable, $column)) {
                return 0;
            }
        }

        foreach ($requiredApprovalColumns as $column) {
            if (!Schema::hasColumn($approvalTable, $column)) {
                return 0;
            }
        }

        $userRoleIds = DB::table('user_roles')
            ->where('user_id', $user->id)
            ->pluck('role_id')
            ->map(fn($id): int => (int) $id)
            ->filter(fn($id): bool => $id > 0)
            ->unique()
            ->values();

        $documentPrimaryKey = $config['document_primary_key'];
        $approvalForeignKey = $config['approval_foreign_key'];

        $documentStatusColumn = $config['document_status_column'];
        $documentInProgressStatus = strtoupper(trim((string) $config['document_in_progress_status']));

        $approvalStatusColumn = $config['approval_status_column'];
        $waitingStatus = strtoupper(trim((string) $config['waiting_status']));

        $stepOrderColumn = $config['step_order_column'];
        $approverTypeColumn = $config['approver_type_column'];
        $approverIdColumn = $config['approver_id_column'];

        return DB::table($documentTable)
            ->when(
                Schema::hasColumn($documentTable, 'deleted_at'),
                /*
                | Dokumen terhapus tidak ikut dihitung. Angka di sidebar yang
                | menunjuk ke dokumen yang tidak akan pernah ditemukan orangnya
                | lebih buruk daripada tidak ada angka sama sekali.
                */
                fn ($query) => $query->whereNull("{$documentTable}.deleted_at"),
            )
            ->whereRaw(
                "UPPER(TRIM({$documentTable}.{$documentStatusColumn})) = ?",
                [$documentInProgressStatus]
            )
            ->whereExists(function ($query) use (
                $user,
                $userRoleIds,
                $documentTable,
                $approvalTable,
                $documentPrimaryKey,
                $approvalForeignKey,
                $approvalStatusColumn,
                $waitingStatus,
                $stepOrderColumn,
                $approverTypeColumn,
                $approverIdColumn,
            ) {
                $query
                    ->selectRaw('1')
                    ->from($approvalTable)
                    ->whereColumn(
                        "{$approvalTable}.{$approvalForeignKey}",
                        "{$documentTable}.{$documentPrimaryKey}"
                    )
                    ->whereRaw(
                        "UPPER(TRIM({$approvalTable}.{$approvalStatusColumn})) = ?",
                        [$waitingStatus]
                    )
                    ->whereRaw(
                        "{$approvalTable}.{$stepOrderColumn} = (
                        SELECT MIN(approval_min.{$stepOrderColumn})
                        FROM {$approvalTable} AS approval_min
                        WHERE approval_min.{$approvalForeignKey} = {$approvalTable}.{$approvalForeignKey}
                          AND UPPER(TRIM(approval_min.{$approvalStatusColumn})) = ?
                    )",
                        [$waitingStatus]
                    )
                    ->where(function ($approverQuery) use (
                        $user,
                        $userRoleIds,
                        $approvalTable,
                        $approverTypeColumn,
                        $approverIdColumn,
                    ) {
                        $approverQuery->where(function ($userQuery) use (
                            $user,
                            $approvalTable,
                            $approverTypeColumn,
                            $approverIdColumn,
                        ) {
                            $userQuery
                                ->whereRaw(
                                    "UPPER(TRIM({$approvalTable}.{$approverTypeColumn})) = ?",
                                    ['USER']
                                )
                                ->where("{$approvalTable}.{$approverIdColumn}", $user->id);
                        });

                        if ($userRoleIds->isNotEmpty()) {
                            $approverQuery->orWhere(function ($roleQuery) use (
                                $userRoleIds,
                                $approvalTable,
                                $approverTypeColumn,
                                $approverIdColumn,
                            ) {
                                $roleQuery
                                    ->whereRaw(
                                        "UPPER(TRIM({$approvalTable}.{$approverTypeColumn})) = ?",
                                        ['ROLE']
                                    )
                                    ->whereIn("{$approvalTable}.{$approverIdColumn}", $userRoleIds->all());
                            });
                        }
                    });
            })
            ->count();
    }
    private function countInventoryPOBadge($user): int
    {
        $roleIds = DB::table('user_roles')
            ->where('user_id', $user->id)
            ->pluck('role_id');

        // Contoh cek role berdasarkan kode
        $role = DB::table('roles')
            ->whereIn('id', $roleIds)
            ->value('kode');

        $query = DB::table('inventory_vendor_po');

        switch ($role) {
            case 'CEO':
                $query->where('disposisi_po', 2)
                    ->where('cfo_result', 1);
                break;

            case 'CFO':
                $query->where('disposisi_po', 1);
                break;

            default:
                return 0;
        }

        return $query->count();
    }
}
