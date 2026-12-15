<?php

namespace App\Models;

use App\Support\ImageVariants;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

class Project extends Model
{
    protected $fillable = [
        'project_category_id', 'slug', 'title', 'title_ar', 'category', 'category_ar',
        'description', 'description_ar', 'image', 'image_variants', 'tags', 'tags_ar',
        'sort_order', 'is_active',
    ];

    protected $casts = [
        'tags' => 'array',
        'tags_ar' => 'array',
        'is_active' => 'boolean',
    ];

    public function projectCategory(): BelongsTo
    {
        return $this->belongsTo(ProjectCategory::class);
    }

    protected function image(): Attribute
    {
        return Attribute::make(
            get: function (?string $value) {
                if (! $value) {
                    return null;
                }
                if (str_starts_with($value, 'http://') || str_starts_with($value, 'https://')) {
                    return $value;
                }

                return Storage::disk('public')->url($value);
            },
        );
    }

    /** Stored as disk paths; served as {width, height, webp: {400: url, ...}, avif: {...}}. */
    protected function imageVariants(): Attribute
    {
        return Attribute::make(
            get: fn (?string $value) => ImageVariants::toUrls($value ? json_decode($value, true) : null),
            set: fn (?array $value) => $value ? json_encode($value) : null,
        );
    }

    /** @return array<string,mixed>|null the stored disk paths, for deleting old variants */
    public function rawImageVariants(): ?array
    {
        $raw = $this->getRawOriginal('image_variants');

        return $raw ? json_decode($raw, true) : null;
    }
}
