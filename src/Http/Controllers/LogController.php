<?php

declare(strict_types=1);

namespace Jurager\Microservice\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Jurager\Microservice\Logs\LogQuery;
use Jurager\Microservice\Logs\LogStore;

class LogController extends Controller
{
    public function __invoke(Request $request, LogStore $store): JsonResponse
    {
        return response()->json($store->read(LogQuery::fromArray($request->query())));
    }
}
