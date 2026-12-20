<?php

namespace App\Http\Controllers\Api\Agent;

use App\Models\Customer;
use App\Models\CustomerFollowup;
use App\Models\CustomerStopRequest;
use App\Services\AgentTaskService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * "Aaj ka Kaam" - the agent's daily recovery / order follow-up / promise
 * list, and the answers they give on it. See AgentTaskService.
 */
class TaskController extends ApiController
{
    public function __construct(private AgentTaskService $tasks)
    {
    }

    // GET /tasks
    public function index()
    {
        return $this->success($this->tasks->build($this->agent()));
    }

    // POST /tasks/{customer}/respond
    public function respond(Request $request, Customer $customer)
    {
        // (int) casts: shared-host PDO returns ints as strings (CLAUDE.md).
        if ((int) $customer->created_by_agent_id !== (int) $this->agent()->id) {
            return $this->error('You do not have access to this customer.', 403);
        }

        $max = $this->tasks->settings()['max_postpone_days'];
        $today = now()->toDateString();

        $data = $request->validate([
            'kind' => ['required', Rule::in(CustomerFollowup::KINDS)],
            'outcome' => ['required', Rule::in(CustomerFollowup::OUTCOMES)],
            'follow_up_date' => [
                'required_if:outcome,promised', 'nullable', 'date_format:Y-m-d',
                'after_or_equal:' . $today, 'before_or_equal:' . now()->addDays($max)->toDateString(),
            ],
            'follow_up_time' => ['nullable', 'date_format:H:i'],
            'promised_amount' => ['nullable', 'numeric', 'min:0'],
            'reason' => ['nullable', 'string', 'max:50', 'required_if:outcome,refused'],
            'note' => ['nullable', 'string', 'max:500', 'required_if:outcome,other'],
        ], [
            'follow_up_date.before_or_equal' => "A promise can be at most {$max} days ahead.",
            'follow_up_date.after_or_equal' => 'The date cannot be in the past.',
        ]);

        if ($data['outcome'] === 'promised' && !empty($data['follow_up_time'])
            && $data['follow_up_date'] === $today && $data['follow_up_time'] <= now()->format('H:i')) {
            throw ValidationException::withMessages(['follow_up_time' => 'This time has already passed today.']);
        }

        $followup = $this->tasks->respond($this->agent(), $customer, $data);

        return $this->success([
            'id' => $followup->id,
            'summary' => $this->tasks->build($this->agent())['summary'],
        ], 'Saved', 201);
    }

    // POST /tasks/{customer}/stop-request
    // Asks admin to stop (deactivate) this customer. Nothing changes on the
    // customer until an admin approves it in Pending Approvals.
    public function stopRequest(Request $request, Customer $customer)
    {
        if ((int) $customer->created_by_agent_id !== (int) $this->agent()->id) {
            return $this->error('You do not have access to this customer.', 403);
        }

        $data = $request->validate([
            'reason' => ['required', Rule::in(array_keys(CustomerStopRequest::REASONS))],
            'note' => ['required', 'string', 'min:3', 'max:500'],
        ]);

        if (!$customer->is_active) {
            throw ValidationException::withMessages(['customer' => 'This customer is already stopped.']);
        }
        if (CustomerStopRequest::where('customer_id', $customer->id)->where('status', 'pending')->exists()) {
            throw ValidationException::withMessages(['customer' => 'A stop request for this customer is already waiting for admin.']);
        }

        $stop = $this->tasks->requestStop($this->agent(), $customer, $data['reason'], trim($data['note']));

        return $this->success([
            'id' => $stop->id,
            'status' => $stop->status,
            'summary' => $this->tasks->build($this->agent())['summary'],
        ], 'Sent to admin for approval', 201);
    }
}
