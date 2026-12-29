<?php

namespace App\Http\Controllers\Reports;

use App\Support\ListPagination;
use App\Http\Controllers\Controller;
use App\Services\Exports\ReportExcelExportService;
use App\Services\Reports\MembershipSalesReportService;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class MembershipSalesReportController extends Controller
{
    public function __construct(
        protected MembershipSalesReportService $membershipSalesReportService,
        protected ReportExcelExportService $reportExcelExportService,
    ) {}

    private function filters(Request $request): array
    {
        return $request->validate([
            'period' => ['nullable', 'in:monthly,quarterly,yearly'],
            'start_date' => ['nullable', 'required_with:end_date', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'required_with:start_date', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'report_filter' => ['nullable', 'string'],
        ]);
    }

    public function index(Request $request)
    {
        return ListPagination::render(
            'Reports/MembershipSales',
            $this->membershipSalesReportService->report(
                $request->user(),
                $this->filters($request)
            ),
            'sales',
        );
    }

    public function export(Request $request): StreamedResponse
    {
        $export = $this->membershipSalesReportService->exportData(
            $request->user(),
            $this->filters($request)
        );

        return $this->reportExcelExportService->download(
            $export['rows'],
            $export['columns'],
            $export['filters'],
            $export['filename'],
            $export['title'],
            $export['summary'] ?? []
        );
    }
}
