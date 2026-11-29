<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An article code (EAN or a shop's own number) that a shop prints for a product.
 * See the create_product_codes_table migration for why it is per shop.
 */
class ProductCode extends Model
{
    protected $fillable = ['product_id', 'shop_id', 'code'];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }
}
