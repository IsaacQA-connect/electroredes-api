<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Brand;
use Illuminate\Http\Request;

class BrandController extends Controller
{
    public function index(Request $request)
    {
        $query = Brand::query()->orderBy('name');

        if (!$request->boolean('all') && !$request->boolean('include_inactive')) {
            $query->where('status', true);
        }

        return response()->json([
            'data' => $query->get(),
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:100|unique:brands,name',
        ]);

        $brand = Brand::create([
            'name'   => $validated['name'],
            'status' => true,
        ]);

        return response()->json([
            'data' => $brand,
        ], 201);
    }

    public function toggleStatus(Brand $brand)
    {
        $brand->update([
            'status' => !$brand->status,
        ]);

        return response()->json([
            'message' => 'Estado de la marca actualizado correctamente.',
            'data'    => $brand->fresh(),
        ]);
    }
}