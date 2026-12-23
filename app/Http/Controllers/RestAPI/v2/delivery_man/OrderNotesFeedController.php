<?php

namespace App\Http\Controllers\RestAPI\v2\delivery_man;

use App\Http\Controllers\Controller;
use App\Services\OrderNotesFeedService;
use App\Utils\Helpers;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Notes of all orders in one list for every account of the delivery man app, each limited to the orders it works on.
 */
class OrderNotesFeedController extends Controller
{
    public function __construct(private readonly OrderNotesFeedService $orderNotesFeedService)
    {
    }

    public function getNotes(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'type' => ['nullable', Rule::in(OrderNotesFeedService::TYPES)],
            'search' => 'nullable|string|max:100',
            'limit' => 'nullable|integer|min:1|max:100',
            'offset' => 'nullable|integer|min:1',
        ]);
        if ($validator->fails()) {
            return response()->json(['errors' => Helpers::validationErrorProcessor($validator)], 403);
        }

        $feed = $this->orderNotesFeedService->getNotes(
            filters: $request->only(['type', 'search']),
            limit: (int)($request['limit'] ?? 20),
            page: (int)($request['offset'] ?? 1),
            viewer: $request['delivery_man'],
        );

        return response()->json([
            'total_size' => $feed['notes']->total(),
            'limit' => $feed['notes']->perPage(),
            'offset' => $feed['notes']->currentPage(),
            'type_counts' => $feed['type_counts'],
            'notes' => $feed['notes']->items(),
        ]);
    }
}
