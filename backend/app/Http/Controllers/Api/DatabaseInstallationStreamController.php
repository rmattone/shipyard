<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DatabaseInstallation;
use App\Support\QueryTokenAuth;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DatabaseInstallationStreamController extends Controller
{
    public function stream(Request $request, DatabaseInstallation $installation): StreamedResponse
    {
        // Authenticate via query param ticket (EventSource doesn't support headers)
        if (! QueryTokenAuth::resolveUser($request)) {
            return new StreamedResponse(function () {
                $this->sendEvent('error', ['message' => 'Unauthorized']);
            }, 401, ['Content-Type' => 'text/event-stream']);
        }

        // Route is outside auth:sanctum: the binding resolved unscoped,
        // so enforce organization membership explicitly (see
        // DeploymentStreamController for rationale).
        //
        // Null-safe: the server can be soft-deleted (trashed) while this
        // DatabaseInstallation row survives, since cascade deletion only
        // fires on force-delete and trashing only guards against a server
        // that still has applications, not a database-only one. ->server
        // then resolves null for the whole trash retention window, and
        // belongsToOrganization() is non-nullable, so passing null through
        // it would throw a TypeError (a 500) instead of the 403 every other
        // failure on this route produces.
        $ownerOrganizationId = $installation->server?->organization_id;
        if ($ownerOrganizationId === null || ! $request->user()->belongsToOrganization($ownerOrganizationId)) {
            return new StreamedResponse(function () {
                $this->sendEvent('error', ['message' => 'Unauthorized']);
            }, 403, ['Content-Type' => 'text/event-stream']);
        }

        $installationId = $installation->id;

        $sessionIsValid = QueryTokenAuth::sessionCheck($request);

        $response = new StreamedResponse(function () use ($installationId, $sessionIsValid) {
            // Set script execution time limit (10 minutes max)
            set_time_limit(600);

            $installation = DatabaseInstallation::find($installationId);
            if (! $installation) {
                $this->sendEvent('error', ['message' => 'Installation not found']);

                return;
            }

            $lastLogLength = strlen($installation->log ?? '');

            // Send initial connection event with current log state
            $this->sendEvent('connected', [
                'installation_id' => $installation->id,
                'status' => $installation->status,
                'log' => $installation->log,
            ]);

            // If installation is already complete, send completion and close
            if (in_array($installation->status, ['success', 'failed'])) {
                $this->sendEvent('complete', [
                    'status' => $installation->status,
                    'is_complete' => true,
                ]);

                return;
            }

            // Disable output buffering for the long-lived polling loop.
            // Deferred until after the early-complete return and guarded so
            // it stops at the first buffer that refuses to close: draining
            // unconditionally at the top destroys the buffer PHPUnit's
            // TestResponse::streamedContent() sets up to capture this output
            // (see BackupRunStreamController for the full rationale).
            while (ob_get_level() > 0 && @ob_end_clean()) {
                // keep draining
            }

            // Poll for updates every 500ms
            $startTime = time();
            $timeout = 300; // 5 minutes timeout
            $lastHeartbeat = time();

            while (true) {
                if (! $sessionIsValid()) {
                    $this->sendEvent('error', ['message' => 'Your session has ended.']);
                    break;
                }

                if (time() - $startTime > $timeout) {
                    $this->sendEvent('timeout', ['message' => 'Connection timed out']);
                    break;
                }

                if (connection_aborted()) {
                    break;
                }

                $installation = DatabaseInstallation::find($installationId);
                if (! $installation) {
                    $this->sendEvent('error', ['message' => 'Installation not found']);
                    break;
                }

                $currentLog = $installation->log ?? '';
                $currentLogLength = strlen($currentLog);

                if ($currentLogLength > $lastLogLength) {
                    $newContent = substr($currentLog, $lastLogLength);
                    $this->sendEvent('log', [
                        'chunk' => $newContent,
                        'timestamp' => now()->toIso8601String(),
                        'is_complete' => false,
                    ]);
                    $lastLogLength = $currentLogLength;
                }

                if (in_array($installation->status, ['success', 'failed'])) {
                    $this->sendEvent('complete', [
                        'status' => $installation->status,
                        'is_complete' => true,
                    ]);
                    break;
                }

                if (time() - $lastHeartbeat >= 15) {
                    $this->sendEvent('heartbeat', ['time' => time()]);
                    $lastHeartbeat = time();
                }

                usleep(500000);
            }
        });

        $response->headers->set('Content-Type', 'text/event-stream');
        $response->headers->set('Cache-Control', 'no-cache');
        $response->headers->set('Connection', 'keep-alive');
        $response->headers->set('X-Accel-Buffering', 'no');

        return $response;
    }

    private function sendEvent(string $event, array $data): void
    {
        echo "event: {$event}\n";
        echo 'data: '.json_encode($data)."\n\n";

        if (ob_get_level()) {
            ob_flush();
        }
        flush();
    }
}
