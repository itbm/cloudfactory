<?php

namespace Database\Seeders\Demo;

use App\Models\Pack;
use App\Services\Packs\PackManifest;

/**
 * Apps (docs/packs.md#the-app-contract-cf-app1). An app pack of Cloudfactory adds Joomla, with
 * a database. The release key signs it. The demo has no release key, so it signs the manifest
 * with a new key. web-1 and web-2 loaded it.
 */
class AppsSeeder extends AreaSeeder
{
    public function run(): void
    {
        $manifest = json_encode([
            'contract' => PackManifest::CONTRACT_3, 'kind' => PackManifest::KIND_APP, 'slug' => 'joomla', 'name' => 'Joomla', 'version' => '1.0.0',
            'publisher' => 'Cloudfactory', 'description' => 'Joomla, a content management system, with a MariaDB or PostgreSQL database. The panel installs Joomla and makes the first administrator.',
            'app' => [
                'contract' => 'cf-app/1', 'version' => '6.2.1',
                'runtimes' => [['runtime' => 'frankenphp', 'versions' => ['8.5', '8.4']], ['runtime' => 'apache-php-fpm', 'versions' => ['8.5', '8.4']]],
                'databases' => [['engine' => 'mariadb'], ['engine' => 'postgresql']], 'fields' => ['title', 'adminUser', 'adminEmail'],
                'minMemory' => '256', 'minDisk' => '1024', 'documentRoot' => 'public',
                'phpExtensions' => ['intl', 'gd', 'zip'],
                'archives' => [[
                    'url' => 'https://github.com/joomla/joomla-cms/releases/download/6.2.1/Joomla_6.2.1-Stable-Full_Package.tar.gz',
                    'sha256' => 'b8f0c920cfe5013a46f8b386720301290eb36f531d462d75bac99d75e4948d07',
                ]],
                'setup' => ['case "$CF_DB_ENGINE" in postgresql) t=pgsql ;; *) t=mysqli ;; esac; php installation/joomla.php install --site-name="$CF_APP_TITLE" --admin-user="$CF_ADMIN_USER" --admin-username="$CF_ADMIN_USER" --admin-password="$CF_ADMIN_PASSWORD" --admin-email="$CF_ADMIN_EMAIL" --db-type="$t" --db-host="$CF_DB_HOST:$CF_DB_PORT" --db-user="$CF_DB_USER" --db-pass="$CF_DB_PASSWORD" --db-name="$CF_DB_NAME" --db-prefix=jos_ --public-folder=/app/public'],
                'cron' => [['schedule' => '*/15 * * * *', 'command' => 'php cli/joomla.php scheduler:run']],
                'adminPath' => '/administrator/', 'healthContains' => 'Joomla',
            ],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";
        $release = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        openssl_sign($manifest, $signature, $release, OPENSSL_ALGO_SHA256);
        $spec = PackManifest::parse($manifest);
        Pack::create([
            'slug' => $spec['slug'], 'kind' => $spec['kind'], 'name' => $spec['name'], 'version' => $spec['version'], 'publisher' => $spec['publisher'],
            'description' => $spec['description'], 'manifest' => $manifest, 'signature' => base64_encode($signature),
            'public_key' => openssl_pkey_get_details($release)['key'], 'plugin_key_id' => null, 'signer' => Pack::RELEASE_KEY,
            'user_id' => $this->user('admin@example.com')->id,
        ]);
        foreach (['web-1', 'web-2'] as $name) {
            $server = $this->server($name);
            $server->update(['agent_packs' => [...($server->agent_packs ?? []), ['slug' => 'joomla', 'version' => '1.0.0']]]);
        }
    }
}
