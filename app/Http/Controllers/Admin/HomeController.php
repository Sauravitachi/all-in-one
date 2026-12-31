<?php

namespace App\Http\Controllers\Admin;

use App\Services\ActivityLogService;
use App\Services\DashboardService;
use App\Services\ResponseService;
use App\Services\Tenancy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class HomeController extends \App\Foundation\Controller
{
    /**
     * Constructor for HomeController
     */
    public function __construct(
        protected DashboardService $service,
        protected ActivityLogService $activityLogService,
        protected ResponseService $responseService
    ) {}

    public function index(Request $request): JsonResponse|View
    {
        // The dashboard below is about leads, so it needs the CRM
        if (! Tenancy::allows($request->user(), Tenancy::CRM)) {
            abort_if($request->ajax(), 403);

            return view('admin.home.company', ['company' => $request->user()->company]);
        }

        if ($request->ajax()) {

            return $this->responseService->json(
                success: true,
                data: $this->service->ajax($request)
            );

        }

        $this->activityLogService->visited('dashboard');

        return view('admin.home.index', $this->service->viewData());
    }
    public function chat(): View
    {
        return view('admin.home.chat');
    }
}
