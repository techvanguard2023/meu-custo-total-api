<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Quote;
use App\Services\SaleSlip;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/** Cupom não fiscal (Caixa e tela da venda): dados para imprimir na bobina, PDF e envio pelo WhatsApp. */
class SaleSlipController extends Controller
{
    /** GET /sale-slip?quotes[]=12&quotes[]=13 — uma ou mais vendas da loja num cupom só */
    public function show(Request $request, SaleSlip $slip)
    {
        return response()->json($slip->data($this->quotes($request, $slip)));
    }

    /** GET /sale-slip/pdf?quotes[]=12 — o cupom em PDF no formato de bobina */
    public function pdf(Request $request, SaleSlip $slip)
    {
        $quotes = $this->quotes($request, $slip);

        return response($slip->render($quotes), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$slip->filename($quotes).'"',
        ]);
    }

    /**
     * POST /sale-slip/whatsapp {quotes: [...]} — manda o cupom em PDF pelo WhatsApp da loja para o cliente da venda.
     * Sem como enviar, devolve o motivo, o telefone e um resumo para a tela abrir o WhatsApp do lojista (wa.me).
     */
    public function whatsapp(Request $request, SaleSlip $slip)
    {
        $quotes = $this->quotes($request, $slip);
        $result = $slip->sendWhatsApp($quotes);
        $digits = preg_replace('/\D/', '', (string) $quotes->sortBy('id')->first()->customer?->phone);

        return response()->json($result + [
            'phone' => $digits === '' ? null : (strlen($digits) <= 11 ? '55'.$digits : $digits),
            'text' => $slip->summaryText($quotes),
        ]);
    }

    /** Vendas pedidas, todas da loja e que podem ter cupom */
    private function quotes(Request $request, SaleSlip $slip): Collection
    {
        $data = $request->validate([
            'quotes' => ['required', 'array', 'min:1', 'max:'.SaleSlip::MAX_QUOTES],
            'quotes.*' => ['integer', 'distinct'],
        ], [
            'quotes.required' => 'Escolha a venda.',
            'quotes.max' => 'Até '.SaleSlip::MAX_QUOTES.' vendas num cupom.',
        ]);

        $quotes = Quote::where('company_id', $request->user()->company_id)->whereIn('id', $data['quotes'])->with(['customer', 'company'])->get();
        abort_if($quotes->count() !== count($data['quotes']), 404, 'Venda não encontrada.');
        if ($reason = $slip->refusal($quotes)) {
            abort(422, $reason);
        }

        return $quotes;
    }
}
