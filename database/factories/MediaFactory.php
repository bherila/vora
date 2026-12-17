<?php

namespace Database\Factories;

use App\Enums\Audience;
use App\Enums\MediaPurpose;
use App\Enums\MediaType;
use App\Enums\ModerationStatus;
use App\Models\Media;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Media>
 */
class MediaFactory extends Factory
{
    protected $model = Media::class;

    public function definition(): array
    {
        $ulid = (string) Str::ulid();
        $type = MediaType::Photo;

        return [
            'user_id' => User::factory(),
            'ulid' => $ulid,
            'type' => $type,
            'purpose' => MediaPurpose::Gallery,
            'disk' => $type->disk(),
            'object_key' => 'uploads/0/'.$ulid.'.jpg',
            'original_filename' => fake()->word().'.jpg',
            'mime_type' => 'image/jpeg',
            'size_bytes' => fake()->numberBetween(10_000, 5_000_000),
            'title' => fake()->optional()->sentence(3),
            'upload_status' => 'ready',
            'audience' => Audience::Everyone,
            'discoverable' => true,
            'moderation_status' => ModerationStatus::Pending,
        ];
    }

    public function audience(Audience $audience): static
    {
        return $this->state(fn (): array => ['audience' => $audience]);
    }

    public function profilePicture(): static
    {
        return $this->state(fn (): array => [
            'purpose' => MediaPurpose::ProfilePicture,
            'title' => 'Profile picture',
        ]);
    }

    public function video(): static
    {
        return $this->state(function (): array {
            $type = MediaType::Video;

            return [
                'type' => $type,
                'purpose' => MediaPurpose::Gallery,
                'disk' => $type->disk(),
                'mime_type' => 'video/mp4',
                'object_key' => 'uploads/0/'.(string) Str::ulid().'.mp4',
                'original_filename' => fake()->word().'.mp4',
            ];
        });
    }

    /**
     * Link-only: discoverable off, audience unchanged (Everyone by default).
     */
    public function unlisted(): static
    {
        return $this->state(fn (): array => ['discoverable' => false]);
    }

    /**
     * A video awaiting review whose review copy has been made (moments after
     * its upload completes): it is listed for review and transcoded from it.
     */
    public function preparedForReview(): static
    {
        return $this->state(fn (array $attributes): array => [
            'reviewed_object_key' => 'videos/0/'.pathinfo((string) $attributes['object_key'], PATHINFO_BASENAME),
        ]);
    }

    public function pendingUpload(): static
    {
        return $this->state(fn (): array => ['upload_status' => 'pending', 'size_bytes' => null]);
    }

    public function approved(): static
    {
        return $this->state(fn (): array => ['moderation_status' => ModerationStatus::Approved]);
    }

    public function rejected(): static
    {
        return $this->state(fn (): array => ['moderation_status' => ModerationStatus::Rejected]);
    }

    /**
     * Uploaded privately and not submitted yet: "Only me", unlisted, not
     * announced (docs/media/upload-draft-review.md).
     */
    public function unsubmitted(): static
    {
        return $this->state(fn (): array => [
            'audience' => Audience::SpecificPeople,
            'discoverable' => false,
            'announce_on_approval' => false,
            'submitted_at' => null,
        ]);
    }
}
