<?php

namespace App\Services;

use App\Models\Attribute;
use App\Models\ProductImageAttribute;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

/**
 * Expands product list rows into one card per visual variant (typically Color),
 * matching Wildberries-style catalog: same product URL, different cover image.
 */
class ProductListingExpander
{
    private const VISUAL_TITLES = [
        'цвет', 'color', 'colour', 'rang', 'ранг', 'ранги',
    ];

    /**
     * Expand a paginator, collection, or list of product-like items.
     *
     * @param  LengthAwarePaginator|Collection|array|null  $products
     * @return LengthAwarePaginator|Collection|array|null
     */
    public static function expand($products)
    {
        if ($products === null) {
            return null;
        }

        if ($products instanceof LengthAwarePaginator) {
            $expanded = self::expandList($products->getCollection());
            $products->setCollection($expanded);

            return $products;
        }

        if ($products instanceof Collection) {
            return self::expandList($products);
        }

        if (is_array($products)) {
            return self::expandList(collect($products))->values()->all();
        }

        return $products;
    }

    /**
     * Expand home payload collections / flash sale product_data in place.
     */
    public static function expandHomeData(array $data): array
    {
        if (!empty($data['collections']) && is_iterable($data['collections'])) {
            foreach ($data['collections'] as $collection) {
                if (is_object($collection) && isset($collection->products)) {
                    $expanded = self::expandList(collect($collection->products));
                    if (method_exists($collection, 'setRelation')) {
                        $collection->setRelation('products', $expanded);
                    } else {
                        $collection->products = $expanded;
                    }
                } elseif (is_array($collection) && isset($collection['products'])) {
                    // Cached JSON shapes are left as-is for collections.
                }
            }
        }

        if (!empty($data['flash_sales']) && is_iterable($data['flash_sales'])) {
            foreach ($data['flash_sales'] as $sale) {
                if (!is_object($sale) || !isset($sale->products) || !is_iterable($sale->products)) {
                    continue;
                }
                $newProducts = collect();
                foreach ($sale->products as $fsp) {
                    $pd = is_object($fsp) ? ($fsp->product_data ?? null) : null;
                    if (!$pd) {
                        $newProducts->push($fsp);
                        continue;
                    }
                    $variants = self::expandList(collect([$pd]));
                    foreach ($variants as $variant) {
                        if (!is_object($fsp)) {
                            $newProducts->push($fsp);
                            continue;
                        }
                        $clone = clone $fsp;
                        if (method_exists($clone, 'setRelation')) {
                            $clone->setRelation('product_data', $variant);
                        } else {
                            $clone->product_data = $variant;
                        }
                        $newProducts->push($clone);
                    }
                }
                if (method_exists($sale, 'setRelation')) {
                    $sale->setRelation('products', $newProducts);
                } else {
                    $sale->products = $newProducts;
                }
            }
        }

        return $data;
    }

    /**
     * @param  Collection  $products
     * @return Collection
     */
    public static function expandList(Collection $products): Collection
    {
        if ($products->isEmpty()) {
            return $products;
        }

        $ids = $products->map(function ($p) {
            return self::productId($p);
        })->filter()->unique()->values()->all();

        if (empty($ids)) {
            return $products;
        }

        $variantMap = self::buildVariantMap($ids);

        $out = collect();
        foreach ($products as $product) {
            $pid = self::productId($product);
            $variants = $variantMap[$pid] ?? [];

            if (empty($variants)) {
                $out->push(self::decorate($product, null, self::productImage($product), $pid));
                continue;
            }

            foreach ($variants as $variant) {
                $out->push(self::decorate(
                    $product,
                    $variant['attribute_value_id'],
                    $variant['image'],
                    $pid
                ));
            }
        }

        return $out->values();
    }

    /**
     * @param  int[]  $productIds
     * @return array<int, array<int, array{attribute_value_id:int, image:string}>>
     */
    private static function buildVariantMap(array $productIds): array
    {
        $rows = ProductImageAttribute::query()
            ->join('product_images', 'product_images.id', '=', 'product_image_attributes.product_image_id')
            ->join('attribute_values', 'attribute_values.id', '=', 'product_image_attributes.attribute_value_id')
            ->leftJoin('attributes', 'attributes.id', '=', 'attribute_values.attribute_id')
            ->leftJoin('attribute_langs', 'attribute_langs.attribute_id', '=', 'attributes.id')
            ->where(function ($q) use ($productIds) {
                $q->whereIn('product_images.product_id', $productIds)
                    ->orWhereIn('product_image_attributes.product_id', $productIds);
            })
            ->orderBy('product_images.id', 'asc')
            ->select([
                'product_images.product_id as image_product_id',
                'product_image_attributes.product_id as pivot_product_id',
                'product_image_attributes.attribute_value_id',
                'product_images.image',
                'product_images.id as product_image_id',
                'attribute_values.attribute_id',
                'attributes.title as attribute_title',
                'attribute_langs.title as attribute_lang_title',
            ])
            ->get();

        // product_id => attribute_id => [av_id => first_image]
        $byProductAttr = [];
        // product_id => attribute_id => titles seen
        $titlesByAttr = [];

        foreach ($rows as $row) {
            $pid = (int) ($row->pivot_product_id ?: $row->image_product_id);
            if ($pid <= 0 || !in_array($pid, $productIds, true)) {
                continue;
            }
            $attrId = (int) $row->attribute_id;
            $avId = (int) $row->attribute_value_id;

            if (!isset($byProductAttr[$pid][$attrId][$avId])) {
                $byProductAttr[$pid][$attrId][$avId] = $row->image;
            }

            foreach ([$row->attribute_title, $row->attribute_lang_title] as $t) {
                if ($t) {
                    $titlesByAttr[$pid][$attrId][mb_strtolower(trim($t))] = true;
                }
            }
        }

        $map = [];
        foreach ($byProductAttr as $pid => $attrs) {
            $visualAttrId = self::pickVisualAttributeId($attrs, $titlesByAttr[$pid] ?? []);
            if ($visualAttrId === null) {
                continue;
            }
            $variants = [];
            foreach ($attrs[$visualAttrId] as $avId => $image) {
                $variants[] = [
                    'attribute_value_id' => (int) $avId,
                    'image' => $image,
                ];
            }
            if (count($variants) > 0) {
                $map[$pid] = $variants;
            }
        }

        return $map;
    }

    /**
     * @param  array<int, array<int, string>>  $attrs  attribute_id => [av_id => image]
     * @param  array<int, array<string, bool>>  $titlesByAttr
     */
    private static function pickVisualAttributeId(array $attrs, array $titlesByAttr): ?int
    {
        $bestVisual = null;
        $bestVisualCount = -1;
        $bestAny = null;
        $bestAnyCount = -1;

        foreach ($attrs as $attrId => $values) {
            $count = count($values);
            if ($count > $bestAnyCount) {
                $bestAnyCount = $count;
                $bestAny = (int) $attrId;
            }

            $titles = array_keys($titlesByAttr[$attrId] ?? []);
            $isVisual = false;
            foreach ($titles as $title) {
                foreach (self::VISUAL_TITLES as $needle) {
                    if ($title === $needle || mb_strpos($title, $needle) !== false) {
                        $isVisual = true;
                        break 2;
                    }
                }
            }

            if ($isVisual && $count > $bestVisualCount) {
                $bestVisualCount = $count;
                $bestVisual = (int) $attrId;
            }
        }

        return $bestVisual ?? $bestAny;
    }

    private static function decorate($product, ?int $avId, ?string $image, $pid)
    {
        $clone = self::cloneProduct($product);

        $listingKey = $avId ? ((string) $pid . '-' . $avId) : ((string) $pid . '-0');

        if (is_array($clone)) {
            if ($image !== null && $image !== '') {
                $clone['image'] = $image;
            }
            $clone['variant_attribute_value_id'] = $avId;
            $clone['listing_key'] = $listingKey;

            return $clone;
        }

        if ($image !== null && $image !== '') {
            $clone->image = $image;
        }
        $clone->variant_attribute_value_id = $avId;
        $clone->listing_key = $listingKey;

        return $clone;
    }

    private static function cloneProduct($product)
    {
        if (is_array($product)) {
            return $product;
        }

        if (is_object($product)) {
            return clone $product;
        }

        return $product;
    }

    private static function productId($product)
    {
        if (is_array($product)) {
            return isset($product['id']) ? (int) $product['id'] : null;
        }
        if (is_object($product) && isset($product->id)) {
            return (int) $product->id;
        }

        return null;
    }

    private static function productImage($product): ?string
    {
        if (is_array($product)) {
            return $product['image'] ?? null;
        }
        if (is_object($product) && isset($product->image)) {
            return $product->image;
        }

        return null;
    }
}
