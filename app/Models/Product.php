<?php

namespace App\Models;

use Database\Factories\ProductFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

class Product extends Model implements HasMedia
{
    /** @use HasFactory<ProductFactory> */
    use HasFactory;

    use InteractsWithMedia;

    protected $fillable = [
        'name',
        'category_id',
        'unit_id',
        'shop_id',
        'count',
        'product_group_id',
        'grouped_at',
        'shoplist',
        'favorite',
    ];

    protected $casts = [
        'grouped_at' => 'datetime',
        'shoplist' => 'boolean',
        'favorite' => 'boolean',
    ];

    protected static function booted(): void
    {
        // A group set or cleared by hand is a decision: mark it, so the
        // automatic grouping never comes back and overrides it.
        static::saving(function (Product $product): void {
            if ($product->isDirty('product_group_id') && ! $product->isDirty('grouped_at')
                && ($product->exists || $product->product_group_id !== null)) {
                $product->grouped_at = now();
            }
        });
    }

    public function category(): BelongsTo
    {
        return $this->BelongsTo(Category::class);
    }

    public function unit(): BelongsTo
    {
        return $this->BelongsTo(Unit::class);
    }

    /** What this product is across shops — see ProductGroup. */
    public function group(): BelongsTo
    {
        return $this->belongsTo(ProductGroup::class, 'product_group_id');
    }

    /** Article codes shops print for this product (EAN or their own numbers). */
    public function codes(): HasMany
    {
        return $this->hasMany(ProductCode::class);
    }
}
