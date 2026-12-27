import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import { mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { dirname, join, resolve } from 'node:path';
import { test } from 'node:test';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '../..');

void test('translated-text rejects words in JSX and accepts t(), symbols and code', () => {
    const directory = mkdtempSync(join(root, 'tools/oxlint/.translated-text-'));
    try {
        writeFileSync(join(directory, 'config.json'), JSON.stringify({
            jsPlugins: [{ name: 'vora', specifier: resolve(root, 'tools/oxlint/translated-text.mjs') }],
            categories: { correctness: 'off' },
            rules: { 'vora/translated-text': 'error' },
        }));
        writeFileSync(join(directory, 'fixture.tsx'), [
            'export const Text = () => <p>Hello</p>;',
            'export const Label = () => <button type="button" aria-label="Close" />;',
            'export const Template = ({ n }: { n: string }) => <img alt={`Photo of ${n}`} />;',
            'export const Fine = ({ n }: { n: string }) => <p className="flex" aria-label={t("Close")}>{n} · × <code>APP_NAME</code>{t("Hello")}</p>;',
        ].join('\n'));
        const result = spawnSync(
            join(root, 'node_modules/.bin/oxlint'),
            ['--config', join(directory, 'config.json'), '--format', 'json', join(directory, 'fixture.tsx')],
            { cwd: root, encoding: 'utf8', timeout: 30_000 },
        );
        assert.ifError(result.error);
        const lines = JSON.parse(result.stdout).diagnostics.map((diagnostic) => diagnostic.labels[0].span.line);
        assert.deepEqual(lines.toSorted((a, b) => a - b), [1, 2, 3]);
    } finally {
        rmSync(directory, { recursive: true, force: true });
    }
});
