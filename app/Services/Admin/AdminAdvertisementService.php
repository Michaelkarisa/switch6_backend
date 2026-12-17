<?php

namespace App\Services\Admin;

use App\Models\Payment;
use App\Models\Advertisement;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\BidRefundService;
use App\Services\PaymentPurposeService;
use App\Services\PaymentService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AdminAdvertisementService
{
    public function __construct(
        private AuditLogService $audit,
        private PaymentService $payments,
        private PaymentPurposeService $purposes,
        private BidRefundService $refunds,
    ) {}

    public function paginate(Request $request): LengthAwarePaginator
    {
        $showDeleted = filter_var($request->query('deleted'), FILTER_VALIDATE_BOOLEAN);

        $page = Advertisement::query()
            ->when($showDeleted, fn ($q) => $q->onlyTrashed())
            ->when($request->query('status'),    fn ($q, $v) => $q->where('status', $v))
            ->when($request->query('file_type'), fn ($q, $v) => $q->where('file_type', $v))
            ->latest()
            ->paginate((int) $request->query('per_page', 20));

        // Times each ad on this page has played, from stream events.
        $plays = app(\App\Services\AdPlayService::class)->plays($page->getCollection()->pluck('id'))->groupBy('ad_id')->map->count();
        $page->getCollection()->each(fn ($ad) => $ad->setAttribute('plays_count', (int) ($plays[$ad->id] ?? 0)));

        return $page;
    }

    public function update(Advertisement $ad, array $data, ?Request $request = null): Advertisement
    {
        $ad->update($data);

        $this->audit->log('admin_ad_updated', 'advertisements', 'Admin updated advertisement',
            ['ad_id' => $ad->id], $ad, $request);

        return $ad->fresh();
    }

    public function setStatus(Advertisement $ad, string $status, ?Request $request = null): Advertisement
    {
        $ad->update(['status' => $status]);

        $this->audit->log('admin_ad_status_changed', 'advertisements', 'Admin changed ad status',
            ['ad_id' => $ad->id, 'status' => $status], $ad, $request);

        return $ad->fresh();
    }

    public function delete(Advertisement $ad, ?Request $request = null): void
    {
        $id = $ad->id;
        $ad->delete(); // soft delete

        $this->audit->log('admin_ad_deleted', 'advertisements', 'Admin soft-deleted advertisement',
            ['ad_id' => $id], null, $request);
    }

    public function restore(Advertisement $ad, ?Request $request = null): Advertisement
    {
        $ad->restore();

        $this->audit->log('admin_ad_restored', 'advertisements', 'Admin restored advertisement',
            ['ad_id' => $ad->id], $ad, $request);

        return $ad->fresh();
    }

    public function forceDelete(Advertisement $ad, ?Request $request = null): void
    {
        $id = $ad->id;
        $ad->forceDelete();

        $this->audit->log('admin_ad_force_deleted', 'advertisements', 'Admin permanently deleted advertisement',
            ['ad_id' => $id], null, $request);
    }

    public function analytics(Advertisement $ad): array
    {
        $svc   = app(\App\Services\AdPlayService::class);
        $plays = $svc->plays([$ad->id]);

        return [
            'advertisement_id'     => $ad->id,
            'title'                => $ad->title,
            'plays'                => $plays->count(),
            'matches'              => $plays->pluck('match_id')->filter()->unique()->count(),
            'by_period'            => $plays->whereNotNull('period')->groupBy('period')->map->count(),
            // Audience while the ad played, kept per platform (never added together).
            'audience_by_platform' => (object) $svc->audienceByPlatform($plays),
        ];
    }

    /**
     * Every payment, newest first, each with who paid and what it was for (`purpose`).
     * Filters: status, type (subscription|advertisement), user_id, from, to, and `search`, which matches the
     * payment id (full or the first characters), M-Pesa receipt, provider reference, phone, or the payer's name / email.
     */
    public function paginatePayments(Request $request): LengthAwarePaginator
    {
        $idColumn = DB::getDriverName() === 'pgsql' ? 'CAST(id AS TEXT)' : 'id';

        $page = Payment::with('user:id,name,email')
            ->when($request->query('status'),  fn ($q, $v) => $q->where('status', $v))
            ->when($request->query('type'),    fn ($q, $v) => $q->where('type', $v))
            ->when($request->query('user_id'), fn ($q, $v) => $q->where('user_id', $v))
            ->when($request->query('from'),    fn ($q, $v) => $q->whereDate('created_at', '>=', $v))
            ->when($request->query('to'),      fn ($q, $v) => $q->whereDate('created_at', '<=', $v))
            ->when(trim((string) $request->query('search')), function ($q, $term) use ($idColumn) {
                $like = '%' . addcslashes($term, '%_\\') . '%';
                $q->where(fn ($w) => $w
                    ->whereRaw("{$idColumn} LIKE ?", [addcslashes($term, '%_\\') . '%'])
                    ->orWhere('transaction_code', 'like', $like)
                    ->orWhere('reference', 'like', $like)
                    ->orWhere('phone', 'like', $like)
                    ->orWhereHas('user', fn ($u) => $u->where('name', 'like', $like)->orWhere('email', 'like', $like)));
            })
            ->latest()
            ->paginate(min((int) $request->query('per_page', 20), 100));

        $purposes = $this->purposes->forPayments($page->items());

        foreach ($page->items() as $payment) {
            $payment->setAttribute('purpose', $purposes[$payment->id] ?? null);
            // `notes` holds the provider's failure reason when a payment fails.
            $payment->setAttribute('failure_reason', $payment->status === 'failed' ? $payment->notes : null);
        }

        return $page;
    }

    public function confirmPayment(Payment $payment, string $transactionCode, ?Request $request = null): Payment
    {
        if ($payment->status === 'completed') {
            abort(response()->json([
                'success' => false,
                'message' => 'Payment is already completed.',
                'data'    => null,
            ], 409));
        }

        if ($payment->status === 'refunded') {
            abort(response()->json([
                'success' => false,
                'message' => 'Payment was refunded and cannot be confirmed.',
                'data'    => null,
            ], 409));
        }

        $code = trim($transactionCode);
        if (Payment::where('transaction_code', $code)->where('id', '!=', $payment->id)->exists()) {
            abort(response()->json([
                'success' => false,
                'message' => 'That M-Pesa reference is already recorded against another payment.',
                'data'    => null,
            ], 409));
        }

        // Goes through PaymentService so whatever the payment was for (ad, slot bids, plan) is switched on too —
        // markPaid() alone would leave the customer paid but their ad still inactive.
        $payment = $this->payments->confirm($payment, $code);

        // `notes` still holds the old failure reason; replace it with who verified this.
        $verifier = $request?->user();
        $payment->update(['notes' => 'Verified by admin' . ($verifier ? " ({$verifier->name})" : '')]);

        $this->audit->log('admin_payment_confirmed', 'payments', 'Admin confirmed payment',
            ['payment_id' => $payment->id, 'transaction_code' => $code],
            $payment, $request);

        return $payment->fresh()->load('user:id,name,email');
    }

    /**
     * Refund a payment. Bids come back at 95% (5% is the non-refundable bid cost); other ad payments in
     * full; nothing at all for an advertiser suspended for a violation.
     *
     * @return array{payment: Payment, refunded: int, fee_kept: int}
     */
    public function refundPayment(Payment $payment, User $admin): array
    {
        $result = $this->refunds->refundPayment($payment, $admin);

        return ['payment' => $payment->fresh()] + $result;
    }

    public function revenueBreakdown(): array
    {
        $base = Payment::where('status', 'completed');

        return [
            'total'      => (clone $base)->sum('amount'),
            'today'      => (clone $base)->whereDate('paid_at', today())->sum('amount'),
            'this_month' => (clone $base)->whereMonth('paid_at', now()->month)->sum('amount'),
            'month'      => (clone $base)->whereMonth('paid_at', now()->month)->sum('amount'), // key the admin UI reads
            'currency'   => 'KES',
            'by_method'      => (clone $base)
                ->selectRaw('payment_method, SUM(amount) as total, COUNT(*) as count')
                ->groupBy('payment_method')->get(),
            'pending_total'  => Payment::where('status', 'pending')->sum('amount'),
            'pending_count'  => Payment::where('status', 'pending')->count(),
        ];
    }
}
