<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\PaymentService;
use App\Models\Unit;
use App\Http\Responses\ApiResponse;
use App\Support\PayerName;
use Illuminate\Http\Request;

class BackPaymentController extends Controller
{
    use ApiResponse;

    public function process(Request $request, PaymentService $service)
    {
        $data = $request->validate([
            'unit_id' => ['required', 'exists:units,id'],
            'billing_ids' => ['required', 'array', 'min:1'],
            'billing_ids.*' => ['integer', 'exists:billings,id'],
            'payment_method_id' => ['required', 'exists:payment_methods,id'],
            'loket_code' => ['nullable', 'string', 'max:20'],
            'payer_name' => PayerName::rules(),
        ]);

        // Kasir selalu tercatat sebagai petugas yang login, tidak pernah dari input klien.
        $data['cashier_name'] = $request->user()->name;

        $receipt = $service->process(Unit::findOrFail($data['unit_id']), $data['billing_ids'], $data, $request->user()->id);

        return $this->success($receipt, 'Pelunasan mundur berhasil diproses.', 201);
        return $this->success($receipt, 'Pelunasan Tagihan Maju berhasil diproses.', 201);
    }
}
