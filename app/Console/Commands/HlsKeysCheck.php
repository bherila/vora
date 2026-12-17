<?php

namespace App\Console\Commands;

use App\Services\Media\HlsInspection;
use App\Services\Media\HlsService;
use Illuminate\Console\Command;

final class HlsKeysCheck extends Command
{
    protected $signature = 'media:hls-keys:check {--limit=100}';

    protected $description = 'Check whether the deployed HLS key set unwraps sampled encrypted videos (read-only).';

    public function handle(HlsInspection $inspection, HlsService $hls): int
    {
        $checked = $failed = 0;
        foreach ($inspection->sample($this->option('limit')) as $video) {
            $info = $inspection->metadata($video);
            if ($info['method'] === 'unreadable') {
                $this->error("$video->ulid unreadable metadata");
                $failed++;
            } elseif (isset($info['dk'], $info['kek'])) {
                $checked++;
                $kek = $info['kek'];
                if (! isset(config('media.hls_keks')[$kek])) {
                    $this->error("$video->ulid missing KEK $kek");
                    $failed++;
                } elseif ($hls->dataKey($video, $info['dk'], readOnly: true, expectedKek: $kek) === null) {
                    $this->error("$video->ulid unwrap failed for KEK $kek");
                    $failed++;
                }
            }
        }
        $this->line("Checked $checked encrypted videos. Failures $failed.");

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
