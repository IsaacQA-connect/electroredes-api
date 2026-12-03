<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\OpenCashRegisterRequest;
use App\Http\Requests\StoreCashMovementRequest;
use App\Models\CashRegister;
use App\Models\User;
use App\Services\CashRegisterService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CashRegisterController extends Controller
{
    public function __construct(
        protected CashRegisterService $cashRegisterService
    ) {}

    private function resolveRoleName(?User $user): string
    {
        if (!$user) {
            return '';
        }

        $role = $user->role;

        if ($role instanceof \BackedEnum) {
            return strtoupper((string) $role->value);
        }

        if (is_object($role)) {
            return strtoupper((string) ($role->name ?? $role->slug ?? ''));
        }

        return strtoupper((string) $role);
    }

    private function isAdmin(?User $user): bool
    {
        return $this->resolveRoleName($user) === 'ADMINISTRADOR';
    }

    private function isSeller(?User $user): bool
    {
        return $this->resolveRoleName($user) === 'VENDEDOR';
    }

    private function isAllowedRole(?User $user): bool
    {
        return $this->isAdmin($user) || $this->isSeller($user);
    }

    private function canAccessRegister(User $user, CashRegister $cashRegister): bool
    {
        if ($this->isAdmin($user)) {
            return true;
        }

        if ($this->isSeller($user)) {
            return (int) $cashRegister->user_id === (int) $user->id;
        }

        return false;
    }

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        if (!$this->isAllowedRole($user)) {
            return response()->json([
                'message' => 'No autorizado para consultar registros de caja.',
            ], 403);
        }

        $query = CashRegister::with([
            'user',
            'movements' => fn ($q) => $q->with('user')->latest('id'),
        ]);

        if ($this->isSeller($user)) {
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

        if (!$this->canAccessRegister($user, $cashRegister)) {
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

    public function current(Request $request): JsonResponse
    {
        $user = $request->user();

        if (!$this->isAllowedRole($user)) {
            return response()->json([
                'message' => 'No autorizado para consultar la caja actual.',
            ], 403);
        }

        //Cada usuario (ADMINISTRADOR o VENDEDOR) consulta solo su propia caja abierta
        $cashRegister = CashRegister::with([
            'user',
            'movements' => fn ($q) => $q->with('user')->latest('id'),
        ])
            ->where('status', 'OPEN')
            ->where('user_id', $user->id)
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
        ], 200);
    }

    public function open(OpenCashRegisterRequest $request): JsonResponse
    {
        $user = $request->user();

        if (!$this->isAllowedRole($user)) {
            return response()->json([
                'message' => 'No autorizado para abrir caja.',
            ], 403);
        }

        $register = $this->cashRegisterService->open($request->validated(), $user);
        $register->load([
            'user',
            'movements' => fn ($q) => $q->with('user')->latest('id'),
        ]);

        return response()->json([
            'message' => 'Caja abierta correctamente.',
            'data'    => $register,
        ], 201);
    }

    public function close(Request $request, CashRegister $cashRegister): JsonResponse
    {
        $user = $request->user();

        if (!$this->canAccessRegister($user, $cashRegister)) {
            return response()->json([
                'message' => 'No autorizado para cerrar esta caja.',
            ], 403);
        }

        $validated = $request->validate([
            'actual_balance' => 'required|numeric|min:0',
            'notes'          => 'nullable|string|max:500',
        ]);

        $updated = $this->cashRegisterService->close($cashRegister, $validated);
        $updated->load([
            'user',
            'movements' => fn ($q) => $q->with('user')->latest('id'),
        ]);

        return response()->json([
            'message' => 'Caja cerrada exitosamente.',
            'data'    => $updated,
        ], 200);
    }

    public function addMovement(StoreCashMovementRequest $request, CashRegister $cashRegister): JsonResponse
    {
        $user = $request->user();

        if (!$this->canAccessRegister($user, $cashRegister)) {
            return response()->json([
                'message' => 'No autorizado para registrar movimientos en esta caja.',
            ], 403);
        }

        $movement = $this->cashRegisterService->addMovement(
            $cashRegister,
            $request->validated(),
            $user
        );
        $movement->load('user');

        return response()->json([
            'message' => 'Movimiento de caja registrado correctamente.',
            'data'    => $movement,
        ], 201);
    }
}