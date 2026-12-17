<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One successful Submit call, kept so a retry with its request id replays its result. */
class UploadSubmitRequest extends Model
{
    protected $fillable = ['request_id', 'batch', 'fingerprint', 'response'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['response' => 'array'];
    }
}
