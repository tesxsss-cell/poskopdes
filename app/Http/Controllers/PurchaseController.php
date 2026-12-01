<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\Purchase;
use App\Models\Supplier;
use App\Services\PurchaseService;
use App\Services\PurchaseCorrectionService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Throwable;

/**
 * HF-03 Penerimaan barang dari pemasok.
 * Dokumen dibuat sebagai draf, lalu diposting untuk memperbarui stok dan HPP rata-rata.
 */
class PurchaseController extends Controller
{
    public function __construct(private readonly PurchaseService $purchases) {}

    public function index(Request $request): View
    {
        return view('purchases.index', [
            'purchases' => Purchase::query()
                ->with(['supplier', 'branch', 'user'])
                ->where('branch_id', $request->user()->branch_id)

                ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')->toString()))
                ->latest('purchase_date')
                ->latest('id')
                ->paginate(10)
                ->withQueryString(),
            'branches' => collect([$request->user()->branch]),
        ]);
    }

    public function create(Request $request): View
    {
        return view('purchases.form', [
            'suppliers' => Supplier::query()->where('is_active', true)->orderBy('name')->get(),
            'branches' => collect([$request->user()->branch]),
            'products' => Product::query()->active()->orderBy('name')->get(['id', 'sku', 'name', 'unit']),
            'purchase' => null,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validatePurchase($request);

        $data['branch_id'] = $request->user()->branch_id;
        $purchase = $this->purchases->create($data, $data['items'], $request->user()->id);

        return redirect()->route('purchases.show', $purchase)
            ->with('status', "Dokumen {$purchase->code} tersimpan sebagai draft. Posting untuk menambah stok.");
    }

    private function validatePurchase(Request $request): array
    {
        return $request->validate([
            'supplier_id' => ['required', 'integer', 'exists:suppliers,id'],

            'purchase_date' => ['required', 'date'],
            'note' => ['nullable', 'string', 'max:255'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.product_id' => ['required', 'integer', 'distinct', 'exists:products,id'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:100000'],
            'items.*.unit_cost' => ['required', 'numeric', 'min:0', 'max:999999999'],
        ]);

    }

    public function edit(Request $request, Purchase $purchase): View
    {
        abort_if($request->user()->branch_id !== $purchase->branch_id, 403);
        abort_unless($purchase->isDraft(), 403, 'Hanya draft yang dapat diedit.');
        return view('purchases.form', [
            'purchase' => $purchase->load('items'),
            'suppliers' => Supplier::query()->where('is_active', true)->orWhere('id', $purchase->supplier_id)->orderBy('name')->get(),
            'products' => Product::withTrashed()->where(function ($q) use ($purchase) {
                $q->where('is_active', true)->whereNull('deleted_at')->orWhereIn('id', $purchase->items->pluck('product_id'));
            })->orderBy('name')->get(['id', 'sku', 'name', 'unit']),
        ]);
    }

    public function update(Request $request, Purchase $purchase): RedirectResponse
    {
        abort_if($request->user()->branch_id !== $purchase->branch_id, 403);
        $data = $this->validatePurchase($request);
        try {
            $this->purchases->updateDraft($purchase, $data, $data['items']);
        } catch (\RuntimeException $e) {
            return back()->withInput()->withErrors(['status' => $e->getMessage()]);
        }
        return redirect()->route('purchases.show', $purchase)->with('status', 'Draft berhasil diperbarui.');
    }

    public function show(Request $request, Purchase $purchase): View
    {
        abort_if($request->user()->branch_id !== $purchase->branch_id, 403);

        $purchase->load(['items.product', 'supplier', 'branch', 'user']);
        $warnings = $this->purchases->priceWarnings($purchase);
        return view('purchases.show', [
            'purchase' => $purchase,
            'priceWarnings' => $warnings,
            'priceWarningHash' => hash('sha256', json_encode($warnings, JSON_THROW_ON_ERROR)),
            'corrections' => DB::table('purchase_corrections')->join('users', 'users.id', '=', 'purchase_corrections.user_id')
                ->where('purchase_corrections.purchase_id', $purchase->id)->orderByDesc('purchase_corrections.id')
                ->get(['purchase_corrections.*', 'users.name as actor_name']),
            'unpostHistory' => DB::table('purchase_posting_cancellations')->join('users', 'users.id', '=', 'purchase_posting_cancellations.user_id')
                ->where('purchase_posting_cancellations.purchase_id', $purchase->id)
                ->orderByDesc('purchase_posting_cancellations.id')
                ->get(['purchase_posting_cancellations.*', 'users.name as actor_name']),
        ]);
    }

    public function correctionForm(Request $request, Purchase $purchase): View
    {
        abort_if($request->user()->branch_id !== $purchase->branch_id, 403);
        abort_unless($purchase->status === \App\Enums\PurchaseStatus::Posted, 403);
        return view('purchases.correction', ['purchase' => $purchase->load('items.product'), 'plan' => null, 'signature' => null]);
    }

    private function correctionData(Request $request): array
    {
        return $request->validate([
            'item_id' => ['required', 'integer'], 'new_quantity' => ['required', 'integer', 'between:0,100000'],
            'new_unit_cost' => ['required', 'numeric', 'between:0,999999999', 'regex:/^\d+(?:\.\d{1,2})?$/'],
            'reason' => ['required', 'string', 'min:3', 'max:255'],
        ]);
    }

    public function correctionPreview(Request $request, Purchase $purchase, PurchaseCorrectionService $service)
    {
        abort_if($request->user()->branch_id !== $purchase->branch_id, 403);
        $data = $this->correctionData($request);
        try {
            $plan = $service->plan($purchase, (int) $data['item_id'], (int) $data['new_quantity'], (float) $data['new_unit_cost'], $data['reason']);
        } catch (\RuntimeException $e) {
            return back()->withInput()->withErrors(['correction' => $e->getMessage()]);
        }
        return view('purchases.correction', ['purchase' => $purchase->load('items.product'), 'plan' => $plan, 'signature' => $service->signature($plan)]);
    }

    public function correctionCommit(Request $request, Purchase $purchase, PurchaseCorrectionService $service): RedirectResponse
    {
        abort_if($request->user()->branch_id !== $purchase->branch_id, 403);
        $data = $this->correctionData($request);
        $request->validate(['signature' => ['required', 'string', 'size:64'], 'confirm_apply' => ['accepted']]);
        try {
            $correction = $service->commit($purchase, (int) $data['item_id'], (int) $data['new_quantity'], (float) $data['new_unit_cost'], $data['reason'], $request->input('signature'), $request->user()->id, $request->boolean('confirm_high_price'));
        } catch (\RuntimeException $e) {
            return redirect()->route('purchases.correction.form', $purchase)->withInput()->withErrors(['correction' => $e->getMessage()]);
        }
        return redirect()->route('purchases.show', $purchase)->with('status', "Koreksi {$correction->code} tersimpan. Penyesuaian HPP dicatat pada periode ini.");
    }

    public function unpost(Request $request, Purchase $purchase): RedirectResponse
    {
        abort_if($request->user()->branch_id !== $purchase->branch_id, 403);
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:255']]);
        try {
            $this->purchases->unpost($purchase, $request->user()->id, $data['reason']);
        } catch (\RuntimeException $e) {
            return back()->withInput()->withErrors(['status' => $e->getMessage()]);
        }
        return redirect()->route('purchases.show', $purchase)->with('status', 'Posting dibatalkan. Dokumen kembali menjadi draft dan dapat diedit.');
    }

    /** Posting dokumen: stok bertambah & biaya rata-rata bergerak terbentuk. */
    public function post(Request $request, Purchase $purchase): RedirectResponse
    {
        abort_if($request->user()->branch_id !== $purchase->branch_id, 403);
        try {
            $this->purchases->post($purchase, $request->user()->id, $request->boolean('confirm_price') ? $request->input('price_warning_hash') : null);
        } catch (Throwable $e) {
            return back()->withErrors(['status' => $e->getMessage()]);
        }

        return back()->with('status', "Dokumen {$purchase->code} diposting. Stok dan HPP rata-rata diperbarui.");
    }
}
