# Copilot instructions

Follow [AGENTS.md](../AGENTS.md), the agent contract for this repository, and
[TESTING.AGENTS.md](../TESTING.AGENTS.md), the validation contract. They cover the
stack (Laravel 13, React 19 + TypeScript, Vite, Tailwind CSS v4, pnpm), database
safety, the security invariants CI enforces, and how tests sign in. Project and
feature documentation is indexed in [docs/README.md](../docs/README.md).

In short:

- Use pnpm, never npm or npx.
- Never run `php artisan migrate` or `schema:dump` unless asked; then use
  `--database=sqlite`. Tests use SQLite in-memory through `Tests\SafeTestCase`.
- People sign in only through an auth-manager identity provider
  (`AUTH_SIGN_IN=embedded` or `provider`); vora has no registration or password
  pages ([docs/auth-modes.md](../docs/auth-modes.md)).
