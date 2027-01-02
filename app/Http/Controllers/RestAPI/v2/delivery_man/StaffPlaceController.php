<?php

namespace App\Http\Controllers\RestAPI\v2\delivery_man;

use App\Http\Controllers\Controller;
use App\Services\PlaceSearchService;
use App\Utils\Helpers;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class StaffPlaceController extends Controller
{
    public function __construct(private readonly PlaceSearchService $placeSearchService) {}

    public function search(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), ['search' => 'required|string|min:3|max:200']);
        if ($validator->fails()) {
            return response()->json(['errors' => Helpers::validationErrorProcessor($validator)], 403);
        }

        $places = $this->placeSearchService->search(text: $request['search']);

        return $places === null ? $this->searchFailedResponse() : response()->json(['places' => $places]);
    }

    public function getPoint(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), ['place_id' => 'required|string|max:400']);
        if ($validator->fails()) {
            return response()->json(['errors' => Helpers::validationErrorProcessor($validator)], 403);
        }

        $point = $this->placeSearchService->getPoint(placeId: $request['place_id']);

        return $point === null ? $this->searchFailedResponse() : response()->json($point);
    }

    private function searchFailedResponse(): JsonResponse
    {
        return response()->json(['errors' => [['code' => 'place', 'message' => translate('the_place_search_did_not_answer_try_again')]]], 403);
    }
}
