<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** アプリ内のお知らせ 1 つ（docs/06 §7）。メールなどアプリの外には送らない */
class Notification extends Model
{
    public const LEVEL_INFO = 'info';

    public const LEVEL_WARN = 'warn';

    public const LEVEL_DANGER = 'danger';

    public const LEVEL_LABELS = [self::LEVEL_INFO => '知らせ', self::LEVEL_WARN => '注意', self::LEVEL_DANGER => '重い'];

    protected $guarded = [];

    protected function casts(): array
    {
        return ['read_at' => 'datetime'];
    }

    public function portfolio(): BelongsTo
    {
        return $this->belongsTo(Portfolio::class);
    }

    /** 本番に関係するもの（口座全体のもの・本番の運用のもの）。確かめ用の運用のものは入れない */
    public function scopeLive(Builder $q): void
    {
        $q->where(fn ($w) => $w->whereNull('portfolio_id')->orWhereIn('portfolio_id', Portfolio::where('kind', Portfolio::KIND_LIVE)->select('id')));
    }

    /** 確かめ用の運用（replay・trial）のもの */
    public function scopeTest(Builder $q): void
    {
        $q->whereIn('portfolio_id', Portfolio::where('kind', '!=', Portfolio::KIND_LIVE)->select('id'));
    }

    public function scopeUnread(Builder $q): void
    {
        $q->whereNull('read_at');
    }
}
