<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\AdvertiserBidsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdvertiserBidsController extends Controller
{
    public function __construct(private AdvertiserBidsService $bids) {}

    /** GET /v1/advertiser/bids?status=won|lost|pending|failed&page= */
    public function index(Request $request): JsonResponse
    {
        $r = $this->bids->paginate($request->user(), $request->query('status'), max(1, (int) $request->query('page', 1)), 20);
        $p = $r['page'];

        return response()->json([
            'success' => true,
            'message' => 'Bids fetched successfully',
            'data'    => $p->items(),
            'meta'    => [
                'current_page' => $p->currentPage(), 'per_page' => $p->perPage(), 'total' => $p->total(), 'last_page' => $p->lastPage(),
                'counts' => $r['counts'], 'totals' => $r['totals'], 'fee_percent' => $r['fee_percent'],
            ],
        ]);
    }

    /** GET /v1/advertiser/bid-fee: the processing fee added to every bid (shown before paying). */
    public function fee(\App\Services\BidRefundService $refunds): JsonResponse
    {
        return response()->json(['success' => true, 'message' => 'Bid fee fetched successfully', 'data' => ['percent' => $refunds->feePercent()]]);
    }
}
