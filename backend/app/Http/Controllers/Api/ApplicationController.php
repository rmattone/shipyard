<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessDaemonRemoval;
use App\Jobs\ProcessDeployment;
use App\Jobs\ProcessScheduledTaskRemoval;
use App\Models\Application;
use App\Models\Deployment;
use App\Models\Organization;
use App\Models\Server;
use App\Rules\DomainName;
use App\Services\ApplicationImportService;
use App\Services\CertbotService;
use App\Services\DomainDnsService;
use App\Services\NginxService;
use App\Services\SSHService;
use App\Support\CurrentOrganization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class ApplicationController extends Controller
{
    public function __construct(
        private NginxService $nginxService,
        private CertbotService $certbotService
    ) {}

    public function index(): JsonResponse
    {
        $applications = Application::with(['server', 'gitProvider', 'domains', 'tags'])
            ->withCount('deployments')
            ->get();

        return response()->json($applications);
    }

    /**
     * Scan a server for existing projects and import them as applications.
     */
    public function import(Server $server, ApplicationImportService $importService): JsonResponse
    {
        try {
            $result = $importService->import($server);

            return response()->json($result);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Import failed: '.$e->getMessage(),
            ], 422);
        }
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            // exists: hits the query builder directly and bypasses global
            // scopes, so constrain to the current organization explicitly.
            'server_id' => [
                'required',
                Rule::exists('servers', 'id')->where('organization_id', CurrentOrganization::id()),
            ],
            'git_provider_id' => [
                'nullable',
                Rule::exists('git_providers', 'id')->where('organization_id', CurrentOrganization::id()),
            ],
            'name' => 'required|string|max:255',
            'type' => 'required|in:laravel,nodejs,static',
            'node_version' => ['nullable', 'string', 'max:50', 'regex:/^[A-Za-z0-9._-]+$/'],
            'port' => 'nullable|integer|min:1|max:65535',
            'php_version' => ['nullable', 'string', 'regex:/^\d+\.\d+$/'],
            'domain' => ['nullable', 'string', 'max:255', new DomainName],
            'repository_url' => 'required|string|max:255',
            'branch' => 'nullable|string|max:255',
            'deploy_path' => ['nullable', 'string', 'max:255', $this->deployPathRule()],
            'deploy_script' => 'nullable|string',
            'ssl_enabled' => 'nullable|boolean',
            'deployment_strategy' => 'nullable|in:in_place,atomic',
            'releases_to_keep' => 'nullable|integer|min:1|max:50',
            'shared_paths' => 'nullable|array',
            'shared_paths.*' => ['filled', 'string', $this->relativePathRule()],
            'writable_paths' => 'nullable|array',
            'writable_paths.*' => ['filled', 'string', $this->relativePathRule()],
        ]);

        $validated['branch'] = $validated['branch'] ?? 'main';

        // Resolve the effective deploy path (the model would otherwise
        // auto-generate it) so we can reject collisions before creating.
        $validated['deploy_path'] = $validated['deploy_path']
            ?? Application::generateDeployPath($validated['name'], Server::find($validated['server_id']));

        if ($this->deployPathTaken($validated['server_id'], $validated['deploy_path'])) {
            return response()->json([
                'message' => 'Another application on this server already uses this deploy path. Choose a different name or deploy path.',
            ], 422);
        }

        $application = Application::create($validated);

        // Create primary domain for the application (if domain provided)
        if (! empty($validated['domain'])) {
            $application->domains()->create([
                'domain' => $validated['domain'],
                'is_primary' => true,
                'ssl_enabled' => $validated['ssl_enabled'] ?? false,
            ]);

            // Generate and deploy nginx config
            try {
                $this->nginxService->deploy($application);
            } catch (\Exception $e) {
                // The application is registered either way; nginx_status
                // tells the client that the site still has to be published.
                report($e);
            }
        }

        $application->load(['server', 'gitProvider', 'domains']);

        return response()->json([
            'application' => $application,
            'webhook_url' => $application->getWebhookUrl(),
            'webhook_secret' => $application->webhook_secret,
        ], 201);
    }

    public function show(Application $application): JsonResponse
    {
        $application->load(['server', 'gitProvider', 'domains', 'tags', 'deployments' => function ($query) {
            $query->latest()->limit(10);
        }]);

        // Include deploy_script and webhook info in the response
        $response = $application->toArray();
        $response['deploy_script'] = $application->deploy_script;
        $response['webhook_url'] = $application->getWebhookUrl();

        // The secret can trigger deployments, so members do not receive it
        if (in_array(CurrentOrganization::role(), [Organization::ROLE_ADMIN, Organization::ROLE_OWNER], true)) {
            $response['webhook_secret'] = $application->webhook_secret;
        }

        return response()->json($response);
    }

    public function update(Request $request, Application $application): JsonResponse
    {
        $validated = $request->validate([
            'server_id' => [
                'sometimes',
                Rule::exists('servers', 'id')->where('organization_id', CurrentOrganization::id()),
            ],
            'git_provider_id' => [
                'nullable',
                Rule::exists('git_providers', 'id')->where('organization_id', CurrentOrganization::id()),
            ],
            'name' => 'sometimes|required|string|max:255',
            'type' => 'sometimes|required|in:laravel,nodejs,static',
            'node_version' => ['nullable', 'string', 'max:50', 'regex:/^[A-Za-z0-9._-]+$/'],
            'port' => 'nullable|integer|min:1|max:65535',
            'php_version' => ['nullable', 'string', 'regex:/^\d+\.\d+$/'],
            'domain' => ['sometimes', 'required', 'string', 'max:255', new DomainName],
            'repository_url' => 'sometimes|required|string|max:255',
            'branch' => 'nullable|string|max:255',
            'deploy_path' => ['sometimes', 'required', 'string', 'max:255', $this->deployPathRule()],
            'deploy_script' => 'nullable|string',
            'ssl_enabled' => 'nullable|boolean',
            'deployment_strategy' => 'nullable|in:in_place,atomic',
            'releases_to_keep' => 'nullable|integer|min:1|max:50',
            'shared_paths' => 'nullable|array',
            'shared_paths.*' => ['filled', 'string', $this->relativePathRule()],
            'writable_paths' => 'nullable|array',
            'writable_paths.*' => ['filled', 'string', $this->relativePathRule()],
        ]);

        $serverId = $validated['server_id'] ?? $application->server_id;
        if (isset($validated['deploy_path'])
            && $this->deployPathTaken($serverId, $validated['deploy_path'], $application->id)) {
            return response()->json([
                'message' => 'Another application on this server already uses this deploy path.',
            ], 422);
        }

        $oldDomain = $application->primaryDomain()?->domain ?? $application->domain;
        $application->update($validated);

        // Update the primary domain and nginx config when the domain changes.
        // NginxService reads from the domains table, so updating only the
        // legacy `domain` column would be a no-op on the served config.
        if (isset($validated['domain']) && $oldDomain !== $validated['domain']) {
            $primary = $application->primaryDomain();
            if ($primary) {
                // The managed DNS record belongs to the old name
                app(DomainDnsService::class)->releaseQuietly($primary);
                $primary->update(['domain' => $validated['domain']]);
            } else {
                $application->domains()->create([
                    'domain' => $validated['domain'],
                    'is_primary' => true,
                    'ssl_enabled' => $application->ssl_enabled,
                ]);
            }

            try {
                // Redeploy (config files are named per app id); pass the old
                // domain so a config deployed under the previous domain-based
                // naming gets cleaned up.
                $this->nginxService->deploy($application->load('domains'), [$oldDomain]);
            } catch (\Exception $e) {
                // Saved here, but not served yet: see nginx_status
                report($e);
            }
        }

        $application->load(['gitProvider', 'domains']);

        return response()->json($application);
    }

    public function destroy(Request $request, Application $application): JsonResponse
    {
        $deleteFiles = $request->boolean('delete_files', false);

        // The record is what lets someone repeat the cleanup, so it stays
        // until the server confirms it. Every step can run again safely.
        // `force` is the way out for a server that no longer exists.
        try {
            if (! $this->nginxService->remove($application)) {
                throw new \RuntimeException('Nginx could not be reloaded, so the site may still be served.');
            }

            if ($deleteFiles) {
                $this->deleteServerFiles($application);
            }
        } catch (\Exception $e) {
            Log::warning('Application cleanup on the server failed', [
                'application_id' => $application->id,
                'server_id' => $application->server_id,
                'forced' => $request->boolean('force'),
                'error' => $e->getMessage(),
            ]);

            if (! $request->boolean('force')) {
                return response()->json([
                    'message' => 'The application was not deleted because the cleanup on the server failed. You can try again. '.$e->getMessage(),
                    'cleanup_failed' => true,
                ], 502);
            }
        }

        // Schedule removal of linked cron entries; the task rows outlive the
        // app (FK nulls on delete) so the jobs can still clean the crontab.
        foreach ($application->scheduledTasks()->where('status', '!=', 'removing')->get() as $task) {
            $task->markAsRemoving();
            ProcessScheduledTaskRemoval::dispatch($task);
        }

        // DNS records ShipYard created for the app's domains (best effort)
        $dnsService = app(DomainDnsService::class);
        foreach ($application->domains()->whereNotNull('dns_record_id')->get() as $domain) {
            $dnsService->releaseQuietly($domain);
        }

        // Same for linked daemons: stop the units before they run a dead path.
        foreach ($application->daemons()->where('status', '!=', 'removing')->get() as $daemon) {
            $daemon->markAsRemoving();
            ProcessDaemonRemoval::dispatch($daemon);
        }

        $application->delete();

        return response()->json(null, 204);
    }

    /**
     * Delete application files from the server.
     */
    private function deleteServerFiles(Application $application): void
    {
        $sshService = app(SSHService::class);
        $sshService->connect($application->server);

        $deployPath = $application->deploy_path;

        // Stop PM2 process for Node.js apps
        if ($application->type === 'nodejs' && ($processName = $this->pm2ProcessName($application)) !== null) {
            $sshService->execute($application->buildPm2DeleteCommand($processName));
        }

        // Remove the deployment directory, but only if it is a safe,
        // sufficiently deep path (never bare prefixes like /home/ or /var/www).
        if (! $this->isSafeDeployPath($deployPath)) {
            $sshService->disconnect();
            throw new \RuntimeException('The deploy path is not safe to delete automatically. Remove the files by hand and delete the application without deleting files.');
        }

        $result = $sshService->execute('rm -rf '.escapeshellarg($deployPath));
        $sshService->disconnect();

        if (! $result['success']) {
            throw new \RuntimeException('The application files could not be removed: '.trim($result['output']));
        }
    }

    /**
     * The name the deploy scripts start the process under. A slug holds only
     * letters, digits and dashes and never starts with a dash, so it cannot be
     * read as an option. PM2 gives "all" and plain numbers (process ids) a
     * special meaning that would hit other applications, so those are refused.
     */
    private function pm2ProcessName(Application $application): ?string
    {
        $name = Str::slug($application->name);

        return $name === '' || $name === 'all' || ctype_digit($name) ? null : $name;
    }

    /**
     * A deploy path validation rule: absolute, at least three levels deep,
     * no traversal. Prevents both collisions and dangerous deletions such as
     * rm -rf /home/.
     */
    private function deployPathRule(): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail) {
            if (! is_string($value) || ! $this->isSafeDeployPath($value)) {
                $fail('The deploy path must be an absolute path at least three levels deep (for example /var/www/shipyard/app) and must not contain "..".');
            }
        };
    }

    /**
     * shared_paths/writable_paths entries are joined onto the release path
     * and fed to rm -rf/chmod during deploys, so they must stay relative and
     * traversal-free (see AtomicDeploymentService::assertSafeRelativePath).
     */
    private function relativePathRule(): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail) {
            if (! is_string($value) || ! preg_match('#^(?!/)(?!.*\.\.)[\w./-]+$#', $value)) {
                $fail('Each path must be relative (like "storage" or ".env") and must not contain "..".');
            }
        };
    }

    private function isSafeDeployPath(?string $path): bool
    {
        if (empty($path) || str_contains($path, '..')) {
            return false;
        }

        // At least three path segments, e.g. /var/www/app or /home/user/app
        return (bool) preg_match('#^(/[A-Za-z0-9._-]+){3,}$#', $path);
    }

    private function deployPathTaken(int $serverId, string $deployPath, ?int $exceptId = null): bool
    {
        return Application::where('server_id', $serverId)
            ->where('deploy_path', $deployPath)
            ->when($exceptId, fn ($q) => $q->where('id', '!=', $exceptId))
            ->exists();
    }

    public function deploy(Request $request, Application $application): JsonResponse
    {
        abort_if($application->server->isLocal(), 422,
            'Local server execution is disabled. Configure an SSH server instead.');

        $request->validate([
            'commit_hash' => 'nullable|string|max:40',
        ]);

        return $application->lockForDeployment(function () use ($request, $application) {
            if ($application->hasDeploymentInProgress()) {
                return response()->json([
                    'message' => 'A deployment is already pending or running for this application.',
                ], 409);
            }

            // For atomic deployments, generate release_id and release_path
            $releaseId = null;
            $releasePath = null;
            if ($application->usesAtomicDeployments()) {
                $releaseId = Deployment::generateReleaseId();
                $releasePath = "{$application->getReleasesPath()}/{$releaseId}";
            }

            // Create deployment record immediately so we can return its ID
            $deployment = Deployment::create([
                'application_id' => $application->id,
                'commit_hash' => $request->input('commit_hash'),
                'commit_message' => $request->input('commit_message'),
                'status' => 'pending',
                'type' => 'deploy',
                'release_id' => $releaseId,
                'release_path' => $releasePath,
            ]);

            ProcessDeployment::dispatch($deployment)->afterCommit();

            return response()->json([
                'message' => 'Deployment queued successfully',
                'deployment_id' => $deployment->id,
            ]);
        });
    }

    public function setupSsl(Request $request, Application $application): JsonResponse
    {
        $request->validate([
            'email' => 'required|email',
        ]);

        try {
            $result = $this->certbotService->obtainCertificate(
                $application,
                $request->input('email')
            );

            // Proxied Cloudflare records waited for the certificate
            $dnsService = app(DomainDnsService::class);
            foreach ($application->domains()->where('dns_status', DomainDnsService::STATUS_PENDING_PROXY)->get() as $domain) {
                $dnsService->activatePendingProxy($domain);
            }

            return response()->json($result);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 422);
        }
    }

    public function getDeployScript(Application $application): JsonResponse
    {
        return response()->json([
            'deploy_script' => $application->deploy_script ?? Application::getDefaultDeployScript($application->type),
        ]);
    }

    public function updateDeployScript(Request $request, Application $application): JsonResponse
    {
        $validated = $request->validate([
            'deploy_script' => 'required|string',
        ]);

        $application->update(['deploy_script' => $validated['deploy_script']]);

        return response()->json([
            'message' => 'Deploy script updated successfully',
            'deploy_script' => $application->deploy_script,
        ]);
    }

    public function getDefaultScript(Request $request): JsonResponse
    {
        $request->validate([
            'type' => 'required|in:laravel,nodejs,static',
            'deployment_strategy' => 'nullable|in:in_place,atomic',
        ]);

        return response()->json([
            'deploy_script' => Application::getDefaultDeployScript(
                $request->input('type'),
                $request->input('deployment_strategy', 'atomic')
            ),
        ]);
    }

    public function generateDeployPath(Request $request): JsonResponse
    {
        $request->validate([
            'name' => 'required|string|max:255',
            'server_id' => 'nullable|integer',
        ]);

        // Server::find is organization scoped; a foreign org id resolves to
        // null and falls back to the legacy base.
        $server = $request->filled('server_id') ? Server::find($request->input('server_id')) : null;

        return response()->json([
            'deploy_path' => Application::generateDeployPath($request->input('name'), $server),
        ]);
    }

    public function syncTags(Request $request, Application $application): JsonResponse
    {
        $validated = $request->validate([
            'tag_ids' => 'present|array',
            'tag_ids.*' => [
                'integer',
                Rule::exists('tags', 'id')->where('server_id', $application->server_id),
            ],
        ]);

        // Verify all tags belong to the same server as the application
        $tagIds = $validated['tag_ids'];
        if (! empty($tagIds)) {
            $validTagCount = $application->server->tags()
                ->whereIn('id', $tagIds)
                ->count();

            if ($validTagCount !== count($tagIds)) {
                return response()->json([
                    'message' => 'One or more tags do not belong to this server.',
                    'errors' => ['tag_ids' => ['All tags must belong to the same server as the application.']],
                ], 422);
            }
        }

        $application->tags()->sync($tagIds);
        $application->load('tags');

        return response()->json($application->tags);
    }
}
