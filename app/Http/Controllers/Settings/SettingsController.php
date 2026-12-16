<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Models\Shop;
use App\Models\TaxConfiguration;
use App\Models\User;
use App\Support\ActivityLogger;
use App\Support\ShopBootstrap;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class SettingsController extends Controller
{
    public function index(Request $request): View
    {
        $user = $request->user();
        ShopBootstrap::ensure();

        return view('settings.index', [
            'users' => $user->isSuperAdmin()
                ? User::query()->orderBy('name')->get()
                : collect(),
            'taxConfigs' => TaxConfiguration::query()->orderByDesc('is_active')->orderByDesc('id')->get(),
            'shops' => Shop::query()->with('accounts')->orderBy('name')->get(),
            'integration' => [
                'adapter' => (string) config('marketplace.website_products.adapter'),
                'available' => app(\App\Services\ProductMapping\ProductMappingService::class)->adapter()->isAvailable(),
                'message' => app(\App\Services\ProductMapping\ProductMappingService::class)->adapter()->statusMessage(),
            ],
            'queue' => (string) config('queue.default'),
            'chunkSize' => Setting::intValue('import.chunk_size', (int) config('marketplace.import.chunk_size', 500), 50, 5000),
            'workers' => Setting::intValue('import.workers', (int) config('marketplace.import.workers', 3), 1, 16),
            'chunkSizeDefault' => (int) config('marketplace.import.chunk_size', 500),
            'workersDefault' => (int) config('marketplace.import.workers', 3),
            'importNote' => (string) (Setting::query()->where('key', 'import.note')->value('value') ?? ''),
            'canManageUsers' => $user->isSuperAdmin(),
        ]);
    }

    public function storeUser(Request $request)
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'email' => ['required', 'email', 'max:191', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8', 'max:255'],
            'role' => ['required', Rule::in(array_keys(User::ROLES))],
        ]);

        $user = User::create([
            'name' => $validated['name'],
            'email' => mb_strtolower($validated['email']),
            'password' => Hash::make($validated['password']),
            'role' => $validated['role'],
            'is_active' => true,
        ]);
        ActivityLogger::log('data_change', 'Menambah pengguna '.$user->email.' ('.$user->roleLabel().')', User::class, $user->id);

        return back()->with('status', 'Pengguna ditambahkan.');
    }

    public function updateUser(Request $request, User $user)
    {
        $validated = $request->validate([
            'role' => ['required', Rule::in(array_keys(User::ROLES))],
            'is_active' => ['nullable', 'boolean'],
            'password' => ['nullable', 'string', 'min:8', 'max:255'],
        ]);
        if ($user->id === $request->user()->id && $validated['role'] !== User::ROLE_SUPER_ADMIN) {
            return back()->withErrors(['user' => 'Anda tidak dapat menurunkan role akun sendiri.']);
        }
        $user->role = $validated['role'];
        $user->is_active = $request->boolean('is_active');
        if (! empty($validated['password'])) {
            $user->password = Hash::make($validated['password']);
        }
        $user->save();
        ActivityLogger::log('data_change', 'Mengubah pengguna '.$user->email.' → role '.$user->roleLabel().', '.($user->is_active ? 'aktif' : 'nonaktif'), User::class, $user->id);

        return back()->with('status', 'Pengguna diperbarui.');
    }

    public function storeTax(Request $request)
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'tax_type' => ['required', 'string', 'max:50'],
            'rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'base_component' => ['required', Rule::in(['net_amount', 'sales_amount', 'compensation_amount'])],
            'effective_from' => ['nullable', 'date_format:Y-m-d'],
            'effective_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:effective_from'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);
        $config = TaxConfiguration::create($validated + ['is_active' => true]);
        ActivityLogger::log('data_change', 'Menambah konfigurasi pajak '.$config->name.' ('.($config->rate !== null ? $config->rate.'%' : 'tarif belum diisi').')', TaxConfiguration::class, $config->id);

        return back()->with('status', 'Konfigurasi pajak disimpan.');
    }

    public function deactivateTax(TaxConfiguration $config)
    {
        $config->update(['is_active' => false]);
        ActivityLogger::log('data_change', 'Menonaktifkan konfigurasi pajak '.$config->name, TaxConfiguration::class, $config->id);

        return back()->with('status', 'Konfigurasi pajak dinonaktifkan.');
    }

    public function updateSetting(Request $request)
    {
        // Form "Parameter Import" di halaman Pengaturan mengirim tiga field sekaligus.
        if ($request->hasAny(['import_chunk_size', 'import_workers', 'import_note'])) {
            $form = $request->validate([
                'import_chunk_size' => ['required', 'integer', 'min:50', 'max:5000'],
                'import_workers' => ['required', 'integer', 'min:1', 'max:16'],
                'import_note' => ['nullable', 'string', 'max:300'],
            ]);
            foreach ([
                'import.chunk_size' => (string) $form['import_chunk_size'],
                'import.workers' => (string) $form['import_workers'],
                'import.note' => trim((string) ($form['import_note'] ?? '')),
            ] as $key => $value) {
                Setting::updateOrCreate(['key' => $key], ['value' => $value, 'group' => 'import']);
            }
            ActivityLogger::log('data_change', 'Mengubah parameter import: chunk '.$form['import_chunk_size'].', worker '.$form['import_workers'], Setting::class, null);

            return back()->with('status', 'Parameter import disimpan.');
        }

        $validated = $request->validate([
            'key' => ['required', 'string', 'max:100', 'regex:/^[a-z0-9_.]+$/'],
            'value' => ['nullable', 'string', 'max:5000'],
            'group' => ['nullable', 'string', 'max:50'],
        ]);
        // Batas nilai parameter import yang dipakai job & worker.
        $value = $validated['value'] ?? null;
        $limits = ['import.chunk_size' => [50, 5000], 'import.workers' => [1, 16]];
        if (isset($limits[$validated['key']])) {
            [$min, $max] = $limits[$validated['key']];
            if (! is_numeric($value) || (int) $value < $min || (int) $value > $max) {
                return back()->withErrors(['value' => 'Nilai '.$validated['key'].' harus angka '.$min.'–'.$max.'.']);
            }
            $value = (string) (int) $value;
        }
        Setting::updateOrCreate(['key' => $validated['key']], ['value' => $value, 'group' => $validated['group'] ?? 'general']);
        ActivityLogger::log('data_change', 'Mengubah pengaturan '.$validated['key'], Setting::class, null);

        return back()->with('status', 'Pengaturan disimpan.');
    }
}
