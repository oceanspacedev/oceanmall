<?php

declare(strict_types=1);

namespace App\Actions\Product;

use App\Livewire\Shopper\Bundles\BundleSkus;
use App\Models\BundleComponent;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Stock\BundleChanged;
use App\Stock\BundleContents;
use App\Stock\BundleItem;
use App\Stock\BundleRefused;
use App\Support\BundleContentsText;
use App\Support\StockLock;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Links bundles from a CSV (App\Actions\Product\BundleCsv): the rows of one
 * sku_bundle become its contents, replacing what it held. All or nothing:
 * one row staff must fix, or one bundle SaveBundle refuses, stores nothing.
 *
 * check() reads the file and tries every bundle it changes in a transaction
 * it rolls back, so staff see every error and what the file changes before
 * they confirm; apply() stores it while the store still is as check() read,
 * compared again once every row it touches is held. The file is judged by
 * the store it leaves: the bundles it changes lose their links first, then
 * each is saved, so a SKU taken out of one bundle may become one itself.
 */
final class ImportBundles
{
    public function check(string $csv): BundleImport
    {
        $plan = $this->plan($csv);

        return $plan instanceof BundleImport ? $plan : $this->save($plan, null, commit: false);
    }

    /**
     * Stores nothing when the file or the store changed since check() gave
     * $fingerprint: the result is then the summary as the store is now.
     */
    public function apply(string $csv, string $fingerprint, ?int $userId): BundleImport
    {
        $plan = $this->plan($csv);

        if ($plan instanceof BundleImport || $plan['fingerprint'] !== $fingerprint) {
            return $plan instanceof BundleImport ? $plan : $this->result($plan, [], applied: false);
        }

        return $this->save($plan, $userId, commit: true);
    }

    /**
     * @return BundleImport|array{bundles: array<string, array{sku: Product|ProductVariant, label: string, rows: list<int>, components: list<array{type: string, id: int, quantity: int}>, status: 'new'|'changed'|'unchanged', own: int}>, fingerprint: string}
     */
    private function plan(string $csv): BundleImport|array
    {
        $read = BundleCsv::read($csv);

        if ($read['error'] !== null) {
            return new BundleImport([['rows' => [], 'message' => $read['error']]]);
        }

        $found = $this->skus(collect($read['rows'])->flatMap(static fn (array $row): array => [$row['bundle'], $row['component']]));
        $errors = [];
        $bundles = [];
        $fail = static function (int $row, string $message) use (&$errors): void {
            $errors[$message][] = $row;
        };

        foreach ($read['rows'] as $number => $row) {
            $bundle = $this->resolve($row['bundle'], 'sku_bundle', $found, $number, $fail);
            $component = $this->resolve($row['component'], 'sku_isi', $found, $number, $fail);
            $quantity = preg_match('/^\d{1,9}$/', $row['quantity']) === 1 ? (int) $row['quantity'] : 0;

            if ($quantity < 1 || $quantity > SaveBundle::MAX_QUANTITY) {
                $fail($number, sprintf('jumlah harus bilangan bulat 1 sampai %d, bukan "%s".', SaveBundle::MAX_QUANTITY, $row['quantity']));
            }

            if ($bundle === null) {
                continue;
            }

            $key = BundleSkus::key($bundle);
            $bundles[$key] ??= ['sku' => $bundle, 'label' => $row['bundle'], 'rows' => [], 'components' => [], 'seen' => []];
            $bundles[$key]['rows'][] = $number;

            if ($component === null) {
                continue;
            }

            $componentKey = BundleSkus::key($component);

            if (isset($bundles[$key]['seen'][$componentKey])) {
                $fail($number, sprintf('SKU isi "%s" sudah ada di baris %d untuk bundle "%s".', $row['component'], $bundles[$key]['seen'][$componentKey], $row['bundle']));

                continue;
            }

            $bundles[$key]['seen'][$componentKey] = $number;
            $bundles[$key]['components'][] = ['type' => $component->getMorphClass(), 'id' => (int) $component->getKey(), 'quantity' => $quantity];
        }

        foreach ($bundles as $bundle) {
            if (count($bundle['seen']) > SaveBundle::MAX_COMPONENTS) {
                foreach ($bundle['rows'] as $number) {
                    $fail($number, sprintf('Bundle "%s" punya %d isi; paling banyak %d.', $bundle['label'], count($bundle['seen']), SaveBundle::MAX_COMPONENTS));
                }
            }
        }

        if ($errors !== []) {
            return new BundleImport(self::errors($errors));
        }

        return $this->compare(array_map(static function (array $bundle): array {
            unset($bundle['seen']);

            return $bundle;
        }, $bundles));
    }

    /**
     * What each bundle holds now, and whether the file changes it.
     *
     * @param  array<string, array{sku: Product|ProductVariant, label: string, rows: list<int>, components: list<array{type: string, id: int, quantity: int}>}>  $bundles
     */
    private function compare(array $bundles): array
    {
        $current = BundleComponent::query()
            ->toBase()
            ->where(static function ($query) use ($bundles): void {
                foreach (collect($bundles)->groupBy(static fn (array $bundle): string => $bundle['sku']->getMorphClass()) as $type => $ofType) {
                    $query->orWhere(static fn ($held) => $held->where('bundle_type', $type)->whereIn('bundle_id', $ofType->map(static fn (array $bundle): int => (int) $bundle['sku']->getKey())->all()));
                }
            })
            ->get(['bundle_type', 'bundle_id', 'component_type', 'component_id', 'quantity'])
            ->groupBy(static fn (object $row): string => $row->bundle_type.':'.$row->bundle_id)
            ->map(static fn (Collection $rows): array => $rows->map(static fn (object $row): array => [
                'type' => (string) $row->component_type,
                'id' => (int) $row->component_id,
                'quantity' => (int) $row->quantity,
            ])->all());

        foreach ($bundles as $key => $bundle) {
            $before = self::sorted($current->get($key, []));
            $bundles[$key]['current'] = $before;
            $bundles[$key]['status'] = match (true) {
                $before === [] => 'new',
                $before === self::sorted($bundle['components']) => 'unchanged',
                default => 'changed',
            };
        }

        // Every save clears the SKU's own units above zero (SaveBundle), a
        // bundle's too: an order placed before it was linked and cancelled
        // after gave its units back to the SKU itself.
        $own = collect($bundles)
            ->reject(static fn (array $bundle): bool => $bundle['status'] === 'unchanged')
            ->groupBy(static fn (array $bundle): string => $bundle['sku']->getMorphClass())
            ->flatMap(static fn (Collection $ofType, string $type): array => collect(BundleSkus::ownStocks($type, $ofType->map(static fn (array $bundle): int => (int) $bundle['sku']->getKey())->values()->all()))
                ->mapWithKeys(static fn (int $units, int $id): array => [$type.':'.$id => $units])
                ->all());

        foreach ($bundles as $key => $bundle) {
            $bundles[$key]['own'] = (int) $own->get($key, 0);
        }

        ksort($bundles);

        return [
            'bundles' => $bundles,
            'fingerprint' => hash('sha256', (string) json_encode(array_map(static fn (array $bundle): array => [
                $bundle['current'],
                self::sorted($bundle['components']),
                $bundle['own'],
            ], $bundles))),
        ];
    }

    /**
     * Saves the bundles the file changes in one transaction, after holding
     * every stock row they touch in one go (StockLock's order), so each
     * SaveBundle finds its rows held already. Once held, the store is read
     * again: when it is not what the plan read (an order took own units, a
     * bundle changed), nothing is stored and the result is the summary as
     * the store is now. Then the bundles lose their links, so each save
     * judges the store as the file leaves it, and each is saved.
     *
     * @param  array{bundles: array<string, array{sku: Product|ProductVariant, label: string, rows: list<int>, components: list<array{type: string, id: int, quantity: int}>, current: list<array{type: string, id: int, quantity: int}>, status: string, own: int}>, fingerprint: string}  $plan
     */
    private function save(array $plan, ?int $userId, bool $commit): BundleImport
    {
        $bundles = array_filter($plan['bundles'], static fn (array $bundle): bool => $bundle['status'] !== 'unchanged');

        if ($bundles === []) {
            return $this->result($plan, [], applied: $commit);
        }

        $refusals = [];
        DB::beginTransaction();

        try {
            StockLock::hold($this->stockRows($bundles));
            $held = $this->compare($plan['bundles']);

            if ($held['fingerprint'] !== $plan['fingerprint']) {
                DB::rollBack();

                return $this->result($held, [], applied: false);
            }

            $this->unlink($bundles);

            foreach ($bundles as $key => $bundle) {
                try {
                    // What went, not what was read: a cancelled order can give the SKU units back in between.
                    $plan['bundles'][$key]['own'] = resolve(SaveBundle::class)->handle($bundle['sku'], $bundle['components'], $userId);
                } catch (BundleRefused $refused) {
                    $refusals[] = ['rows' => $bundle['rows'], 'message' => $refused->getMessage()];
                }
            }
        } catch (BundleChanged) {
            // A bundle changed while its rows were waited for.
            DB::rollBack();

            return $this->result($this->compare($plan['bundles']), [], applied: false);
        } catch (Throwable $e) {
            DB::rollBack();

            throw $e;
        }

        $applied = $commit && $refusals === [];
        $applied ? DB::commit() : DB::rollBack();

        return $this->result($plan, $refusals, applied: $applied);
    }

    /**
     * Drops the links of the bundles the file changes, inside save()'s
     * transaction once their rows are held.
     *
     * @param  array<string, array{sku: Product|ProductVariant}>  $bundles
     */
    private function unlink(array $bundles): void
    {
        foreach (collect($bundles)->groupBy(static fn (array $bundle): string => $bundle['sku']->getMorphClass()) as $type => $ofType) {
            BundleComponent::query()
                ->where('bundle_type', $type)
                ->whereIn('bundle_id', $ofType->map(static fn (array $bundle): int => (int) $bundle['sku']->getKey())->all())
                ->delete();
        }
    }

    /**
     * The bundles, what they hold now and will hold, and the bundles that
     * hold one of them.
     *
     * @param  array<string, array{sku: Product|ProductVariant, components: list<array{type: string, id: int}>, current: list<array{type: string, id: int}>}>  $bundles
     * @return list<Model>
     */
    private function stockRows(array $bundles): array
    {
        $skus = collect($bundles)->flatMap(static fn (array $bundle): array => [
            ['type' => $bundle['sku']->getMorphClass(), 'id' => (int) $bundle['sku']->getKey()],
            ...$bundle['components'],
            ...$bundle['current'],
        ]);

        $holders = BundleComponent::query()
            ->toBase()
            ->where(static function ($query) use ($bundles): void {
                foreach (collect($bundles)->groupBy(static fn (array $bundle): string => $bundle['sku']->getMorphClass()) as $type => $ofType) {
                    $query->orWhere(static fn ($held) => $held->where('component_type', $type)->whereIn('component_id', $ofType->map(static fn (array $bundle): int => (int) $bundle['sku']->getKey())->all()));
                }
            })
            ->get(['bundle_type', 'bundle_id'])
            ->map(static fn (object $row): array => ['type' => (string) $row->bundle_type, 'id' => (int) $row->bundle_id]);

        return $skus->concat($holders)
            ->unique(static fn (array $sku): string => $sku['type'].':'.$sku['id'])
            ->map(static function (array $sku): Model {
                $class = Relation::getMorphedModel($sku['type']) ?? $sku['type'];

                return (new $class)->forceFill([(new $class)->getKeyName() => $sku['id']]);
            })
            ->values()
            ->all();
    }

    /**
     * Every product and variant holding one of these SKUs, as stored: a SKU
     * matches exactly, so "set-10" is not "SET-10" on any database, and a
     * barcode is text: "0", "001" and "1" are three SKUs ("1" stands as the
     * key 1 in $found, which a lookup by "1" finds).
     *
     * @param  Collection<int, string>  $skus
     * @return array<string, list<Product|ProductVariant>>
     */
    private function skus(Collection $skus): array
    {
        $found = [];

        foreach ($skus->reject(static fn (string $sku): bool => $sku === '')->uniqueStrict()->chunk(500) as $chunk) {
            $values = $chunk->values()->all();
            $models = ProductVariant::query()->withoutEagerLoads()->with('product:id,name')->whereHas('product')->whereIn('sku', $values)->get()
                ->concat(Product::query()->withoutEagerLoads()->withCount('variants')->whereIn('sku', $values)->get());

            foreach ($models as $model) {
                if (in_array($model->sku, $values, true)) {
                    $found[$model->sku][] = $model;
                }
            }
        }

        return $found;
    }

    /**
     * @param  array<string, list<Product|ProductVariant>>  $found
     * @param  callable(int, string): void  $fail
     */
    private function resolve(string $sku, string $column, array $found, int $row, callable $fail): Product|ProductVariant|null
    {
        $models = $found[$sku] ?? [];
        $label = $column === 'sku_bundle' ? 'SKU bundle' : 'SKU isi';

        // A product sold through its variants is no SKU of its own: when it
        // carries the SKU of a variant, the variant is meant.
        if (array_filter($models, static fn (Model $model): bool => $model instanceof ProductVariant) !== []) {
            $models = array_values(array_filter($models, static fn (Model $model): bool => ! ($model instanceof Product && $model->variants_count > 0)));
        }

        if ($sku === '') {
            $fail($row, "{$column} kosong.");
        } elseif ($models === []) {
            $fail($row, "{$label} \"{$sku}\" tidak ditemukan.");
        } elseif (count($models) > 1) {
            $fail($row, sprintf('SKU "%s" dipakai oleh lebih dari satu barang: %s.', $sku, implode(', ', array_map(BundleSkus::name(...), $models))));
        } elseif ($models[0] instanceof Product && $models[0]->variants_count > 0) {
            $fail($row, "SKU \"{$sku}\" milik produk yang punya varian. Pakai SKU variannya.");
        } else {
            return $models[0];
        }

        return null;
    }

    /**
     * @param  array{bundles: array<string, array{label: string, sku: Product|ProductVariant, status: string, own: int}>, fingerprint: string}  $plan
     * @param  list<array{rows: list<int>, message: string}>  $refusals
     */
    private function result(array $plan, array $refusals, bool $applied): BundleImport
    {
        $count = static fn (string $status): int => count(array_filter($plan['bundles'], static fn (array $bundle): bool => $bundle['status'] === $status));

        return new BundleImport(
            errors: self::errors(collect($refusals)->groupBy('message')->map(static fn (Collection $same): array => $same->flatMap->rows->all())->all()),
            new: $count('new'),
            changed: $count('changed'),
            unchanged: $count('unchanged'),
            cleared: collect($plan['bundles'])
                ->filter(static fn (array $bundle): bool => $bundle['status'] !== 'unchanged' && $bundle['own'] > 0)
                ->map(static fn (array $bundle): array => ['sku' => $bundle['sku']->sku, 'name' => BundleSkus::name($bundle['sku']), 'units' => $bundle['own']])
                ->values()
                ->all(),
            fingerprint: $plan['fingerprint'],
            applied: $applied,
            changes: self::changes($plan['bundles']),
        );
    }

    /**
     * The bundles whose contents the file replaces, by SKU: what each holds
     * now and what it will hold, named as the bundle pages name them. Staff
     * see whose work a file would undo, also when the summary is shown again
     * because the store changed since the check.
     *
     * @param  array<string, array{sku: Product|ProductVariant, components: list<array{type: string, id: int, quantity: int}>, current: list<array{type: string, id: int, quantity: int}>, status: string}>  $bundles
     * @return list<array{sku: ?string, name: string, before: list<string>, after: list<string>}>
     */
    private static function changes(array $bundles): array
    {
        $changed = array_slice(array_filter($bundles, static fn (array $bundle): bool => $bundle['status'] === 'changed'), 0, BundleImport::LISTED, true);
        $rows = collect();

        foreach ($changed as $key => $bundle) {
            foreach (['before' => $bundle['current'], 'after' => self::sorted($bundle['components'])] as $side => $components) {
                foreach ($components as $component) {
                    $rows->push(['group' => $key.'|'.$side, 'bundle' => $key, ...$component]);
                }
            }
        }

        $named = BundleContents::named($rows);
        $text = static fn (string $group): array => array_map(static fn (BundleItem $item): string => BundleContentsText::item($item), $named[$group] ?? []);

        return array_values(array_map(static fn (array $bundle, string $key): array => [
            'sku' => $bundle['sku']->sku,
            'name' => BundleSkus::name($bundle['sku']),
            'before' => $text($key.'|before'),
            'after' => $text($key.'|after'),
        ], $changed, array_keys($changed)));
    }

    /**
     * @param  array<string, list<int>>  $errors  message => rows
     * @return list<array{rows: list<int>, message: string}>
     */
    private static function errors(array $errors): array
    {
        return collect($errors)
            ->map(static fn (array $rows, string $message): array => ['rows' => collect($rows)->unique()->sort()->values()->all(), 'message' => $message])
            ->sortBy(static fn (array $error): int => $error['rows'][0] ?? 0)
            ->values()
            ->all();
    }

    /**
     * @param  list<array{type: string, id: int, quantity: int}>  $components
     * @return list<array{type: string, id: int, quantity: int}>
     */
    private static function sorted(array $components): array
    {
        usort($components, static fn (array $a, array $b): int => [$a['type'], $a['id']] <=> [$b['type'], $b['id']]);

        return $components;
    }
}
