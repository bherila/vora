"""Exercise release source and filesystem safety without SSH or a database."""
import hashlib
import json
from http.server import BaseHTTPRequestHandler, HTTPServer
import os
from pathlib import Path
import shutil
import subprocess
import tempfile
import textwrap
from threading import Thread
import unittest

SCRIPT = Path(__file__).resolve().parents[2] / 'scripts/deploy-instance-remote.sh'
RELEASE_WORKFLOW = SCRIPT.parent.parent / '.github/workflows/release-instance.yml'
PUBLISH_SCRIPT = SCRIPT.parent / 'publish-instance-remote.sh'
DEPLOY_WORKFLOW = SCRIPT.parent.parent / '.github/workflows/deploy.yml'
LINUX_HOOKS = SCRIPT.parent / 'deploy/linux'
SHARED_ACTION_PIN = 'bherila/shared-cpanel-deployment@2c24b93b3056dca98dd78953a487c70b5cbd8971 # v2.9.0'


def workflow_job(name):
    """The text of one job in release-instance.yml, up to the next job."""
    body = RELEASE_WORKFLOW.read_text().split('\n  ' + name + ':\n', 1)[1]
    return body.split('\n\n  deploy', 1)[0] if name != 'deploy-linux' else body


def job_step(job, name):
    return job.split('      - name: ' + name + '\n', 1)[1].split('\n      - ', 1)[0]


class ReleaseWorkflowSourceTest(unittest.TestCase):
    def test_release_is_staged_and_preflighted_before_live_files_are_replaced(self):
        workflow = RELEASE_WORKFLOW.read_text()
        transfer = workflow.split('      - name: Transfer tested release\n', 1)[1].split('\n      - ', 1)[0]
        self.assertIn('$DEPLOY_PATH.release-$RELEASE_ID/', transfer)
        self.assertNotIn('release/ "$SSH_USERNAME@$SSH_HOST:$DEPLOY_PATH/"', transfer)
        self.assertLess(workflow.index('- name: Preflight and publish tested release'),
                        workflow.index('- name: Configure, verify profile, migrate and refresh web roots'))
        self.assertIn('scripts/publish-instance-remote.sh scripts/preflight-instance.php', workflow)

    def source_guard(self, repository, source_ref, host_profile=None):
        workflow = RELEASE_WORKFLOW.read_text()
        step = workflow.split('      - name: Validate release source\n', 1)[1].split('\n      - ', 1)[0]
        script = textwrap.dedent(step.split('        run: |\n', 1)[1])
        env = {**os.environ, 'CALLER_REPOSITORY': repository, 'SOURCE_REF': source_ref}
        env.pop('HOST_PROFILE', None)
        if host_profile is not None:
            env['HOST_PROFILE'] = host_profile
        return subprocess.run(['bash', '-c', script], env=env, text=True, capture_output=True, check=False)

    def test_cross_repository_call_requires_an_explicit_vora_ref(self):
        result = self.source_guard('example/event-instance', '')
        self.assertNotEqual(result.returncode, 0)
        self.assertIn('must set source_ref', result.stdout)

    def test_cross_repository_call_accepts_an_explicit_vora_commit(self):
        self.assertEqual(self.source_guard('example/event-instance', 'a' * 40).returncode, 0)

    def test_primary_release_can_keep_the_triggering_commit_default(self):
        self.assertEqual(self.source_guard('bherila/vora', '').returncode, 0)

    def test_host_profile_must_be_cpanel_or_linux(self):
        for profile, accepted in (('', True), ('cpanel', True), ('linux', True), ('plesk', False), ('Linux', False)):
            result = self.source_guard('bherila/vora', '', profile)
            self.assertEqual(result.returncode == 0, accepted, profile)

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


class ReleaseArchiveTest(unittest.TestCase):
    def setUp(self):
        workspace = tempfile.TemporaryDirectory(prefix='vora-release-test-')
        self.addCleanup(workspace.cleanup)
        self.work = Path(workspace.name)
        self.output = self.work / 'output'
        self.archive = self.work / 'release.tgz'
        self.archive.write_bytes(b'tested archive')
        sha = 'a' * 40
        self.env = dict(
            GITHUB_EVENT_NAME='push', GITHUB_REF='refs/heads/main',
            GITHUB_REPOSITORY='bherila/vora', GITHUB_SHA=sha,
            CALLER_WORKFLOW='bherila/vora/.github/workflows/deploy.yml@refs/heads/main',
            RELEASE_ENVIRONMENT='event-prod', HOST_PROFILE='linux', SOURCE_REF='',
            RELEASE_SHA=sha, GITHUB_OUTPUT=str(self.output),
            PRIMARY_ARCHIVE=sha + ':' + hashlib.sha256(self.archive.read_bytes()).hexdigest(),
        )

    def step(self, name, **overrides):
        script = textwrap.dedent(job_step(workflow_job('test'), name).split('        run: |', 1)[1])
        return subprocess.run(['bash', '-c', script], cwd=self.work,
                              env={**self.env, **overrides}, capture_output=True, text=True)

    def test_same_run_release_reuses_only_the_verified_archive(self):
        self.assertIn('primary_archive: ${{ needs.release.outputs.tested_archive }}', DEPLOY_WORKFLOW.read_text())
        bind = 'Bind the release archive to the tested commit'
        self.assertEqual(self.step(bind, PRIMARY_ARCHIVE='').returncode, 0)
        self.assertEqual(self.output.read_text().strip(), 'identity=' + self.env['PRIMARY_ARCHIVE'])
        self.assertEqual(self.step('Select release build').returncode, 0)
        self.assertIn('reuse=true', self.output.read_text())
        self.assertEqual(self.step(bind).returncode, 0)
        self.archive.write_bytes(b'changed')
        self.assertNotEqual(self.step(bind).returncode, 0)

    def test_standalone_release_takes_the_full_build_path(self):
        self.assertEqual(self.step('Select release build', PRIMARY_ARCHIVE='',
                                   GITHUB_EVENT_NAME='workflow_dispatch').returncode, 0)
        self.assertFalse(self.output.exists())

    def test_wrong_source_or_caller_cannot_reuse_a_build(self):
        for key, value in dict(GITHUB_EVENT_NAME='workflow_dispatch', GITHUB_REF='refs/heads/topic',
                               GITHUB_REPOSITORY='example/site', CALLER_WORKFLOW='other',
                               HOST_PROFILE='cpanel', RELEASE_ENVIRONMENT='prod', SOURCE_REF='v1',
                               GITHUB_SHA='b' * 40, PRIMARY_ARCHIVE='a' * 40 + ':broken',
                               RELEASE_SHA='b' * 40).items():
            with self.subTest(key=key):
                self.assertNotEqual(self.step('Select release build', **{key: value}).returncode, 0)
                self.assertFalse(self.output.exists())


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


class PublicHealthCheckTest(unittest.TestCase):
    """Exercise the actual release probe with real curl and loopback-only GETs."""

    def probe(self, statuses):
        requests = []

        class Handler(BaseHTTPRequestHandler):
            def do_GET(self):
                requests.append(self.path)
                if self.path == '/login':
                    self.send_response(302)
                    self.send_header('Location', '/auth/login?state=private-state')
                    self.send_header('cf-mitigated', 'challenge')
                elif self.path == '/auth/login?state=private-state':
                    status = statuses.pop(0) if statuses else 500
                    if isinstance(status, tuple):
                        self.send_response(status[0])
                        self.send_header('cf-mitigated', status[1])
                    else:
                        self.send_response(status)
                else:
                    self.send_response(200)
                self.end_headers()
                self.wfile.write(b'private-body')

            def log_message(self, *args):
                pass

        cpanel = job_step(workflow_job('deploy'), 'Verify instance health')
        linux = job_step(workflow_job('deploy-linux'), 'Verify instance health')
        self.assertIn('run: *verify_public_health', linux)
        script = textwrap.dedent(cpanel.split('        run: &verify_public_health |', 1)[1])
        # Check the retry delay without waiting for real sleeps in every deployment.
        script = 'sleep() { [[ "$1" == 3 ]] || exit 2; echo waiting; }\n' + script
        with HTTPServer(('127.0.0.1', 0), Handler) as server:
            origin = 'http://127.0.0.1:' + str(server.server_port)
            worker = Thread(target=server.serve_forever, args=(0.01,), daemon=True)
            worker.start()
            try:
                result = subprocess.run(['bash', '-c', script], capture_output=True, text=True, timeout=10,
                                        env={'PATH': os.environ['PATH'], 'DEPLOY_HEALTH_URL': origin + '/'})
            finally:
                server.shutdown()
                worker.join()
        for private in (origin, 'private-body', 'private-state', 'private-marker', 'cf-mitigated'):
            self.assertNotIn(private, result.stdout + result.stderr)
        self.assertEqual(requests[:2], ['/up', '/'])
        return result, requests[2:]

    def test_retries_a_redirected_403_with_a_body_from_the_original_path(self):
        result, login = self.probe([403, 200])
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(login, ['/login', '/auth/login?state=private-state'] * 2)
        self.assertEqual(result.stdout.count('waiting'), 1)
        self.assertIn('/login on attempt 1/5 (HTTP 403, redirects 1, curl 22)', result.stderr)

    def test_only_the_final_response_can_identify_a_challenge(self):
        result, login = self.probe([(403, 'challenge'), (403, 'private-marker'), 403, 200])
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(login.count('/login'), 4)
        self.assertEqual(result.stderr.count('edge_challenge=detected'), 1)
        self.assertEqual(result.stderr.count('edge_challenge=unconfirmed'), 2)
        self.assertIn('attempt 1/5 (HTTP 403, redirects 1, curl 22) edge_challenge=detected', result.stderr)

    def test_persistent_denial_fails_after_four_retries(self):
        result, login = self.probe([(403, 'challenge')] * 5 + [200])
        self.assertNotEqual(result.returncode, 0)
        self.assertEqual(result.stderr.count('edge_challenge=detected'), 5)
        self.assertEqual(login.count('/login'), 5)
        self.assertEqual(result.stdout.count('waiting'), 4)
        self.assertIn('/login on attempt 5/5 (HTTP 403', result.stderr)

    def test_other_success_status_does_not_pass(self):
        result, login = self.probe([204, 200])
        self.assertNotEqual(result.returncode, 0)
        self.assertEqual(login.count('/login'), 1)
        self.assertIn('HTTP 204', result.stderr)


class ReleaseWorkflowSecretScopeTest(unittest.TestCase):
    def test_deploy_secrets_reach_no_step_before_the_ancestry_check(self):
        workflow = RELEASE_WORKFLOW.read_text()
        deploy = workflow.split('\n  deploy:\n', 1)[1]
        header, steps = deploy.split('\n    steps:\n', 1)
        self.assertNotIn('secrets.', header)
        before = steps.split('      - name: Require the tested commit to be on main\n', 1)[0]
        self.assertNotIn('secrets.', before)
        self.assertIn('secrets.SSH_PRIVATE_KEY', steps)


class LinuxHostWorkflowTest(unittest.TestCase):
    def test_linux_job_secrets_reach_no_step_before_the_ancestry_check(self):
        job = workflow_job('deploy-linux')
        header, steps = job.split('\n    steps:\n', 1)
        self.assertNotIn('secrets.', header)
        before = steps.split('      - name: Require the tested commit to be on main\n', 1)[0]
        self.assertNotIn('secrets.', before)
        self.assertIn('secrets.SSH_PRIVATE_KEY', steps)

    def test_both_jobs_prove_the_same_main_ancestry(self):
        cpanel = job_step(workflow_job('deploy'), 'Require the tested commit to be on main')
        linux = job_step(workflow_job('deploy-linux'), 'Require the tested commit to be on main')
        self.assertEqual(cpanel, linux)

    def test_exactly_one_deploy_job_runs_for_each_profile(self):
        self.assertIn("    if: inputs.host_profile != 'linux'\n", workflow_job('deploy').split('\n    steps:\n', 1)[0])
        self.assertIn("    if: inputs.host_profile == 'linux'\n", workflow_job('deploy-linux').split('\n    steps:\n', 1)[0])

    def test_primary_and_event_instances_use_the_linux_profile(self):
        deploy = DEPLOY_WORKFLOW.read_text()
        primary = deploy.split('\n  release:\n', 1)[1].split('\n\n', 1)[0]
        event = deploy.split('\n  release-event:\n', 1)[1]
        # One repository variable sends the primary back to cPanel; the test job
        # refuses any other value before building (test_host_profile_must_be_cpanel_or_linux).
        self.assertIn("      environment: prod\n      primary: true\n"
                      "      host_profile: ${{ vars.PRIMARY_HOST_PROFILE || 'linux' }}\n", primary)
        # The Event instance stays on linux, whatever the primary's switch says.
        self.assertIn('      environment: event-prod\n      host_profile: linux\n', event)
        self.assertNotIn('PRIMARY_HOST_PROFILE', event)
        self.assertIn('    needs: release\n', event)

    def test_shared_action_is_pinned_and_configured_for_host_owned_cron(self):
        step = job_step(workflow_job('deploy-linux'), 'Deploy with the shared deployment action')
        self.assertIn('        uses: ' + SHARED_ACTION_PIN + '\n', step)
        for line in (
            'host-profile: linux',
            'install-cron: false',
            'cron-gate-file: ${{ secrets.DEPLOY_CRON_GATE_FILE }}',
            'verify-web-php: false',
            'failure-policy: maintenance',
            'persistent-paths: storage',
        ):
            self.assertIn('\n          ' + line + '\n', step, line)
        self.assertIn('\n          env-assert: |\n            AUTH_SIGN_IN=${{ env.VORA_DEPLOY_SIGN_IN }}\n'
                      '            APP_DEBUG=false\n', step)
        self.assertNotIn('\n          env-source:', step)

    def test_sign_in_mode_defaults_to_provider_and_gates_provider_migrations(self):
        # An environment without DEPLOY_SIGN_IN (the Event instance) keeps the provider
        # assertion and runs no provider migrations, as before; embedded runs them.
        header = workflow_job('deploy-linux').split('\n    steps:\n', 1)[0]
        self.assertIn("      VORA_DEPLOY_SIGN_IN: ${{ vars.DEPLOY_SIGN_IN || 'provider' }}\n", header)
        step = job_step(workflow_job('deploy-linux'), 'Deploy with the shared deployment action')
        self.assertIn("\n          run-auth-manager-migrations: ${{ env.VORA_DEPLOY_SIGN_IN == 'embedded' }}\n", step)
        self.assertNotIn('run-auth-manager-migrations', workflow_job('deploy'))

    def test_configured_hooks_exist_in_the_checkout(self):
        step = job_step(workflow_job('deploy-linux'), 'Deploy with the shared deployment action')
        compose = job_step(workflow_job('deploy-linux'), 'Unpack tested release and compose hooks')
        for hook in ('preflight', 'quiesce', 'post-deploy', 'post-activate', 'verification'):
            line = next(line for line in step.splitlines() if line.strip().startswith(hook + '-script:'))
            value = line.split(':', 1)[1].strip()
            if value.startswith('source/'):
                self.assertTrue((SCRIPT.parent.parent / value.removeprefix('source/')).is_file(), value)
            else:
                name = value.split('/vora-linux-', 1)[1].removesuffix('.sh')
                self.assertIn('for hook in preflight post-deploy;', compose)
                self.assertTrue((LINUX_HOOKS / (name + '.sh')).is_file(), value)

    def test_uploaded_paths_are_the_tested_release(self):
        step = job_step(workflow_job('deploy-linux'), 'Deploy with the shared deployment action')
        paths = step.split('          paths: |\n', 1)[1].split('\n          persistent-paths:', 1)[0].split()
        self.assertTrue(paths and all(path.startswith('release/') for path in paths), paths)
        self.assertIn('release/scripts', paths)
        self.assertNotIn('release/storage', paths)

    def compose(self, gate, release_sha='a' * 40, workflow_sha='a' * 40, sign_in='provider', profile='event'):
        step = job_step(workflow_job('deploy-linux'), 'Unpack tested release and compose hooks')
        script = textwrap.dedent(step.split('        run: |\n', 1)[1])
        with tempfile.TemporaryDirectory() as directory:
            work = Path(directory)
            source = work / 'source'
            shutil.copytree(LINUX_HOOKS.parent, source / 'scripts/deploy')
            # The controller must use main even if the selected release has a different checker.
            def git(*args):
                subprocess.run(['git', '-C', str(source), *args], check=True, capture_output=True)
            git('init', '-q')
            git('add', 'scripts/deploy/verify-embedded-provider.php')
            git('-c', 'user.name=Example', '-c', 'user.email=test@example.test',
                'commit', '--no-gpg-sign', '-qm', 'controller')
            git('update-ref', 'refs/remotes/origin/main', 'HEAD')
            (source / 'scripts/deploy/verify-embedded-provider.php').write_text('<?php exit(0);')
            subprocess.run(['tar', '-czf', str(work / 'release.tgz'), '-C', str(SCRIPT.parent.parent), 'artisan'], check=True)
            (work / 'runner').mkdir()
            result = subprocess.run(['bash', '-c', script], cwd=work, text=True, capture_output=True, check=False,
                                    env={**os.environ, 'DEPLOY_PROFILE': profile, 'DEPLOY_CRON_GATE_FILE': gate,
                                         'RUNNER_TEMP': str(work / 'runner'), 'RELEASE_SHA': release_sha,
                                         'GITHUB_SHA': workflow_sha, 'VORA_DEPLOY_SIGN_IN': sign_in})
            hook = work / 'runner/vora-linux-preflight.sh'
            post_deploy = work / 'runner/vora-linux-post-deploy.sh'
            if post_deploy.exists():
                self.assertEqual(post_deploy.read_text().split('#!', 1)[0], hook.read_text().split('#!', 1)[0])
            return result, hook.read_text() if hook.exists() else None

    def test_missing_cron_gate_stops_before_the_action(self):
        result, hook = self.compose('')
        self.assertNotEqual(result.returncode, 0)
        self.assertIn('DEPLOY_CRON_GATE_FILE', result.stdout)
        self.assertIsNone(hook)

    def test_a_source_ref_other_than_the_workflow_commit_is_refused(self):
        # The action would record the workflow's commit as the release's.
        result, hook = self.compose('.config/example/cron-enabled', release_sha='b' * 40)
        self.assertNotEqual(result.returncode, 0)
        self.assertIn('only the workflow', result.stdout)
        self.assertIsNone(hook)

    def test_composed_hooks_carry_the_profile_and_sign_in_mode(self):
        result, hook = self.compose('.config/example/cron-enabled')
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertTrue(hook.startswith('VORA_DEPLOY_PROFILE=event\nVORA_DEPLOY_SIGN_IN=provider\n#!/usr/bin/env bash\n'))

    def test_the_primary_composes_hooks_for_its_embedded_provider(self):
        result, hook = self.compose('.config/example/cron-enabled', sign_in='embedded', profile='vora')
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertTrue(hook.startswith('VORA_DEPLOY_PROFILE=vora\nVORA_DEPLOY_SIGN_IN=embedded\n#!/usr/bin/env bash\n'))

    def test_rollback_checks_both_releases_before_quiescing_and_keeps_policy_data(self):
        result, hook = self.compose('.config/example/cron-enabled', sign_in='embedded', profile='vora')
        self.assertEqual(result.returncode, 0, result.stderr)
        package = next(p for p in json.loads((SCRIPT.parent.parent / 'composer.lock').read_text())['packages']
                       if p['name'] == 'bherila/auth-manager')
        with tempfile.TemporaryDirectory() as directory:
            home = Path(directory)
            live = home / 'site'
            candidate = home / '.deployments/site/releases/123-1'
            for release in (live, candidate):
                (release / 'vendor/composer').mkdir(parents=True)
            (live / '.env').write_text('AUTH_SIGN_IN=embedded\n')
            (candidate / 'artisan').touch()
            (candidate / 'scripts').mkdir()
            (candidate / 'scripts/preflight-instance.php').write_text('<?php exit(0);')

            def metadata(release, data):
                for path in ('composer.lock', 'vendor/composer/installed.json'):
                    (release / path).write_text(json.dumps({'packages': [data]}))

            def preflight():
                return subprocess.run(['bash', '-s', '--', str(candidate.relative_to(home)),
                                       shutil.which('php'), 'site'], input=hook, text=True, capture_output=True,
                                      env={**os.environ, 'HOME': str(home)})

            settings = live / 'policies.json'
            for minimum, refresh in [(None, None), ('mfa', None), ('mfa', 'mfa')]:
                policy = json.dumps({'minimum_sign_in': minimum, 'minimum_sign_in_on_refresh': refresh})
                settings.write_text(policy)
                metadata(candidate, package)
                metadata(live, package)
                ready = preflight()
                self.assertEqual(ready.returncode, 0, ready.stderr)
                for root, role in [(candidate, 'incoming'), (live, 'recovery')]:
                    with self.subTest(minimum=minimum, refresh=refresh, role=role):
                        metadata(root, {**package, 'version': '0.1.53'})
                        refused = preflight()
                        self.assertNotEqual(refused.returncode, 0)
                        self.assertIn(role, refused.stderr)
                        metadata(root, package)
                        installed = root / 'vendor/composer/installed.json'
                        wrong = {**package, 'source': {'reference': '0' * 40}}
                        installed.write_text(json.dumps({'packages': [wrong]}))
                        self.assertNotEqual(preflight().returncode, 0)
                        installed.unlink()
                        self.assertNotEqual(preflight().returncode, 0)
                        metadata(root, package)
                        self.assertEqual(settings.read_text(), policy)

    def test_an_unsupported_sign_in_mode_stops_before_the_action(self):
        # The value is also written into env-assert, so nothing else may get through.
        for sign_in in ('', 'local', 'Embedded', 'embedded\nAPP_DEBUG=true'):
            result, hook = self.compose('.config/example/cron-enabled', sign_in=sign_in)
            self.assertNotEqual(result.returncode, 0, sign_in)
            self.assertIn('DEPLOY_SIGN_IN must be provider or embedded', result.stdout)
            self.assertIsNone(hook)


class LinuxHookTest(unittest.TestCase):
    """Run each host-profile linux hook against a throwaway account home."""

    candidate_path = '.deployments/event-app/releases/abc123-9-1'

    def setUp(self):
        self.workspace = tempfile.TemporaryDirectory(prefix='vora-linux-hook-test-')
        self.home = Path(self.workspace.name)
        self.stable = self.home / 'event-app'
        self.candidate = self.home / self.candidate_path
        for app in (self.stable, self.candidate):
            (app / 'scripts').mkdir(parents=True)
            (app / 'bootstrap/cache').mkdir(parents=True)
            (app / 'artisan').write_text('')
            (app / 'scripts/preflight-instance.php').write_text('')
        (self.stable / '.env').write_text('APP_PROFILE=event\n')
        self.log = self.home / 'commands.log'
        self.bin = self.home / 'bin'
        self.bin.mkdir()
        self.php = self.fake('php', '''
printf '%s\\n' "$*" >> "$TEST_LOG"
if [ "$1" = -r ]; then printf '%s' "${TEST_PHP_VERSION:-8.5}"; exit 0; fi
case "$*" in *"${TEST_FAIL_ON:-never matches}"*) exit 1;; esac
''')

    def tearDown(self):
        self.workspace.cleanup()

    def fake(self, name, body):
        path = self.bin / name
        path.write_text('#!/usr/bin/env bash\nset -euo pipefail\n' + body)
        path.chmod(0o755)
        return path

    def run_hook(self, hook, *args, **env):
        return subprocess.run(['bash', str(LINUX_HOOKS / hook), *args], text=True, capture_output=True, check=False,
                              env={**os.environ, 'HOME': str(self.home), 'TEST_LOG': str(self.log),
                                   'PATH': f"{self.bin}:{os.environ['PATH']}", **env})

    def commands(self):
        return self.log.read_text().splitlines() if self.log.exists() else []

    def test_preflight_checks_the_carried_environment_with_the_incoming_code(self):
        for sign_in in ('provider', 'embedded'):
            result = self.run_hook('preflight.sh', self.candidate_path, str(self.php), 'event-app',
                                   VORA_DEPLOY_PROFILE='event', VORA_DEPLOY_SIGN_IN=sign_in)
            self.assertEqual(result.returncode, 0, result.stderr)
            self.assertEqual(self.commands()[-1],
                             f'{self.candidate}/scripts/preflight-instance.php {self.stable} event {sign_in}')

    def test_preflight_refuses_the_wrong_php_profile_sign_in_or_paths(self):
        ok = {'VORA_DEPLOY_PROFILE': 'event', 'VORA_DEPLOY_SIGN_IN': 'provider'}
        cases = [
            ((self.candidate_path, str(self.php), 'event-app'), {**ok, 'TEST_PHP_VERSION': '8.4'}),
            ((self.candidate_path, str(self.php), 'event-app'), {'VORA_DEPLOY_SIGN_IN': 'provider'}),
            ((self.candidate_path, str(self.php), 'event-app'), {'VORA_DEPLOY_PROFILE': 'event'}),
            ((self.candidate_path, str(self.php), 'event-app'), {**ok, 'VORA_DEPLOY_SIGN_IN': 'local'}),
            ((self.candidate_path, str(self.php), 'other-app'), ok),
            (('../event-app', str(self.php), 'event-app'), ok),
            ((self.candidate_path, 'php', 'event-app'), ok),
        ]
        for args, env in cases:
            self.assertNotEqual(self.run_hook('preflight.sh', *args, **env).returncode, 0, (args, env))
        self.assertFalse(any('preflight-instance.php' in line for line in self.commands()))

    def test_preflight_failure_propagates(self):
        result = self.run_hook('preflight.sh', self.candidate_path, str(self.php), 'event-app',
                               VORA_DEPLOY_PROFILE='event', VORA_DEPLOY_SIGN_IN='provider',
                               TEST_FAIL_ON='preflight-instance.php')
        self.assertNotEqual(result.returncode, 0)

    def test_preflight_refuses_a_symlinked_environment(self):
        (self.stable / '.env').unlink()
        (self.stable / '.env').symlink_to(self.home / 'elsewhere.env')
        result = self.run_hook('preflight.sh', self.candidate_path, str(self.php), 'event-app',
                               VORA_DEPLOY_PROFILE='event', VORA_DEPLOY_SIGN_IN='provider')
        self.assertNotEqual(result.returncode, 0)

    def test_post_deploy_runs_the_instance_checks_in_order(self):
        result = self.run_hook('post-deploy.sh', self.candidate_path, str(self.php), 'event-app', VORA_DEPLOY_PROFILE='event')
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual([line.split(' artisan ', 1)[1] for line in self.commands()], [
            'ops:instance-profile --expect=event --no-interaction',
            'bherila-auth:provider-identity-cutover check --no-interaction',
            'schema:assert-persona --no-interaction',
        ])

    def test_post_deploy_stops_at_the_first_failed_check(self):
        result = self.run_hook('post-deploy.sh', self.candidate_path, str(self.php), VORA_DEPLOY_PROFILE='event',
                               TEST_FAIL_ON='ops:instance-profile')
        self.assertNotEqual(result.returncode, 0)
        self.assertEqual(len(self.commands()), 1)

    def test_post_deploy_requires_a_profile(self):
        self.assertNotEqual(self.run_hook('post-deploy.sh', self.candidate_path, str(self.php)).returncode, 0)
        self.assertEqual(self.commands(), [])

    def test_post_activate_keeps_secrets_owner_only_and_public_reachable(self):
        config = self.stable / 'bootstrap/cache/config.php'
        config.write_text('<?php return [];')
        for path, mode in ((self.stable, 0o755), (self.stable / '.env', 0o644), (config, 0o644)):
            path.chmod(mode)
        result = self.run_hook('post-activate.sh', 'event-app', str(self.php), self.candidate_path)
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(self.stable.stat().st_mode & 0o777, 0o711)
        self.assertEqual((self.stable / '.env').stat().st_mode & 0o777, 0o600)
        self.assertEqual(config.stat().st_mode & 0o777, 0o600)

    def test_post_activate_refuses_symlinks_and_unsafe_paths(self):
        self.assertNotEqual(self.run_hook('post-activate.sh', '../event-app', str(self.php), self.candidate_path).returncode, 0)
        alias = self.home / 'alias-app'
        alias.symlink_to(self.stable, target_is_directory=True)
        self.stable.chmod(0o755)
        self.assertNotEqual(self.run_hook('post-activate.sh', 'alias-app', str(self.php), self.candidate_path).returncode, 0)
        self.assertEqual(self.stable.stat().st_mode & 0o777, 0o755)

    def quiesce(self, remaining, status=0, timeout='3'):
        counter = self.home / 'remaining'
        counter.write_text(str(remaining))
        self.fake('pgrep', f'''
[ "$*" = "-c -u $(id -u) -f [a]rtisan" ] || exit 9
n=$(cat {counter})
if [ "{status}" != 0 ]; then exit {status}; fi
if [ "$n" -le 0 ]; then echo 0; exit 1; fi
echo "$n"; echo $((n - 1)) > {counter}
''')
        return self.run_hook('quiesce.sh', self.candidate_path, str(self.php), 'event-app',
                             VORA_QUIESCE_TIMEOUT_SECONDS=timeout, VORA_QUIESCE_POLL_SECONDS='1')

    def test_quiesce_waits_for_running_artisan_processes(self):
        result = self.quiesce(1)
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIn('Waiting for 1 Artisan process(es)', result.stdout)

    def test_quiesce_times_out_while_processes_remain(self):
        result = self.quiesce(100, timeout='1')
        self.assertNotEqual(result.returncode, 0)
        self.assertIn('refusing to migrate', result.stderr)

    def test_quiesce_fails_when_processes_cannot_be_inspected(self):
        self.assertNotEqual(self.quiesce(0, status=3).returncode, 0)

    def test_quiesce_refuses_unsafe_paths(self):
        self.fake('pgrep', 'exit 1\n')
        result = self.run_hook('quiesce.sh', '../x', str(self.php), 'event-app')
        self.assertEqual(result.returncode, 2)

    def verify(self, responses, site='https://event.example.test', sign_in='provider'):
        # A fake ssh runs the remote script locally; a fake curl answers per path.
        self.fake('ssh', 'shift\nexec bash -c "$1"\n')
        mapping = '\n'.join(f'  *{path}) printf %s "{answer}" ;;' for path, answer in responses.items())
        self.fake('curl', f'''
url="${{!#}}"
case "$url" in
{mapping}
  *) printf %s "404 " ;;
esac
''')
        env = {'DEPLOY_SSH_TARGET': 'vora-instance', 'DEPLOY_SITE_URL': site, 'VERIFY_RETRY_DELAY_SECONDS': '0'}
        if sign_in is not None:
            env['VORA_DEPLOY_SIGN_IN'] = sign_in
        return self.run_hook('verify-live.sh', **env)

    healthy = {
        '/build/manifest.json': '200 ', '/robots.txt': '200 ', ':443/': '200 ',
        '/login': '302 https://id.example.test/oauth/authorize?client_id=x',
    }

    def test_live_verification_accepts_a_serving_origin(self):
        result = self.verify(self.healthy)
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIn('/login: HTTP 302 to the identity provider', result.stdout)

    def test_live_verification_refuses_unreadable_assets_or_local_sign_in(self):
        for path, answer in (('/build/manifest.json', '403 '), (':443/', '503 '),
                             ('/login', '302 https://event.example.test/auth/login'), ('/login', '200 ')):
            result = self.verify({**self.healthy, path: answer})
            self.assertNotEqual(result.returncode, 0, (path, answer))

    def test_live_verification_refuses_a_site_url_with_a_path(self):
        self.assertEqual(self.verify(self.healthy, site='https://event.example.test/app').returncode, 2)

    def test_live_verification_requires_a_sign_in_mode(self):
        for sign_in in (None, '', 'local'):
            self.assertEqual(self.verify(self.healthy, sign_in=sign_in).returncode, 2, sign_in)

    # The fake curl takes the first matching path, so the provider's own page comes first.
    embedded = {
        '/auth/login': '200 ',
        '/build/manifest.json': '200 ', '/robots.txt': '200 ', ':443/': '200 ',
        '/login': '302 https://app.example.test/auth/oauth/authorize?client_id=x&state=y',
    }

    def test_live_verification_accepts_an_embedded_provider_on_the_same_site(self):
        result = self.verify(self.embedded, site='https://app.example.test', sign_in='embedded')
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIn('/login: HTTP 302 to the embedded identity provider', result.stdout)
        self.assertIn('Origin /auth/login: HTTP 200', result.stdout)

    def test_live_verification_follows_a_custom_provider_mount(self):
        responses = {'/id/login': '200 ', **self.embedded,
                     '/login': '302 https://app.example.test/id/oauth/authorize?client_id=x'}
        del responses['/auth/login']
        result = self.verify(responses, site='https://app.example.test', sign_in='embedded')
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertIn('Origin /id/login: HTTP 200', result.stdout)

    def test_embedded_live_verification_refuses_a_broken_or_foreign_hand_off(self):
        for path, answer in (
            # The provider's own sign-in page does not render.
            ('/auth/login', '500 '),
            # Sign-in leaves the site, or goes somewhere other than the provider's authorize endpoint.
            ('/login', '302 https://id.example.test/oauth/authorize?client_id=x'),
            ('/login', '302 https://app.example.test/login'),
            ('/login', '302 https://app.example.test/oauth/authorize?client_id=x'),
            ('/login', '200 '),
        ):
            result = self.verify({**self.embedded, path: answer}, site='https://app.example.test', sign_in='embedded')
            self.assertNotEqual(result.returncode, 0, (path, answer))

    def test_provider_live_verification_refuses_an_embedded_hand_off(self):
        result = self.verify(self.embedded, site='https://app.example.test', sign_in='provider')
        self.assertNotEqual(result.returncode, 0)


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

    def test_web_worker_can_traverse_without_reading_private_runtime_files(self):
        result = self.deploy(roots='')
        self.assertEqual(result.returncode, 0, result.stderr)
        # A worker outside the account's group must reach the public symlink;
        # granting traversal must not grant directory listing or secret reads.
        self.assertEqual(self.app.stat().st_mode & 0o007, 0o001)
        for path in ['.env', 'bootstrap/cache/config.php']:
            self.assertEqual((self.app / path).stat().st_mode & 0o077, 0)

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


class CandidatePublicationTest(unittest.TestCase):
    """Run the real dotenv preflight and rsync against disposable directories."""

    def setUp(self):
        self.workspace = tempfile.TemporaryDirectory(prefix='.vora-publish-test-', dir=Path.home())
        self.root = Path(self.workspace.name)
        self.live = self.root / 'app'
        self.candidate = self.root / 'app.release-123-1'
        self.live.mkdir()
        self.candidate.mkdir()
        (self.live / 'storage').mkdir()
        (self.live / 'storage/retained.bin').write_bytes(b'original stored data')
        (self.live / 'bootstrap/cache').mkdir(parents=True)
        (self.live / 'bootstrap/cache/config.php').write_text('old active config')
        (self.live / 'release-marker.txt').write_text('old release')
        (self.live / 'obsolete-code.php').write_text('old code')
        self.web = self.root / 'web'
        self.web.symlink_to(self.live / 'public', target_is_directory=True)
        self.environment = self.live / '.env'
        self.environment.write_text('APP_PROFILE=event\nAUTH_SIGN_IN=provider\nAPP_KEY=synthetic-private-value\n')
        (self.candidate / '.vora-release-candidate').write_text('123-1\n')
        (self.candidate / 'release-marker.txt').write_text('incoming release')
        (self.candidate / 'scripts').mkdir()
        shutil.copyfile(SCRIPT.parent / 'preflight-instance.php', self.candidate / 'scripts/preflight-instance.php')
        (self.candidate / 'vendor').symlink_to(SCRIPT.parent.parent / 'vendor', target_is_directory=True)
        (self.candidate / 'config').mkdir()
        for name in ('auth.php', 'instance.php'):
            shutil.copyfile(SCRIPT.parent.parent / 'config' / name, self.candidate / 'config' / name)
        self.php = shutil.which('php')
        self.assertIsNotNone(self.php)

    def tearDown(self):
        self.workspace.cleanup()

    def publish(self, candidate=None, expected_profile='event'):
        # Do not let this workstation's process configuration supply a missing
        # value and hide the production regression the fixture represents.
        env = {k: v for k, v in os.environ.items()
               if not k.startswith(('AUTH_', 'APP_PROFILE', 'MODULE_', 'DB_', 'APP_CONFIG_CACHE'))}
        return subprocess.run([
            'bash', str(PUBLISH_SCRIPT), str(self.live.relative_to(Path.home())),
            str((candidate or self.candidate).relative_to(Path.home())),
            self.php, expected_profile,
        ], env=env, text=True, capture_output=True, check=False)

    def assert_live_unchanged(self, environment):
        self.assertEqual((self.live / 'release-marker.txt').read_text(), 'old release')
        self.assertEqual((self.live / 'obsolete-code.php').read_text(), 'old code')
        self.assertEqual((self.live / 'bootstrap/cache/config.php').read_text(), 'old active config')
        self.assertEqual((self.live / 'storage/retained.bin').read_bytes(), b'original stored data')
        self.assertEqual(self.environment.read_text(), environment)
        self.assertEqual(self.web.readlink(), self.live / 'public')

    def test_unconfirmed_utc_transition_stops_before_publication(self):
        contents = self.environment.read_text() + 'DB_CONNECTION=mariadb\n'
        self.environment.write_text(contents)
        result = self.publish()
        self.assertNotEqual(result.returncode, 0)
        self.assertIn('docs/utc-upgrades.md', result.stderr)
        self.assertNotIn('synthetic-private-value', result.stderr)
        self.assert_live_unchanged(contents)

    def test_review_marker_is_not_a_persistent_deployment_setting(self):
        contents = self.environment.read_text() + 'DB_CONNECTION=mysql\n'
        self.environment.write_text(contents)
        marker = self.live / '.vora-utc-upgrade'
        marker.write_text('reviewed\n')
        result = self.publish()
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertFalse(marker.exists())
        self.assertEqual(self.environment.read_text(), contents)

    def test_missing_invalid_and_removed_auth_modes_leave_the_live_release_unchanged(self):
        for mode in (None, '', 'local', 'unknown'):
            with self.subTest(mode=mode):
                contents = 'APP_PROFILE=event\nAPP_KEY=synthetic-private-value\n'
                if mode is not None:
                    contents += f'AUTH_SIGN_IN={mode}\n'
                self.environment.write_text(contents)
                result = self.publish()
                self.assert_live_unchanged(contents)
                self.assertNotEqual(result.returncode, 0)
                self.assertIn('AUTH_SIGN_IN must be provider or embedded', result.stderr)
                self.assertNotIn('synthetic-private-value', result.stdout + result.stderr)

    def test_cpanel_checks_embedded_release_before_in_place_publish(self):
        step = job_step(workflow_job('deploy'), 'Preflight and publish tested release')
        self.assertLess(step.index('refs/remotes/origin/main:scripts/deploy/verify-embedded-provider.php'),
                        step.index('scripts/publish-instance-remote.sh'))
        checker = (LINUX_HOOKS.parent / 'verify-embedded-provider.php').read_text()
        def check():
            return subprocess.run([self.php, '--', str(self.candidate), str(self.live), 'cpanel'],
                                  input=checker, text=True, capture_output=True,
                                  env={k: v for k, v in os.environ.items() if not k.startswith('AUTH_')})
        # Standalone sign-in has no embedded dependency on the serving host.
        self.assertEqual(check().returncode, 0)
        self.environment.write_text('APP_PROFILE=event\nAUTH_SIGN_IN=embedded\n')
        self.assertNotEqual(check().returncode, 0)
        shutil.copyfile(SCRIPT.parent.parent / 'composer.lock', self.candidate / 'composer.lock')
        compatible = check()
        self.assertEqual(compatible.returncode, 0, compatible.stderr)
        (self.candidate / 'composer.lock').write_text('{"packages":[]}')
        self.assertNotEqual(check().returncode, 0)
        self.assertEqual((self.live / 'release-marker.txt').read_text(), 'old release')

    def test_supported_modes_publish_without_overwriting_environment_or_storage(self):
        for mode in ('provider', 'embedded'):
            with self.subTest(mode=mode):
                contents = f'APP_PROFILE=event\nexport AUTH_SIGN_IN="{mode}"\n'
                self.environment.write_text(contents)
                result = self.publish()
                self.assertEqual(result.returncode, 0, result.stderr)
                self.assertEqual((self.live / 'release-marker.txt').read_text(), 'incoming release')
                self.assertFalse((self.live / 'obsolete-code.php').exists())
                self.assertEqual(self.environment.read_text(), contents)
                self.assertEqual((self.live / 'storage/retained.bin').read_bytes(), b'original stored data')
                self.assertFalse((self.live / '.vora-release-candidate').exists())
                self.assertFalse((self.candidate / '.env').exists())
                self.assertEqual(self.web.readlink(), self.live / 'public')

    def test_a_profile_mismatch_leaves_the_live_release_unchanged(self):
        contents = self.environment.read_text()
        self.assertNotEqual(self.publish(expected_profile='vora').returncode, 0)
        self.assert_live_unchanged(contents)

    def test_bad_dotenv_input_is_refused_without_disclosing_its_contents(self):
        contents = 'AUTH_SIGN_IN=provider\nAPP_KEY="synthetic-private-unclosed\n'
        self.environment.write_text(contents)
        result = self.publish()
        self.assertNotEqual(result.returncode, 0)
        self.assert_live_unchanged(contents)
        self.assertNotIn('synthetic-private-unclosed', result.stdout + result.stderr)

    def test_missing_candidate_marker_cannot_publish(self):
        contents = self.environment.read_text()
        (self.candidate / '.vora-release-candidate').unlink()
        self.assertNotEqual(self.publish().returncode, 0)
        self.assert_live_unchanged(contents)

    def test_a_candidate_alias_to_the_live_tree_is_refused(self):
        contents = self.environment.read_text()
        alias = self.root / 'app.release-456-1'
        alias.symlink_to(self.live, target_is_directory=True)
        self.assertNotEqual(self.publish(candidate=alias).returncode, 0)
        self.assert_live_unchanged(contents)

    def candidate_step(self, name, release_id='123-1'):
        workflow = RELEASE_WORKFLOW.read_text()
        step = workflow.split('      - name: ' + name + '\n', 1)[1].split('\n      - ', 1)[0]
        script = textwrap.dedent(step.split("<<'REMOTE'\n", 1)[1].split('\n          REMOTE', 1)[0])
        return subprocess.run(['bash', '-s', '--', str(self.live.relative_to(Path.home())), release_id],
                              input=script, text=True, capture_output=True, check=False)

    def test_failed_preflight_candidate_is_cleaned_without_touching_live_files(self):
        contents = 'APP_PROFILE=event\n'
        self.environment.write_text(contents)
        self.assertNotEqual(self.publish().returncode, 0)
        result = self.candidate_step('Clean isolated release directory')
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertFalse(self.candidate.exists())
        self.assert_live_unchanged(contents)

    def test_preparation_and_cleanup_refuse_an_existing_unowned_directory(self):
        (self.candidate / '.vora-release-candidate').write_text('different-owner\n')
        self.assertNotEqual(self.candidate_step('Prepare isolated release directory').returncode, 0)
        self.assertNotEqual(self.candidate_step('Clean isolated release directory').returncode, 0)
        self.assertEqual((self.candidate / 'release-marker.txt').read_text(), 'incoming release')
        self.assert_live_unchanged(self.environment.read_text())

    def test_candidate_preparation_creates_a_private_owned_directory(self):
        fresh = self.root / 'app.release-456-2'
        result = self.candidate_step('Prepare isolated release directory', '456-2')
        self.assertEqual(result.returncode, 0, result.stderr)
        self.assertEqual(fresh.stat().st_mode & 0o777, 0o700)
        marker = fresh / '.vora-release-candidate'
        self.assertEqual(marker.read_text(), '456-2\n')
        self.assertEqual(marker.stat().st_mode & 0o777, 0o600)

    def test_cleanup_refuses_a_symlink_even_with_a_matching_marker(self):
        (self.live / '.vora-release-candidate').write_text('456-2\n')
        alias = self.root / 'app.release-456-2'
        alias.symlink_to(self.live, target_is_directory=True)
        self.assertNotEqual(self.candidate_step('Clean isolated release directory', '456-2').returncode, 0)
        self.assertTrue(alias.is_symlink())
        self.assert_live_unchanged(self.environment.read_text())


class PreflightSignInTest(unittest.TestCase):
    """Run the real preflight with an expected sign-in mode, as the linux hook does."""

    def setUp(self):
        self.workspace = tempfile.TemporaryDirectory(prefix='vora-preflight-sign-in-test-')
        self.root = Path(self.workspace.name)
        self.target = self.root / 'app'
        (self.target / 'storage/app/private').mkdir(parents=True)
        self.candidate = self.root / 'candidate'
        (self.candidate / 'scripts').mkdir(parents=True)
        shutil.copyfile(SCRIPT.parent / 'preflight-instance.php', self.candidate / 'scripts/preflight-instance.php')
        (self.candidate / 'vendor').symlink_to(SCRIPT.parent.parent / 'vendor', target_is_directory=True)
        (self.candidate / 'config').mkdir()
        for name in ('auth.php', 'instance.php'):
            shutil.copyfile(SCRIPT.parent.parent / 'config' / name, self.candidate / 'config' / name)
        # Embedded keys usually live outside the application, as on the primary's host.
        self.keys = self.root / 'private-config/auth-manager/oauth'
        self.php = shutil.which('php')
        self.assertIsNotNone(self.php)

    def tearDown(self):
        self.workspace.cleanup()

    def write_keys(self, directory, private_mode=0o600):
        directory.mkdir(parents=True, exist_ok=True)
        (directory / 'oauth-private.key').write_text('synthetic private key')
        (directory / 'oauth-public.key').write_text('synthetic public key')
        (directory / 'oauth-private.key').chmod(private_mode)
        (directory / 'oauth-public.key').chmod(0o644)

    def preflight(self, environment, *sign_in, profile='vora'):
        (self.target / '.env').write_text(environment)
        env = {k: v for k, v in os.environ.items()
               if not k.startswith(('AUTH_', 'APP_PROFILE', 'MODULE_', 'PASSPORT_', 'DB_', 'APP_CONFIG_CACHE'))}
        result = subprocess.run([self.php, str(self.candidate / 'scripts/preflight-instance.php'),
                                 str(self.target), profile, *sign_in],
                                env=env, text=True, capture_output=True, check=False)
        # Nothing about the key directory's location reaches a public job log.
        self.assertNotIn(str(self.root), result.stdout + result.stderr)
        return result

    def embedded_env(self, keys=None):
        line = f'AUTH_MANAGER_EMBEDDED_KEYS_PATH={keys if keys is not None else self.keys}\n'
        return 'APP_PROFILE=vora\nAUTH_SIGN_IN=embedded\n' + line

    def test_the_embedded_primary_is_accepted_with_keys_outside_the_application(self):
        self.write_keys(self.keys)
        result = self.preflight(self.embedded_env(), 'embedded')
        self.assertEqual(result.returncode, 0, result.stderr)

    def test_the_default_key_directory_is_under_the_targets_storage(self):
        self.write_keys(self.target / 'storage/app/private/auth-manager/oauth')
        result = self.preflight('APP_PROFILE=vora\nAUTH_SIGN_IN=embedded\n', 'embedded')
        self.assertEqual(result.returncode, 0, result.stderr)

    def test_missing_or_exposed_embedded_keys_stop_the_release(self):
        cases = {
            'no keys': lambda: None,
            'no public key': lambda: (self.write_keys(self.keys), (self.keys / 'oauth-public.key').unlink()),
            'group-readable private key': lambda: self.write_keys(self.keys, 0o640),
            'group-writable private key': lambda: self.write_keys(self.keys, 0o620),
            'world-readable private key': lambda: self.write_keys(self.keys, 0o644),
            'relative key directory': lambda: self.write_keys(self.target / 'keys'),
        }
        for name, prepare in cases.items():
            with self.subTest(name):
                shutil.rmtree(self.keys.parent.parent, ignore_errors=True)
                prepare()
                environment = self.embedded_env('keys' if name == 'relative key directory' else None)
                result = self.preflight(environment, 'embedded')
                self.assertNotEqual(result.returncode, 0)
                self.assertIn('Live files were not changed', result.stderr)

    def test_the_sign_in_mode_must_be_the_environments(self):
        self.write_keys(self.keys)
        result = self.preflight(self.embedded_env(), 'provider')
        self.assertNotEqual(result.returncode, 0)
        self.assertIn("does not match the release environment's sign-in mode", result.stderr)
        result = self.preflight('APP_PROFILE=event\nAUTH_SIGN_IN=provider\n', 'embedded', profile='event')
        self.assertNotEqual(result.returncode, 0)

    def test_an_unsupported_expected_mode_is_refused(self):
        self.write_keys(self.keys)
        self.assertNotEqual(self.preflight(self.embedded_env(), 'local').returncode, 0)

    def test_provider_mode_needs_no_provider_keys(self):
        result = self.preflight('APP_PROFILE=event\nAUTH_SIGN_IN=provider\n', 'provider', profile='event')
        self.assertEqual(result.returncode, 0, result.stderr)

    def test_unpinned_database_needs_a_review_even_when_other_connections_are_utc(self):
        (self.target / 'config').mkdir()
        source = (SCRIPT.parent.parent / 'config/database.php').read_text()
        previous = self.target / 'config/database.php'
        env = 'APP_PROFILE=event\nAUTH_SIGN_IN=provider\nDB_CONNECTION=mysql\n'
        previous.write_text(source.replace("'timezone' => '+00:00',", '', 1))
        for value in ('', 'yes', 'empty'):
            (self.target / '.vora-utc-upgrade').write_text(value)
            result = self.preflight(env, 'provider', profile='event')
            self.assertNotEqual(result.returncode, 0, value)
            self.assertIn('docs/utc-upgrades.md', result.stderr)
        marker = self.target / '.vora-utc-upgrade'
        marker.write_text('reviewed\n')
        self.assertEqual(self.preflight(env, 'provider', profile='event').returncode, 0)
        marker.unlink()
        previous.write_text(source)
        self.assertEqual(self.preflight(env, 'provider', profile='event').returncode, 0)

    def test_uncached_utc_pin_must_belong_to_the_selected_connection_and_driver(self):
        (self.target / 'config').mkdir()
        previous = self.target / 'config/database.php'
        source = (SCRIPT.parent.parent / 'config/database.php').read_text()
        env = 'APP_PROFILE=vora\nAUTH_SIGN_IN=provider\nDB_CONNECTION=mariadb\n'
        default = "env('DB_CONNECTION', 'sqlite')"
        for old, new, accepted in (
                (default, default, True), (default, "'mariadb'", True),
                (default, "'mysql'", False), (default, "env('OLD_DRIVER', 'mysql')", False),
                ("'driver' => 'mariadb'", "'driver' => 'mysql'", False)):
            with self.subTest(new=new):
                self.assertIn(old, source)
                previous.write_text(source.replace(old, new))
                result = self.preflight(env)
                self.assertEqual(result.returncode == 0, accepted, result.stderr)

    def test_uncached_connection_url_must_keep_the_utc_pin_without_printing_values(self):
        (self.target / 'config').mkdir()
        previous = self.target / 'config/database.php'
        source = (SCRIPT.parent.parent / 'config/database.php').read_text()
        head, mariadb = source.split("'mariadb' => [", 1)
        standard = "'url' => env('DB_URL'),"
        self.assertIn(standard, mariadb)
        env = 'APP_PROFILE=vora\nAUTH_SIGN_IN=provider\nDB_CONNECTION=mariadb\n'
        literal = 'mariadb://example:synthetic-secret@database.example.test/example'
        for url, accepted in (
                (standard, True), ("'url' => env('DB_URL', null),", True), ('', True), ("'url' => null,", True),
                (f"'url' => '{literal}',", True),
                (f"'url' => '{literal}?timezone=-05:00',", False),
                (f"'url' => '{literal}?timezone=%2B00:00',", True),
                ("'url' => 'sqlite:///synthetic-secret.sqlite',", False),
                ("'url' => env('OLD_DATABASE_URL'),", False),
                (f"'url' => env('DB_URL', '{literal}?timezone=-05:00'),", False),
                ("'url' => env('DB_URL') ?: env('OLD_DATABASE_URL'),", False),
                (standard + " 'url' => null,", False)):
            with self.subTest(url=url):
                previous.write_text(head + "'mariadb' => [" + mariadb.replace(standard, url, 1))
                result = self.preflight(env)
                self.assertEqual(result.returncode == 0, accepted, result.stderr)
                self.assertNotIn('synthetic-secret', result.stdout + result.stderr)
                if not accepted:
                    self.assertIn('docs/utc-upgrades.md', result.stderr)

    def test_stale_cache_overrides_pinned_source_without_executing_php_or_printing_values(self):
        (self.target / 'config').mkdir()
        shutil.copyfile(SCRIPT.parent.parent / 'config/database.php', self.target / 'config/database.php')
        cache = self.target / 'bootstrap/cache/config.php'
        cache.parent.mkdir(parents=True)
        self.write_keys(self.keys)
        env = self.embedded_env() + 'DB_CONNECTION=mariadb\n'
        pinned = ("<?php return array ('database' => array ('default' => 'mariadb', 'connections' => "
                  "array ('mariadb' => array ('driver' => 'mariadb', 'url' => NULL, 'timezone' => '+00:00'))));")
        cache.write_text(pinned)
        result = self.preflight(env, 'embedded')
        self.assertEqual(result.returncode, 0, result.stderr)
        for stale in (pinned.replace('+00:00', '-05:00'), pinned.replace("'timezone'", "'other'"),
                      pinned.replace("'+00:00'", "env('SYNTHETIC_ZONE')"),
                      pinned.replace('NULL', "'mysql://database.example.test/example?timezone=-05:00'"),
                      pinned.replace("'default' => 'mariadb'", "'default' => 'mysql'"),
                      pinned.replace("'driver' => 'mariadb'", "'driver' => 'mysql'"),
                      "<?php exit('synthetic-secret');", "<?php return ['synthetic-secret'"):
            cache.write_text(stale)
            result = self.preflight(env, 'embedded')
            self.assertNotEqual(result.returncode, 0, stale)
            self.assertNotIn('synthetic-secret', result.stdout + result.stderr)
            self.assertIn('docs/utc-upgrades.md', result.stderr)

    def test_empty_mysql_install_requires_explicit_confirmation_and_url_overrides_are_checked(self):
        env = 'APP_PROFILE=vora\nAUTH_SIGN_IN=provider\nDB_CONNECTION=mysql\n'
        self.assertNotEqual(self.preflight(env).returncode, 0)
        marker = self.target / '.vora-utc-upgrade'
        marker.write_text('empty\n')
        self.assertEqual(self.preflight(env).returncode, 0)
        marker.write_text('reviewed\n')
        url = 'mysql://example:synthetic-secret@database.example.test/example'
        for invalid in (env.replace('mysql', 'sqlite') + f'DB_URL={url}\n',
                        env + f'DB_URL={url}?timezone=-05:00\n'):
            result = self.preflight(invalid)
            self.assertNotEqual(result.returncode, 0)
            self.assertNotIn('synthetic-secret', result.stdout + result.stderr)

    def test_the_cpanel_call_without_a_mode_is_unchanged(self):
        # publish-instance-remote.sh passes two arguments and checks no keys.
        result = self.preflight(self.embedded_env())
        self.assertEqual(result.returncode, 0, result.stderr)


if __name__ == '__main__':
    unittest.main()
