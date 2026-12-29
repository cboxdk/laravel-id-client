<?php

declare(strict_types=1);

namespace Cbox\Id\Client\Console;

use Cbox\Id\Client\Authz\ManifestPublisher;
use Illuminate\Console\Command;
use Throwable;

/**
 * Push this app's declared roles/permissions (config `cbox-id-client.authz`) to
 * Cbox ID. Run it on deploy so the console always reflects the app's current
 * catalog. Idempotent — an unchanged manifest is a server-side no-op.
 */
class PublishManifestCommand extends Command
{
    protected $signature = 'cbox-id:publish-manifest {--allow-empty : Explicitly retire all previously declared definitions}';

    protected $description = "Publish this app's roles & permissions manifest to Cbox ID.";

    public function handle(ManifestPublisher $publisher): int
    {
        try {
            $manifest = $publisher->manifest();
            if ($manifest['roles'] === [] && $manifest['permissions'] === [] && ! $this->option('allow-empty')) {
                $this->error('No authorization definitions configured. Use --allow-empty only to retire all definitions intentionally.');

                return self::FAILURE;
            }
            $result = $publisher->publish();
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            // The most common cause is the app's client lacking the manifest scope —
            // point at the fix rather than leaving a bare HTTP error.
            if (str_contains($e->getMessage(), '403') || stripos($e->getMessage(), 'forbidden') !== false) {
                $this->line('The app client likely lacks the <options=bold>apps.manifest</> scope — grant it on the Cbox ID instance, then retry.');
            }

            return self::FAILURE;
        }

        if (($result['unchanged'] ?? false) === true) {
            $this->info('Manifest already up to date.');

            return self::SUCCESS;
        }

        $roles = is_int($result['roles_declared'] ?? null) ? $result['roles_declared'] : 0;
        $permissions = is_int($result['permissions_declared'] ?? null) ? $result['permissions_declared'] : 0;
        $this->info(sprintf('Manifest published — %d role(s), %d permission(s).', $roles, $permissions));

        if (($resource = $publisher->resource()) !== null) {
            $this->info(sprintf('API %s — %d scope(s).', $resource['identifier'], count($resource['scopes'])));
        }

        return self::SUCCESS;
    }
}
