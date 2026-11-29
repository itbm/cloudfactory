<?php

namespace App\Services;

use App\Enums\AgentAction;
use App\Enums\JobState;
use App\Models\AgentJob;
use App\Models\Database;
use App\Models\Website;
use App\Validation\InputRules;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The PostgreSQL extensions of a database (docs/databases.md). A user turns on the extensions
 * of the set postgresExtensions of schema/input-rules.json. The users of the websites are not
 * superusers, so the agent makes the extensions.
 *
 * Only the built-in engine PostgreSQL has extensions: not MariaDB, not Valkey and not the
 * engines of the database packs.
 *
 * The list of a database is the list that the agent made. A change starts the job
 * SetDatabaseExtensions, and the panel records the new list when the job succeeds. The job is
 * one transaction. When it fails, for example because a table uses an extension that the user
 * turned off, the database keeps its extensions, and the panel keeps its list.
 */
class DatabaseExtensions
{
    /** The engine with extensions. */
    public const ENGINE = 'postgresql';

    /**
     * The rules of the field "extensions" of a request.
     *
     * @return array<string, list<mixed>>
     */
    public static function rules(bool $present = false): array
    {
        return [
            'extensions' => [$present ? 'present' : 'sometimes', 'array', 'max:'.count(InputRules::POSTGRES_EXTENSIONS)],
            'extensions.*' => ['string', 'distinct', Rule::in(InputRules::POSTGRES_EXTENSIONS)],
        ];
    }

    /** @return array<string, string> */
    public static function messages(): array
    {
        return [
            'extensions.*.in' => 'Select extensions from the list: '.implode(', ', InputRules::POSTGRES_EXTENSIONS).'.',
            'extensions.*.distinct' => 'Select each extension one time.',
        ];
    }

    /**
     * The extensions of a request for a database of an engine, in alphabetical order.
     *
     * @param  list<string>  $extensions
     * @return list<string>
     *
     * @throws ValidationException
     */
    public static function forEngine(string $engine, array $extensions): array
    {
        if ($extensions !== [] && $engine !== self::ENGINE) {
            throw ValidationException::withMessages(['extensions' => DatabaseEngines::label($engine).' has no extensions. Only a PostgreSQL database can have extensions.']);
        }
        $extensions = array_values(array_unique($extensions));
        sort($extensions);

        return $extensions;
    }

    /**
     * Starts the job that gives the database the extensions. The agent removes only the
     * extensions that the user turned off: an extension that the website made itself stays.
     *
     * @param  list<string>  $extensions
     *
     * @throws ValidationException
     */
    public static function change(JobDispatcher $jobs, Website $website, Database $database, array $extensions): AgentJob
    {
        $extensions = self::forEngine($database->engine, $extensions);
        DatabaseServers::refuseMoving($database->databaseServer, 'database');
        // Each job has the full list. Two jobs at the same time could make a list that is
        // different from the list of the panel.
        abort_if(self::changing($database), 409, 'A change of the extensions of this database is in progress. Wait until it is complete.');

        return $jobs->dispatch($database->databaseServer->server, AgentAction::SetDatabaseExtensions, [
            'websiteId' => $website->id,
            'unixUser' => $website->unix_user,
            'engine' => $database->engine,
            'name' => $database->name,
            'extensions' => $extensions,
            'remove' => array_values(array_diff($database->extensions, $extensions)),
            'databaseServer' => $database->database_server_id,
            // The agent of a different server has no record of the website.
            'customer' => $website->customer_id,
            // The panel records the list when the job succeeds (applied).
            'databaseId' => $database->id,
        ], "Set the extensions of database {$database->name}", $website, ref: self::ref($database), databaseServer: $database->databaseServer);
    }

    /** True while a job changes the extensions of the database. */
    public static function changing(Database $database): bool
    {
        return AgentJob::where('ref', self::ref($database))->whereIn('state', [JobState::Queued->value, JobState::Running->value])->exists();
    }

    /** The job succeeded: the database has the extensions of the job. */
    public static function applied(array $payload): void
    {
        Database::find($payload['databaseId'] ?? '')?->update(['extensions' => self::forEngine(self::ENGINE, array_values(array_filter((array) ($payload['extensions'] ?? []), 'is_string')))]);
    }

    private static function ref(Database $database): string
    {
        return 'database-extensions:'.$database->id;
    }
}
