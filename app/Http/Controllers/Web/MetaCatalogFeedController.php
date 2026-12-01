<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Services\MetaCatalogFeedService;
use Illuminate\Http\Response;

class MetaCatalogFeedController extends Controller
{
    public function __construct(private readonly MetaCatalogFeedService $metaCatalogFeedService) {}

    public function index(): Response
    {
        return response($this->metaCatalogFeedService->getFeedCsv(), 200, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
