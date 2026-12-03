<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\CloseCashRegisterRequest;
use App\Http\Requests\OpenCashRegisterRequest;
use App\Http\Requests\StoreCashMovementRequest;
use App\Models\CashRegister;
use App\Services\CashRegisterService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CashRegisterController extends Controller
{
    public function __construct(
        protected CashRegisterService $cashRegisterService
    ) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $roleName = is_object($user?->role) ? $user->role->name : $user?->role;

        $query = CashRegister::with([
            'user',
            'movements' => fn ($q) => $q->with('user')->latest('id'),
        ]);

        if (strtoupper((string) $roleName) !== 'ADMIN') {
            $query->where('user_id', $user->id);
        }

        $registers = $query->latest('id')->get();

        return response()->json([
            'status' => true,
            'data'   => $registers,
        ], 200);
    }

    public function show(Request $request, CashRegister $cashRegister): JsonResponse
    {
        $user = $request->user();
        $roleName = is_object($user?->role) ? $user->role->name : $user?->role;

        if (strtoupper((string) $roleName) !== 'ADMIN' && $cashRegister->user_id !== $user->id) {
            return response()->json([
                'message' => 'No autorizado para ver este registro de caja.',
            ], 403);
        }

        $cashRegister->load([
            'user',
            'movements' => fn ($q) => $q->with('user')->latest('id'),
        ]);

        return response()->json([
            'status' => true,
            'data'   => $cashRegister,
        ], 200);
    }

    public function current(Request $request)
    {
        $cashRegister = CashRegister::with([
            'user',
            'movements' => fn ($q) => $q->with('user')->latest('id'),
        ])
            ->where('status', 'OPEN')
            ->latest('id')
            ->first();

        if (!$cashRegister) {
            return response()->json([
                'message' => 'No hay una caja abierta actualmente',
                'data'    => null,
            ], 200);
        }

        return response()->json([
            'data' => $cashRegister,
        ]);
    }

    public function open(OpenCashRegisterRequest $request): JsonResponse
    {
        $register = $this->cashRegisterService->open($request->validated(), $request->user());

        return response()->json([
            'message' => 'Caja abierta correctamente.',
            'data' => $register,
        ], 201);
    }

    public function close(Request $request, CashRegister $cashRegister): JsonResponse
    {
        $validated = $request->validate([
            'actual_balance' => 'required|numeric|min:0',
            'notes'          => 'nullable|string|max:500',
        ]);

        $updated = $this->cashRegisterService->close($cashRegister, $validated);
        $updated->load(['user', 'movements' => fn ($q) => $q->with('user')->latest('id')]);

        return response()->json([
            'message' => 'Caja cerrada exitosamente.',
            'data'    => $updated,
        ]);
    }

    public function addMovement(StoreCashMovementRequest $request, CashRegister $cashRegister): JsonResponse
    {
        $movement = $this->cashRegisterService->addMovement(
            $cashRegister,
            $request->validated(),
            $request->user()
        );

        return response()->json([
            'message' => 'Movimiento de caja registrado correctamente.',
            'data' => $movement,
        ], 201);
    }
}