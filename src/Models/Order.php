<?php

declare(strict_types=1);

namespace Kraite\Core\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Facades\DB;
use Kraite\Core\Abstracts\BaseModel;
use Kraite\Core\Concerns\Order\HandlesChanges;
use Kraite\Core\Concerns\Order\HasGetters;
use Kraite\Core\Concerns\Order\HasScopes;
use Kraite\Core\Concerns\Order\HasStatuses;
use Kraite\Core\Concerns\Order\HasTradingActions;
use Kraite\Core\Concerns\Order\InteractsWithApis;
use Kraite\Core\Support\Math;
use StepDispatcher\Models\Step;
use UnexpectedValueException;

/**
 * @property int $id
 * @property int $position_id
 * @property string|null $uuid
 * @property string|null $client_order_id
 * @property string $type
 * @property string|null $status
 * @property string|null $reference_status
 * @property string|null $reference_price
 * @property string|null $reference_quantity
 * @property string|null $original_price
 * @property string|null $original_quantity
 * @property string|null $exchange_order_id
 * @property string|null $quantity
 * @property string|null $price
 * @property string|null $filled_quantity
 * @property CarbonInterface|null $filled_at
 * @property string|null $side
 * @property string|null $position_side
 * @property-read Position|null $position
 * @property bool $is_algo
 *
 * @method \Kraite\Core\Models\ExchangeSymbol exchangeSymbol()
 */
final class Order extends BaseModel
{
    use HandlesChanges;
    use HasGetters;
    use HasScopes;
    use HasStatuses;
    use HasTradingActions;
    use InteractsWithApis;

    protected $casts = [
        'opened_at' => 'datetime',
        'filled_at' => 'datetime',

        'price' => 'string',
        'quantity' => 'string',
        'filled_quantity' => 'string',
        'reference_price' => 'string',
        'reference_quantity' => 'string',
        'original_price' => 'string',
        'original_quantity' => 'string',
        'is_algo' => 'boolean',
    ];

    /** Persist changes against current locked state so stale workers cannot regress execution. */
    public function save(array $options = []): bool
    {
        if (! $this->exists) {
            return parent::save($options);
        }

        return DB::transaction(function () use ($options): bool {
            Position::query()->whereKey($this->position_id)->lockForUpdate()->first();
            $current = self::query()->whereKey($this->getKey())->lockForUpdate()->firstOrFail();
            $changes = $this->getDirty();
            $this->setRawAttributes($current->getAttributes(), true);
            $this->forceFill($changes);

            return parent::save($options);
        });
    }

    /**
     * Atomically claim an order slot and persist the order.
     *
     * The parent position lock serializes the observer's active-order count
     * with the insert across every worker and database connection.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function createForPosition(array $attributes): self
    {
        return DB::transaction(function () use ($attributes): self {
            $position = Position::query()
                ->whereKey($attributes['position_id'] ?? null)
                ->lockForUpdate()
                ->first();

            $order = new self;
            $order->fill($attributes);

            if ($position !== null) {
                $order->setRelation('position', $position);
            }

            $order->save();

            return $order;
        });
    }

    public function steps()
    {
        return $this->morphMany(Step::class, 'relatable');
    }

    /**
     * Record cumulative execution independently of placement intent. The
     * conditional write protects against stale REST responses and workers.
     * State/price saves still own observer dispatch and updated_at.
     */
    public function recordFilledQuantity(mixed $quantity): void
    {
        if (! is_numeric($quantity) || Math::lt((string) $quantity, '0')) {
            return;
        }

        $quantity = Math::add((string) $quantity, '0', 8);
        self::query()->whereKey($this->id)
            ->where(fn ($query) => $query->whereNull('filled_quantity')->orWhere('filled_quantity', '<', $quantity))
            ->toBase()->update(['filled_quantity' => $quantity]);

        $this->filled_quantity = self::query()->whereKey($this->id)->value('filled_quantity');
        $this->syncOriginalAttribute('filled_quantity');
    }

    /** Refresh execution truth before sizing a replacement or closing order. */
    public function refreshFilledQuantity(): void
    {
        if ($this->exchange_order_id === null || $this->is_algo) {
            return;
        }

        $response = $this->apiQuery();
        $quantity = $response->result['executed_quantity'] ?? null;

        if (! is_numeric($quantity) || Math::lt((string) $quantity, '0')) {
            throw new UnexpectedValueException("Executed quantity unavailable for order #{$this->id}.");
        }

        $this->recordFilledQuantity($quantity);
    }

    public function apiRequestLogs()
    {
        return $this->morphMany(ApiRequestLog::class, 'relatable');
    }

    /**
     * @return BelongsTo<Position, $this>
     */
    public function position(): BelongsTo
    {
        return $this->belongsTo(Position::class);
    }

    public function ordersHistory()
    {
        return $this->hasMany(self::class, 'order_id');
    }

    public function apiSnapshots(): MorphMany
    {
        return $this->morphMany(ApiSnapshot::class, 'responsable');
    }

    public function getPriceAttribute($value): ?string
    {
        return $value === null ? null : $this->removeTrailingZeros($value);
    }

    public function getQuantityAttribute($value): ?string
    {
        return $value === null ? null : $this->removeTrailingZeros($value);
    }

    public function getOriginalPriceAttribute($value): ?string
    {
        return $value === null ? null : $this->removeTrailingZeros($value);
    }

    public function getOriginalQuantityAttribute($value): ?string
    {
        return $value === null ? null : $this->removeTrailingZeros($value);
    }

    /**
     * Trim the decimal tail of a DECIMAL(20,8) string coming off the DB.
     *
     * Kept as a pure string operation: casting through `(float)` introduces
     * IEEE-754 round-trip artifacts on large integer-ish quantities (e.g.
     * `692672.00000000` printed back as `692672.0000000001`), which leaks
     * into the UI as a phantom drift between our DB and the exchange.
     */
    private function removeTrailingZeros(mixed $value): string
    {
        $str = (string) $value;

        if (! str_contains($str, '.')) {
            return $str;
        }

        return mb_rtrim(mb_rtrim($str, '0'), '.');
    }
}
