<?php

namespace App\Http\Controllers\front;

use App\Http\Controllers\Controller;
use App\Models\RepairRequest;
use App\Models\AccountNotice;
use App\Services\ProjectFinance;
use Illuminate\Http\Request;

class WebsiteController extends Controller
{
    public function login()
    {
        return view('front.auth.login');
    }
    public function register()
    {
        return view('front.auth.register');
    }
    public function forgotPassword()
    {
        return view('front.auth.forgot-password');
    }

    public function dashboard(Request $request, ProjectFinance $finance)
    {
        $customer = $request->user();
        $estimates = RepairRequest::where('user_id', $customer->id);
        $customerActions = (clone $estimates)->whereIn('status', ['approved', 'needs_info']);
        $counts = (clone $estimates)->selectRaw('status, COUNT(*) AS aggregate')->groupBy('status')->pluck('aggregate', 'status');
        $projects = $customer->projects();
        return view('front.pages.dashboard', [
            'openEstimateCount' => $counts->only([...RepairRequest::ADMIN_ACTION_STATUSES, 'ai_pending', 'ai_retrying', 'needs_info', 'approved'])->sum(),
            'projectCounts' => (clone $projects)->selectRaw('status, COUNT(*) AS aggregate')->groupBy('status')->pluck('aggregate', 'status'),
            'activeProjects' => $projects->whereIn('status', ['scheduled', 'in_progress'])->latest('updated_at')->limit(4)->get(['id', 'reference', 'address', 'status', 'estimated_completion_date']),
            'estimateCounts' => $counts,
            'awaitingApprovalCount' => $counts->get('approved', 0),
            'revisionCount' => $counts->get('revision_requested', 0),
            'customerActionCount' => $counts->only(['approved', 'needs_info'])->sum(),
            'customerActions' => $customerActions->latest('updated_at')->orderByDesc('id')->limit(5)->get(),
            'recentEstimates' => $estimates->with('currentRelease')->latest('updated_at')->orderByDesc('id')->limit(5)->get(),
            'billing' => $finance->dashboardBilling($customer->id),
            'activity' => AccountNotice::where('user_id', $customer->id)->latest('id')->limit(5)->get(),
        ]);
    }
    public function new_estimate_request()
    {
        return view('front.pages.new_estimate_request');
    }
    public function estimate_requests()
    {
        return view('front.pages.estimate_request');
    }
    public function estimate_request_detail($id = null)
    {
        return view('front.pages.estimate_request_detail', compact('id'));
    }
    public function projects()
    {
        return view('front.pages.projects');
    }
    public function project_detail($id = null)
    {
        return view('front.pages.project_detail', compact('id'));
    }
    public function notifications()
    {
        $completed = request()->user()->projects()->where('status', 'completed')->latest('updated_at')->paginate(20);
        return view('front.pages.notifications', ['completed' => $completed]);
    }
    public function profile()
    {
        return view('front.pages.profile');
    }
}
