<?php

namespace App\Console\Commands;

use App\Services\Media\HlsInspection;
use Illuminate\Console\Command;

final class HlsEncryptionStatus extends Command
{
    protected $signature = 'media:hls-encryption:status {--limit=100}';

    protected $description = 'Count the encryption states and wrapping key IDs of resolved videos (read-only).';

    public function handle(HlsInspection $inspection): int
    {
        $counts = ['plain' => 0, 'encrypted' => 0, 'unknown' => 0, 'unreadable' => 0];
        foreach ($inspection->sample($this->option('limit')) as $video) {
            $info = $inspection->metadata($video);
            $counts[$info['method']]++;
            if (isset($info['kek'])) {
                $label = 'KEK '.$info['kek'];
                $counts[$label] = ($counts[$label] ?? 0) + 1;
            }
        }
        foreach ($counts as $name => $count) {
            $this->line("$name $count");
        }

        return $counts['unreadable'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
