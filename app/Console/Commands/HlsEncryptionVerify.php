<?php

namespace App\Console\Commands;

use App\Services\Media\HlsInspection;
use Illuminate\Console\Command;

final class HlsEncryptionVerify extends Command
{
    protected $signature = 'media:hls-encryption:verify {ulid?} {--limit=5}';

    protected $description = 'Decrypt the first init and media segment of each encrypted rendition (read-only).';

    public function handle(HlsInspection $inspection): int
    {
        $verified = $failed = 0;
        foreach ($inspection->sample($this->option('limit'), $this->argument('ulid')) as $video) {
            $info = $inspection->metadata($video);
            if (in_array($info['method'], ['plain', 'unknown'], true)) {
                $this->line($video->ulid.' skipped '.$info['method']);

                continue;
            }
            $results = $info['method'] === 'encrypted' ? $inspection->verify($video) : [];
            if ($results === []) {
                $this->error("$video->ulid FAIL metadata or master playlist");
                $failed++;
            }
            foreach ($results as $path => $ok) {
                $this->line("$video->ulid $path ".($ok ? 'PASS' : 'FAIL'));
                $ok ? $verified++ : $failed++;
            }
        }
        if ($verified === 0) {
            $this->error('No encrypted renditions verified.');
        }

        return $failed || ! $verified ? self::FAILURE : self::SUCCESS;
    }
}
