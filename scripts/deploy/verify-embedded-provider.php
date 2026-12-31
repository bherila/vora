<?php

// Streamed by the release controller. A rollback target cannot supply its own approvals.
// Linux can restore the selected release before migrations. cPanel publishes in place.
use Dotenv\Dotenv;
use Illuminate\Support\Env;

const PROVIDERS = [
    // Reviewed tag commit and Composer dist checksum from the attested source ZIP.
    '0.1.56' => ['03b15f0e6362c2ec90449b256e847a513ac295b0', 'ec1f1daea016101c906ad5600e096b30f185646c'],
    '0.1.57' => ['9afe04f3e496f9364a57c219f80986df12c07de2', '28d5bc1e6953b0ced580fc1f141ab6f314c67f8a'],
    '0.1.58' => ['15d33dbeb1c9c2ee2e5a9403997a6edb6ce9b28d', 'f10461364b2f1b5839731ae4015020688d4402d4'],
    '0.1.59' => ['230662e61a6645382d746754fe18864113fbea32', 'e7d85b4a1e24d5a17889e3a9c0b15c4aea97b86b'],
    '0.1.60' => ['bb771c07cb61e2f45f1169c0bb3c105307caaf18', '11c2f2895d48347cfcc46588ddfacfdecc020de0'],
    '0.1.61' => ['f44bce3b21d3bafabc70d2f1ffd8f080ae791be1', 'f0bcca6f6b37748e1eff3ebb0a0c36f82176691b'],
    '0.1.62' => ['43f7e0336bd6492748d8592f89950fb13985532b', '152b8db065c701ab3b4eae1427af2fa899365d7b'],
];

function providerRevision(string $file): string
{
    if (! is_file($file) || is_link($file)) {
        throw new RuntimeException;
    }
    $document = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
    $providers = array_filter($document['packages'] ?? [], static fn (array $p) => ($p['name'] ?? null) === 'bherila/auth-manager');
    if (count($providers) !== 1) {
        throw new RuntimeException;
    }
    $provider = reset($providers);
    $version = $provider['version'] ?? '';
    if (! isset(PROVIDERS[$version])) {
        throw new RuntimeException;
    }
    [$commit, $checksum] = PROVIDERS[$version];
    $dist = $provider['dist'] ?? [];
    if (($provider['source']['reference'] ?? null) !== $commit
        || ($dist['reference'] ?? null) !== $commit
        || ($dist['shasum'] ?? null) !== $checksum
        || ($dist['url'] ?? null) !== "https://github.com/bherila/auth-manager/releases/download/v{$version}/auth-manager-source-v{$version}.zip") {
        throw new RuntimeException;
    }

    return $commit;
}

function verifyProvider(string $root): void
{
    if (providerRevision($root.'/composer.lock') !== providerRevision($root.'/vendor/composer/installed.json')) {
        throw new RuntimeException;
    }
}

$stage = 'incoming';
try {
    [, $candidate, $selected, $host] = $argv;
    if ($host === 'cpanel') {
        // This host has no deployment mode variable. Follow the normal dotenv preflight.
        require $candidate.'/vendor/autoload.php';
        Dotenv::create(Env::getRepository(), $selected)->load();
        $auth = require $candidate.'/config/auth.php';
        if (($auth['sign_in'] ?? null) === 'provider') {
            exit(0);
        }
        if (($auth['sign_in'] ?? null) !== 'embedded') {
            throw new RuntimeException;
        }
    } elseif ($host !== 'linux') {
        throw new RuntimeException;
    }

    verifyProvider($candidate);
    if ($host === 'linux') {
        $stage = 'recovery';
        verifyProvider($selected);
    }
} catch (Throwable) {
    // Parser errors can include private environment values.
    file_put_contents('php://stderr', "Cannot verify sign-in compatibility of the {$stage} embedded provider. See docs/auth-modes.md.\n");
    exit(1);
}
