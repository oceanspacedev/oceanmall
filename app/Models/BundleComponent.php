<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Unguarded;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * One SKU a bundle consists of, and how many of it are in one bundle. A SKU
 * with at least one row is a bundle; one component of quantity 1 makes two
 * SKUs share one stock. Written by App\Actions\Product\SaveBundle only.
 *
 * @property string $bundle_type
 * @property int $bundle_id
 * @property string $component_type
 * @property int $component_id
 * @property int $quantity
 */
#[Unguarded]
final class BundleComponent extends Model
{
    protected $table = 'bundle_components';

    /** @return MorphTo<Model, $this> */
    public function bundle(): MorphTo
    {
        return $this->morphTo();
    }

    /** @return MorphTo<Model, $this> */
    public function component(): MorphTo
    {
        return $this->morphTo();
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'bundle_id' => 'integer',
            'component_id' => 'integer',
            'quantity' => 'integer',
        ];
    }
}
