<?php

namespace App\Console\Commands;

use BWH\Auth\OAuth\Server\OAuthResourceIndicator;
use BWH\AuthManager\Services\ApiAuthorization\ApiCatalog;
use Illuminate\Console\Command;

final class UploadAgentCatalog extends Command
{
    protected $signature = 'upload-agent:catalog {--application=vora : Registered application key}';

    protected $description = 'Print the upload MCP catalog for review by the identity provider operator';

    public function handle(): int
    {
        $application = $this->option('application');
        $scopes = config('bherila-auth.oauth_server.scopes');
        $api = [
            'application' => $application, 'name' => 'Vora uploads', 'enabled' => true,
            'default_resource' => 'mcp',
            'resources' => ['mcp' => [
                'identifier' => OAuthResourceIndicator::resource(), 'scopes' => $scopes, 'requires' => $scopes,
            ]],
            'scopes' => ['mcp:use' => [
                'description' => 'Read upload metadata including private paths and destinations. Propose changes for browser review.',
                'connection' => true,
            ]],
            'policy' => ['user_access' => 'granted', 'dynamic_registration' => true, 'first_party_consent_skip' => false],
        ];
        $api['fragment'] = ['sha256' => hash('sha256', json_encode($api, JSON_THROW_ON_ERROR))];
        $json = json_encode([
            'catalog_version' => 1,
            'source' => ['kind' => 'application', 'deployed_with' => [$application]],
            'apis' => ['vora-uploads' => $api],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        if (ApiCatalog::load(OAuthResourceIndicator::issuer(), null, $json)['errors']) {
            $this->error('Check the registered application key and the public HTTPS URLs for Vora and its identity provider.');

            return self::FAILURE;
        }
        $this->line($json);

        return self::SUCCESS;
    }
}
