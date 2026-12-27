<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\QueryTokenAuth;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class StreamTicketController extends Controller
{
    /**
     * Issue a single-use ticket for one SSE stream. Whether the resource
     * exists or is visible to the user is not checked here: the stream
     * controllers do that, and answering here would leak existence.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'stream' => ['required', 'string', Rule::in(QueryTokenAuth::STREAMS)],
            'id' => 'required|integer|min:1',
        ]);

        return response()->json([
            'ticket' => QueryTokenAuth::issueTicket($request->user(), $validated['stream'], (int) $validated['id']),
        ], 201);
    }
}
