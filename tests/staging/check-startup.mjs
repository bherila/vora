import assert from 'node:assert/strict';

// The stack serves the app over HTTPS (docker/local/Caddyfile); Node trusts its
// local CA through NODE_EXTRA_CA_CERTS.
const base = new URL(process.env.STAGING_APP_URL ?? 'https://127.0.0.1:18080');
assert(base.protocol === 'https:' && ['127.0.0.1', 'localhost', '[::1]'].includes(base.hostname), 'Startup checks require the loopback staging application.');

/** Fetches a page and checks that each module script it references is a built, correctly typed asset. */
async function checkPage(path, { finalPath, mount, assets }) {
  const response = await fetch(new URL(path, base), { signal: AbortSignal.timeout(10_000) });
  assert(response.ok, `${path} must respond successfully.`);
  const landed = new URL(response.url);
  assert(landed.origin === base.origin && landed.pathname === finalPath, `${path} must land on ${finalPath}, not ${landed.pathname}.`);
  const html = await response.text();
  assert(mount.test(html), `${finalPath} must contain its application mount, not a PHP router error.`);
  const modules = [...html.matchAll(/<script\b[^>]*>/gi)]
    .filter(([tag]) => /\btype=["']module["']/.test(tag))
    .map(([tag]) => tag.match(/\bsrc=["']([^"']+)["']/)?.[1])
    .filter(Boolean);
  assert(modules.length > 0, `${finalPath} must reference built JavaScript entrypoints.`);
  for (const source of modules) {
    const asset = new URL(source, base);
    assert(asset.origin === base.origin && asset.pathname.startsWith(assets), `${finalPath} assets must come from ${assets}.`);
    const result = await fetch(asset, { method: 'HEAD', signal: AbortSignal.timeout(10_000) });
    assert(result.ok && /javascript/.test(result.headers.get('content-type') ?? ''), `Every ${finalPath} JavaScript entrypoint must be served with its correct content type.`);
  }
  return modules.length;
}

// vora's own pages and built assets.
const app = await checkPage('/terms', { finalPath: '/terms', mount: /\bid=["']navbar["']/, assets: '/build/assets/' });
// Signing in starts at vora and lands on the embedded provider's password form,
// served with the provider's own built assets.
const provider = await checkPage('/login', { finalPath: '/auth/login', mount: /\bid=["']password-login-form["']/, assets: '/auth/build/assets/' });
console.log(`Application (${app}) and identity provider sign-in (${provider}) JavaScript entrypoints are ready.`);
