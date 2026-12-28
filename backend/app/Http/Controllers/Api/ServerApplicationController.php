<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Application;
use App\Models\Deployment;
use App\Models\Server;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ServerApplicationController extends Controller
{
    private const PER_PAGE = 50;

    /**
     * Summary of the applications of one server, with the state of the
     * latest deployment. Never includes logs, scripts or history: the number
     * of queries does not depend on the number of applications.
     */
    public function index(Request $request, Server $server): JsonResponse
    {
        $validated = $request->validate([
            'tags' => 'sometimes|array|max:50',
            'tags.*' => 'integer',
        ]);

        $matching = Application::query()->where('server_id', $server->id);

        // An application must have all the selected tags
        foreach (array_unique($validated['tags'] ?? []) as $tagId) {
            $matching->whereHas('tags', fn (Builder $tags) => $tags->whereKey($tagId));
        }

        $byStatus = (clone $matching)->toBase()
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $page = $matching
            ->select(['id', 'server_id', 'name', 'type', 'domain', 'repository_url', 'branch', 'status'])
            ->with('tags:id,name,color')
            ->orderBy('id')
            ->paginate(self::PER_PAGE);

        $latest = $this->latestDeployments($page->pluck('id')->all());

        return response()->json([
            'data' => $page->map(fn (Application $application) => [
                ...$application->only(['id', 'server_id', 'name', 'type', 'domain', 'repository_url', 'branch', 'status']),
                'tags' => $application->tags->map->only(['id', 'name', 'color'])->values(),
                'last_deployment' => $latest->get($application->id)?->only(['id', 'status', 'created_at']),
            ]),
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'total' => $page->total(),
            'active' => (int) $byStatus->get('active', 0),
            'failed' => (int) $byStatus->get('failed', 0),
            'server_total' => $server->applications()->count(),
        ]);
    }

    private function latestDeployments(array $applicationIds)
    {
        $latestIds = Deployment::query()
            ->whereIn('application_id', $applicationIds)
            ->groupBy('application_id')
            ->selectRaw('max(id)');

        return Deployment::query()
            ->whereIn('id', $latestIds)
            ->get(['id', 'application_id', 'status', 'created_at'])
            ->keyBy('application_id');
    }
}
