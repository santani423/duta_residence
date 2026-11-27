<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Billing;
use App\Models\Cluster;
use App\Models\LandingContactSetting;
use App\Models\PaymentScheme;
use App\Models\PaymentTransaction;
use App\Models\Receipt;
use App\Models\Unit;
use App\Services\PaymentPrintService;
use App\Services\PaymentSchemeService;
use App\Services\PenaltyService;
use App\Services\ContinuousFormReceiptPrinter;
use App\Services\ThermalReceiptPrinter;
use App\Support\UnitFilters;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;

class DocumentController extends Controller
{
    /**
     * DomPDF memakai ~0,2MB per baris tabel (di atas ~200 baris melewati memory_limit 128M dan
     * berakhir HTTP 500). Cetak PDF daftar dibatasi jumlah barisnya; untuk data lebih besar
     * pengguna diminta mempersempit filter atau memakai ekspor Excel/CSV yang di-stream.
     */
    private const LIST_PDF_MAX_ROWS = 500;

    /**
     * Kuitansi pembayaran loket. ?format=a4 (default) atau ?format=thermal (struk printer thermal 58/80 mm,
     * lihat kwitansi() untuk parameter pengaturannya).
     */
    public function spt(Request $request, Receipt $receipt, PaymentPrintService $printService)
    {
        return $this->kwitansi($request, $printService->forReceipt($receipt), "SPT-{$receipt->number}.pdf");
    }

    /**
     * Kuitansi dari satu transaksi yang sudah dibayar. Transaksi loket memakai kuitansi aslinya
     * (nomor yang sama); transfer/gateway yang sudah terverifikasi dibuatkan dari alokasi pembayarannya.
     */
    public function paymentTransactionReceipt(Request $request, PaymentTransaction $transaction, PaymentPrintService $printService)
    {
        abort_if($transaction->status !== 'paid', 422, 'Kuitansi hanya tersedia untuk transaksi yang sudah dibayar.');

        $receipt = Receipt::query()->where('payment_transaction_id', $transaction->id)->first();
        $data = $receipt ? $printService->forReceipt($receipt) : $printService->forTransaction($transaction);

        return $this->kwitansi($request, $data, 'Kuitansi-'.($receipt->number ?? $transaction->invoice_number).'.pdf');
    }

    /**
     * Satu sumber data kuitansi ($data dari PaymentPrintService), template cetak per format:
     * - a4 (default): pdf.kwitansi.
     * - thermal: pdf.kwitansi-thermal, dengan pengaturan ?paper=58|80, ?width= (lebar cetak, mm), ?margin= (mm),
     *   ?font_size= (pt). ?output=html mengembalikan HTML untuk preview dan cetak langsung dari browser;
     *   tanpa itu PDF dengan panjang halaman mengikuti isi struk.
     */
    
private function kwitansi(Request $request, array $data, string $filename)
{
    $format = $request->query('format', 'a4');

    // Thermal Printer
    if ($format === 'thermal') {
        $thermal = app(ThermalReceiptPrinter::class);
        $settings = $thermal->settings($request);

        if ($request->query('output') === 'html') {
            return response($thermal->html($data, $settings), 200, [
                'Content-Type' => 'text/html; charset=UTF-8',
                'Cache-Control' => 'no-store',
            ]);
        }

        return $thermal->pdf($data, $settings)->download($filename);
    }

    // Continuous Form / NCR Paper
    if ($format === 'form') {
        $form = app(ContinuousFormReceiptPrinter::class);
        $settings = $form->settings($request);

        if ($request->query('output') === 'html') {
            return response($form->html($data, $settings), 200, [
                'Content-Type' => 'text/html; charset=UTF-8',
                'Cache-Control' => 'no-store',
            ]);
        }

        return $form->pdf($data, $settings)->download($filename);
    }

    // Standard A4
    return Pdf::loadHTML(
        view('pdf.kwitansi', ['data' => $data])->render()
    )
        ->setPaper('a4')
        ->download($filename);
}


    public function spk(Billing $billing, PenaltyService $penaltyService)
    {
        $billing->load(['unit.cluster', 'status']);
        $penaltyDetail = $penaltyService->calculateInvoiceTotal($billing);

        return Pdf::loadHTML(view('pdf.spk', compact('billing', 'penaltyDetail'))->render())
            ->download("SPK-{$billing->id}.pdf");
    }

    public function billingRecap(Request $request, PenaltyService $penaltyService)
    {
        $billings = $this->filteredBillings($request)->get();
        $penaltyDetails = $billings->mapWithKeys(fn (Billing $billing) => [$billing->id => $penaltyService->calculateInvoiceTotal($billing)]);
        $unit = $request->filled('unit_id')
            ? Unit::query()->with(['cluster', 'resident', 'tenantResident'])->whereKey(trim($request->query('unit_id')))->first()
            : null;
        $residentName = $unit?->billing_payer === 'penyewa'
            ? ($unit->tenantResident?->name ?? $unit->resident?->name)
            : ($unit?->resident?->name ?? $unit?->tenantResident?->name);
        $lastBilling = $unit?->billings()
            ->where('status_id', '!=', Billing::STATUS_CANCELLED)
            ->orderByDesc('year')->orderByDesc('month')
            ->first();
        $lastFee = $lastBilling
            ? max(0, (float) $lastBilling->amount - (float) $lastBilling->discount)
            : null;
        $grandTotals = [
            'principal_amount' => $penaltyDetails->sum('principal_amount'),
            'penalty_amount' => $penaltyDetails->sum('penalty_amount'),
            'total_amount' => $penaltyDetails->sum('total_amount'),
        ];
        $address = $unit
            ? trim(($unit->cluster?->name ?? '').' '.($unit->block ?? '').'/'.($unit->lot_number ?? ''))
            : null;
        $contact = LandingContactSetting::query()->first();
        $adminNumber = $contact?->phone ?: ($contact?->whatsapp ?: '-');
        $printDate = now()->locale('id')->translatedFormat('d F Y');

        return Pdf::loadHTML(view('pdf.billing-recap', compact('billings', 'penaltyDetails', 'unit', 'residentName', 'address', 'lastFee', 'grandTotals', 'adminNumber', 'printDate'))->render())
            ->download('billing-recap.pdf');
    }

    /**
     * Ekspor CSV (dibuka langsung oleh Excel/Sheets, tanpa perlu dependency tambahan)
     * dari daftar tagihan sesuai filter yang sedang aktif di halaman Tagihan - bukan cuma
     * kolom mentah, tapi juga umur tunggakan/denda/total hasil hitung PenaltyService supaya
     * konsisten dengan yang tampil di layar.
     */
    public function billingRecapExcel(Request $request, PenaltyService $penaltyService)
    {
        $billings = $this->filteredBillings($request)->get();

        return response()->streamDownload(function () use ($billings, $penaltyService) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // BOM supaya Excel mendeteksi UTF-8 dengan benar.
            fputcsv($out, ['SURAT TAGIHAN IURAN PEMELIHARAAN KEBERSIHAN LINGKUNGAN (IPKL) PERUMAHAN DUTA INDAH RESIDANCE']);
            fputcsv($out, ['']);
            fputcsv($out, [
                'ID', 'Penghuni', 'Unit', 'Cluster', 'Periode', 'Tipe', 'Keterangan', 'Pokok', 'Diskon',
                'Umur Tunggakan (bulan)', 'Denda', 'Total', 'Sudah Dibayar', 'Sisa Tagihan',
                'Status', 'Disetujui', 'Tanggal Disetujui',
            ]);

            foreach ($billings as $billing) {
                $detail = $penaltyService->calculateInvoiceTotal($billing);
                fputcsv($out, [
                    $billing->id,
                    $billing->unit->resident->name ?? '-',
                    $billing->unit_id,
                    $billing->unit->cluster->name ?? '-',
                    sprintf('%04d-%02d', $billing->year, $billing->month),
                    $billing->billing_type === 'back' ? 'Tagihan Maju' : $billing->billing_type,
                    $billing->description ?? '',
                    (float) $billing->amount,
                    (float) $billing->discount,
                    $detail['overdue_months'],
                    $detail['penalty_amount'],
                    $detail['total_amount'],
                    $detail['total_paid'],
                    $detail['total_outstanding'],
                    $billing->status->name ?? $billing->status_id,
                    $billing->approved_at ? 'Ya' : 'Tidak',
                    $billing->approved_at?->format('Y-m-d H:i') ?? '-',
                ]);
            }

            fclose($out);
        }, 'tagihan.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function filteredBillings(Request $request)
    {
        return Billing::query()
            ->with(['unit.cluster', 'unit.resident', 'status'])
            ->tap(fn ($q) => UnitFilters::apply($q, $request))
            ->when($request->query('year'), fn ($q, $value) => $q->where('year', $value))
            ->when($request->query('month'), fn ($q, $value) => $q->where('month', $value))
            ->when($request->query('status_id'), fn ($q, $value) => $q->where('status_id', $value))
            ->when($request->boolean('outstanding'), fn ($q) => $q->outstanding())
            ->orderByDesc('year')->orderByDesc('month');
    }

    public function paymentTransactions(Request $request)
    {
        $query = $this->filteredTransactions($request);
        $this->guardListPdfSize($query, 'transaksi');
        $transactions = $query->get();

        return Pdf::loadHTML(view('pdf.payment-transactions', compact('transactions'))->render())
            ->setPaper('a4', 'landscape')
            ->download('transaksi-gateway.pdf');
    }

    /**
     * Bukti transaksi untuk satu transaksi pembayaran (loket, transfer manual, atau gateway),
     * apa pun statusnya - berbeda dengan kuitansi (spt) yang hanya ada untuk pembayaran loket.
     */
    public function paymentTransaction(PaymentTransaction $transaction, PaymentPrintService $printService)
    {
        $transaction->load(['unit.cluster', 'unit.resident', 'billings', 'allocations.billing', 'verifier', 'creator']);
        $print = $printService->forTransaction($transaction);

        return Pdf::loadHTML(view('pdf.payment-transaction', compact('transaction', 'print'))->render())
            ->download("Transaksi-{$transaction->invoice_number}.pdf");
    }

    /** Detail lengkap satu skema pembayaran (dipakai dari tombol "Cetak PDF" di drawer detail skema). */
    public function paymentScheme(Request $request, PaymentScheme $paymentScheme, PaymentSchemeService $service, PaymentPrintService $printService)
    {
        $paymentScheme->load(['unit.cluster', 'unit.resident', 'submitter', 'adjuster', 'decider', 'items.billing']);
        $service->annotate([$paymentScheme], $request->user());
        $company = $printService->company();

        return Pdf::loadHTML(view('pdf.payment-scheme', compact('paymentScheme', 'company'))->render())
            ->download("Skema-Pembayaran-{$paymentScheme->id}.pdf");
    }

    /**
     * Ekspor CSV (dibuka langsung oleh Excel/Sheets) dari daftar transaksi gateway sesuai
     * filter yang sedang aktif di tab "Transaksi Gateway" halaman Pembayaran.
     */
    public function paymentTransactionsExcel(Request $request)
    {
        $transactions = $this->filteredTransactions($request)->get();

        return response()->streamDownload(function () use ($transactions) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Invoice', 'Penghuni', 'Unit', 'Alamat Unit', 'Via', 'Total', 'Status', 'Dibuat', 'Nama Pembayar']);

            foreach ($transactions as $transaction) {
                fputcsv($out, [
                    $transaction->invoice_number,
                    $transaction->unit->resident->name ?? '-',
                    $transaction->unit_id,
                    trim(($transaction->unit->cluster->name ?? '').' '.($transaction->unit->block ?? '').'/'.($transaction->unit->lot_number ?? '')),
                    $transaction->payment_provider,
                    (float) $transaction->total,
                    $transaction->status,
                    $transaction->created_at?->format('Y-m-d H:i') ?? '-',
                    $transaction->payer_name ?? '-',
                ]);
            }

            fclose($out);
        }, 'transaksi-gateway.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function filteredTransactions(Request $request)
    {
        return PaymentTransaction::query()
            ->with(['unit.cluster', 'unit.resident'])
            ->when($request->query('search'), fn ($q, $value) => $q->where(fn ($inner) => $inner
                ->where('transaction_number', 'like', "%{$value}%")
                ->orWhere('invoice_number', 'like', "%{$value}%")
                ->orWhere('provider_reference', 'like', "%{$value}%")
                ->orWhere('payer_name', 'like', "%{$value}%")
                ->orWhere('unit_id', 'like', "%{$value}%")
                ->orWhereHas('unit', fn ($u) => $u
                    ->where('block', 'like', "%{$value}%")
                    ->orWhere('lot_number', 'like', "%{$value}%")
                    ->orWhereHas('cluster', fn ($c) => $c->where('name', 'like', "%{$value}%"))
                    ->orWhereHas('resident', fn ($r) => $r->where('name', 'like', "%{$value}%")))))
            ->tap(fn ($q) => UnitFilters::apply($q, $request))
            ->when($request->query('provider'), fn ($q, $value) => $q->where('payment_provider', $value))
            ->when($request->query('status'), fn ($q, $value) => $q->where('status', $value))
            ->when($request->query('date_from'), fn ($q, $value) => $q->whereDate('created_at', '>=', $value))
            ->when($request->query('date_to'), fn ($q, $value) => $q->whereDate('created_at', '<=', $value))
            ->latest();
    }

    public function paymentReceipts(Request $request)
    {
        $query = $this->filteredReceipts($request);
        $this->guardListPdfSize($query, 'kuitansi');
        $receipts = $query->get();

        return Pdf::loadHTML(view('pdf.payment-receipts', compact('receipts'))->render())
            ->setPaper('a4', 'landscape')
            ->download('riwayat-kuitansi.pdf');
    }

    /**
     * Ekspor CSV (dibuka langsung oleh Excel/Sheets) dari daftar kuitansi sesuai filter
     * yang sedang aktif di tab "Riwayat Kuitansi" halaman Pembayaran.
     */
    public function paymentReceiptsExcel(Request $request)
    {
        $receipts = $this->filteredReceipts($request)->get();

        return response()->streamDownload(function () use ($receipts) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['Nomor', 'Penghuni', 'Unit', 'Alamat Unit', 'Tanggal', 'Periode', 'Total', 'Status', 'Kasir', 'Nama Pembayar']);

            foreach ($receipts as $receipt) {
                fputcsv($out, [
                    $receipt->number,
                    $receipt->resident_name,
                    $receipt->unit_id,
                    trim(($receipt->cluster_name ?? '').' '.($receipt->block ?? '').'/'.($receipt->lot_number ?? '')),
                    $receipt->transaction_date?->format('Y-m-d H:i') ?? '-',
                    $receipt->billing_periods,
                    (float) $receipt->grand_total,
                    $receipt->status,
                    $receipt->cashier_name,
                    $receipt->payer_name ?? '-',
                ]);
            }

            fclose($out);
        }, 'riwayat-kuitansi.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function filteredReceipts(Request $request)
    {
        return Receipt::query()
            ->when($request->query('search'), fn ($q, $value) => $q->where(fn ($inner) => $inner
                ->where('number', 'like', "%{$value}%")
                ->orWhere('unit_id', 'like', "%{$value}%")
                ->orWhere('resident_name', 'like', "%{$value}%")
                ->orWhere('payer_name', 'like', "%{$value}%")))
            ->when($request->query('address'), fn ($q, $value) => $q->where(fn ($inner) => $inner
                ->where('cluster_name', 'like', "%{$value}%")
                ->orWhere('block', 'like', "%{$value}%")
                ->orWhere('lot_number', 'like', "%{$value}%")))
            ->when($request->query('customer'), fn ($q, $value) => $q->where('resident_name', 'like', "%{$value}%"))
            // Customer & Alamat dicocokkan ke snapshot di kuitansi (nama/alamat saat transaksi).
            ->tap(fn ($q) => UnitFilters::apply($q, $request, except: ['customer', 'address']))
            ->when($request->query('date_from'), fn ($q, $value) => $q->whereDate('transaction_date', '>=', $value))
            ->when($request->query('date_to'), fn ($q, $value) => $q->whereDate('transaction_date', '<=', $value))
            // Pilihan checkbox di tab "Riwayat Kuitansi": hanya kuitansi bernomor ini yang dicetak/diekspor.
            ->when(array_filter((array) $request->query('numbers')), fn ($q, $numbers) => $q->whereIn('number', $numbers))
            ->latest('transaction_date');
    }

    private function guardListPdfSize($query, string $noun): void
    {
        $total = (clone $query)->reorder()->count();
        $max = self::LIST_PDF_MAX_ROWS;

        abort_if(
            $total > $max,
            422,
            "Terlalu banyak {$noun} untuk dicetak ({$total} baris, maksimal {$max}). Persempit filter (tanggal, cluster, dsb.) atau gunakan Export Excel."
        );

        // Cukup untuk batas baris di atas; hanya menaikkan, tidak pernah menurunkan batas server.
        if (($limit = $this->memoryLimitBytes()) !== -1 && $limit < 512 * 1024 * 1024) {
            ini_set('memory_limit', '512M');
        }
    }

    private function memoryLimitBytes(): int
    {
        $raw = trim((string) ini_get('memory_limit'));
        $value = (int) $raw;

        return match (strtolower(substr($raw, -1))) {
            'g' => $value * 1024 ** 3,
            'm' => $value * 1024 ** 2,
            'k' => $value * 1024,
            default => $value,
        };
    }

    public function residentList()
    {
        $units = Unit::with(['cluster', 'resident'])->orderBy('cluster_id')->orderBy('block')->get();

        return Pdf::loadHTML(view('pdf.resident-list', compact('units'))->render())
            ->download('resident-list.pdf');
    }

    public function clusterRecap()
    {
        $clusters = Cluster::withCount('units')->orderBy('name')->get();

        return Pdf::loadHTML(view('pdf.cluster-recap', compact('clusters'))->render())
            ->download('cluster-recap.pdf');
    }
}
