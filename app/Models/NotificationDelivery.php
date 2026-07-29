<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * One row per notification that has been handed to the delivery layer. See
 * App\Services\NotificationDispatcher for how it is used.
 */
#[Fillable(['dedupe_key', 'notification', 'notifiable_type', 'notifiable_id'])]
class NotificationDelivery extends Model
{
    public const UPDATED_AT = null;

    /**
     * @return MorphTo<Model, self>
     */
    public function notifiable(): MorphTo
    {
        return $this->morphTo();
    }
}
