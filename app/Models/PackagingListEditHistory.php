<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PackagingListEditHistory extends Model
{
    protected $fillable = [
        'packaging_list_id',
        'packing_number',
        'project_id',
        'actor_id',
        'actor_name',
        'change_reason',
        'before_snapshot',
        'after_snapshot',
        'downstream_evidence',
        'content_hash',
    ];

    protected $casts = [
        'before_snapshot' => 'array',
        'after_snapshot' => 'array',
        'downstream_evidence' => 'array',
    ];

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('Packaging-list edit history is immutable.'));
        static::deleting(fn () => throw new \LogicException('Packaging-list edit history is immutable.'));
    }

    public function packagingList(): BelongsTo
    {
        return $this->belongsTo(PackagingList::class);
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
