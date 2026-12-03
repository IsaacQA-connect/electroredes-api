<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use App\Models\CashRegister;

class OrderService
{
    public function __construct(
        protected InventoryService $inventoryService
    ) {
    }

    public function create(array $data, User $user): Order
    {
        return DB::transaction(function () use ($data, $user) {

            $subtotal = 0;
            $details = [];

            foreach ($data['details'] as $detail) {

                $product = Product::query()
                    ->lockForUpdate()
                    ->findOrFail($detail['product_id']);

                if (!$product->status) {
                    throw ValidationException::withMessages([
                        'product' => [
                            "El producto {$product->name} está inactivo."
                        ],
                    ]);
                }

                if ($product->stock < $detail['quantity']) {
                    throw ValidationException::withMessages([
                        'stock' => [
                            "Stock insuficiente para {$product->name}. " .
                            "Disponible: {$product->stock}"
                        ],
                    ]);
                }

                $unitPrice = $product->sale_price;
                $lineSubtotal = $unitPrice * $detail['quantity'];
                $subtotal += $lineSubtotal;
                $details[] = [
                    'product_id' => $product->id,
                    'quantity' => $detail['quantity'],
                    'unit_price' => $unitPrice,
                    'subtotal' => $lineSubtotal,
                ];
            }

            $discount = $data['discount'] ?? 0;

            if ($discount > $subtotal) {
                throw ValidationException::withMessages([
                    'discount' => [
                        'El descuento no puede ser mayor al subtotal.'
                    ],
                ]);
            }

            $total = $subtotal - $discount;

            $channel = strtoupper((string) ($data['channel'] ?? 'WEB'));
            $notes = (string) ($data['notes'] ?? '');
            $rawDeliveryType = strtoupper(trim((string) ($data['delivery_type'] ?? '')));

            if (in_array($rawDeliveryType, ['PICKUP', 'STORE_PICKUP', 'TIENDA', 'RECOJO'], true)) {
                $deliveryType = 'PICKUP';
            } elseif ($rawDeliveryType === 'DELIVERY') {
                $deliveryType = 'DELIVERY';
            } elseif ($channel === 'POS') {
                $deliveryType = 'PICKUP';
            } elseif (str_contains(mb_strtolower($notes), 'recojo en tienda') || str_contains(mb_strtolower($notes), 'recojo')) {
                $deliveryType = 'PICKUP';
            } else {
                $deliveryType = 'DELIVERY';
            }

            $logisticsStatus = $channel === 'POS' ? 'DELIVERED' : 'PREPARING';
            $deliveredAt = $logisticsStatus === 'DELIVERED' ? now() : null;

            $order = Order::create([
                'customer_id' => $data['customer_id'] ?? null,
                'user_id' => $user->id,
                'channel' => $data['channel'],
                'delivery_type'    => $deliveryType,
                'logistics_status' => $logisticsStatus,
                'delivered_at'     => $deliveredAt,
                'invoice_type'    => $data['invoice_type'] ?? null,
                'document_type'   => $data['document_type'] ?? null,
                'document_number' => $data['document_number'] ?? null,
                'business_name'   => $data['business_name'] ?? null,
                'status' => OrderStatus::PENDING,
                'subtotal' => $subtotal,
                'discount' => $discount,
                'total' => $total,
                'order_date' => $data['order_date'] ?? now(),
                'notes' => $data['notes'] ?? null,
            ]);

            foreach ($details as $detail) {
                $order->details()->create($detail);
            }

            $this->registerPayments(
                $order,
                $data['payments'] ?? [],
                $user
            );

            if ($order->channel === 'POS') {

                $this->inventoryService->registerSaleExit(
                    $order->load('details'),
                    $user
                );

                $order->update([
                    'status' => OrderStatus::COMPLETED,
                ]);

                // Generar correlativo (B001, F001 o NV01) y emitir a ApisPeru si es Boleta/Factura
                app(InvoiceService::class)->createInvoiceFromPosOrder(
                    $order,
                    $data,
                    $user
                );
            }

            $order->load('details.product', 'payments', 'invoice');

            return $order;
        });
    }

    public function updateStatus(
        Order $order,
        OrderStatus|string $newStatus,
        User $user,
        ?string $cancellationReason = null
    ): Order {
        if (is_string($newStatus)) {
            $newStatus = OrderStatus::from($newStatus);
        }

        if ($newStatus === OrderStatus::CANCELLED && blank($cancellationReason)) {
            throw ValidationException::withMessages([
                'cancellation_reason' => [
                    'Debes indicar el motivo de la cancelación.'
                ],
            ]);
        }

        $oldStatus = $order->status;

        // Si el estado enviado es el mismo que ya tiene, no tocamos inventario
        if ($oldStatus === $newStatus) {
            if ($newStatus === OrderStatus::CANCELLED && $cancellationReason) {
                $order->update(['cancellation_reason' => trim($cancellationReason)]);
            }
            return $order;
        }

        return DB::transaction(function () use ($order, $oldStatus, $newStatus, $user, $cancellationReason) {

            // Evaluamos si el stock ya estaba descontado o si debe estarlo ahora
            $wasDeducted = ($oldStatus === OrderStatus::COMPLETED);
            $willBeDeducted = ($newStatus === OrderStatus::COMPLETED);

            // 🟢 CASO 1: Pasa a COMPLETED (desde PENDING o CANCELLED)
            // -> Debemos verificar stock y realizar la salida de inventario.
            if (!$wasDeducted && $willBeDeducted) {
                $order->load('details.product');
                
                foreach ($order->details as $detail) {
                    if ($detail->product->stock < $detail->quantity) {
                        throw ValidationException::withMessages([
                            'stock' => [
                                "Stock insuficiente para {$detail->product->name}. Disponible: {$detail->product->stock}"
                            ],
                        ]);
                    }
                }

                $this->inventoryService->registerSaleExit($order, $user);
            }

            // 🔴 CASO 2: Sale de COMPLETED (pasa a PENDING o CANCELLED)
            // -> Se debe devolver el stock previamente descontado.
            if ($wasDeducted && !$willBeDeducted) {
                if (method_exists($this->inventoryService, 'registerCancellationReturn')) {
                    $this->inventoryService->registerCancellationReturn($order, $user);
                }
            }

            // 🟡 CASO 3: Transición entre PENDING y CANCELLED (o viceversa)
            // -> No toca el inventario en absoluto.

            // Actualizamos el estado y el motivo de cancelación
            $order->update([
                'status'              => $newStatus,
                'cancellation_reason' => $newStatus === OrderStatus::CANCELLED
                    ? trim($cancellationReason)
                    : null,
            ]);

            return $order->fresh(['details.product', 'payments', 'customer', 'invoice']);
        });
    }

    private function registerPayments(
        Order $order,
        array $payments,
        User $user
    ): void {
        
        if ($order->channel === 'POS' && empty($payments)) {
            throw ValidationException::withMessages([
                'payments' => [
                    'Una venta POS debe registrar al menos un pago.'
                ],
            ]);
        }

        // Buscar si el usuario tiene una caja abierta
        $openCashRegister = CashRegister::query()
            ->where('user_id', $user->id)
            ->where('status', 'OPEN')
            ->first();

        // Si es una venta POS, exigir que el usuario tenga caja abierta
        if ($order->channel === 'POS' && !$openCashRegister) {
            throw ValidationException::withMessages([
                'cash_register' => [
                    'No tienes ninguna caja abierta para procesar esta venta POS.'
                ],
            ]);
        }

        $totalPaid = 0;

        foreach ($payments as $payment) {

            $method = PaymentMethod::from($payment['method']);

            $status = match ($order->channel) {
                'POS' => PaymentStatus::APPROVED,
                'WEB' => $method === PaymentMethod::ONLINE_PAYMENT
                    ? PaymentStatus::PENDING
                    : PaymentStatus::APPROVED,
                default => PaymentStatus::PENDING,
            };

            $order->payments()->create([
                'method' => $method,
                'amount' => $payment['amount'],
                'status' => $status,
                'transaction_code' => $payment['transaction_code'] ?? null,
                'payment_date' => now(),
            ]);

            if ($status === PaymentStatus::APPROVED) {
                $totalPaid += $payment['amount'];
                // Generar el ingreso a la caja abierta activa del usuario
                if ($openCashRegister) {
                    $openCashRegister->movements()->create([
                        'user_id' => $user->id,
                        'type' => 'INFLOW',
                        'amount' => $payment['amount'],
                        'description' => "Venta POS #{$order->id} - Método: {$method->value}",
                        'reference_type' => 'order',
                        'reference_id' => $order->id,
                    ]);
                }
            }
        }

        if ($order->channel === 'POS') {

            if (round($totalPaid, 2) !== round((float) $order->total, 2)) {
                throw ValidationException::withMessages([
                    'payments' => [
                        "El total pagado (S/ {$totalPaid}) " .
                        "no coincide con el total de la venta (S/ {$order->total})."
                    ],
                ]);
            }
        }
    }
}