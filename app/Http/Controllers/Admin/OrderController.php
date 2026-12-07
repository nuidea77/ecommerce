<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\ProductVariant;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class OrderController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = Order::with(['user:id,name,email,phone', 'courier:id,name,phone'])->withCount('items');

        if ($q = trim((string) $request->query('q'))) {
            $query->where(fn ($w) => $w->where('order_number', 'like', "%$q%")
                ->orWhere('shipping_name', 'like', "%$q%")
                ->orWhere('shipping_phone', 'like', "%$q%"));
        }
        foreach (['status', 'payment_status', 'delivery_status', 'payment_method'] as $f) {
            if ($request->filled($f)) {
                $query->where($f, $request->query($f));
            }
        }
        if ($request->boolean('backorder')) {
            $query->where('has_backorder', true);
        }

        return response()->json($query->latest()->paginate((int) $request->query('per_page', 15))->withQueryString());
    }

    public function show(Order $order): JsonResponse
    {
        return response()->json([
            'order' => $order->load(['user', 'courier', 'items', 'histories.user:id,name,role', 'payments']),
            'couriers' => User::where('role', 'courier')->where('is_active', true)->withCount([
                'deliveries as active_deliveries_count' => fn ($q) => $q->whereIn('delivery_status', ['assigned', 'picked_up', 'in_transit']),
            ])->get(['id', 'name', 'phone']),
        ]);
    }

    public function updateStatus(Request $request, Order $order): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(Order::STATUSES)],
            'comment' => ['nullable', 'string', 'max:500'],
        ]);

        DB::transaction(function () use ($order, $data) {
            $updates = ['status' => $data['status']];
            if ($data['status'] === 'shipped') {
                $updates['shipped_at'] = now();
            }
            if ($data['status'] === 'delivered') {
                $updates['delivered_at'] = now();
                $updates['delivery_status'] = 'delivered';
            }
            if ($data['status'] === 'cancelled' && $order->status !== 'cancelled') {
                $updates['cancelled_at'] = now();
                foreach ($order->items as $item) {
                    if ($item->product_variant_id) {
                        ProductVariant::where('id', $item->product_variant_id)->increment('stock', $item->quantity);
                    }
                }
                $order->payments()->where('status', 'pending')->update(['status' => 'cancelled']);
            }
            $order->update($updates);
            $order->addHistory($data['status'], $data['comment'] ?? null);
        });

        return $this->show($order->fresh());
    }

    public function updatePayment(Request $request, Order $order): JsonResponse
    {
        $data = $request->validate([
            'payment_status' => ['required', Rule::in(['unpaid', 'paid', 'refunded', 'failed'])],
        ]);

        $order->update([
            'payment_status' => $data['payment_status'],
            'paid_at' => $data['payment_status'] === 'paid' ? now() : $order->paid_at,
        ]);
        if ($data['payment_status'] === 'paid') {
            $order->payments()->where('status', 'pending')->update(['status' => 'paid', 'paid_at' => now()]);
        }
        $order->addHistory($data['payment_status'], 'Админ төлбөрийн төлөв өөрчиллөө', 'payment');

        return $this->show($order->fresh());
    }

    public function assignCourier(Request $request, Order $order): JsonResponse
    {
        $data = $request->validate([
            'courier_id' => ['nullable', Rule::exists('users', 'id')->where('role', 'courier')],
        ]);

        $order->update([
            'courier_id' => $data['courier_id'],
            'delivery_status' => $data['courier_id'] ? 'assigned' : 'unassigned',
            'status' => $data['courier_id'] && in_array($order->status, ['pending', 'awaiting_payment', 'confirmed']) ? 'processing' : $order->status,
        ]);

        $courier = $data['courier_id'] ? User::find($data['courier_id']) : null;
        $order->addHistory(
            $data['courier_id'] ? 'assigned' : 'unassigned',
            $courier ? "Хүргэлтийн ажилтан {$courier->name} томилогдлоо" : 'Хүргэлтийн ажилтан цуцлагдлаа',
            'delivery'
        );

        return $this->show($order->fresh());
    }

    /** Move one pre-ordered line through its supply lifecycle. */
    public function updateBackorderItem(Request $request, Order $order, OrderItem $item): JsonResponse
    {
        abort_unless($item->order_id === $order->id && $item->is_backorder, 404);

        $data = $this->validateBackorder($request);

        DB::transaction(function () use ($order, $item, $data) {
            $this->applyBackorder($item, $data);
            $order->addHistory('backorder_'.$data['backorder_status'], $this->backorderComment($item, $data), 'backorder');
            $this->promoteIfSupplied($order);
        });

        return $this->show($order->fresh());
    }

    /** Update every open pre-ordered line of one variant at once (used from the dashboard supply list). */
    public function updateBackorderVariant(Request $request): JsonResponse
    {
        $data = $this->validateBackorder($request, [
            'product_variant_id' => ['required', 'integer'],
        ]);

        $items = OrderItem::where('is_backorder', true)
            ->where('product_variant_id', $data['product_variant_id'])
            ->whereHas('order', fn ($q) => $q->whereNotIn('status', ['delivered', 'cancelled']))
            ->with('order')->get();

        DB::transaction(function () use ($items, $data) {
            foreach ($items as $item) {
                $this->applyBackorder($item, $data);
                $item->order->addHistory('backorder_'.$data['backorder_status'], $this->backorderComment($item, $data), 'backorder');
                $this->promoteIfSupplied($item->order);
            }
        });

        return response()->json(['updated' => $items->count(), 'order_ids' => $items->pluck('order_id')->unique()->values()]);
    }

    private function validateBackorder(Request $request, array $extra = []): array
    {
        return $request->validate($extra + [
            'backorder_status' => ['required', Rule::in(OrderItem::BACKORDER_STATUSES)],
            'expected_at' => ['nullable', 'date', 'after_or_equal:today'],
            'note' => ['nullable', 'string', 'max:255'],
        ], [
            'expected_at.after_or_equal' => 'Ирэх огноо өнгөрсөн байж болохгүй.',
        ]);
    }

    private function applyBackorder(OrderItem $item, array $data): void
    {
        $item->update([
            'backorder_status' => $data['backorder_status'],
            'expected_at' => $data['backorder_status'] === 'arrived' ? null : ($data['expected_at'] ?? $item->expected_at),
            'backorder_note' => array_key_exists('note', $data) ? $data['note'] : $item->backorder_note,
        ]);
    }

    private function backorderComment(OrderItem $item, array $data): string
    {
        $text = "{$item->product_name}".($item->variant_label ? " ({$item->variant_label})" : '').' × '.$item->quantity;
        if ($data['backorder_status'] !== 'arrived' && ! empty($data['expected_at'])) {
            $text .= ' · ирэх огноо '.$data['expected_at'];
        }
        if (! empty($data['note'])) {
            $text .= ' — '.$data['note'];
        }

        return $text;
    }

    /** Once every pre-ordered line is on hand, a paid order can be picked. */
    private function promoteIfSupplied(Order $order): void
    {
        $order->refresh();
        if ($order->status !== 'confirmed') {
            return;
        }
        $pending = $order->items()->where('is_backorder', true)->where('backorder_status', '!=', 'arrived')->exists();
        if (! $pending) {
            $order->update(['status' => 'processing']);
            $order->addHistory('processing', 'Урьдчилсан захиалгын бүх бараа ирсэн тул бэлтгэж эхэллээ');
        }
    }
}
