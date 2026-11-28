<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\LowStock;
use Illuminate\Http\Request;

/** Produtos → Repor estoque: o que chegou no estoque mínimo (todos os perfis que veem produtos). */
class LowStockController extends Controller
{
    public function __construct(private LowStock $lowStock) {}

    /** GET /products/low-stock */
    public function index(Request $request)
    {
        $items = $this->lowStock->items($request->user()->company);

        return response()->json([
            'count' => $items->count(),
            'out_of_stock' => $items->where('stock', '<=', 0)->count(),
            'items' => $items,
        ]);
    }

    /** GET /products/low-stock/count — contador do menu e do Dashboard. */
    public function count(Request $request)
    {
        return response()->json(['count' => $this->lowStock->count($request->user()->company)]);
    }
}
