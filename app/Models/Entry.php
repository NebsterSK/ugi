<?php

namespace App\Models;

use Database\Factories\EntryFactory;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $internal_id
 * @property string $url
 * @property string $title
 * @property Carbon|null $seen_at
 * @property Carbon|null $favorited_at
 * @property bool $is_ignored
 * @property int $rooms
 * @property string $street
 * @property string $district
 * @property int $area
 * @property int $price
 * @property int $price_per_sqm
 * @property string|null $comment
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read bool $is_favorite
 * @property-read bool $is_price_per_sqm_extreme
 * @property-read string $price_per_sqm_background
 * @method static \Database\Factories\EntryFactory factory($count = null, $state = [])
 * @method static Builder<static>|Entry favorite()
 * @method static Builder<static>|Entry ignored()
 * @method static Builder<static>|Entry newModelQuery()
 * @method static Builder<static>|Entry newQuery()
 * @method static Builder<static>|Entry newState()
 * @method static Builder<static>|Entry notIgnored()
 * @method static Builder<static>|Entry query()
 * @method static Builder<static>|Entry seen()
 * @method static Builder<static>|Entry whereArea($value)
 * @method static Builder<static>|Entry whereComment($value)
 * @method static Builder<static>|Entry whereCreatedAt($value)
 * @method static Builder<static>|Entry whereDistrict($value)
 * @method static Builder<static>|Entry whereFavoritedAt($value)
 * @method static Builder<static>|Entry whereId($value)
 * @method static Builder<static>|Entry whereInternalId($value)
 * @method static Builder<static>|Entry whereIsIgnored($value)
 * @method static Builder<static>|Entry wherePrice($value)
 * @method static Builder<static>|Entry wherePricePerSqm($value)
 * @method static Builder<static>|Entry whereRooms($value)
 * @method static Builder<static>|Entry whereSeenAt($value)
 * @method static Builder<static>|Entry whereStreet($value)
 * @method static Builder<static>|Entry whereTitle($value)
 * @method static Builder<static>|Entry whereUpdatedAt($value)
 * @method static Builder<static>|Entry whereUrl($value)
 * @mixin \Eloquent
 */
class Entry extends Model
{
    /** @use HasFactory<EntryFactory> */
    use HasFactory;

    protected $casts = [
        'seen_at' => 'datetime:Y-m-d H:i:s',
        'favorited_at' => 'datetime:Y-m-d H:i:s',
        'is_ignored' => 'boolean',
    ];

    // Scopes

    /**
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function newState(Builder $query): void
    {
        $query->whereNull('seen_at')->whereNull('favorited_at')->where('is_ignored', false);
    }

    /**
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function seen(Builder $query): void
    {
        $query->whereNotNull('seen_at')->whereNull('favorited_at')->where('is_ignored', false);
    }

    /**
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function favorite(Builder $query): void
    {
        $query->whereNotNull('seen_at')->whereNotNull('favorited_at')->where('is_ignored', false);
    }

    /**
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function ignored(Builder $query): void
    {
        $query->where('is_ignored', true);
    }

    /**
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function notIgnored(Builder $query): void
    {
        $query->where('is_ignored', false);
    }

    // Accessors & Mutators

    /**
     * @return Attribute<bool, never>
     */
    public function isFavorite(): Attribute
    {
        return Attribute::make(get: function (): bool {
            return (bool) $this->favorited_at;
        });
    }

    /**
     * Background colour of the price per m2, from green for the cheapest to red for the most expensive of all not ignored entries.
     *
     * @return Attribute<string, never>
     */
    public function pricePerSqmBackground(): Attribute
    {
        return Attribute::make(get: function (): string {
            ['min' => $min, 'max' => $max] = self::pricePerSqmRange();

            $position = $max > $min ? ($this->price_per_sqm - $min) / ($max - $min) : 0;
            $hue = (int) round(120 * (1 - min(max($position, 0), 1)));

            return 'hsl('.$hue.', 70%, 82%)';
        });
    }

    /**
     * Whether the price per m2 is the lowest or the highest of all not ignored entries.
     *
     * @return Attribute<bool, never>
     */
    public function isPricePerSqmExtreme(): Attribute
    {
        return Attribute::make(get: function (): bool {
            return in_array($this->price_per_sqm, self::pricePerSqmRange(), true);
        });
    }

    // Methods

    /**
     * @return array{min: int, max: int}
     */
    public static function pricePerSqmRange(): array
    {
        return once(function (): array {
            $min = self::query()->notIgnored()->min('price_per_sqm');
            $max = self::query()->notIgnored()->max('price_per_sqm');

            return [
                'min' => is_numeric($min) ? (int) $min : 0,
                'max' => is_numeric($max) ? (int) $max : 0,
            ];
        });
    }
}
