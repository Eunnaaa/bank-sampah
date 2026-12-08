<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreWasteCategoryRequest;
use App\Http\Requests\UpdateWasteCategoryRequest;
use App\Models\AuditLog;
use App\Models\WasteCategory;
use App\Services\PublicSiteCache;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CategoryController extends Controller
{
    public function __construct(private PublicSiteCache $publicCache) {}

    public function index()
    {
        $categories = WasteCategory::forTenant(auth()->user()->tenant_id)->orderBy('name')->get();

        return view('admin.kategori', compact('categories'));
    }

    public function store(StoreWasteCategoryRequest $request): RedirectResponse
    {
        $response = DB::transaction(function () use ($request): RedirectResponse {
            $validated = $request->validated();

            $cat = WasteCategory::create([
                'id' => Str::uuid(),
                'tenant_id' => auth()->user()->tenant_id,
                'name' => $validated['name'],
                'unit' => $validated['unit'],
                'price_per_unit' => $validated['price_per_unit'],
                'acceptance_criteria' => $validated['acceptance_criteria'] ?? null,
                'preparation_guide' => $validated['preparation_guide'] ?? null,
                'ready_threshold' => $validated['ready_threshold'] ?? null,
                'is_active' => true,
            ]);

            AuditLog::create([
                'id' => Str::uuid(),
                'actor_id' => auth()->id(),
                'tenant_id' => auth()->user()->tenant_id,
                'actor_name' => auth()->user()->full_name,
                'action' => 'CREATE_CATEGORY',
                'target_type' => 'waste_category',
                'target_id' => $cat->id,
                'details' => "Menambahkan kategori sampah: {$cat->name} (Rp {$cat->price_per_unit}/{$cat->unit})",
                'ip_address' => $request->ip(),
            ]);

            return back()->with('success', "Komoditas {$cat->name} berhasil ditambahkan ke katalog.");
        });

        $this->publicCache->invalidate(auth()->user()->tenant_id);

        return $response;
    }

    public function updatePrice(Request $request, string $id): RedirectResponse
    {
        $response = DB::transaction(function () use ($request, $id): RedirectResponse {
            $request->validate([
                'price_per_unit' => 'required|integer|min:1|max:2147483647',
            ]);

            $cat = WasteCategory::forTenant(auth()->user()->tenant_id)->lockForUpdate()->findOrFail($id);
            $oldPrice = $cat->price_per_unit;
            $cat->update(['price_per_unit' => $request->price_per_unit]);

            AuditLog::create([
                'id' => Str::uuid(),
                'actor_id' => auth()->id(),
                'tenant_id' => auth()->user()->tenant_id,
                'actor_name' => auth()->user()->full_name,
                'action' => 'UPDATE_PRICE',
                'target_type' => 'waste_category',
                'target_id' => $cat->id,
                'details' => "Penyesuaian harga {$cat->name}: Rp {$oldPrice} -> Rp {$cat->price_per_unit}",
                'ip_address' => $request->ip(),
            ]);

            return back()->with('success', "Harga {$cat->name} berhasil diperbarui.");
        });

        $this->publicCache->invalidate(auth()->user()->tenant_id);

        return $response;
    }

    public function update(UpdateWasteCategoryRequest $request, string $id): RedirectResponse
    {
        $response = DB::transaction(function () use ($request, $id): RedirectResponse {
            $cat = WasteCategory::forTenant(auth()->user()->tenant_id)->lockForUpdate()->findOrFail($id);
            $validated = $request->validated();

            if ($validated['unit'] !== $cat->unit && $cat->hasHistory()) {
                throw ValidationException::withMessages(['unit' => 'Satuan komoditas yang sudah digunakan tidak dapat diubah. Buat komoditas baru untuk satuan berbeda.']);
            }

            $oldName = $cat->name;
            $oldUnit = $cat->unit;
            $oldPrice = $cat->price_per_unit;
            $oldThreshold = $cat->ready_threshold;
            $cat->update($validated);
            $threshold = fn (?string $value): string => $value === null ? 'tanpa ambang' : rtrim(rtrim($value, '0'), '.')." {$cat->unit}";

            AuditLog::create([
                'id' => Str::uuid(),
                'actor_id' => auth()->id(),
                'tenant_id' => auth()->user()->tenant_id,
                'actor_name' => auth()->user()->full_name,
                'action' => 'UPDATE_CATEGORY',
                'target_type' => 'waste_category',
                'target_id' => $cat->id,
                'details' => "Pembaruan komoditas {$oldName} -> {$cat->name}; satuan {$oldUnit} -> {$cat->unit}; harga Rp {$oldPrice} -> Rp {$cat->price_per_unit}; ambang siap angkut {$threshold($oldThreshold)} -> {$threshold($cat->ready_threshold)}",
                'ip_address' => request()->ip(),
            ]);

            return back()->with('success', "Komoditas {$cat->name} berhasil diperbarui.");
        });

        $this->publicCache->invalidate(auth()->user()->tenant_id);

        return $response;
    }

    public function destroy(string $id): RedirectResponse
    {
        $response = DB::transaction(function () use ($id): RedirectResponse {
            $cat = WasteCategory::forTenant(auth()->user()->tenant_id)->lockForUpdate()->findOrFail($id);
            if ($cat->hasHistory()) {
                $cat->update(['is_active' => false]);

                AuditLog::create([
                    'actor_id' => auth()->id(), 'tenant_id' => auth()->user()->tenant_id,
                    'actor_name' => auth()->user()->full_name, 'action' => 'DISABLE_CATEGORY',
                    'target_type' => 'waste_category', 'target_id' => $cat->id,
                    'details' => "Menonaktifkan komoditas {$cat->name} yang memiliki riwayat transaksi atau pengajuan setoran.",
                    'ip_address' => request()->ip(),
                ]);

                return back()->with('success', "Komoditas {$cat->name} memiliki riwayat transaksi atau pengajuan setoran sehingga dinonaktifkan.");
            }

            $name = $cat->name;
            $cat->delete();

            AuditLog::create([
                'id' => Str::uuid(),
                'actor_id' => auth()->id(),
                'tenant_id' => auth()->user()->tenant_id,
                'actor_name' => auth()->user()->full_name,
                'action' => 'DELETE_CATEGORY',
                'target_type' => 'waste_category',
                'target_id' => $id,
                'details' => "Menghapus komoditas {$name}",
                'ip_address' => request()->ip(),
            ]);

            return back()->with('success', "Komoditas {$name} berhasil dihapus dari katalog.");
        });

        $this->publicCache->invalidate(auth()->user()->tenant_id);

        return $response;
    }

    public function toggleStatus(string $id): RedirectResponse
    {
        $response = DB::transaction(function () use ($id): RedirectResponse {
            $cat = WasteCategory::forTenant(auth()->user()->tenant_id)->lockForUpdate()->findOrFail($id);
            $cat->update(['is_active' => ! $cat->is_active]);

            AuditLog::create([
                'id' => Str::uuid(),
                'actor_id' => auth()->id(),
                'tenant_id' => auth()->user()->tenant_id,
                'actor_name' => auth()->user()->full_name,
                'action' => 'TOGGLE_CATEGORY',
                'target_type' => 'waste_category',
                'target_id' => $cat->id,
                'details' => "Status {$cat->name} diubah menjadi: ".($cat->is_active ? 'Aktif' : 'Non-Aktif'),
                'ip_address' => request()->ip(),
            ]);

            return back()->with('success', "Status komoditas {$cat->name} berhasil diubah.");
        });

        $this->publicCache->invalidate(auth()->user()->tenant_id);

        return $response;
    }
}
