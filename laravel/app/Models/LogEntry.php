<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LogEntry extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'batch_id',
        'line_number',
        'level',
        'channel',
        'logged_at',
        'signature',
        'message',
        'raw_line',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'line_number' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(LogBatch::class, 'batch_id');
    }

    /**
     * Filter entries by level, channel, normalized signature, or search term.
     *
     * @param  array{level?: ?string, channel?: ?string, signature?: ?string, q?: ?string}  $filters
     */
    public function scopeFilter(Builder $query, array $filters): Builder
    {
        $level = strtoupper(trim((string) ($filters['level'] ?? '')));
        if ($level !== '' && $level !== 'ALL') {
            $query->where('level', $level);
        }

        $channel = trim((string) ($filters['channel'] ?? ''));
        if ($channel !== '' && $channel !== 'ALL') {
            $query->where('channel', $channel);
        }

        $signature = trim((string) ($filters['signature'] ?? ''));
        if ($signature !== '') {
            $query->where('signature', $signature);
        }

        $search = trim((string) ($filters['q'] ?? ''));
        if ($search !== '') {
            $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $search).'%';
            $query->where(function (Builder $sub) use ($like): void {
                $sub->where('message', 'like', $like)
                    ->orWhere('raw_line', 'like', $like)
                    ->orWhere('signature', 'like', $like);
            });
        }

        return $query;
    }
}
