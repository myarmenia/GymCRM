<?php

namespace App\Http\Controllers;

use App\Support\ListPagination;
use App\Services\Finance\DailyCashboxService;
use Illuminate\Http\Request;
use Inertia\Response;

class DailyCashboxController extends Controller
{
    public function index(Request $request, DailyCashboxService $service): Response
    {
        return ListPagination::render('Finance/DailyCashbox', $service->pageData($request->user()), 'entries');
    }
}
