<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\Product;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class OrderController extends Controller
{
    public function index()
    {
        return response()->json(
            Order::with(['customer', 'user', 'items', 'payment'])
                ->latest()
                ->get()
        );
    }

    public function store(Request $request)
    {
        $request->validate([
            'customer_id' => 'nullable|exists:customers,id',
            'payment_method' => 'required|in:cash,bakong,card',
            'notes' => 'nullable|string',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|exists:products,id',
            'items.*.quantity' => 'required|integer|min:1',
        ]);

        return DB::transaction(function () use ($request) {
            $subtotal = 0;
            $itemsData = [];

            foreach ($request->items as $item) {
                $product = Product::findOrFail($item['product_id']);
                $lineSubtotal = $product->price * $item['quantity'];

                $subtotal += $lineSubtotal;

                $itemsData[] = [
                    'product' => $product,
                    'quantity' => $item['quantity'],
                    'subtotal' => $lineSubtotal,
                ];
            }

            $tax = 0;
            $discount = 0;
            $total = $subtotal + $tax - $discount;

            $order = Order::create([
                'order_number' => 'ORD-' . now()->format('YmdHis'),
                'customer_id' => $request->customer_id,
                'user_id' => $request->user()->id,
                'subtotal' => $subtotal,
                'tax' => $tax,
                'discount' => $discount,
                'total' => $total,
                'payment_method' => $request->payment_method,
                'payment_status' => $request->payment_method === 'cash' ? 'paid' : 'pending',
                'status' => 'pending',
                'notes' => $request->notes,
            ]);

            foreach ($itemsData as $row) {
                OrderItem::create([
                    'order_id' => $order->id,
                    'product_id' => $row['product']->id,
                    'product_name' => $row['product']->name,
                    'price' => $row['product']->price,
                    'quantity' => $row['quantity'],
                    'subtotal' => $row['subtotal'],
                ]);

                $row['product']->decrement('stock', $row['quantity']);
            }

            Payment::create([
                'order_id' => $order->id,
                'method' => $request->payment_method,
                'amount' => $total,
                'currency' => 'KHR',
                'status' => $request->payment_method === 'cash' ? 'paid' : 'pending',
                'paid_at' => $request->payment_method === 'cash' ? now() : null,
            ]);

            return response()->json(
                $order->load(['customer', 'user', 'items', 'payment']),
                201
            );
        });
    }

    public function show(Order $order)
    {
        return response()->json(
            $order->load(['customer', 'user', 'items', 'payment'])
        );
    }

    public function update(Request $request, Order $order)
    {
        $request->validate([
            'status' => 'nullable|in:pending,preparing,completed,cancelled',
            'payment_status' => 'nullable|in:pending,paid,failed',
            'notes' => 'nullable|string',
        ]);

        $order->update($request->only([
            'status',
            'payment_status',
            'notes',
        ]));

        if ($request->filled('payment_status') && $order->payment) {
            $order->payment->update([
                'status' => $request->payment_status,
                'paid_at' => $request->payment_status === 'paid' ? now() : null,
            ]);
        }

        return response()->json(
            $order->load(['customer', 'user', 'items', 'payment'])
        );
    }

    public function destroy(Order $order)
    {
        $order->delete();

        return response()->json([
            'message' => 'Order deleted successfully',
        ]);
    }
}