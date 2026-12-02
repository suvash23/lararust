<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LogBatch extends Model
{
    use HasUuids;

    protected $fillable = [
        'id',
        'filename',
        'source',
        'status',
        'total_bytes',
        'total_lines',
        'critical_count',
        'error_count',
        'warning_count',
        'info_count',
        'debug_count',
        'duration_us',
        'top_patterns',
    ];

    protected function casts(): array
    {
        return [
            'total_bytes' => 'integer',
            'total_lines' => 'integer',
            'critical_count' => 'integer',
            'error_count' => 'integer',
            'warning_count' => 'integer',
            'info_count' => 'integer',
            'debug_count' => 'integer',
            'duration_us' => 'integer',
            'top_patterns' => 'array',
        ];
    }

    public function entries(): HasMany
    {
        return $this->hasMany(LogEntry::class, 'batch_id');
    }

    public function durationMs(): float
    {
        return round($this->duration_us / 1000, 2);
    }

    public function throughputMbPerSec(): float
    {
        if ($this->duration_us <= 0) {
            return 0.0;
        }

        $seconds = $this->duration_us / 1_000_000;

        return round(($this->total_bytes / (1024 * 1024)) / $seconds, 2);
    }

    public function linesPerSec(): int
    {
        if ($this->duration_us <= 0) {
            return 0;
        }

        return (int) round($this->total_lines / ($this->duration_us / 1_000_000));
    }

    public function humanSize(): string
    {
        $bytes = $this->total_bytes;
        if ($bytes < 1024) {
            return $bytes.' B';
        }
        if ($bytes < 1024 * 1024) {
            return round($bytes / 1024, 1).' KB';
        }

        return round($bytes / (1024 * 1024), 2).' MB';
    }
}
