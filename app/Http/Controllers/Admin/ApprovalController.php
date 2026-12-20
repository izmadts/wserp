<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\CustomerStopRequest;
use App\Models\Sale;
use App\Models\SalePayment;
use App\Services\SaleService;
use App\Services\FcmService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Everything submitted by a sales agent (app or web portal) or a customer
 * through the mandi API lands here for review before it has any stock/ledger
 * effect - see Api\Agent\SaleController, Agent\SaleController, and
 * Api\Customer\OrderController, none of which can post directly any more.
 */
class ApprovalController extends Controller
{
    protected $saleService;
    protected $fcmService;

    public function __construct(SaleService $saleService, FcmService $fcmService)
    {
        $this->saleService = $saleService;
        $this->fcmService = $fcmService;
    }

    public function index()
    {
        $pendingSales = Sale::where('status', 'draft')
            ->with('customer', 'agent', 'createdBy', 'payments')
            ->orderByDesc('created_at')
            ->get();

        // Payments still tied to a draft sale are resolved together with
        // that sale's own Confirm/Reject action (see Admin\SaleController::
        // confirm/reject), so they're excluded here to avoid listing the
        // same pending item twice.
        $pendingPayments = SalePayment::where('status', 'pending')
            ->whereHas('sale', fn ($q) => $q->where('status', '!=', 'draft'))
            ->with('sale.customer', 'createdBy')
            ->orderByDesc('created_at')
            ->get();

        $stopRequests = CustomerStopRequest::where('status', 'pending')
            ->with('customer', 'agent')
            ->orderByDesc('created_at')
            ->get();
        $stopBalances = $stopRequests->isEmpty() ? collect() : Customer::ledgerStats();

        return view('admin.approvals.index', compact('pendingSales', 'pendingPayments', 'stopRequests', 'stopBalances'));
    }

    /**
     * Agent asked to stop a customer: mark it inactive. Its ledger, balance
     * and history are untouched, and money still owed stays on the agent's
     * recovery list. Reactivate any time from Customers > Edit.
     */
    public function approveStop(CustomerStopRequest $stopRequest)
    {
        $done = DB::transaction(function () use ($stopRequest) {
            $req = CustomerStopRequest::whereKey($stopRequest->id)->lockForUpdate()->first();
            if (!$req || $req->status !== 'pending') {
                return false;
            }
            $req->update(['status' => 'approved', 'reviewed_by' => Auth::id(), 'reviewed_at' => now()]);
            $req->customer?->update(['is_active' => false]);
            return true;
        });

        if (!$done) {
            return back()->with('error', 'This request was already decided.');
        }

        $stopRequest->refresh();
        if ($stopRequest->agent) {
            $this->fcmService->sendToUser(
                $stopRequest->agent,
                'Customer stop approved',
                "Admin approved stopping {$stopRequest->customer?->name}. It will no longer appear in your order list.",
                ['type' => 'task_stop_approved', 'customer_id' => $stopRequest->customer_id]
            );
        }

        return back()->with('success', "Customer {$stopRequest->customer?->name} stopped (marked inactive).");
    }

    public function rejectStop(Request $request, CustomerStopRequest $stopRequest)
    {
        $data = $request->validate(['review_note' => 'nullable|string|max:500']);

        $done = DB::transaction(function () use ($stopRequest, $data) {
            $req = CustomerStopRequest::whereKey($stopRequest->id)->lockForUpdate()->first();
            if (!$req || $req->status !== 'pending') {
                return false;
            }
            $req->update([
                'status' => 'rejected', 'reviewed_by' => Auth::id(), 'reviewed_at' => now(),
                'review_note' => $data['review_note'] ?? null,
            ]);
            return true;
        });

        if (!$done) {
            return back()->with('error', 'This request was already decided.');
        }

        $stopRequest->refresh();
        if ($stopRequest->agent) {
            $this->fcmService->sendToUser(
                $stopRequest->agent,
                'Customer stop rejected',
                "Admin did not approve stopping {$stopRequest->customer?->name}. Keep visiting this customer."
                    . ($stopRequest->review_note ? " Note: {$stopRequest->review_note}" : ''),
                ['type' => 'task_stop_rejected', 'customer_id' => $stopRequest->customer_id]
            );
        }

        return back()->with('success', 'Stop request rejected; the customer stays active.');
    }

    public function approvePayment(SalePayment $payment)
    {
        try {
            $this->saleService->approvePayment($payment, Auth::id());
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }

        $agent = $payment->sale?->agent;
        if ($agent) {
            $this->fcmService->sendToUser(
                $agent,
                'Payment Approved',
                "Your payment of Rs. " . number_format($payment->amount, 2) . " for sale #{$payment->sale->invoice_no} has been approved.",
                ['type' => 'payment_approved', 'sale_id' => $payment->sale_id]
            );
        }

        return back()->with('success', 'Payment approved and posted to the ledger.');
    }

    public function rejectPayment(SalePayment $payment)
    {
        try {
            $this->saleService->rejectPayment($payment, Auth::id());
        } catch (\Exception $e) {
            return back()->with('error', $e->getMessage());
        }

        $agent = $payment->sale?->agent;
        if ($agent) {
            $this->fcmService->sendToUser(
                $agent,
                'Payment Rejected',
                "Your payment of Rs. " . number_format($payment->amount, 2) . " for sale #{$payment->sale->invoice_no} has been rejected.",
                ['type' => 'payment_rejected', 'sale_id' => $payment->sale_id]
            );
        }

        return back()->with('success', 'Payment rejected.');
    }
}
