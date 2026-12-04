"""Exercise release source and filesystem safety without SSH or a database."""
import os
from pathlib import Path
import subprocess
import tempfile
import textwrap
import unittest

SCRIPT = Path(__file__).resolve().parents[2] / 'scripts/deploy-instance-remote.sh'
RELEASE_WORKFLOW = SCRIPT.parent.parent / '.github/workflows/release-instance.yml'


class ReleaseWorkflowSourceTest(unittest.TestCase):
    def source_guard(self, repository, source_ref):
        workflow = RELEASE_WORKFLOW.read_text()
        step = workflow.split('      - name: Validate release source\n', 1)[1].split('\n      - ', 1)[0]
        script = textwrap.dedent(step.split('        run: |\n', 1)[1])
        return subprocess.run(['bash', '-c', script], env={
            **os.environ, 'CALLER_REPOSITORY': repository, 'SOURCE_REF': source_ref,
        }, text=True, capture_output=True, check=False)

    def test_cross_repository_call_requires_an_explicit_vora_ref(self):
        result = self.source_guard('example/event-instance', '')
        self.assertNotEqual(result.returncode, 0)
        self.assertIn('must set source_ref', result.stdout)

    def test_cross_repository_call_accepts_an_explicit_vora_commit(self):
        self.assertEqual(self.source_guard('example/event-instance', 'a' * 40).returncode, 0)

    def test_primary_release_can_keep_the_triggering_commit_default(self):
        self.assertEqual(self.source_guard('bherila/vora', '').returncode, 0)

    def test_pull_request_refs_are_rejected_before_checkout(self):
        for ref in ('refs/pull/12/head', 'refs/pull/12/merge', 'pull/12/head'):
            result = self.source_guard('example/event-instance', ref)
            self.assertNotEqual(result.returncode, 0, ref)
            self.assertIn('Pull request refs cannot be released', result.stdout)

    def test_checkout_uses_vora_instead_of_the_callers_repository(self):
        workflow = RELEASE_WORKFLOW.read_text()
        checkout = workflow.split('      - uses: actions/checkout@3d3c42e5aac5ba805825da76410c181273ba90b1 # v7.0.1\n', 1)[1].split('\n      - ', 1)[0]
        self.assertIn('repository: bherila/vora', checkout)
        self.assertIn('ref: ${{ inputs.source_ref || github.sha }}', checkout)
        self.assertIn('fetch-depth: 0', checkout)

    def test_ancestry_check_runs_before_anything_is_built(self):
        workflow = RELEASE_WORKFLOW.read_text()
        self.assertLess(workflow.index('- uses: actions/checkout@3d3c42e5aac5ba805825da76410c181273ba90b1 # v7.0.1'),
                        workflow.index('- name: Require a reviewed main commit'))
        self.assertLess(workflow.index('- name: Require a reviewed main commit'),
                        workflow.index('- name: Install Composer (with dev)'))


class ReleaseWorkflowAncestryTest(unittest.TestCase):
    """Run the main-ancestry step against a throwaway repository."""

    def setUp(self):
        self.workspace = tempfile.TemporaryDirectory(prefix='vora-ancestry-test-')
        self.repo = Path(self.workspace.name)
        self.git('init', '-q', '-b', 'main')
        self.git('config', 'user.email', 'ci@example.com')
        self.git('config', 'user.name', 'CI')
        self.git('commit', '-q', '--allow-empty', '-m', 'one')
        self.reviewed = self.git('rev-parse', 'HEAD')
        self.git('commit', '-q', '--allow-empty', '-m', 'two')
        self.git('update-ref', 'refs/remotes/origin/main', 'HEAD')
        self.git('tag', 'v1', self.reviewed)
        self.git('checkout', '-q', '-b', 'feature', self.reviewed)
        self.git('commit', '-q', '--allow-empty', '-m', 'unreviewed')
        self.unreviewed = self.git('rev-parse', 'HEAD')
        self.git('tag', 'v-unreviewed', self.unreviewed)

    def tearDown(self):
        self.workspace.cleanup()

    def git(self, *args):
        return subprocess.run(['git', *args], cwd=self.repo, text=True,
                              capture_output=True, check=True).stdout.strip()

    def ancestry_check(self, ref):
        self.git('checkout', '-q', '--detach', ref)
        workflow = RELEASE_WORKFLOW.read_text()
        step = workflow.split('      - name: Require a reviewed main commit\n', 1)[1].split('\n      - ', 1)[0]
        script = textwrap.dedent(step.split('        run: |\n', 1)[1])
        return subprocess.run(['bash', '-c', script], cwd=self.repo, text=True,
                              capture_output=True, check=False)

    def test_main_commits_and_tags_on_main_are_accepted(self):
        for ref in (self.reviewed, 'main', 'v1'):
            self.assertEqual(self.ancestry_check(ref).returncode, 0, ref)

    def test_branches_and_tags_off_main_are_rejected(self):
        for ref in ('feature', self.unreviewed, 'v-unreviewed'):
            result = self.ancestry_check(ref)
            self.assertNotEqual(result.returncode, 0, ref)
            self.assertIn('is not on main', result.stdout)

    def deploy_check(self, ref, release_sha):
        self.git('checkout', '-q', '--detach', ref)
        workflow = RELEASE_WORKFLOW.read_text()
        step = workflow.split('      - name: Require the tested commit to be on main\n', 1)[1].split('\n      - ', 1)[0]
        script = textwrap.dedent(step.split('        run: |\n', 1)[1])
        return subprocess.run(['bash', '-c', script], cwd=self.repo, text=True, capture_output=True,
                              check=False, env={**os.environ, 'RELEASE_SHA': release_sha})

    def test_deploy_job_accepts_the_tested_main_commit(self):
        self.assertEqual(self.deploy_check(self.reviewed, self.reviewed).returncode, 0)

    def test_deploy_job_rejects_a_commit_off_main(self):
        result = self.deploy_check(self.unreviewed, self.unreviewed)
        self.assertNotEqual(result.returncode, 0)
        self.assertIn('is not on main', result.stdout)

    def test_deploy_job_rejects_a_missing_or_different_tested_commit(self):
        for release_sha in ('', 'main', self.unreviewed):
            self.assertNotEqual(self.deploy_check(self.reviewed, release_sha).returncode, 0, release_sha)


class ReleaseWorkflowSecretScopeTest(unittest.TestCase):
    def test_deploy_secrets_reach_no_step_before_the_ancestry_check(self):
        workflow = RELEASE_WORKFLOW.read_text()
        deploy = workflow.split('\n  deploy:\n', 1)[1]
        header, steps = deploy.split('\n    steps:\n', 1)
        self.assertNotIn('secrets.', header)
        before = steps.split('      - name: Require the tested commit to be on main\n', 1)[0]
        self.assertNotIn('secrets.', before)
        self.assertIn('secrets.SSH_PRIVATE_KEY', steps)


class InstanceDeploymentTest(unittest.TestCase):
    def setUp(self):
        self.workspace = tempfile.TemporaryDirectory(prefix='.vora-release-test-', dir=Path.home())
        self.root = Path(self.workspace.name)
        self.app = self.root / 'app'
        self.app.mkdir()
        (self.app / '.env').write_text('APP_PROFILE=event\n')
        self.log = self.root / 'commands.log'
        self.php = self.root / 'php'
        self.php.write_text('''#!/usr/bin/env bash
set -euo pipefail
printf '%s\\n' "$*" >> "$TEST_DEPLOY_COMMAND_LOG"
if [ "$1" = -r ]; then
  if [ "${TEST_DEPLOY_CONFIG_READ_FAIL:-false}" = true ]; then exit 1; fi
  printf '%s' "${TEST_DEPLOY_SIGN_IN-provider}"
  exit 0
fi
if [ "$2" = config:cache ]; then touch bootstrap/cache/config.php; fi
if [ "$2" = ops:instance-profile ] && [ "${TEST_DEPLOY_PROFILE_MATCH:-true}" = false ]; then exit 1; fi
if [ "$2" = bherila-auth:provider-identity-cutover ] && [ "${TEST_DEPLOY_CUTOVER_CHECK_FAIL:-false}" = true ]; then exit 1; fi
if [ "$2" = auth-manager:migrate ] && [ "${TEST_DEPLOY_EMBEDDED_MIGRATION_FAIL:-false}" = true ]; then exit 1; fi
''')
        self.php.chmod(0o700)
        self.target = self.root / 'web'

    def tearDown(self):
        self.workspace.cleanup()

    def deploy(self, roots=None, profile_matches=True, path=None, sign_in='provider',
               config_read_fails=False, embedded_migration_fails=False, cutover_check_fails=False):
        return subprocess.run([
            'bash', str(SCRIPT), str((path or self.app).relative_to(Path.home())), str(self.php),
            'event', str(self.target.relative_to(Path.home())) if roots is None else roots,
        ], env={**os.environ, 'TEST_DEPLOY_COMMAND_LOG': str(self.log),
                'TEST_DEPLOY_PROFILE_MATCH': str(profile_matches).lower(),
                'TEST_DEPLOY_SIGN_IN': sign_in,
                'TEST_DEPLOY_CONFIG_READ_FAIL': str(config_read_fails).lower(),
                'TEST_DEPLOY_EMBEDDED_MIGRATION_FAIL': str(embedded_migration_fails).lower(),
                'TEST_DEPLOY_CUTOVER_CHECK_FAIL': str(cutover_check_fails).lower()},
            text=True, capture_output=True, check=False)

    def test_release_preserves_state_and_creates_public_symlink(self):
        (self.app / 'storage').mkdir()
        retained = self.app / 'storage' / 'retained.bin'
        retained.write_bytes(b'retained')
        result = self.deploy()
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(self.target.readlink(), self.app / 'public')
        self.assertEqual(retained.read_bytes(), b'retained')
        self.assertEqual((self.app / '.env').read_text(), 'APP_PROFILE=event\n')
        commands = self.log.read_text().splitlines()
        self.assertLess(commands.index('artisan ops:instance-profile --expect=event'),
                        commands.index('artisan migrate --force --no-interaction'))
        self.assertEqual((self.app / 'bootstrap/cache/config.php').stat().st_mode & 0o777, 0o600)

    def test_existing_directory_is_never_removed_or_migrated(self):
        self.target.mkdir()
        marker = self.target / 'unrelated.txt'
        marker.write_text('keep')
        self.assertNotEqual(self.deploy().returncode, 0)
        self.assertEqual(marker.read_text(), 'keep')
        self.assertFalse(self.log.exists())

    def test_application_directory_cannot_become_a_web_symlink(self):
        self.assertNotEqual(self.deploy(str(self.app.relative_to(Path.home()))).returncode, 0)
        self.assertFalse(self.log.exists())
        self.assertTrue(self.app.is_dir())

    def test_symlink_ancestor_cannot_be_replaced_with_a_self_reference(self):
        alias = self.root / 'alias'
        alias.symlink_to(self.root, target_is_directory=True)
        result = self.deploy(roots=str(alias.relative_to(Path.home())), path=alias / 'app')
        self.assertNotEqual(result.returncode, 0)
        self.assertEqual(alias.readlink(), self.root)
        self.assertFalse(self.log.exists())

    def test_document_root_with_a_domain_name_is_supported(self):
        self.target = self.root / 'event.example.com'
        self.assertEqual(self.deploy().returncode, 0)
        self.assertEqual(self.target.readlink(), self.app / 'public')

    def test_mismatched_profile_stops_before_database_changes(self):
        self.assertNotEqual(self.deploy(profile_matches=False).returncode, 0)
        self.assertNotIn('artisan migrate', self.log.read_text())
        self.assertFalse(self.target.exists())

    def test_direct_document_root_requires_no_symlink(self):
        self.assertEqual(self.deploy(roots='').returncode, 0)
        self.assertFalse(self.target.exists())

    def test_only_embedded_mode_migrates_provider_tables(self):
        self.assertEqual(self.deploy(sign_in='provider').returncode, 0)
        self.assertNotIn('artisan auth-manager:migrate', self.log.read_text())

    def test_missing_or_removed_sign_in_mode_stops_before_database_changes(self):
        for mode in ['', 'local', 'unknown']:
            with self.subTest(mode=mode):
                self.log.unlink(missing_ok=True)
                result = self.deploy(sign_in=mode)
                self.assertNotEqual(result.returncode, 0)
                self.assertIn('AUTH_SIGN_IN must be provider or embedded', result.stderr)
                commands = self.log.read_text()
                self.assertNotIn('artisan ops:instance-profile', commands)
                self.assertNotIn('artisan migrate', commands)
                self.assertFalse(self.target.exists())

    def test_embedded_schema_is_migrated_before_final_checks_and_web_roots(self):
        result = self.deploy(sign_in='embedded')
        self.assertEqual(result.returncode, 0, result.stderr)
        commands = self.log.read_text().splitlines()
        embedded = commands.index('artisan auth-manager:migrate --force --no-interaction')
        self.assertLess(commands.index('artisan migrate --force --no-interaction'), embedded)
        check = commands.index('artisan bherila-auth:provider-identity-cutover check')
        self.assertLess(embedded, check)
        self.assertLess(check, commands.index('artisan schema:assert-persona'))
        self.assertEqual(self.target.readlink(), self.app / 'public')

    def test_cutover_check_failure_stops_before_final_checks_and_web_roots(self):
        result = self.deploy(sign_in='embedded', cutover_check_fails=True)
        self.assertNotEqual(result.returncode, 0)
        self.assertNotIn('artisan schema:assert-persona', self.log.read_text())
        self.assertFalse(self.target.exists())

    def test_provider_migration_failure_stops_deployment(self):
        result = self.deploy(sign_in='embedded', embedded_migration_fails=True)
        self.assertNotEqual(result.returncode, 0)
        self.assertNotIn('artisan schema:assert-persona', self.log.read_text())
        self.assertFalse(self.target.exists())

    def test_configuration_read_failure_cannot_silently_skip_provider_migrations(self):
        self.assertNotEqual(self.deploy(config_read_fails=True).returncode, 0)
        self.assertNotIn('artisan schema:assert-persona', self.log.read_text())
        self.assertFalse(self.target.exists())


if __name__ == '__main__':
    unittest.main()
