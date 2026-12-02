<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\LogisticsStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Order\UpdateLogisticsStatusRequest;
use App\Http\Resources\OrderResource;
use App\Models\Order;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class OrderLogisticsController extends Controller
{
    public function update(UpdateLogisticsStatusRequest $request, Order $order): JsonResponse
    {
        $targetStatus  = LogisticsStatus::from($request->validated()['logistics_status']);
        $currentStatus = $order->logistics_status;
        $user          = $request->user();

        $allowedNext = match ($currentStatus) {
            LogisticsStatus::PREPARING          => [LogisticsStatus::READY_FOR_DISPATCH],
            LogisticsStatus::READY_FOR_DISPATCH => [LogisticsStatus::SHIPPED, LogisticsStatus::DELIVERED],
            LogisticsStatus::SHIPPED            => [LogisticsStatus::DELIVERED],
            LogisticsStatus::DELIVERED          => [],
            null                                => [LogisticsStatus::PREPARING, LogisticsStatus::READY_FOR_DISPATCH],
        };

        if (!in_array($targetStatus, $allowedNext, true)) {
            throw ValidationException::withMessages([
                'logistics_status' => [
                    'No se puede cambiar de ' . ($currentStatus?->value ?? 'SIN_ESTADO') . " a {$targetStatus->value}."
                ],
            ]);
        }

        $updates = [
            'logistics_status' => $targetStatus,
        ];

        if ($targetStatus === LogisticsStatus::READY_FOR_DISPATCH && !$order->picked_by) {
            $updates['picked_by'] = $user?->id;
        }

        if ($targetStatus === LogisticsStatus::DELIVERED) {
            if ($request->hasFile('delivery_proof')) {
                try {
                    $path = $request->file('delivery_proof')
                        ->store("delivery-proofs/order_{$order->id}", 's3');

                    if (!$path) {
                        throw new \Exception('No se pudo obtener la ruta de la evidencia en S3.');
                    }

                    $updates['delivery_proof_path'] = Storage::disk('s3')->url($path);
                } catch (\Throwable $e) {
                    $awsError = $e->getPrevious()?->getMessage() ?? $e->getMessage();
                    Log::error('Error S3 al subir evidencia de entrega:', [
                        'order_id' => $order->id,
                        'detail'   => $awsError,
                    ]);

                    throw ValidationException::withMessages([
                        'delivery_proof' => ["Error al subir evidencia a S3: {$awsError}"],
                    ]);
                }
            }

            $updates['delivered_at'] = now();
            $updates['delivered_by'] = $user?->id;
        }

        $order->update($updates);
        $order->load(['customer', 'details.product', 'payments', 'invoice', 'pickedBy', 'deliveredBy']);

        return response()->json([
            'message' => 'Estado logístico actualizado correctamente.',
            'data'    => new OrderResource($order),
        ]);
    }
}