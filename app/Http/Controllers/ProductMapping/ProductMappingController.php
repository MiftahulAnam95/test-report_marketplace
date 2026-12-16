<?php

namespace App\Http\Controllers\ProductMapping;

use App\Http\Controllers\Controller;
use App\Models\ProductMarketplaceMapping;
use App\Services\ProductMapping\ProductMappingService;
use App\Support\ActivityLogger;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Halaman Mapping Produk Marketplace: produk hasil import ↔ ID produk website.
 */
class ProductMappingController extends Controller
{
    public function __construct(private readonly ProductMappingService $service) {}

    public function index(Request $request): View
    {
        $status = (string) $request->query('status', '');
        if (! in_array($status, ['pending', 'matched', 'rejected'], true)) {
            $status = '';
        }
        $search = trim((string) $request->query('q', ''));
        $sort = (string) $request->query('sort', 'product_name');
        $dir = strtolower((string) $request->query('dir', 'asc')) === 'desc' ? 'desc' : 'asc';
        $allowedSort = ['product_name', 'sku', 'status', 'mapped_at'];
        $sort = in_array($sort, $allowedSort, true) ? $sort : 'product_name';

        $query = ProductMarketplaceMapping::query()
            ->with(['account.shop:id,name', 'mapper:id,name'])
            ->when($status !== '', fn ($q) => $q->where('status', $status))
            ->when($search !== '', function ($q) use ($search): void {
                $like = '%'.addcslashes($search, '%_\\').'%';
                $q->where(fn ($x) => $x->where('product_name', 'like', $like)
                    ->orWhere('sku', 'like', $like)
                    ->orWhere('variation', 'like', $like)
                    ->orWhere('website_product_id', 'like', $like));
            });

        $counts = [
            'all' => ProductMarketplaceMapping::query()->count(),
            'pending' => ProductMarketplaceMapping::query()->where('status', 'pending')->count(),
            'matched' => ProductMarketplaceMapping::query()->where('status', 'matched')->count(),
            'rejected' => ProductMarketplaceMapping::query()->where('status', 'rejected')->count(),
        ];

        $mappings = $query->orderBy($sort, $dir)->orderBy('id')->paginate(25)->withQueryString();
        $adapter = $this->service->adapter();

        return view('product-mappings.index', [
            'mappings' => $mappings,
            'status' => $status,
            'q' => $search,
            'sort' => $sort,
            'dir' => $dir,
            'counts' => $counts,
            'adapterAvailable' => $adapter->isAvailable(),
            'adapterMessage' => $adapter->statusMessage(),
        ]);
    }

    public function update(Request $request, ProductMarketplaceMapping $mapping)
    {
        $validated = $request->validate([
            'status' => ['required', Rule::in(['matched', 'rejected', 'pending'])],
            'website_product_id' => ['nullable', 'string', 'max:64', 'required_if:status,matched'],
            'website_product_label' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ], [
            'website_product_id.required_if' => 'ID produk website wajib diisi bila status Matched.',
        ]);

        $old = $mapping->only(['status', 'website_product_id']);
        $mapping->fill([
            'status' => $validated['status'],
            'website_product_id' => $validated['status'] === 'rejected' ? null : ($validated['website_product_id'] ?? null),
            'website_product_label' => $validated['status'] === 'rejected' ? null : ($validated['website_product_label'] ?? null),
            'notes' => $validated['notes'] ?? null,
            'mapped_by' => $request->user()?->id,
            'mapped_at' => now(),
        ])->save();

        ActivityLogger::log('product_mapping', 'Mapping produk "'.$mapping->product_name.'" → '.$mapping->status.($mapping->website_product_id ? ' (ID website '.$mapping->website_product_id.')' : ''), ProductMarketplaceMapping::class, $mapping->id, ['old' => $old, 'new' => $mapping->only(['status', 'website_product_id'])]);

        if ($request->expectsJson()) {
            return response()->json(['id' => $mapping->id, 'status' => $mapping->status, 'website_product_id' => $mapping->website_product_id, 'message' => 'Mapping disimpan.']);
        }

        return back()->with('status', 'Mapping produk disimpan.');
    }

    /** Pencarian master produk website melalui adapter (kosong bila belum terhubung). */
    public function searchWebsiteProducts(Request $request)
    {
        $keyword = trim((string) $request->query('q', ''));
        $adapter = $this->service->adapter();
        if (! $adapter->isAvailable()) {
            return response()->json(['available' => false, 'message' => $adapter->statusMessage(), 'results' => []]);
        }

        return response()->json(['available' => true, 'results' => $adapter->search($keyword, 20)]);
    }
}
