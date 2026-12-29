<?php

namespace App\Http\Controllers\Reports;

use App\Support\ListPagination;
use App\Http\Controllers\Controller;
use App\Services\Exports\ReportExcelExportService;
use App\Services\Reports\TrainerCommissionsReportService;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class TrainerCommissionsReportController extends Controller
{
    public function __construct(
        protected TrainerCommissionsReportService $trainerCommissionsReportService,
        protected ReportExcelExportService $reportExcelExportService,
    ) {}

    public function index(Request $request)
    {
        return ListPagination::render(
            'Reports/TrainerCommissions',
            $this->trainerCommissionsReportService->report($request->user(), $request->query()),
            'commissions',
        );
    }

    public function export(Request $request): StreamedResponse
    {
        $export = $this->trainerCommissionsReportService->exportData($request->user(), $request->query());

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
