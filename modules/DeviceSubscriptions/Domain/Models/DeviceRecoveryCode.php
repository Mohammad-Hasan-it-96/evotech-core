<?php

namespace Modules\DeviceSubscriptions\Domain\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A one-time code that makes the phone that sends it the main phone of this shop
 * (ADR 0011, 5c). Only the newest code of a shop counts; see the migration header for
 * what is stored and why.
 *
 * @property int $id
 * @property int $device_business_id
 * @property string $code_hash
 * @property Carbon $expires_at
 * @property Carbon|null $used_at
 * @property string|null $used_by_device_id
 * @property string|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read DeviceBusiness $business
 */
class DeviceRecoveryCode extends Model
{
    /** One day: a shop often reads the message from support hours later. */
    public const LIFETIME_HOURS = 24;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'device_business_id',
        'code_hash',
        'expires_at',
        'used_at',
        'used_by_device_id',
        'created_by',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = ['code_hash'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'used_at' => 'datetime',
        ];
    }

    /** Nobody has used it yet, and its time is not over. */
    public function isOpen(): bool
    {
        return $this->used_at === null && $this->expires_at->isFuture();
    }

    /** This phone used the code a few minutes ago, so it may be asking again. */
    public function wasJustUsedBy(string $deviceId): bool
    {
        return $this->used_by_device_id === $deviceId
            && $this->used_at !== null
            && $this->used_at->isAfter(Carbon::now()->subMinutes(DeviceSeat::REPEAT_MINUTES));
    }

    /**
     * @return BelongsTo<DeviceBusiness, $this>
     */
    public function business(): BelongsTo
    {
        return $this->belongsTo(DeviceBusiness::class, 'device_business_id');
    }
}
