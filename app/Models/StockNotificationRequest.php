<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\StockNotificationRequestFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A standing request to be told when a product comes back into stock.
 */
#[Fillable(['user_id', 'product_id'])]
class StockNotificationRequest extends Model
{
    /** @use HasFactory<StockNotificationRequestFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'notified_at' => 'datetime',
            'cycle' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<User, self>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Product, self>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function isPending(): bool
    {
        return $this->notified_at === null;
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopePending(Builder $query): void
    {
        $query->whereNull('notified_at');
    }

    /**
     * Identifies one notification for one subscription cycle. Feeding this to
     * NotificationDispatcher is what makes "the same request must not produce
     * duplicate notifications" true even when the queued job is retried.
     */
    public function dedupeKey(): string
    {
        return "stock.restocked:request:{$this->id}:cycle:{$this->cycle}";
    }
}
