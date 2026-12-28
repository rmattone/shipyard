<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\GitProviderException;
use App\Http\Controllers\Controller;
use App\Models\GitProvider;
use App\Rules\SshHostKey;
use App\Services\GitProviderService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

class GitProviderController extends Controller
{
    public function __construct(
        private GitProviderService $gitProviderService
    ) {}

    public function index(): JsonResponse
    {
        $providers = GitProvider::withCount('applications')->get();

        return response()->json($providers);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'type' => 'required|in:gitlab,github,bitbucket',
            'host' => 'nullable|string|max:255',
            'access_token' => 'nullable|string',
            'ssh_host_key' => ['nullable', 'string', 'max:4096', new SshHostKey],
            'private_key' => 'nullable|string',
            'username' => 'required_if:type,bitbucket|nullable|string|max:255',
            'is_default' => 'nullable|boolean',
        ]);

        // Validate that at least one auth method is provided
        if (empty($validated['access_token']) && empty($validated['private_key'])) {
            return response()->json([
                'message' => 'Either access_token or private_key must be provided.',
                'errors' => [
                    'access_token' => ['Either access_token or private_key is required.'],
                    'private_key' => ['Either access_token or private_key is required.'],
                ],
            ], 422);
        }

        $validated['is_default'] = $validated['is_default'] ?? false;

        $provider = GitProvider::create($validated);

        return response()->json($provider, 201);
    }

    public function show(GitProvider $gitProvider): JsonResponse
    {
        $gitProvider->load('applications');

        return response()->json($gitProvider);
    }

    public function update(Request $request, GitProvider $gitProvider): JsonResponse
    {
        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'type' => 'sometimes|required|in:gitlab,github,bitbucket',
            'host' => 'nullable|string|max:255',
            'access_token' => 'nullable|string',
            'ssh_host_key' => ['nullable', 'string', 'max:4096', new SshHostKey],
            'private_key' => 'nullable|string',
            'username' => 'nullable|string|max:255',
            'is_default' => 'nullable|boolean',
        ]);

        // Only update access_token if provided (avoid overwrite with empty value)
        if (empty($validated['access_token'])) {
            unset($validated['access_token']);
        }

        // Only update private_key if provided (avoid overwrite with empty value)
        if (empty($validated['private_key'])) {
            unset($validated['private_key']);
        }

        // Handle is_default being explicitly set to false
        if (! isset($validated['is_default'])) {
            unset($validated['is_default']);
        }

        // Stored credentials belong to the destination they were entered for.
        // When it changes, the ones that were not entered again are dropped, so
        // no later connection can send them to the new host. The API never
        // reveals them, and pointing the provider elsewhere must not either.
        $destination = $gitProvider->credentialDestination();
        $gitProvider->fill($validated);

        if ($gitProvider->credentialDestination() !== $destination) {
            if (! isset($validated['access_token']) && ! isset($validated['private_key'])) {
                $message = 'Enter the access token or the private key again when changing the provider type or host.';

                return response()->json([
                    'message' => $message,
                    'errors' => ['access_token' => [$message], 'private_key' => [$message]],
                ], 422);
            }

            $gitProvider->access_token = $validated['access_token'] ?? null;
            $gitProvider->private_key = $validated['private_key'] ?? null;
        }

        $gitProvider->save();

        return response()->json($gitProvider);
    }

    public function destroy(GitProvider $gitProvider): JsonResponse
    {
        if ($gitProvider->applications()->exists()) {
            return response()->json([
                'message' => 'Cannot delete provider with associated applications. Reassign applications first.',
            ], 422);
        }

        $gitProvider->delete();

        return response()->json(null, 204);
    }

    public function testConnection(GitProvider $gitProvider): JsonResponse
    {
        try {
            $result = $this->gitProviderService->testConnection($gitProvider);

            return response()->json($result);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $this->failureMessage($e, $gitProvider),
            ], 422);
        }
    }

    public function repositories(Request $request, GitProvider $gitProvider): JsonResponse
    {
        $search = $request->query('search', '');
        $page = (int) $request->query('page', 1);
        $perPage = (int) $request->query('per_page', 20);

        try {
            $result = $this->gitProviderService->listRepositories($gitProvider, $search, $page, $perPage);

            return response()->json($result);
        } catch (\Exception $e) {
            return response()->json([
                'error' => $this->failureMessage($e, $gitProvider),
            ], 422);
        }
    }

    public function branches(Request $request, GitProvider $gitProvider): JsonResponse
    {
        $request->validate([
            'repository' => 'required|string',
        ]);

        try {
            $result = $this->gitProviderService->listBranches($gitProvider, $request->query('repository'));

            return response()->json($result);
        } catch (\Exception $e) {
            return response()->json([
                'error' => $this->failureMessage($e, $gitProvider),
            ], 422);
        }
    }

    /**
     * Only messages written by ShipYard reach the client. Those of the HTTP
     * client, for example, contain the address that was contacted.
     */
    private function failureMessage(\Exception $e, GitProvider $gitProvider): string
    {
        if ($e instanceof ConnectionException) {
            return GitProviderException::unreachable($gitProvider)->getMessage();
        }

        // Exactly RuntimeException: its subclasses come from libraries
        if ($e instanceof GitProviderException || $e::class === RuntimeException::class) {
            return $e->getMessage();
        }

        report($e);

        return 'The request to the Git provider failed. Try again, and check the ShipYard log if it continues.';
    }
}
