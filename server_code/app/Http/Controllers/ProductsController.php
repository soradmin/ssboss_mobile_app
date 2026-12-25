<?php

namespace App\Http\Controllers;

use App\Models\Admin;
use App\Models\Attribute;
use App\Models\Brand;
use App\Models\BundleDeal;
use App\Models\Cart;
use App\Models\Category;
use App\Models\CollectionWithProduct;
use App\Models\CompareList;
use App\Models\FlashSaleProduct;
use App\Models\Helper\ControllerHelper;
use App\Models\Helper\FileHelper;
use App\Models\Helper\Response;
use App\Models\Helper\Utils;
use App\Models\Helper\Validation;
use App\Models\Inventory;
use App\Models\InventoryAttribute;
use App\Models\Order;
use App\Models\OrderedProduct;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductCollection;
use App\Models\ProductImage;
use App\Models\ProductImageAttribute;
use App\Models\ProductLang;
use App\Models\RatingReview;
use App\Models\ReviewImage;
use App\Models\ShippingRule;
use App\Models\SubCategory;
use App\Models\TaxRules;
use App\Models\UpdatedInventory;
use App\Models\UserWishlist;
use App\Models\WysiwygImage;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

class ProductsController extends ControllerHelper
{

    public function all(Request $request)
    {
        try {
            $lang = $request->header('language');

            if ($can = Utils::userCan($this->user, 'product.view')) {
                return $can;
            }

            $query = Product::query();

            $query = $query->orderBy('products.' . $request->orderby, $request->type);

            if ($this->isVendor) {
                $query = $query->where('admin_id', $this->user->id);
            }

            if ($request->categories) {
                $ids = explode(",", $request->categories);

                $query = $query->join('product_categories as pc', function ($join) use ($ids) {
                    $join->on('pc.product_id', '=', 'products.id');
                    $join->whereIn('pc.category_id', $ids);
                });
            }


            if ($request->brands) {
                $ids = explode(",", $request->brands);

                $query = $query->whereIn('products.brand_id', $ids);
            }


            if ($lang) {
                $query = $query->leftJoin('product_langs as pl', function ($join) use ($lang) {
                    $join->on('pl.product_id', '=', 'products.id');
                    $join->where('pl.lang', $lang);
                });

                // COALESCE: if *_langs has no row for this locale, keep the base title
                // (otherwise PDO overwrites title with NULL → "Н/Д" / empty dropdowns).
                $query = $query->with(['brand' => function ($query) use ($lang) {
                    $query->leftJoin('brand_langs as bl',
                        function ($join) use ($lang) {
                            $join->on('brands.id', '=', 'bl.brand_id');
                            $join->where('bl.lang', $lang);
                        })
                        ->select('brands.id', DB::raw('COALESCE(NULLIF(bl.title, ""), brands.title) as title'));
                }]);

                $query = $query->with(['tax_rules' => function ($query) use ($lang) {
                    $query->leftJoin('tax_rule_langs as trl',
                        function ($join) use ($lang) {
                            $join->on('tax_rules.id', '=', 'trl.tax_rule_id');
                            $join->where('trl.lang', $lang);
                        })
                        ->select('tax_rules.id', DB::raw('COALESCE(NULLIF(trl.title, ""), tax_rules.title) as title'));
                }]);

                $query = $query->with(['product_categories' => function($query) use ($lang){
                    $query->with(['category' => function($query) use ($lang) {
                        $query->leftJoin('category_langs as cl',
                            function ($join) use ($lang) {
                                $join->on('categories.id', '=', 'cl.category_id');
                                $join->where('cl.lang', $lang);
                            })
                            ->select(
                                'categories.*',
                                DB::raw('COALESCE(NULLIF(cl.title, ""), categories.title) as title'),
                                DB::raw('COALESCE(NULLIF(cl.meta_title, ""), categories.meta_title) as meta_title'),
                                DB::raw('COALESCE(NULLIF(cl.meta_description, ""), categories.meta_description) as meta_description'),
                                DB::raw('COALESCE(NULLIF(cl.meta_keywords, ""), categories.meta_keywords) as meta_keywords')
                            );
                    }]);
                }]);

                $query = $query->with(['product_inventories' => function($query) use ($lang){
                    $query->with(['inventory_attributes' => function($query) use ($lang) {
                        $query->with(['attribute_value' => function($query) use ($lang) {
                            $query->with(['attribute' => function($query) use ($lang){

                                $query->leftJoin('attribute_langs as al',
                                    function ($join) use ($lang) {
                                        $join->on('attributes.id', '=', 'al.attribute_id');
                                        $join->where('al.lang', $lang);
                                    })
                                    ->select('attributes.*', DB::raw('COALESCE(NULLIF(al.title, ""), attributes.title) as title'));
                            }]);
                            $query->leftJoin('attribute_value_langs as avl',
                                function ($join) use ($lang) {
                                    $join->on('attribute_values.id', '=', 'avl.attribute_value_id');
                                    $join->where('avl.lang', $lang);
                                })
                                ->select('attribute_values.*',
                                    DB::raw('COALESCE(NULLIF(avl.title, ""), attribute_values.title) as title'));
                        }]);
                    }]);
                }]);

                $query = $query->select(
                    'products.id',
                    'products.image',
                    'products.tax_rule_id',
                    'products.shipping_rule_id',
                    'products.brand_id',
                    'products.purchased',
                    'products.selling',
                    'products.offered',
                    'products.status',
                    'products.created_at',
                    DB::raw('COALESCE(NULLIF(pl.title, ""), products.title) as title'),
                    DB::raw('COALESCE(NULLIF(pl.unit, ""), products.unit) as unit'),
                    DB::raw('COALESCE(NULLIF(pl.description, ""), products.description) as description'),
                    DB::raw('COALESCE(NULLIF(pl.overview, ""), products.overview) as overview'),
                    DB::raw('COALESCE(NULLIF(pl.badge, ""), products.badge) as badge'),
                    DB::raw('COALESCE(NULLIF(pl.meta_title, ""), products.meta_title) as meta_title'),
                    DB::raw('COALESCE(NULLIF(pl.meta_description, ""), products.meta_description) as meta_description'),
                    DB::raw('COALESCE(NULLIF(pl.meta_keywords, ""), products.meta_keywords) as meta_keywords')
                );

                if ($request->q) {
                    $query = $query->whereHas('product_inventories', function ($query) use ($request) {
                        $query->where('sku','LIKE', "%{$request->q}%");
                    });

                    $query = $query->orWhere('pl.title', 'LIKE', "%{$request->q}%")
                        ->orWhere('products.title', 'LIKE', "%{$request->q}%");
                }

            } else {

                $query = $query->with(['product_inventories' => function($query) use ($lang){
                    $query->with(['inventory_attributes' => function($query) use ($lang) {
                        $query->with(['attribute_value' => function($query) use ($lang) {
                            $query->with(['attribute']);
                        }]);
                    }]);
                }]);


                $query = $query->with(['product_categories' => function($query){
                    $query->with(['category']);
                }]);






                $query = $query->with('brand');
                $query = $query->with('tax_rules');

                $query = $query->select('products.id', 'products.title', 'products.image',
                    'products.unit', 'products.tax_rule_id', 'products.shipping_rule_id',
                    'products.brand_id', 'products.purchased', 'products.selling',
                    'products.offered', 'products.status', 'products.created_at');

                if ($request->q) {

                    $query = $query->whereHas('product_inventories', function ($query) use ($request) {
                        $query->where('sku','LIKE', "%{$request->q}%");
                    });

                    $query = $query->orWhere('products.title', 'LIKE', "%{$request->q}%");
                }
            }



            $data = $query->paginate(Config::get('constants.api.PAGINATION'));

            if ($request->time_zone) {
                foreach ($data as $item) {
                    $item['created'] = Utils::formatDate(Utils::convertTimeToUSERzone($item->created_at, $request->time_zone));
                }
            } else {
                foreach ($data as $item) {
                    $item['created'] = Utils::formatDate($item->created_at);
                }
            }

            return response()->json(new Response($request->token, $data));

        } catch (\Exception $ex) {
            return response()->json(Validation::error($request->token, $ex->getMessage()));
        }
    }

    public function dropDownData(Request $request)
    {

        try {
            // Prefer the translation, but keep the base title when the language
            // row is missing. New brands can store the name only in brand_langs.
            $lang = $request->header('language');
            $res['brands'] = $this->dropdownTitles(
                Brand::orderBy('created_at', 'ASC')->get(['id', 'title']),
                'brand_langs',
                'brand_id',
                $lang
            );
            $res['categories'] = $this->dropdownTitles(
                Category::orderBy('created_at', 'ASC')->get(['id', 'title']),
                'category_langs',
                'category_id',
                $lang
            );
            $res['tax_rules'] = $this->dropdownTitles(
                TaxRules::orderBy('created_at', 'ASC')->get(['id', 'title']),
                'tax_rule_langs',
                'tax_rule_id',
                $lang
            );
            $res['shipping_rules'] = $this->dropdownTitles(
                ShippingRule::orderBy('created_at', 'ASC')->get(['id', 'title']),
                'shipping_rule_langs',
                'shipping_rule_id',
                $lang
            );
            $res['product_collections'] = $this->dropdownTitles(
                ProductCollection::orderBy('created_at', 'ASC')->get(['id', 'title']),
                'product_collection_langs',
                'product_collection_id',
                $lang
            );
            $res['bundle_deals'] = $this->dropdownTitles(
                BundleDeal::orderBy('created_at', 'ASC')->get(['id', 'title']),
                'bundle_deal_langs',
                'bundle_deal_id',
                $lang
            );
            $attributes = Attribute::with(['values' => function ($query) {
                $query->select('id', 'title', 'attribute_id');
            }])->orderBy('created_at', 'ASC')->get(['id', 'title']);
            $res['attributes'] = $this->dropdownTitles($attributes, 'attribute_langs', 'attribute_id', $lang);
            if ($lang) {
                $valueIds = [];
                foreach ($attributes as $attribute) {
                    foreach (($attribute->values ?? []) as $value) {
                        $valueIds[] = $value->id;
                    }
                }
                $valueTitles = $valueIds
                    ? DB::table('attribute_value_langs')->where('lang', $lang)->whereIn('attribute_value_id', $valueIds)->pluck('title', 'attribute_value_id')
                    : collect();
                foreach ($res['attributes'] as $index => $attribute) {
                    $values = [];
                    foreach (($attributes[$index]->values ?? []) as $value) {
                        $translated = trim((string) ($valueTitles[$value->id] ?? ''));
                        $values[] = [
                            'id' => $value->id,
                            'title' => $translated !== '' ? $translated : $value->title,
                            'attribute_id' => $value->attribute_id,
                        ];
                    }
                    $res['attributes'][$index]['values'] = $values;
                }
            } else {
                foreach ($res['attributes'] as $index => $attribute) {
                    $res['attributes'][$index]['values'] = $attributes[$index]->values;
                }
            }

            // Список продавцов/магазинов — только для админов (не vendor)
            $res['sellers'] = [];
            if (!$this->isVendor) {
                $res['sellers'] = Admin::query()
                    ->leftJoin('stores', 'stores.admin_id', '=', 'admins.id')
                    ->select('admins.id', 'admins.name', 'admins.email', 'stores.name as store_name')
                    ->orderBy('admins.name')
                    ->get()
                    ->map(function ($row) {
                        $title = trim((string) ($row->store_name ?: $row->name));
                        if ($row->email) {
                            $title .= ' — ' . $row->email;
                        }
                        return [
                            'id' => $row->id,
                            'title' => $title,
                        ];
                    })
                    ->values();
            }

            return response()->json(new Response($request->token, $res));


        } catch (\Exception $ex) {
            return response()->json(Validation::error($request->token, $ex->getMessage()));
        }

    }

    private function dropdownTitles($rows, string $langTable, string $foreignKey, ?string $lang): array
    {
        $translated = collect();
        if ($lang && $rows->isNotEmpty()) {
            $translated = DB::table($langTable)
                ->where('lang', $lang)
                ->whereIn($foreignKey, $rows->pluck('id'))
                ->pluck('title', $foreignKey);
        }

        return $rows->map(function ($row) use ($translated) {
            $title = trim((string) ($translated[$row->id] ?? ''));
            if ($title === '') {
                $title = trim((string) $row->title);
            }
            return [
                'id' => $row->id,
                'title' => $title,
            ];
        })->values()->all();
    }


    public function find(Request $request, $id)
    {
        try {
            $lang = $this->resolveLanguage($request);

            if ($can = Utils::userCan($this->user, 'product.view')) {
                return $can;
            }

            $query = Product::query();

            $query = $query->with('product_categories.category');


            $query = $query->with(['product_images.attributes']);

            $query = $query->with('flash_sale_product.flash_sale');
            $query = $query->with('product_collections');

            // Never join lang columns into the same select as products.* —
            // duplicate names (title, etc.) can wipe values depending on PDO.
            $data = $query->find($id);

            if ($this->isVendor && $isOwner = Utils::isDataOwner($this->user, $data)) {
                return $isOwner;
            }

            if (is_null($data)) {
                return response()->json(Validation::noDataLang($lang));
            }

            $data = $this->applyProductLangOverlay($data, $lang);

            $primaryProductCat = ProductCategory::where('primary', true)->where('product_id', $id)->first();

            if ($primaryProductCat) {
                $data['primary_category_id'] = $primaryProductCat->category_id;
            } else {
                $data['primary_category_id'] = null;
            }


            return response()->json(new Response($request->token, $data));


        } catch (\Exception $ex) {
            return response()->json(Validation::error($request->token, $ex->getMessage()));
        }
    }


    public function action(Request $request, $id = null)
    {
        try {

            $lang = $this->resolveLanguage($request);

            // Fallback if route param name ever mismatches (legacy {product} routes).
            if (!$id) {
                $id = $request->route('product')
                    ?? $request->route('id')
                    ?? $request->input('id')
                    ?: null;
            }
            if ($id === '' || $id === '0' || $id === 0) {
                $id = null;
            }

            // Auto-fill SEO fields so empty meta does not block publish.
            if (!trim((string) $request->input('meta_title', ''))) {
                $request->merge(['meta_title' => (string) $request->input('title', '')]);
            }
            if (!trim((string) $request->input('meta_description', ''))) {
                $fallback = trim(strip_tags((string) $request->input('overview', '')));
                if ($fallback === '') {
                    $fallback = trim(strip_tags((string) $request->input('description', '')));
                }
                if ($fallback === '') {
                    $fallback = (string) $request->input('title', '');
                }
                $request->merge(['meta_description' => mb_substr($fallback, 0, 500)]);
            }

            // Cyrillic / empty slugs → Latin transliteration for clean URLs.
            Utils::normalizeRequestSlug($request, 'product');

            $validate = Validation::productMain($request);
            if ($validate) {
                return response()->json($validate);
            }

            $primaryCategory = $request->primary_category_id;
            $langFields = [
                'description', 'title', 'overview', 'unit', 'badge',
                'meta_title', 'meta_description', 'meta_keywords',
            ];

            $bySlug = Product::where('slug', $request['slug'])->first();

            if ($id) {
                if ($can = Utils::userCan($this->user, 'product.edit')) {
                    return $can;
                }

                $existing = Product::find($id);
                if ($this->isVendor && $isOwner = Utils::isDataOwner($this->user, $existing)) {
                    return $isOwner;
                }

                if ($bySlug && $bySlug['id'] != $id) {
                    return response()->json(Validation::error($request->token,
                        __('lang.slug_exists', [], $lang)));
                }

                $filtered = $this->scalarProductPayload($request->all());
                unset($filtered['primary_category_id']);

                // Vendor не может менять владельца товара
                if ($this->isVendor) {
                    unset($filtered['admin_id']);
                } elseif (array_key_exists('admin_id', $filtered)) {
                    $newOwnerId = (int) $filtered['admin_id'];
                    if ($newOwnerId > 0 && Admin::where('id', $newOwnerId)->exists()) {
                        $filtered['admin_id'] = $newOwnerId;
                    } else {
                        unset($filtered['admin_id']);
                    }
                }

                if ($lang) {
                    [$langData, $mainData] = Utils::seperateLangData($filtered, $langFields);
                    // Dual-write: keep main row filled so admin form reload never blanks out
                    // when Language header is missing or PDO overwrites join columns.
                    Product::where('id', $id)->update(array_merge($mainData, $langData));
                    $this->syncProductLang($id, $lang, $langData);
                } else {
                    Product::where('id', $id)->update($filtered);
                }

                // Синхронизируем владельца у изображений товара
                if (!$this->isVendor && isset($filtered['admin_id'])) {
                    ProductImage::where('product_id', $id)->update([
                        'admin_id' => $filtered['admin_id'],
                    ]);
                }

            } else {

                if ($can = Utils::userCan($this->user, 'product.create')) {
                    return $can;
                }

                if ($bySlug) {
                    return response()->json(Validation::error($request->token,
                        __('lang.slug_exists', [], $lang)));
                }

                $request['image'] = Config::get('constants.media.DEFAULT_IMAGE');
                // Админ может указать продавца; vendor — только себя
                if ($this->isVendor) {
                    $request['admin_id'] = $request->user()->id;
                } else {
                    $requestedOwner = (int) $request->input('admin_id', 0);
                    if ($requestedOwner > 0 && Admin::where('id', $requestedOwner)->exists()) {
                        $request['admin_id'] = $requestedOwner;
                    } else {
                        $request['admin_id'] = $request->user()->id;
                    }
                }
                $request['id'] = Utils::idGenerator(new Product);

                $payload = $this->scalarProductPayload($request->all());

                if ($lang) {
                    [$langData, $mainData] = Utils::seperateLangData($payload, $langFields);
                    // Dual-write main + lang so response/find always have titles.
                    $product = Product::create(array_merge($mainData, $langData));
                    $id = $product->id;
                    $this->syncProductLang($id, $lang, $langData);
                } else {
                    $product = Product::create($payload);
                    $id = $product->id;
                }
            }

            //Product categories

            if (!is_null($request['product_categories'])) {
                ProductCategory::where('product_id', $id)->delete();
                $productCategoriesIds = $request['product_categories'];
                $now = Carbon::now();
                $productCategories = [];
                foreach ($productCategoriesIds as $i) {

                    $pc = [
                        'category_id' => $i,
                        'product_id' => $id,
                        'updated_at' => $now,
                        'created_at' => $now
                    ];

                    if ($primaryCategory && $i == $primaryCategory) {
                        $pc['primary'] = true;
                    } else {
                        $pc['primary'] = false;

                    }

                    array_push($productCategories, $pc);
                }
                ProductCategory::insert($productCategories);
            }

            //Product collection
            if (!is_null($request['product_collections'])) {
                CollectionWithProduct::where('product_id', $id)->delete();
                $productCollectionIds = $request['product_collections'];
                $now = Carbon::now();
                $productCollections = [];
                foreach ($productCollectionIds as $i) {
                    array_push($productCollections,
                        [
                            'product_collection_id' => $i,
                            'product_id' => $id,
                            'updated_at' => $now,
                            'created_at' => $now
                        ]);
                }
                CollectionWithProduct::insert($productCollections);
            }


            $product = Product::with(['product_images.attributes'])
                ->with('product_categories')
                ->with('product_collections')
                ->find($id);

            $product = $this->applyProductLangOverlay($product, $lang);

            $primaryProductCat = ProductCategory::where('primary', true)->where('product_id', $id)->first();

            if ($primaryProductCat) {
                $product['primary_category_id'] = $primaryProductCat->category_id;
            } else {
                $product['primary_category_id'] = null;
            }


            return response()->json(new Response($request->token, $product));

        } catch (\Exception $ex) {
            return response()->json(Validation::error($request->token, $ex->getMessage()));
        }
    }

    /**
     * Admin SPA sometimes omits Language header for the default locale (langCode stays null).
     * Fall back to the site default language so product_langs stay in sync.
     */
    private function resolveLanguage(Request $request): ?string
    {
        $lang = trim((string) ($request->header('language') ?? ''));
        if ($lang !== '') {
            return $lang;
        }

        try {
            $default = \App\Models\Language::where('status', Config::get('constants.status.PUBLIC'))
                ->where('default', 1)
                ->value('code');
            return $default ?: null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Persist product_langs without letting lang-table issues abort the main product save.
     */
    private function syncProductLang($productId, string $lang, array $langData): void
    {
        try {
            $allowed = [
                'description', 'title', 'overview', 'unit', 'badge',
                'meta_title', 'meta_description', 'meta_keywords',
            ];
            $payload = array_intersect_key($langData, array_flip($allowed));
            $payload['product_id'] = $productId;
            $payload['lang'] = $lang;

            $existingLang = ProductLang::where('product_id', $productId)
                ->where('lang', $lang)
                ->first();

            if (!$existingLang) {
                ProductLang::create($payload);
            } else {
                $existingLang->fill($payload);
                $existingLang->save();
            }
        } catch (\Throwable $e) {
            // Main products row already saved — do not fail publish for lang sync.
            \Log::warning('product_langs sync failed: ' . $e->getMessage(), [
                'product_id' => $productId,
                'lang' => $lang,
            ]);
        }
    }

    /**
     * Keep only scalar product fields and normalize empty numeric/status values.
     */
    private function scalarProductPayload(array $input): array
    {
        $filtered = array_filter($input, function ($element) {
            return !is_array($element);
        });

        // Empty strings break float/int columns under strict SQL modes.
        foreach (['offered', 'brand_id', 'bundle_deal_id', 'subcategory_id'] as $nullable) {
            if (array_key_exists($nullable, $filtered) && $filtered[$nullable] === '') {
                $filtered[$nullable] = null;
            }
        }

        if (array_key_exists('status', $filtered) && $filtered['status'] !== '' && $filtered['status'] !== null) {
            $filtered['status'] = (int) $filtered['status'];
        }

        foreach (['selling', 'purchased'] as $money) {
            if (array_key_exists($money, $filtered) && $filtered[$money] !== '' && $filtered[$money] !== null) {
                $filtered[$money] = (float) $filtered[$money];
            }
        }

        unset($filtered['token'], $filtered['created_at'], $filtered['updated_at'], $filtered['flash_sale_product']);

        // Drop emoji / 4-byte UTF-8 that utf8mb3 columns reject (SQLSTATE 1366).
        return Utils::sanitizeProductTextFields($filtered);
    }

    /**
     * Overlay translated fields from product_langs without SQL column collisions.
     */
    private function applyProductLangOverlay($product, ?string $lang)
    {
        if (!$product || !$lang) {
            return $product;
        }

        $langRow = ProductLang::where('product_id', $product->id)
            ->where('lang', $lang)
            ->first();

        if (!$langRow) {
            return $product;
        }

        foreach ([
            'title', 'description', 'overview', 'unit', 'badge',
            'meta_title', 'meta_description', 'meta_keywords',
        ] as $field) {
            if (isset($langRow[$field]) && $langRow[$field] !== null && $langRow[$field] !== '') {
                $product[$field] = $langRow[$field];
            }
        }

        return $product;
    }


    public function delete(Request $request, $id)
    {
        try {

            $lang = $request->header('language');
            if ($can = Utils::userCan($this->user, 'product.delete')) {
                return $can;
            }


            $ids = explode(",", $id);

            foreach ($ids as $i) {

                $product = Product::find($i);

                if ($this->isVendor && $isOwner = Utils::isDataOwner($this->user, $product)) {
                    return $isOwner;
                }

                if (is_null($product)) {
                    return response()->json(Validation::noDataLang($lang));
                }

                FlashSaleProduct::where('product_id', $i)->delete();

                OrderedProduct::where('product_id', $i)->delete();

                CollectionWithProduct::where('product_id', $i)->delete();

                $product_inventories = UpdatedInventory::where('product_id', $i)->get();

                ProductCategory::where('product_id', $i)->delete();

                foreach ($product_inventories as $inv) {
                    InventoryAttribute::where('inventory_id', $inv->id)->delete();
                }

                Cart::where('product_id', $i)->delete();
                CompareList::where('product_id', $i)->delete();


                $product_images = ProductImage::where(['product_id' => $i])->get();

                foreach ($product_images as $img) {

                    ProductImageAttribute::where('product_image_id', $img->id)->delete();

                    $img->delete();

                    FileHelper::deleteFile($img->image);
                }

                UpdatedInventory::where('product_id', $i)->delete();

                $description_images = WysiwygImage::where('item_id', $i)->get();
                foreach ($description_images as $di) {
                    $di->delete();
                    FileHelper::deleteFile($di->image);
                }



                UserWishlist::where('product_id', $i)->delete();

                $reviewImages = ReviewImage::leftJoin('rating_reviews', 'review_images.rating_review_id', '=', 'rating_reviews.id')
                    ->where('rating_reviews.product_id', $i);

                $rimages = $reviewImages->get();
                foreach ($rimages as $img) {
                    FileHelper::deleteFile($img->image);
                }

                $reviewImages->delete();

                RatingReview::where('product_id', $i)->delete();
                ProductLang::where('product_id', $i)->delete();

                if ($product->delete()) {
                    FileHelper::deleteFile($product->image);
                    FileHelper::deleteFile($product->video);
                    FileHelper::deleteFile($product->video_thumb);
                }
            }


            return response()->json(new Response($request->token, null));

            //return response()->json(Validation::errorTokenLang($request->token, $lang));
        } catch (\Exception $ex) {
            return response()->json(Validation::error($request->token, $ex->getMessage()));
        }
    }


    public function allImages(Request $request, $productId)
    {
        $data = ProductImage::orderBy('created_at', 'ASC')->where(['product_id' => $productId])->get();
        return response()->json(new Response($request->token, $data));
    }


    public function deleteProductImage(Request $request, $productImageId)
    {

        $lang = $request->header('language');

        if ($can = Utils::userCan($this->user, 'product.edit')) {
            return $can;
        }

        $product_image = ProductImage::find($productImageId);

        if ($this->isVendor && $isOwner = Utils::isDataOwner($this->user, $product_image)) {
            return $isOwner;
        }

        if (is_null($product_image)) {
            return response()->json(Validation::nothingFoundLang($lang));
        }

        ProductImageAttribute::where('product_image_id', $product_image->id)->delete();


        if ($product_image->delete()) {
            if (config('env.media.STORAGE') != config('env.media.URL')) {
                FileHelper::deleteFile($product_image->image);
            }

            $images = ProductImage::with('attributes')
                ->where('product_id', $product_image->product_id)
                ->get();
            return response()->json(new Response($request->token, $images));
        }
        return response()->json($request->token, Validation::error());
    }


    public function multipleImageUpload(Request $request, $productId)
    {
        try {
            $lang = $request->header('language');


            if ($can = Utils::userCan($this->user, 'product.edit')) {
                return $can;
            }

            $product = Product::find($productId);

            if (is_null($product)) {
                return response()->json(Validation::noData(201, null, 'multiple_image'));
            }

            if ($this->isVendor && $isOwner = Utils::isDataOwner($this->user, $product)) {
                return $isOwner;
            }

            // Checking if the image resource is URL
            if (config('env.media.STORAGE') == config('env.media.URL')) {
                $validate = Validation::image($request, 'multiple_image');
                if ($validate) {
                    return response()->json($validate);
                }

                $image_info = FileHelper::uploadImage($request['photo'], 'product');

                $product_image['image'] = $image_info['name'];
                $product_image['admin_id'] = $request->user()->id;
                $product_image['product_id'] = $productId;

                $created = ProductImage::create($product_image);
                $this->attachImageAttributeValue($created->id, $productId, $request);

                $images = ProductImage::with('attributes')
                    ->where('product_id', $productId)
                    ->get();

                return response()->json(new Response($request->token, $images));
            }


            if ($request->hasFile('images')) {
                $createdIds = [];

                foreach ($request->images as $img) {

                    $validate = Validation::multipleImages(['photo' => $img], $request->token);
                    if ($validate) {
                        return response()->json($validate);
                    }

                    $image_info = FileHelper::uploadImage($img, 'product');

                    $created = ProductImage::create([
                        'image' => $image_info['name'],
                        'admin_id' => $request->user()->id,
                        'product_id' => $productId,
                    ]);
                    $createdIds[] = $created->id;
                    $this->attachImageAttributeValue($created->id, $productId, $request);
                }

                $images = ProductImage::with('attributes')
                    ->where('product_id', $productId)
                    ->get();

                return response()->json(new Response($request->token, $images));
            }

            return response()->json(Validation::error($request->token,
                __('lang.invalid_parameter', [], $lang),
                'multiple_image'));
            // return response()->json(Validation::invalid_parameter($request->token));

        } catch (\Exception $ex) {
            return response()->json(Validation::error($request->token, $ex->getMessage(), 'multiple_image'));
        }
    }

    /**
     * Optionally tag newly uploaded gallery images with an attribute value
     * (e.g. color) so multiple photos can share one variant.
     */
    private function attachImageAttributeValue($productImageId, $productId, Request $request): void
    {
        $avId = $request->input('attribute_value_id');
        if ($avId === null || $avId === '' || (int) $avId <= 0) {
            return;
        }

        ProductImageAttribute::firstOrCreate([
            'product_image_id' => $productImageId,
            'product_id' => $productId,
            'attribute_value_id' => (int) $avId,
        ]);
    }

    public function uploadVideo(Request $request, $id = null)
    {

        try {
            $lang = $request->header('language');


            $validate = Validation::video($request);
            if ($validate) {
                return response()->json($validate);
            }

            $image_info = FileHelper::uploadImage($request['video_file'], 'product-video', false);
            $thumb_info = FileHelper::uploadImage($request['thumb'], 'product-video-thumb', false);
            $request['video'] = null;


            $product = $id ? Product::with('product_images.attributes')

                ->with('flash_sale_product.flash_sale')
                ->with('product_collections')
                ->find($id) : null;

            if (is_null($product)) {

                if ($can = Utils::userCan($this->user, 'product.create')) {
                    return $can;
                }

                $request['admin_id'] = $request->user()->id;
                $request['id'] = Utils::idGenerator(new Product);
                $request['video'] = $image_info['name'];
                $request['video_thumb'] = $thumb_info['name'];

                $product = Product::create($request->all());

                $id = $product->id;

            } else {

                if ($can = Utils::userCan($this->user, 'product.edit')) {
                    return $can;
                }

                if ($this->isVendor && $isOwner = Utils::isDataOwner($this->user, $product)) {
                    return $isOwner;
                }

                $video = $product->video;
                $thumb = $product->video_thumb;
                if ($product->update([
                    'video' => $image_info['name'],
                    'video_thumb' => $thumb_info['name']
                ])) {
                    FileHelper::deleteFile($video);
                    FileHelper::deleteFile($thumb);
                }
            }


            $query = Product::query();
            $query = $query->with(['product_images.attributes']);
            $query = $query->with('product_categories.category');
            $query = $query->with('flash_sale_product.flash_sale');
            $query = $query->with('product_collections');

            if ($lang) {
                $query = $query->leftJoin('product_langs as pl', function ($join) use ($lang) {
                    $join->on('pl.product_id', '=', 'products.id');
                    $join->where('pl.lang', $lang);
                });
                $query = $query->select('products.*', 'pl.title', 'pl.description',
                    'pl.overview', 'pl.unit', 'pl.badge',
                    'pl.meta_title', 'pl.meta_description', 'pl.meta_keywords');
            }

            $data = $query->find($id);

            return response()->json(new Response($request->token, $data));

        } catch (\Exception $ex) {
            return response()->json(Validation::error($request->token, $ex->getMessage()));
        }
    }


    public function upload(Request $request, $id = null)
    {
        try {
            $lang = $request->header('language');


            $validate = Validation::image($request);
            if ($validate) {
                return response()->json($validate);
            }

            $image_info = FileHelper::uploadImage($request['photo'], 'product');
            $request['image'] = $image_info['name'];

            $product = $id ? Product::with('product_images')
                ->with('flash_sale_product.flash_sale')
                ->with('product_collections')
                ->find($id) : null;

            if (is_null($product)) {

                if ($can = Utils::userCan($this->user, 'product.create')) {
                    return $can;
                }

                $request['admin_id'] = $request->user()->id;
                $request['id'] = Utils::idGenerator(new Product);
                $product = Product::create($request->all());
                $id = $product->id;

            } else {

                if ($can = Utils::userCan($this->user, 'product.edit')) {
                    return $can;
                }

                if ($this->isVendor && $isOwner = Utils::isDataOwner($this->user, $product)) {
                    return $isOwner;
                }

                $image = $product->image;
                if ($product->update($request->all())) {
                    FileHelper::deleteFile($image);
                }
            }


            $query = Product::query();
            $query = $query->with(['product_images.attributes']);
            $query = $query->with('product_categories.category');
            $query = $query->with('flash_sale_product.flash_sale');
            $query = $query->with('product_collections');

            if ($lang) {
                $query = $query->leftJoin('product_langs as pl', function ($join) use ($lang) {
                    $join->on('pl.product_id', '=', 'products.id');
                    $join->where('pl.lang', $lang);
                });
                $query = $query->select('products.*', 'pl.title', 'pl.description',
                    'pl.overview', 'pl.unit', 'pl.badge',
                    'pl.meta_title', 'pl.meta_description', 'pl.meta_keywords');
            }

            $data = $query->find($id);


            return response()->json(new Response($request->token, $data));

        } catch (\Exception $ex) {
            return response()->json(Validation::error($request->token, $ex->getMessage()));
        }
    }
}
