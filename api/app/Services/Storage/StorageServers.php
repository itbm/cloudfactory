<?php

namespace App\Services\Storage;

use App\Enums\ServerRole;
use App\Models\Server;
use App\Models\StorageInstance;
use Illuminate\Validation\ValidationException;

/**
 * The storage servers (docs/storage.md): the servers with the role "storage". Each one has one
 * public host name for the S3 API. The edge proxy of the server gets the TLS certificate of
 * the name, and sends each request to the storage instance of the customer that owns the
 * bucket.
 */
class StorageServers
{
    /** The optional feature of an agent that can operate storage instances. */
    public const FEATURE = 'storage';

    /** The storage block of a server in the API. Null until an administrator sets up storage. */
    public static function present(Server $s): ?array
    {
        if ($s->storage_hostname === null) {
            return null;
        }

        return [
            'hostname' => $s->storage_hostname,
            // "starting", "running" or "failed".
            'status' => $s->storage_status,
            'instances' => StorageInstance::where('server_id', $s->id)->count(),
        ];
    }

    /** True when the server can get a new storage instance. */
    public static function ready(Server $s): bool
    {
        return in_array(ServerRole::Storage->value, $s->roles ?? [], true)
            && $s->storage_hostname !== null && $s->storage_status === 'running'
            && $s->hasAgentFeature(self::FEATURE);
    }

    /** @throws ValidationException */
    public static function checkReady(Server $s, string $field): void
    {
        $message = match (true) {
            ! in_array(ServerRole::Storage->value, $s->roles ?? [], true) => "The server {$s->name} does not have the storage role.",
            ! $s->hasAgentFeature(self::FEATURE) => "The agent on the server {$s->name} did not report that it can operate storage instances. Update the agent of the server, then try again.",
            $s->storage_status !== 'running' => "Storage on the server {$s->name} is not ready. Set up storage on the server, or wait until the setup is complete.",
            default => null,
        };
        if ($message !== null) {
            throw ValidationException::withMessages([$field => $message]);
        }
    }

    /**
     * A server keeps the storage role while it has storage instances: the data of the
     * customers is on it.
     *
     * @param  list<string>|null  $roles  The new roles of the server, or null for no change.
     *
     * @throws ValidationException
     */
    public static function refuseRoleRemoval(Server $s, ?array $roles): void
    {
        if ($roles !== null && ! in_array(ServerRole::Storage->value, $roles, true) && StorageInstance::where('server_id', $s->id)->exists()) {
            throw ValidationException::withMessages(['roles' => 'This server has storage instances. Remove the storage instances before you remove the storage role.']);
        }
    }

    /** @throws ValidationException */
    public static function refuseRemoval(Server $s): void
    {
        $count = StorageInstance::where('server_id', $s->id)->count();
        if ($count > 0) {
            throw ValidationException::withMessages(['server' => "This server has {$count} ".($count === 1 ? 'storage instance' : 'storage instances').'. Remove the storage instances first.']);
        }
    }
}
