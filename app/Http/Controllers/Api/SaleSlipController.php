<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Quote;
use App\Services\SaleSlip;
use Illuminate\Http\Request;

/** Cupom não fiscal: os dados prontos para a tela imprimir na bobina (Caixa e lista de vendas). */
class SaleSlipController extends Controller
{
    /** GET /sale-slip?quotes[]=12&quotes[]=13 — uma ou mais vendas da loja num cupom só */
    public function show(Request $request, SaleSlip $slip)
    {
        $data = $request->validate([
            'quotes' => ['required', 'array', 'min:1', 'max:'.SaleSlip::MAX_QUOTES],
            'quotes.*' => ['integer', 'distinct'],
        ], [
            'quotes.required' => 'Escolha a venda.',
            'quotes.max' => 'Até '.SaleSlip::MAX_QUOTES.' vendas num cupom.',
        ]);

        $quotes = Quote::where('company_id', $request->user()->company_id)->whereIn('id', $data['quotes'])->get();
        abort_if($quotes->count() !== count($data['quotes']), 404, 'Venda não encontrada.');
        if ($reason = $slip->refusal($quotes)) {
            abort(422, $reason);
        }

        return response()->json($slip->data($quotes));
    }
}
