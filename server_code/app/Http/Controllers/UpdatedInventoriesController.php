<?php

namespace App\Http\Controllers;

use App\Models\Cart;
use App\Models\Helper\FileHelper;
use App\Models\Helper\Response;
use App\Models\Helper\Validation;
use App\Models\InventoryAttribute;
use App\Models\OrderedProduct;
use App\Models\UpdatedInventory;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Models\Product;

class UpdatedInventoriesController extends Controller
{
    public function byProduct(Request $request, $productId)
    {
        try {
            // Admin inventory must use base attribute_values titles — lang joins
            // previously blanked titles and broke the attributes UI.
            $data = UpdatedInventory::with('inventory_attributes.attribute_value')
                ->where('product_id', $productId)
                ->get();

            return response()->json(new Response($request->token, $data));

        } catch (\Exception $ex) {
            return response()->json(Validation::error($request->token, $ex->getMessage()));
        }
    }

    public function action(Request $request, $productId)
    {
        try {
            $lang = $request->header('language');


            $validate = Validation::updatedInventory($request, 'inventory');
            if ($validate) {
                return response()->json($validate);
            }

            // Любая комбинация, уже попавшая в заказ (даже отменённый), защищена FK
            // ordered_products.inventory_id → updated_inventories.id. Удалять нельзя.
            $protectedInventoryIds = OrderedProduct::query()
                ->where('product_id', $productId)
                ->whereNotNull('inventory_id')
                ->where('inventory_id', '!=', 0)
                ->pluck('inventory_id')
                ->unique()
                ->values()
                ->all();


            $now = Carbon::now();
            $product = Product::where('id', $productId)->select(['offered', 'selling'])->first();
            $currentPrice = $product->offered > 0 ? $product->offered : $product->selling;

            $data = UpdatedInventory::with('inventory_attributes.attribute_value')
                ->where('product_id', $productId)->get();




            // Preparing the existing inventory attributes for checking
            $deletedInventories = [];

            $existingImages = [];



            $existingAttributes = [];
            foreach ($data as $i) {
                array_push($deletedInventories, $i->id);
                if (!key_exists($i->id, $existingAttributes)) {
                    $existingAttributes[$i->id] = [];
                }


                foreach ($i->inventory_attributes as $j) {
                    array_push($existingAttributes[$i->id], $j->attribute_value['id']);
                }
            }






            // Add / edit / delete inventories
            foreach ($request->inventories as $i) {



                if(!key_exists('values', $i)){
                    $i['values'] = [];
                }


                $price = 0;
                if (count($i['values']) > 0) {
                    $price = $currentPrice != $i['price'] ? $i['price'] : 0;
                }




                // Inventory updating
                if (key_exists('id', $i) && $i['id'] && key_exists($i['id'], $existingAttributes)) {
                    UpdatedInventory::where('id', $i['id'])->update([
                        'quantity' => $i['quantity'],
                        'sku' => $i['sku'],
                        'price' => $price
                    ]);



                    // Add / edit / delete inventory attributes
                    $addedAttributes = [];
                    foreach ($i['values'] as $j) {
                        // Checking if the attribute value already exists
                        if (($key = array_search($j['id'], $existingAttributes[$i['id']])) !== false) {
                            unset($existingAttributes[$i['id']][$key]);

                        } else {
                            array_push($addedAttributes, [
                                'inventory_id' => $i['id'],
                                'attribute_value_id' => $j['id'],
                                'updated_at' => $now,
                                'created_at' => $now
                            ]);
                        }
                    }


                    $newImagesArr = [];



                    InventoryAttribute::whereIn('id', $existingAttributes[$i['id']])->delete();

                    InventoryAttribute::insert($addedAttributes);


                    // Removing the inventory from array to delete the inventory from database
                    if (($key = array_search($i['id'], $deletedInventories)) !== false) {
                        unset($deletedInventories[$key]);
                    }
                } else {


                    // Inventory adding
                    $addedInventory = UpdatedInventory::create([
                        'product_id' => $productId,
                        'quantity' => $i['quantity'],
                        'sku' => $i['sku'],
                        'price' => $price
                    ]);

                    // Adding inventory attributes
                    $addedAttributes = [];
                    foreach ($i['values'] as $j) {
                        array_push($addedAttributes, [
                            'inventory_id' => $addedInventory['id'],
                            'attribute_value_id' => $j['id'],
                            'updated_at' => $now,
                            'created_at' => $now
                        ]);
                    }



                    InventoryAttribute::insert($addedAttributes);
                }
            }


            // Ещё раз отфильтруем по FK (на случай гонок / пропущенных id).
            if (!empty($deletedInventories)) {
                $stillReferenced = OrderedProduct::whereIn('inventory_id', $deletedInventories)
                    ->pluck('inventory_id')
                    ->unique()
                    ->all();
                $protectedInventoryIds = array_values(array_unique(array_merge(
                    $protectedInventoryIds,
                    $stillReferenced
                )));
            }

            // Комбинации из заказов не удаляем — только снимаем с продажи.
            if (!empty($protectedInventoryIds)) {
                $toKeep = array_values(array_intersect($deletedInventories, $protectedInventoryIds));
                $deletedInventories = array_values(array_diff($deletedInventories, $protectedInventoryIds));
                if (!empty($toKeep)) {
                    UpdatedInventory::whereIn('id', $toKeep)->update(['quantity' => 0]);
                }
            }

            // Deleting inventories that are safe to remove
            if (!empty($deletedInventories)) {
                InventoryAttribute::whereIn('inventory_id', $deletedInventories)->delete();
                Cart::whereIn('inventory_id', $deletedInventories)->delete();
                UpdatedInventory::whereIn('id', $deletedInventories)->delete();
            }


            $result = UpdatedInventory::with('inventory_attributes.attribute_value')
                ->where('product_id', $productId)
                ->get();

            return response()->json(new Response($request->token, $result));

        } catch (\Exception $ex) {



            return response()->json(Validation::error(null, explode('.', $ex->getMessage())[0], 'inventory'));
        }
    }
}
