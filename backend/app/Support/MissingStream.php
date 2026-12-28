<?php

namespace App\Support;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Answer for a stream whose record does not exist, registered as
 * ->missing() in routes/api.php. Route model binding fails before the
 * controller checks the ticket, so a plain 404 would tell anyone which ids
 * exist. This gives the same refusals as the controllers: 401 without a
 * valid ticket, 403 for somebody who may not see the record.
 */
final class MissingStream
{
    public static function refuse(Request $request): StreamedResponse
    {
        $status = QueryTokenAuth::resolveUser($request) ? 403 : 401;

        return new StreamedResponse(function () {
            echo "event: error\n";
            echo 'data: '.json_encode(['message' => 'Unauthorized'])."\n\n";
        }, $status, ['Content-Type' => 'text/event-stream']);
    }
}
