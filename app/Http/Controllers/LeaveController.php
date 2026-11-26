<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Models\Department;
use App\Models\Holiday;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Office;
use App\Services\LeaveService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/**
 * The company-wide leave register for Admin and HR, and the final step of the
 * approval chain: a request reaches here once its manager has passed it on, or
 * straight away when the employee has no manager.
 */
class LeaveController extends Controller
{
    public function __construct(
        protected LeaveService $leave,
    ) {}

    public function index(Request $request)
    {
        $companyId = $this->companyId();

        $requests = LeaveRequest::with(['employee.department', 'employee.manager', 'leaveType', 'approver', 'managerApprover'])
            ->where('company_id', $companyId)
            ->tap(fn ($q) => $this->branchScoped($q, 'employee.office_id'))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->status))
            ->when($request->filled('leave_type_id'), fn ($q) => $q->where('leave_type_id', $request->leave_type_id))
            ->when($request->filled('department_id'), fn ($q) => $q->whereHas('employee',
                fn ($e) => $e->where('department_id', $request->department_id)))
            ->when($request->filled('q'), fn ($q) => $q->whereHas('employee', fn ($e) => $e
                ->where(fn ($w) => $w
                    ->where('first_name', 'like', "%{$request->q}%")
                    ->orWhere('last_name', 'like', "%{$request->q}%")
                    ->orWhere('employee_code', 'like', "%{$request->q}%"))))
            // Date filters match anything *overlapping* the window rather than
            // starting inside it, so a long absence still shows up in a month
            // it merely runs through.
            ->when($request->filled('from') || $request->filled('to'), fn ($q) => $q->overlapping(
                $request->input('from', '0001-01-01'),
                $request->input('to', '9999-12-31'),
            ))
            ->latest('start_date')
            ->paginate($this->perPage('leave'))
            ->withQueryString();

        $today = $this->companyNow()->toDateString();

        // Split the pending pile by who owns it. "Awaiting HR" is the queue this
        // screen can actually clear; the rest is sitting with line managers.
        $awaitingHr = LeaveRequest::where('company_id', $companyId)->pending()
            ->where(fn ($q) => $q->whereNotNull('manager_approved_at')
                ->orWhereHas('employee', fn ($e) => $e->whereNull('manager_id')))
            ->count();

        $stats = [
            'pending'    => LeaveRequest::where('company_id', $companyId)->pending()->count(),
            'awaiting_hr' => $awaitingHr,
            'on_leave'   => LeaveRequest::where('company_id', $companyId)->approved()
                                ->overlapping($today, $today)->count(),
            'upcoming'   => LeaveRequest::where('company_id', $companyId)->approved()
                                ->where('start_date', '>', $today)->count(),
            'this_month' => LeaveRequest::where('company_id', $companyId)->approved()
                                ->overlapping($this->companyNow()->startOfMonth()->toDateString(),
                                              $this->companyNow()->endOfMonth()->toDateString())->count(),
        ];

        $types       = LeaveType::where('company_id', $companyId)->orderBy('name')->get();
        $departments = Department::where('company_id', $companyId)->orderBy('name')->get();

        return view('leave.index', compact('requests', 'stats', 'types', 'departments'));
    }

    /**
     * The month, and who is away in it (A6.7).
     *
     * A calendar rather than a list because the question it answers is spatial:
     * "can I approve this Thursday" is about who else is already off that day,
     * and a list sorted by employee cannot be read that way at all.
     *
     * Approved and pending are both drawn, in different weights. A manager
     * deciding on cover needs to see the request they are about to approve
     * alongside the ones already granted — showing only approved leave means
     * approving three people onto the same day one at a time.
     */
    public function calendar(Request $request)
    {
        $companyId = $this->companyId();

        $month = Carbon::parse($request->input('month', $this->companyNow()->format('Y-m')) . '-01')->startOfMonth();
        $start = $month->copy()->startOfMonth();
        $end   = $month->copy()->endOfMonth();

        $requests = LeaveRequest::with(['employee.department', 'leaveType'])
            ->where('company_id', $companyId)
            ->tap(fn ($q) => $this->branchScoped($q, 'employee.office_id'))
            ->whereIn('status', ['approved', 'pending'])
            ->overlapping($start->toDateString(), $end->toDateString())
            ->when($request->filled('department_id'), fn ($q) => $q->whereHas(
                'employee',
                fn ($e) => $e->where('department_id', $request->department_id),
            ))
            ->get();

        // Expanded to one entry per date up front, so the grid below is a lookup
        // rather than a scan of every request for every one of thirty-one days.
        $byDate = [];

        foreach ($requests as $leave) {
            $from = Carbon::parse(max($leave->start_date->toDateString(), $start->toDateString()));
            $to   = Carbon::parse(min($leave->end_date->toDateString(), $end->toDateString()));

            for ($day = $from->copy(); $day->lte($to); $day->addDay()) {
                $byDate[$day->toDateString()][] = $leave;
            }
        }

        $company  = Company::find($companyId);
        $weekend  = $this->leave->weekendDays($company);
        $holidays = Holiday::datesBetween($companyId, $start->toDateString(), $end->toDateString());

        return view('leave.calendar', [
            'month'       => $month,
            'byDate'      => $byDate,
            'weekend'     => $weekend,
            'holidays'    => $holidays,
            'departments' => Department::where('company_id', $companyId)->orderBy('name')->get(),
            'total'       => $requests->count(),
        ]);
    }

    /**
     * The file the employee attached to support the request (B4.1).
     *
     * Company-scoped like everything else on this controller, and behind
     * `manage-leave` at the route: whoever is deciding needs to open the sick
     * note, and nobody else in the building does. Streamed from the private
     * disk — these never sit under `public/`, for the same reason the document
     * vault does not.
     */
    public function attachment(LeaveRequest $leaveRequest)
    {
        $this->authoriseCompany($leaveRequest);

        abort_unless($leaveRequest->hasAttachment(), 404);

        return Storage::disk(LeaveRequest::ATTACHMENT_DISK)
            ->download($leaveRequest->attachment, $leaveRequest->attachmentDownloadName());
    }

    /**
     * Final approval. HR/Admin can grant a request still sitting with its
     * manager — they outrank the step — but the register flags that clearly so
     * it is a deliberate override rather than an accident.
     */
    public function approve(Request $request, LeaveRequest $leaveRequest)
    {
        $this->authoriseCompany($leaveRequest);

        $this->leave->approve($leaveRequest, auth()->id(), $request->input('decision_note'));

        return back()->with('success', sprintf(
            "%s's leave has been approved.",
            $leaveRequest->employee?->first_name ?? 'The',
        ));
    }

    public function reject(Request $request, LeaveRequest $leaveRequest)
    {
        $this->authoriseCompany($leaveRequest);

        $data = $request->validate(
            ['decision_note' => 'required|string|max:1000'],
            ['decision_note.required' => 'Please give a reason — the employee sees this.'],
        );

        $this->leave->reject($leaveRequest, auth()->id(), $data['decision_note']);

        return back()->with('success', 'Request rejected.');
    }

    protected function authoriseCompany(LeaveRequest $leaveRequest): void
    {
        abort_unless($leaveRequest->company_id === $this->companyId(), 403);
        $this->assertInBranch($leaveRequest->employee?->office_id);
    }
}
