<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * What a product is, whatever the shop calls it — "Bananas" for BANAANI,
 * Banaani Chiquita and Luomubanaani. The shopping list predicts per group.
 *
 * @property int $id
 * @property string $name
 */
class ProductGroup extends Model
{
    protected $fillable = ['name'];

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    /** An existing group by name, case ignored, or a new one. */
    public static function named(string $name): self
    {
        $name = trim($name);

        return self::whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->first()
            ?? self::create(['name' => $name]);
    }
}
