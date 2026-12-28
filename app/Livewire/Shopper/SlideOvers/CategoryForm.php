<?php

declare(strict_types=1);

namespace App\Livewire\Shopper\SlideOvers;

use App\Livewire\Shopper\SchemaFields;
use App\Models\Category;
use Closure;
use Filament\Forms\Components\Select;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;

/**
 * Shopper offered a category itself, and everything under it, as its parent. Saved that way the
 * whole branch hung under itself and left the category tree.
 */
class CategoryForm extends \Shopper\Livewire\SlideOvers\CategoryForm
{
    public function form(Schema $schema): Schema
    {
        $schema = parent::form($schema);

        foreach (SchemaFields::named($schema, 'parent_id') as $field) {
            if ($field instanceof Select) {
                $field
                    ->relationship('parent', 'name', fn (Builder $query): Builder => $query
                        ->where('is_enabled', true)
                        ->whereNotIn('id', $this->ownBranch()))
                    ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                        if (filled($value) && in_array((int) $value, $this->ownBranch(), true)) {
                            $fail('Kategori tidak bisa berada di dalam dirinya sendiri atau subkategorinya.');
                        }
                    });
            }
        }

        return $schema;
    }

    /**
     * The category and everything under it, also where an older save already made a circle.
     *
     * @return list<int>
     */
    private function ownBranch(): array
    {
        $branch = [];
        $level = array_filter([(int) $this->category->id]);

        while ($level !== []) {
            $branch = [...$branch, ...$level];
            $level = Category::query()->whereIn('parent_id', $level)->whereNotIn('id', $branch)->pluck('id')->map(intval(...))->all();
        }

        return $branch;
    }
}
