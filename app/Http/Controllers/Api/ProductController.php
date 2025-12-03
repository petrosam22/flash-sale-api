<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Services\StockService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProductController extends Controller
{
    public function __construct(
        private StockService $stockService
    ) {}

    public function show(int $id): JsonResponse
    {
        $product = Product::findOrFail($id);

        $availableStock = $this->stockService->getAvailableStock($id);

        return response()->json([
            'id' => $product->id,
            'name' => $product->name,
            'price' => $product->price,
            'stock' => $product->stock,
            'available_stock' => $availableStock,
            'created_at' => $product->created_at,
            'updated_at' => $product->updated_at,
        ]);
    }
}

