<?php

namespace App\Models;

use App\Enums\UploadDestinationKind;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An upload session: the browser's batch id and the destination its files
 * are meant for (docs/media/upload-draft-review.md). Owned by one account;
 * the same id from another account is another batch.
 */
class UploadBatch extends Model
{
    protected $attributes = ['discarded' => false];

    protected $fillable = ['batch', 'destination_kind', 'event_id', 'library_collection_id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'discarded' => 'boolean',
            'destination_kind' => UploadDestinationKind::class,
            'event_id' => 'integer',
            'library_collection_id' => 'integer',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Event, $this> */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    /** @return BelongsTo<LibraryCollection, $this> */
    public function collection(): BelongsTo
    {
        return $this->belongsTo(LibraryCollection::class, 'library_collection_id');
    }
}
