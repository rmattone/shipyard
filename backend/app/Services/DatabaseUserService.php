<?php

namespace App\Services;

use App\Models\Database;
use App\Models\DatabaseUser;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use RuntimeException;

/**
 * Keeps the inventory and the accounts on the database server in step.
 *
 * The record is written before the server is changed and only settles after
 * the server answered, so an interruption leaves a `creating` or `removing`
 * record that the same request can finish later.
 *
 * A `creating` record is written only after checking that the account does
 * not exist, and is dropped when the server refuses to create it. An account
 * found next to a `creating` record is therefore ours; any other is not, and
 * is never changed or removed.
 */
class DatabaseUserService
{
    /** Longer than the SSH commands of one operation can take. */
    private const LOCK_SECONDS = 700;

    public function __construct(
        private DatabaseService $databaseService
    ) {}

    /**
     * @throws InvalidArgumentException when the request cannot be accepted
     * @throws RuntimeException when the server did not finish it
     */
    public function create(Database $database, string $username, #[\SensitiveParameter] string $password, string $host): DatabaseUser
    {
        return $this->exclusively($database, function () use ($database, $username, $password, $host) {
            $user = $database->users()->where('username', $username)->where('host', $host)->first();

            if ($user && $user->status !== DatabaseUser::STATUS_CREATING) {
                throw new InvalidArgumentException('A user with this username and host already exists.');
            }

            $existsRemotely = $this->existsRemotely($database, $username, $host);

            if ($user && $existsRemotely) {
                // The first attempt did create it, with the stored password.
                if (! hash_equals($user->password, $password)) {
                    throw new InvalidArgumentException('This user was already created with the password of the first attempt. Use that password, or delete the user and create it again.');
                }

                return $this->activate($user);
            }

            if ($existsRemotely) {
                throw new InvalidArgumentException('This user already exists on the database server and was not changed. Choose another username.');
            }

            if ($user) {
                $user->update(['password' => $password]);
            } else {
                try {
                    $user = $database->users()->create([
                        'username' => $username,
                        'password' => $password,
                        'host' => $host,
                        'status' => DatabaseUser::STATUS_CREATING,
                    ]);
                } catch (UniqueConstraintViolationException) {
                    throw new InvalidArgumentException('A user with this username and host already exists.');
                }
            }

            try {
                $this->databaseService->createUser($database, $username, $password, $host);
            } catch (RuntimeException $e) {
                if ($this->serverRefused($e)) {
                    $user->delete();
                }

                throw $e;
            }

            return $this->activate($user);
        });
    }

    /**
     * Dropping is idempotent on the server, so a `removing` record can
     * always be deleted again.
     *
     * @throws InvalidArgumentException|RuntimeException
     */
    public function delete(DatabaseUser $user): void
    {
        $this->exclusively($user->database, function () use ($user) {
            $previousStatus = $user->status;
            $user->update(['status' => DatabaseUser::STATUS_REMOVING]);

            try {
                $this->databaseService->dropUser($user->database, $user->username, $user->host);
            } catch (RuntimeException $e) {
                if ($this->serverRefused($e)) {
                    $user->update(['status' => $previousStatus]);
                }

                throw $e;
            }

            try {
                $user->delete();
            } catch (QueryException $e) {
                report($e);
                throw new RuntimeException('The user was removed from the database server but is still listed here. Delete it again to finish.');
            }
        });
    }

    private function activate(DatabaseUser $user): DatabaseUser
    {
        try {
            $user->update(['status' => DatabaseUser::STATUS_ACTIVE]);
        } catch (QueryException $e) {
            report($e);
            throw new RuntimeException('The user was created on the database server but could not be confirmed here. Repeat the request with the same password to finish.');
        }

        return $user;
    }

    private function existsRemotely(Database $database, string $username, string $host): bool
    {
        foreach ($this->databaseService->listRemoteUsers($database) as $remote) {
            // PostgreSQL roles have no host
            if ($remote['username'] === $username
                && (! $database->isMySQL() || strcasecmp($remote['host'], $host) === 0)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The drivers put the exit code of the command in the exception. Both
     * clients exit with 1 when the server answered with an error. Anything
     * else (timeout, killed client, psql's 2 for a lost connection) means the
     * change may have happened.
     */
    private function serverRefused(RuntimeException $e): bool
    {
        return $e->getCode() === 1;
    }

    /**
     * One change at a time per server: several inventories can point to the
     * same accounts.
     */
    private function exclusively(Database $database, \Closure $operation): mixed
    {
        try {
            return Cache::lock("database-users:{$database->server_id}", self::LOCK_SECONDS)->block(5, $operation);
        } catch (LockTimeoutException) {
            throw new InvalidArgumentException('Another change to the database users of this server is running. Try again in a moment.');
        }
    }
}
