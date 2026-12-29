<?php

namespace App\Http\Controllers\Reports;

use App\Support\ListPagination;
use App\Http\Controllers\Controller;
use App\Services\Exports\ReportExcelExportService;
use App\Services\Reports\PartnerMembershipInvoiceService;
use App\Services\Reports\PartnerMembershipSalesReportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PartnerMembershipSalesReportController extends Controller
{
    public function __construct(
        private readonly PartnerMembershipSalesReportService $service,
        private readonly ReportExcelExportService $exports,
    ) {}

    private function filters(Request $request): array
    {
        return $request->validate([
            'start_date' => ['nullable', 'required_with:end_date', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'required_with:start_date', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'partner_id' => ['nullable', 'regex:/^(all|none|[1-9][0-9]*)$/'],
            'gym_id' => ['nullable', 'integer', 'exists:gyms,id'],
            'payment_status' => ['nullable', Rule::in(['paid', 'partial', 'unpaid', 'pending', 'cancelled', 'refunded'])],
            'search' => ['nullable', 'string', 'max:100'],
        ]);
    }

    public function index(Request $request)
    {
        return ListPagination::render('Reports/PartnerMembershipSales', $this->service->report($request->user(), $this->filters($request)), 'sales');
    }

    public function export(Request $request): StreamedResponse
    {
        $data = $this->service->exportData($request->user(), $this->filters($request));

        return $this->exports->download($data['rows'], $data['columns'], $data['filters'], $data['filename'], $data['title'], $data['summary']);
    }

    public function invoice(Request $request, PartnerMembershipInvoiceService $invoices): Response
    {
        $filters = $request->validate(PartnerMembershipInvoiceService::validationRules(), [], PartnerMembershipInvoiceService::validationAttributes());

        return $invoices->download($invoices->data($request->user(), $filters));
    }

    public function saveInvoiceSettings(Request $request, PartnerMembershipInvoiceService $invoices): JsonResponse
    {
        $input = $request->validate(PartnerMembershipInvoiceService::profileValidationRules(), [], PartnerMembershipInvoiceService::validationAttributes());
        $invoices->saveProfile($request->user(), $input);
        $form = $invoices->form($request->user(), ['end_date' => $input['end_date'] ?? now()->endOfMonth()->toDateString()]);

        return response()->json(['partners' => $form['partners'], 'message' => __('partner_sales.invoice_settings_saved')]);
    }
}
