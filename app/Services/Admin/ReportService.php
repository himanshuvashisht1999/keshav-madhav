<?php

namespace App\Services\Admin;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Auth;
use App\Models\Vendor;
use App\Models\OrderMain;
use App\Models\ProductionSlipDigitizationParts;
use App\Models\OrderProductSet;
use App\Models\MasterSizeMeasurement;
use App\Models\FabricReceipt;
use App\Models\FabricReceiptDetail;
use App\Models\Fabric;
use App\Models\MasterFabricWarehouse;
use App\Models\PurchaseOrder;
use App\Models\OrderStageTracking;
use App\Models\OrderStageWiseTimeTracking;
use App\Models\MasterProductStage;
use App\Models\PackingCarton;
use App\Models\MasterCustomer;
use App\Models\OrderDispatch;
use App\Models\FabricRollAssigning;
use App\Models\OrderStageTransaction;
use App\Models\OrderPrintingStageTransaction;

use Carbon\Carbon;

class ReportService
{

    //    public function salesOrder(Request $request){
//         $orders = OrderMain::with('customer')->all();
//         foreach($orders as $order){
//             $all_data = ProductionSlipDigitizationParts::where('from_stage_id',3)->where('to_stage_id',4)->where('order_no',$order->sku)->get();
//             $lot_no = '';
//             $total_pieces = 0;
//             foreach($all_data as $single_data){
//                 $part_data = ProductionSlipDigitizationParts::where('id',$single_data->id)->first();
//                 if($part_data){
//                     $master_size = MasterSize::where('id',$part_data->set_size)->first();
//                     $lot_no = $part_data->lot_no;
//                     $total_pieces+= $part_data->set_quantity;
//                 }
//             }
//             if($data){
//                 $result['order_date'] = $order->created_at;
//                 $result['customer'] = $order->customer->name;
//                 $result['order_no'] = $order->created_at;
//                 $result['lot_no'] = $lot_no;
//                 $result['total_pieces'] = $total_pieces;
//                 $result['pieces_in_lot'] = $order->created_at;
//                 $result['status'] = $order->created_at;
//             }
//         }


    //         dd($order_ids);
//    }

    /**
     * Sales Order report (admin page and export, owner Sales Orders): one row per lot of each order.
     * order_done = the order is marked Completed (status 3). A lot of a Completed order is not in production, so it
     * is never delayed (same rule as the owner Lots page and Home): isDelayed 'No'. plan_missed keeps the lot's own
     * figure (its current stage is past its planned end). delay_status Yes / No filters on isDelayed; any other
     * value is ignored.
     */
    public function salesOrder(Request $request)
    {
        // Built from the real lot records (order_lots, roll sheets, stage moves, packing cartons).
        $orders = $this->reportOrders($request);
        $totals = $this->orderPieces($orders->pluck('id'));
        $lots = $this->reportLots($orders->pluck('id'), $request);
        $facts = $this->lotFacts($lots->flatten()->pluck('lot_no'));
        $now = now()->toDateTimeString();
        $delayFilter = in_array($request->delay_status, ['Yes', 'No'], true) ? $request->delay_status : null;

        $result = [];
        foreach ($orders as $order) {
            $base = [
                'order_date' => $order->created_at,
                'order_id' => $order->id,
                'customer' => $order->customer->name ?? '',
                'order_no' => $order->sku,
                'total_pcs_in_order' => (int) ($totals[$order->id] ?? 0),
                'order_done' => (int) $order->status === 3,
            ];
            $orderLots = $lots[$order->id] ?? collect();

            if ($orderLots->isEmpty()) {
                if ($request->filled('lot_no') || $delayFilter === 'Yes') {
                    continue;
                }
                $result[] = $base + [
                    'lot_no' => '-',
                    'pieces_in_lot' => 0,
                    'dispatched' => 0,
                    'stage_name' => 'Not Issued',
                    'isDelayed' => 'No',
                    'plan_missed' => 'No',
                    'allowed_till_datetime' => null,
                    'current_datetime' => $now,
                ];
                continue;
            }

            foreach ($orderLots as $lot) {
                $f = $facts[self::lotKey($lot->lot_no)];
                // a lot of a Completed order is not delayed (not in production any more)
                $isDelayed = $base['order_done'] ? 'No' : $f['is_delayed'];
                if ($delayFilter && $delayFilter !== $isDelayed) {
                    continue;
                }
                $result[] = $base + [
                    'lot_no' => $lot->lot_no,
                    'pieces_in_lot' => $f['pieces'],
                    'dispatched' => $f['dispatched'] + $f['in_stock'],
                    'stage_name' => $f['stage_name'],
                    'isDelayed' => $isDelayed,
                    'plan_missed' => $f['is_delayed'],
                    'allowed_till_datetime' => $f['allowed_till'],
                    'current_datetime' => $now,
                ];
            }
        }

        return collect($result)->groupBy('order_no');
    }

    /** Orders of the Sales Order / Order Tracking reports (same filters as before; customer = the order's customer). */
    private function reportOrders(Request $request)
    {
        return OrderMain::with('customer')
            ->when($request->filled('order_no'), function ($q) use ($request) {
                $q->where('sku', 'like', '%' . $request->order_no . '%');
            })
            ->when($request->filled('customer_id'), function ($q) use ($request) {
                $q->where('master_customer_id', $request->customer_id);
            })
            ->when($request->filled('date_from'), function ($q) use ($request) {
                $q->whereDate('created_at', '>=', $request->date_from);
            })
            ->when($request->filled('date_to'), function ($q) use ($request) {
                $q->whereDate('created_at', '<=', $request->date_to);
            })
            ->orderBy('id', 'desc')
            ->get();
    }

    /** Ordered pieces per order (sum of its lines). */
    private function orderPieces($orderIds)
    {
        return OrderProductSet::whereIn('order_main_id', $orderIds)
            ->groupBy('order_main_id')
            ->selectRaw('order_main_id, SUM(total_quantity) as pcs')
            ->pluck('pcs', 'order_main_id');
    }

    /** Lots of the orders, grouped by order id (optional lot no filter). */
    private function reportLots($orderIds, Request $request)
    {
        return \App\Models\OrderLot::whereIn('order_main_id', $orderIds)
            ->when($request->filled('lot_no'), function ($q) use ($request) {
                $q->where('lot_no', 'like', '%' . $request->lot_no . '%');
            })
            ->orderBy('id')
            ->get(['id', 'order_main_id', 'order_products_set_id', 'lot_no'])
            ->groupBy('order_main_id');
    }

    /** lotFacts() for other pages (owner panel, WIP Complete): facts of each lot, keyed by lotKeyOf($lotNo). */
    public function lotProgress($lotNos): array
    {
        return $this->lotFacts($lotNos);
    }

    public static function lotKeyOf($lotNo): string
    {
        return self::lotKey($lotNo);
    }

    private static function lotKey($lotNo): string
    {
        return mb_strtolower(rtrim((string) $lotNo));
    }

    /**
     * What the records say about each lot:
     * - pieces: cut into the lot (roll sheets, as the Lots report)
     * - dispatched / in_stock: packed pieces in dispatched cartons / in domestic stock cartons
     * - stage: where the latest move sent the lot (same rule as getLastCurrentStage); "Dispatched" once all
     *   cut pieces have left packing (dispatched or put in domestic stock)
     * - is_delayed: the current stage's plan (order_lot_stage_timings) is not finished and its planned end
     *   (allowed_till) has passed
     * - expected_end: the latest planned end of the lot's stages
     */
    private function lotFacts($lotNos): array
    {
        $lotNos = collect($lotNos)->map(fn($l) => (string) $l)->filter(fn($l) => $l !== '')->unique()->values()->all();
        $facts = [];
        foreach ($lotNos as $l) {
            $facts[self::lotKey($l)] = ['lot_no' => $l, 'pieces' => 0, 'packed' => 0, 'dispatched' => 0, 'in_stock' => 0,
                'stage_id' => 3, 'stage_name' => 'Cutting', 'is_delayed' => 'No', 'allowed_till' => null, 'expected_end' => null];
        }
        if (!$facts) {
            return [];
        }
        $put = function ($lot, $field, $value) use (&$facts) {
            $key = self::lotKey($lot);
            if (isset($facts[$key])) {
                $facts[$key][$field] = $value;
            }
        };
        $stageNames = MasterProductStage::pluck('name', 'id');
        $latest = [];
        $timings = collect();

        foreach (array_chunk($lotNos, 500) as $chunk) {
            \DB::table('production_fabric_roll_assigning as r')
                ->join('production_fabric_roll_assigning_details as d', 'd.production_fabric_roll_assigning_id', '=', 'r.id')
                ->whereIn('r.lot_no', $chunk)->groupBy('r.lot_no')
                ->selectRaw('r.lot_no, SUM(d.quantity) as pcs')->get()
                ->each(fn($r) => $put($r->lot_no, 'pieces', (int) $r->pcs));

            \DB::table('packing_items as p')
                ->leftJoin('packing_cartons as c', 'c.id', '=', 'p.packing_carton_id')
                ->whereIn('p.lot_no', $chunk)->groupBy('p.lot_no')
                ->selectRaw('p.lot_no, SUM(p.quantity) as packed, SUM(CASE WHEN c.status = 2 THEN p.quantity ELSE 0 END) as dispatched, SUM(CASE WHEN c.status = 3 THEN p.quantity ELSE 0 END) as in_stock')
                ->get()
                ->each(function ($r) use ($put) {
                    $put($r->lot_no, 'packed', (int) $r->packed);
                    $put($r->lot_no, 'dispatched', (int) $r->dispatched);
                    $put($r->lot_no, 'in_stock', (int) $r->in_stock);
                });

            // latest move of each kind (highest id), then the newest of those, in getLastCurrentStage's order
            foreach (['order_stage_transactions', 'order_godam_stage_transactions', 'order_printing_stage_transactions', 'order_printing_to_stiching_transactions'] as $table) {
                $rows = \DB::table($table . ' as t')
                    ->joinSub(\DB::table($table)->whereIn('lot_no', $chunk)->groupBy('lot_no')->selectRaw('MAX(id) as mid'), 'm', 'm.mid', '=', 't.id')
                    ->get(['t.lot_no', 't.to_stage_id', 't.created_at']);
                foreach ($rows as $r) {
                    $key = self::lotKey($r->lot_no);
                    if (!isset($latest[$key]) || (string) $r->created_at > (string) $latest[$key]->created_at) {
                        $latest[$key] = $r;
                    }
                }
            }

            $timings = $timings->concat(\App\Models\OrderLotStageTiming::whereIn('lot_no', $chunk)->get(['lot_no', 'master_stage_id', 'end_date', 'complete_date']));
        }
        $timings = $timings->groupBy(fn($t) => self::lotKey($t->lot_no));

        foreach ($facts as $key => &$f) {
            if (isset($latest[$key]) && isset($stageNames[$latest[$key]->to_stage_id])) {
                $f['stage_id'] = (int) $latest[$key]->to_stage_id;
                $f['stage_name'] = $stageNames[$latest[$key]->to_stage_id];
            }
            $lotTimings = $timings[$key] ?? collect();
            $ends = $lotTimings->pluck('end_date')->filter();
            $f['expected_end'] = $ends->isNotEmpty() ? (string) $ends->max() : null;

            if ($f['pieces'] > 0 && $f['dispatched'] + $f['in_stock'] >= $f['pieces']) {
                $f['stage_id'] = 12;
                $f['stage_name'] = ($f['in_stock'] > 0 && $f['dispatched'] == 0) ? 'Packed (stock)' : 'Dispatched';
                continue;
            }
            $plan = $lotTimings->firstWhere('master_stage_id', $f['stage_id']);
            if ($plan && $plan->end_date) {
                $f['allowed_till'] = (string) $plan->end_date;
                if (!$plan->complete_date && now()->gt(Carbon::parse($plan->end_date))) {
                    $f['is_delayed'] = 'Yes';
                }
            }
        }
        unset($f);

        return $facts;
    }

    /**
     * Stage figures of many lots at once, keyed [lotKeyOf($lotNo)][$stageId]. Each entry holds exactly what
     * getLotDetails($lotNo, $stageId) returns (unit_name, quantity = In, remaining_quantity = WIP, done,
     * time_allocation, completed_time, start_date) plus unit_count (how many units received pieces at the stage).
     * A fixed number of grouped queries per 500 lots instead of ~5 queries per lot and stage.
     * $stageIds defaults to master_stages().
     */
    public function lotStageFigures($lotNos, $stageIds = null): array
    {
        // one entry per lot key (lot numbers match case-insensitively, like the database)
        $lotNos = collect($lotNos)->map(fn($l) => (string) $l)->filter(fn($l) => $l !== '')
            ->unique(fn($l) => self::lotKey($l))->values()->all();
        $stageIds = collect($stageIds ?? $this->master_stages()->pluck('id'))->map(fn($s) => (int) $s)->unique()->values()->all();
        if (!$lotNos || !$stageIds) {
            return [];
        }

        // receipts of a stage come from one table, its sends from several (same tables as getLotDetails)
        $tables = ['stage' => 'order_stage_transactions', 'godam' => 'order_godam_stage_transactions',
            'printing' => 'order_printing_stage_transactions', 'p2s' => 'order_printing_to_stiching_transactions'];
        $receiptTable = fn($s) => $s === 1 ? 'printing' : ($s === 13 ? 'godam' : 'stage');
        $sendTables = fn($s) => $s === 1 ? ['p2s', 'godam', 'printing', 'stage'] : ['stage', 'godam'];
        $isReverse = function ($r) {
            if ($r->type == 2) {
                return true;
            }
            return $r->from_stage_id && $r->to_stage_id
                && $r->from_stage_id >= 4 && $r->from_stage_id <= 12 && $r->to_stage_id >= 4 && $r->to_stage_id <= 12
                && $r->from_stage_id > $r->to_stage_id;
        };
        // unit-to-unit transfer inside one stage: neither a receipt nor a send (as getLotDetails)
        $sameStage = fn($r) => $r->from_stage_id !== null && $r->to_stage_id !== null && (int) $r->from_stage_id === (int) $r->to_stage_id;

        $moves = [];    // [lotKey][table][] = group (from, to, type, unit, qty, first_id)
        $packed = [];   // [lotKey] => packed pcs (packing_items)
        $outflow = [];  // [lotKey] => debit / dead / sampling / damage pcs (non-packing outflows)
        $timings = [];  // [lotKey][stageId] => OrderLotStageTiming
        $sets = [];     // [lotKey] => order lines whose design number is the lot no (stage 3 only)
        $unitIds = [];

        foreach (array_chunk($lotNos, 500) as $chunk) {
            foreach ($tables as $k => $table) {
                \DB::table($table)->whereIn('lot_no', $chunk)
                    ->groupBy('lot_no', 'from_stage_id', 'to_stage_id', 'type', 'sub_stage_id_to')
                    ->selectRaw('lot_no, from_stage_id, to_stage_id, type, sub_stage_id_to, SUM(quantity) as qty, MIN(id) as first_id')
                    ->get()
                    ->each(function ($r) use (&$moves, &$unitIds, $k) {
                        $moves[self::lotKey($r->lot_no)][$k][] = $r;
                        if ($r->sub_stage_id_to) {
                            $unitIds[(int) $r->sub_stage_id_to] = true;
                        }
                    });
            }
            if (in_array(11, $stageIds, true)) {
                \DB::table('packing_items')->whereIn('lot_no', $chunk)->groupBy('lot_no')
                    ->selectRaw('lot_no, SUM(quantity) as qty')->get()
                    ->each(function ($r) use (&$packed) { $packed[self::lotKey($r->lot_no)] = ($packed[self::lotKey($r->lot_no)] ?? 0) + (int) $r->qty; });
                \DB::table('production_outflow_inventories')->whereIn('lot_no', $chunk)->whereNotIn('type', ['packing', 'packing_divert'])
                    ->groupBy('lot_no')->selectRaw('lot_no, SUM(quantity) as qty')->get()
                    ->each(function ($r) use (&$outflow) { $outflow[self::lotKey($r->lot_no)] = ($outflow[self::lotKey($r->lot_no)] ?? 0) + (int) $r->qty; });
            }
            \App\Models\OrderLotStageTiming::whereIn('lot_no', $chunk)->whereIn('master_stage_id', $stageIds)->orderBy('id')
                ->get(['id', 'lot_no', 'master_stage_id', 'unit_id', 'start_date', 'end_date', 'complete_date'])
                ->each(function ($t) use (&$timings, &$unitIds) {
                    $key = self::lotKey($t->lot_no);
                    if (!isset($timings[$key][(int) $t->master_stage_id])) {
                        $timings[$key][(int) $t->master_stage_id] = $t;
                    }
                    if ($t->unit_id) {
                        $unitIds[(int) $t->unit_id] = true;
                    }
                });
            if (in_array(3, $stageIds, true)) {
                OrderProductSet::whereIn('design_number', $chunk)->orderBy('id')
                    ->get(['id', 'design_number', 'total_quantity', 'remain_total_quantity', 'stage_master_unit_id'])
                    ->each(function ($s) use (&$sets, &$unitIds) {
                        $sets[self::lotKey($s->design_number)][] = $s;
                        if ($s->stage_master_unit_id) {
                            $unitIds[(int) $s->stage_master_unit_id] = true;
                        }
                    });
            }
        }
        $unitNames = $unitIds ? \App\Models\StageMasterUnit::whereIn('id', array_keys($unitIds))->pluck('name', 'id')->all() : [];

        $result = [];
        foreach ($lotNos as $lotNo) {
            $key = self::lotKey($lotNo);
            foreach ($stageIds as $s) {
                $unitName = '-';
                $unitCount = 0;
                if ($s === 3) {
                    $records = collect($sets[$key] ?? []);
                    $first = $records->first();
                    $unitName = ($first && $first->stage_master_unit_id ? ($unitNames[(int) $first->stage_master_unit_id] ?? null) : null) ?? '-';
                    $unitCount = $records->pluck('stage_master_unit_id')->filter()->unique()->count();
                    $totalQuantity = $records->sum('total_quantity');
                    $remainingQuantity = $records->sum('remain_total_quantity');
                } else {
                    $in1 = $inAll = $outT2 = $outAll = 0;
                    $firstId = null;
                    $units = [];
                    foreach ($moves[$key][$receiptTable($s)] ?? [] as $r) {
                        if ($r->to_stage_id === null || (int) $r->to_stage_id !== $s) {
                            continue;
                        }
                        // the stage's unit is the unit of its first receipt (lowest id), as getLotDetails
                        if ($firstId === null || (int) $r->first_id < $firstId) {
                            $firstId = (int) $r->first_id;
                            $unitName = ($r->sub_stage_id_to ? ($unitNames[(int) $r->sub_stage_id_to] ?? null) : null) ?? '-';
                        }
                        if ($r->sub_stage_id_to) {
                            $units[(int) $r->sub_stage_id_to] = true;
                        }
                        if ($sameStage($r)) {
                            continue;
                        }
                        $inAll += (int) $r->qty;
                        if (!$isReverse($r)) {
                            $in1 += (int) $r->qty;
                        }
                    }
                    $unitCount = count($units);
                    foreach ($sendTables($s) as $t) {
                        foreach ($moves[$key][$t] ?? [] as $r) {
                            if ($r->from_stage_id === null || (int) $r->from_stage_id !== $s || $sameStage($r)) {
                                continue;
                            }
                            $outAll += (int) $r->qty;
                            if ($isReverse($r)) {
                                $outT2 += (int) $r->qty;
                            }
                        }
                    }
                    if ($s === 11) {
                        $outAll += ($packed[$key] ?? 0) + ($outflow[$key] ?? 0);
                    }
                    $totalQuantity = max(0, $in1 - $outT2);
                    $remainingQuantity = max(0, $inAll - $outAll);
                }

                $timing = $timings[$key][$s] ?? null;
                if ($unitName === '-' && $timing && $timing->unit_id) {
                    $unitName = $unitNames[(int) $timing->unit_id] ?? '-';
                }

                $result[$key][$s] = [
                    'unit_name' => $unitName,
                    'unit_count' => $unitCount,
                    'quantity' => $totalQuantity,
                    'remaining_quantity' => $remainingQuantity,
                    'done' => max(0, $totalQuantity - $remainingQuantity),
                    'time_allocation' => $timing->end_date ?? null,
                    'completed_time' => $timing->complete_date ?? null,
                    'start_date' => $timing->start_date ?? null,
                ];
            }
        }

        return $result;
    }

    /**
     * Lots of the WIP Complete report (admin and owner). Orders of the customer (all customers when none is given)
     * that have lots, newest first, then each order line and its lots, as the report always listed them.
     * Chosen orders / designs / lots that do not belong to the customer are dropped (a stale filter used to empty the page).
     * Returns the filter options, the filters actually applied and the rows [order, set, lot].
     */
    public function wipCompleteLots($customerId, $orderIds = [], $designNos = [], $lotNos = [], $season = null): array
    {
        $orders = OrderMain::when($customerId, fn($q) => $q->where('master_customer_id', $customerId))
            ->with(['OrderProductSets' => fn($q) => $q->has('orderLots'), 'OrderProductSets.orderLots', 'OrderProductSets.season'])
            ->latest()
            ->get();

        // season of the order line ('none' = without season); the choices and rows keep only matching lines
        $seasonOk = fn($set) => $season === null || $season === ''
            || ($season === 'none' ? $set->product_season_id === null : (int) $set->product_season_id === (int) $season);

        $options = ['orders' => [], 'designs' => [], 'lots' => []];
        foreach ($orders as $order) {
            $sets = $order->OrderProductSets->filter($seasonOk);
            if ($sets->isEmpty()) {
                continue;
            }
            $options['orders'][$order->id] = $order->sku;
            foreach ($sets as $set) {
                if (!empty($set->design_number)) {
                    $options['designs'][$set->design_number][$order->id] = $order->id;
                }
                foreach ($set->orderLots as $lot) {
                    $options['lots'][$lot->lot_no] = ['order_id' => $order->id, 'design' => $set->design_number];
                }
            }
        }

        // keep only choices that exist for this customer (same loose match as the filter below)
        $keep = fn($chosen, $available) => array_values(array_filter((array) $chosen, fn($v) => $v !== null && $v !== '' && in_array($v, $available)));
        $orderIds = $keep($orderIds, array_keys($options['orders']));
        $designNos = $keep($designNos, array_map('strval', array_keys($options['designs'])));
        $lotNos = $keep($lotNos, array_map('strval', array_keys($options['lots'])));

        $rows = [];
        foreach ($orders as $order) {
            if (!empty($orderIds) && !in_array($order->id, $orderIds)) {
                continue;
            }
            foreach ($order->OrderProductSets as $set) {
                if (!$seasonOk($set)) {
                    continue;
                }
                if (!empty($designNos) && !in_array($set->design_number, $designNos)) {
                    continue;
                }
                foreach ($set->orderLots as $lot) {
                    if (!empty($lotNos) && !in_array($lot->lot_no, $lotNos)) {
                        continue;
                    }
                    $rows[] = ['order' => $order, 'set' => $set, 'lot' => $lot];
                }
            }
        }

        // a lot is listed only when it has roll sheets or a cutting entry with its order line (what lotDetails() needed)
        $lotKeys = array_map(fn($r) => (string) $r['lot']->lot_no, $rows);
        $known = [];
        foreach (array_chunk(array_values(array_unique($lotKeys)), 500) as $chunk) {
            FabricRollAssigning::whereIn('lot_no', $chunk)->distinct()->pluck('lot_no')
                ->each(function ($l) use (&$known) { $known[self::lotKey($l)] = true; });
        }
        $missing = array_values(array_filter(array_unique($lotKeys), fn($l) => !isset($known[self::lotKey($l)])));
        if ($missing) {
            $seen = [];
            \App\Models\OrderCuttingStage::with('orderProductSet:id')->whereIn('lot_no', $missing)->orderBy('id')->get(['id', 'lot_no', 'set_product_id'])
                ->each(function ($c) use (&$seen, &$known) {
                    $key = self::lotKey($c->lot_no);
                    if (!isset($seen[$key])) {
                        $seen[$key] = true;
                        if ($c->orderProductSet) {
                            $known[$key] = true;
                        }
                    }
                });
        }
        $rows = array_values(array_filter($rows, fn($r) => $r['lot']->lot_no && isset($known[self::lotKey($r['lot']->lot_no)])));

        return [
            'options' => $options,
            'selected' => ['order_ids' => $orderIds, 'design_nos' => $designNos, 'lot_nos' => $lotNos],
            'rows' => $rows,
        ];
    }

    // public function getSalesOrderDetails($id)
    // {
    //     // 1. Fetch Order and Product Sets
    //     $order = OrderMain::where('id', $id) // Switch to ID
    //         ->with([
    //             'customer',
    //             'OrderProductSets.colors',
    //             'OrderProductSets.sizeMeasurement'
    //         ])
    //         ->firstOrFail();

    //     // 2. Process hierarchy
    //     // Structure: Order -> Sets -> Lots -> Transactions

    //     $order->OrderProductSets->each(function ($set) {

    //         // Collect Unique Lots for this set
    //         // Lots can be found via product_set_details -> fabric_roll_assigning
    //         // Or if design level, maybe we need to fetch lots by design_id?
    //         // Let's stick to what we know: fabric_roll_assigning links to order_products_set_id

    //         $lots = \App\Models\FabricRollAssigning::where('order_products_set_id', $set->id)
    //             ->with(['stageMasterUnit.masterStage'])
    //             ->get();
    //         $allStages = \App\Models\MasterProductStage::where('status', 1)->get()
    //             ->sortBy(function ($stage) {
    //                 $order = [3, 2, 1, 4, 5, 6, 7, 8, 9, 10, 11, 12];
    //                 $pos = array_search($stage->id, $order);
    //                 return $pos === false ? 999 : $pos;
    //             });


    //         $lots->each(function ($lot) use ($allStages, $set) {
    //             // Fetch transaction history
    //             $transactions = \App\Models\OrderStageTransaction::where('lot_no', $lot->lot_no)->get();

    //             // Calculate Initial Pieces from Roll Assigning (Input to Cutting - Stage 3)
    //             // We need to calculate pieces from meter or if it's stored.
    //             // Looking at earlier code index: $pieces_in_lot += $no_of_pcs * $single_part->set_quantity;
    //             // But FabricRollAssigning doesn't have set_quantity. It has meter.
    //             // Actually, the lot is created IN Cutting. 
    //             // Let's assume the "Total Pcs" for the lot is the sum of quantities of the first transaction? 
    //             // OR we can sum up everything that ENTERED a stage.

    //             $summary = [];

    //             foreach($allStages as $stage) {

    //                 // IN: Transactions arriving at this stage
    //                 // If multiple sources send to this stage (e.g. Stitching receives from Cutting AND Printing),
    //                 // they are likely parallel parts of the same lot. We should take the MAX flow, not SUM.
    //                 // Group by 'from_stage_id' and sum, then take max.

    //                 $inFlows = $transactions->where('to_stage_id', $stage->id)
    //                     ->groupBy('from_stage_id')
    //                     ->map(function ($rows) {
    //                         return $rows->sum('quantity');
    //                     });

    //                 $in = $inFlows->isEmpty() ? 0 : $inFlows->max();

    //                 // OUT: Transactions leaving this stage
    //                 // If sending to multiple targets (e.g. Cutting sends to Stitching AND Printing),
    //                 // we should take the MAX flow to determine how much "Lot Quantity" has moved on.

    //                 $outFlows = $transactions->where('from_stage_id', $stage->id)
    //                     ->groupBy('to_stage_id')
    //                     ->map(function ($rows) {
    //                         return $rows->sum('quantity');
    //                     });

    //                 $out = $outFlows->isEmpty() ? 0 : $outFlows->max();

    //                 // Special Case: Cutting (Stage 3) - Initial In
    //                 if ($stage->id == 3 && $in == 0) {
    //                      $parts = \App\Models\ProductionSlipDigitizationParts::where('lot_no', $lot->lot_no)->get();
    //                      $initial_pcs = 0;
    //                      foreach($parts as $part){
    //                          $pcs_per_set = \App\Models\MasterSizeMeasurement::where('id', $part->set_size)->value('no_of_pcs') ?? 0;
    //                          $initial_pcs += ($part->set_quantity * $pcs_per_set);
    //                      }
    //                      // If we found initial pcs, that's our IN.
    //                      if($initial_pcs > 0) {
    //                          $in = $initial_pcs;
    //                      }
    //                 }


    //                 $summary[] = [
    //                     'stage_name' => $stage->name,
    //                     'in' => $in,
    //                     'out' => $out,
    //                     'balance' => $in - $out
    //                 ];

    //             }

    //             $lot->stage_summary = $summary;

    //             // Keep history for detailed view if needed
    //             $lot->history = $transactions->load(['from_stage', 'to_stage']);
    //         });

    //         $set->lots = $lots;
    //     });

    //     return $order;
    // }

    // optimize code rrr 
    public function getSalesOrderDetails($id)
    {
        $order = OrderMain::where('id', $id)
            ->with([
                'customer',
                'OrderProductSets.colors',
                'OrderProductSets.sizeMeasurement'
            ])
            ->firstOrFail();

        $allStages = \App\Models\MasterProductStage::where('status', 1)->get()
            ->sortBy(function ($stage) {
                $order = [3, 2, 1, 13, 4, 5, 6, 7, 8, 9, 10, 11, 12];
                $pos = array_search($stage->id, $order);
                return $pos === false ? 999 : $pos;
            });
        $stageNames = \App\Models\MasterProductStage::pluck('name', 'id');

        $order->OrderProductSets->each(function ($set) use ($allStages, $stageNames) {

            $lots = \App\Models\OrderLot::where('order_products_set_id', $set->id)->orderBy('id')->get(['id', 'lot_no', 'order_products_set_id']);

            if ($lots->isEmpty()) {
                $set->lots = collect();
                return;
            }

            $lotNos = $lots->pluck('lot_no')->all();
            $facts = $this->lotFacts($lotNos);

            // every move of the lots: normal, printing, printing -> stitching, godam
            $moves = collect();
            foreach (['order_stage_transactions', 'order_printing_stage_transactions', 'order_printing_to_stiching_transactions', 'order_godam_stage_transactions'] as $table) {
                $moves = $moves->concat(\DB::table($table)->whereIn('lot_no', $lotNos)
                    ->get(['lot_no', 'from_stage_id', 'to_stage_id', 'quantity', 'remarks', 'processed_by', 'created_at']));
            }
            $movesByLot = $moves->groupBy(fn($m) => self::lotKey($m->lot_no));

            // processed_by holds the id of the admin who digitised the move: show the name, not the number
            $adminIds = $moves->pluck('processed_by')->map(fn($id) => (int) $id)->filter()->unique()->values();
            $adminNames = $adminIds->isEmpty() ? collect() : \App\Models\User::whereIn('id', $adminIds->all())->get()
                ->mapWithKeys(fn($u) => [$u->id => trim($u->name, ' .')]);

            $lots->each(function ($lot) use ($allStages, $stageNames, $facts, $movesByLot, $adminNames) {
                $f = $facts[self::lotKey($lot->lot_no)];
                $lotMoves = ($movesByLot[self::lotKey($lot->lot_no)] ?? collect())
                    ->filter(fn($m) => (int) $m->from_stage_id !== (int) $m->to_stage_id); // unit to unit inside one stage is not a stage move
                // pieces that left packing: dispatched or put in domestic stock
                $left = $f['dispatched'] + $f['in_stock'];
                if ($left > 0) {
                    $lotMoves = $lotMoves->push((object) ['from_stage_id' => 11, 'to_stage_id' => 12, 'quantity' => $left]);
                }

                $summary = [];
                foreach ($allStages as $stage) {
                    $inFlows = $lotMoves->where('to_stage_id', $stage->id)->groupBy('from_stage_id')->map(fn($rows) => $rows->sum('quantity'));
                    $outFlows = $lotMoves->where('from_stage_id', $stage->id)->groupBy('to_stage_id')->map(fn($rows) => $rows->sum('quantity'));
                    $in = $inFlows->isEmpty() ? 0 : $inFlows->max();
                    $out = $outFlows->isEmpty() ? 0 : $outFlows->max();

                    // Cutting: what was cut into the lot
                    if ($stage->id == 3 && $in == 0) {
                        $in = $f['pieces'];
                    }

                    $summary[] = [
                        'stage_id' => $stage->id,
                        'stage_name' => $stage->name,
                        'in' => $in,
                        'out' => $out,
                        'balance' => $in - $out,
                    ];
                }

                $lot->stage_summary = $summary;
                $lot->current_stage = $f['stage_name'];
                $lot->history = ($movesByLot[self::lotKey($lot->lot_no)] ?? collect())
                    ->sortBy('created_at')
                    ->map(fn($m) => (object) [
                        'created_at' => Carbon::parse($m->created_at),
                        'from_stage' => (object) ['name' => $stageNames[$m->from_stage_id] ?? '-'],
                        'to_stage' => (object) ['name' => $stageNames[$m->to_stage_id] ?? '-'],
                        'quantity' => $m->quantity,
                        'remarks' => $m->remarks,
                        'processed_by' => ((int) $m->processed_by && $adminNames->has((int) $m->processed_by)) ? $adminNames[(int) $m->processed_by] : $m->processed_by,
                    ])->values();
            });

            $set->lots = $lots;
        });
        return $order;
    }

    public function stock(Request $request)
    {
        $level = 'fabrics';

        if ($request->filled('fabric_id') && $request->filled('type')) {
            $level = $request->type; // 'receipts' or 'usages'
        } elseif ($request->filled('fabric_id')) {
            $level = 'warehouses';
        }

        if ($level === 'fabrics') {
            // Level 1: All Fabrics Paginated manually joined for efficiency
            $query = Fabric::query()
                ->select([
                    'fabrics.id',
                    'fabrics.name',
                    'vendors.name as vendor_name'
                ])
                ->leftJoin('vendors', 'fabrics.vendor_id', '=', 'vendors.id');

            if ($request->filled('warehouse_id')) {
                $whIds = array_map('intval', (array) $request->warehouse_id);
                // Per-fabric sums for the chosen warehouses, each computed once and joined on fabric_id
                // (the old correlated subqueries ran 3 scans per fabric: 2-3 s per query).
                // received = receipts booked at the warehouses + moves in from warehouses outside the choice;
                // remaining = rolls lying there now. Moves between two chosen warehouses count in neither.
                $whReceived = \DB::table('fabric_receipt_details as frd')
                    ->join('fabric_receipts as fr', 'frd.fabric_receipt_id', '=', 'fr.id')
                    ->whereIn('fr.master_fabric_warehouse_id', $whIds)
                    ->groupBy('frd.fabric_id')
                    ->select('frd.fabric_id', \DB::raw('SUM(frd.meter) as meter'));
                $whTransferIn = \DB::table('fabric_transfer_items as fti')
                    ->join('fabric_transfers as ft', 'fti.fabric_transfer_id', '=', 'ft.id')
                    ->whereIn('ft.to_warehouse_id', $whIds)
                    ->whereNotIn('ft.from_warehouse_id', $whIds)
                    ->groupBy('fti.fabric_id')
                    ->select('fti.fabric_id', \DB::raw('SUM(fti.meter) as meter'));
                $whRemaining = \DB::table('fabric_receipt_details as frd')
                    ->whereIn('frd.master_fabric_warehouse_id', $whIds)
                    ->groupBy('frd.fabric_id')
                    ->select('frd.fabric_id', \DB::raw('SUM(frd.remaining_quantity) as meter'));
                $query->leftJoinSub($whReceived, 'wh_rec', 'wh_rec.fabric_id', '=', 'fabrics.id')
                    ->leftJoinSub($whTransferIn, 'wh_tin', 'wh_tin.fabric_id', '=', 'fabrics.id')
                    ->leftJoinSub($whRemaining, 'wh_rem', 'wh_rem.fabric_id', '=', 'fabrics.id')
                    ->selectRaw('(COALESCE(MAX(wh_rec.meter), 0) + COALESCE(MAX(wh_tin.meter), 0)) as total_received')
                    ->selectRaw('COALESCE(MAX(wh_rem.meter), 0) as total_remaining')
                    ->selectRaw('((COALESCE(MAX(wh_rec.meter), 0) + COALESCE(MAX(wh_tin.meter), 0)) - COALESCE(MAX(wh_rem.meter), 0)) as total_issued')
                    ->groupBy('fabrics.id', 'fabrics.name', 'vendors.name');
            } else {
                $query->selectRaw('COALESCE(SUM(fabric_receipt_details.meter), 0) as total_received')
                    ->selectRaw('COALESCE(SUM(fabric_receipt_details.remaining_quantity), 0) as total_remaining')
                    ->selectRaw('COALESCE(SUM(fabric_receipt_details.meter - fabric_receipt_details.remaining_quantity), 0) as total_issued')
                    ->leftJoin('fabric_receipt_details', 'fabrics.id', '=', 'fabric_receipt_details.fabric_id')
                    ->groupBy('fabrics.id', 'fabrics.name', 'vendors.name');
            }

            if ($request->filled('vendor_id')) {
                $vendorIds = array_filter((array) $request->vendor_id);
                if (!empty($vendorIds)) {
                    $query->whereIn('fabrics.vendor_id', $vendorIds);
                }
            }

            $query->having('total_received', '>', 0)
                ->when($request->filled('qty_from'), function ($q) use ($request) {
                    $q->having('total_remaining', '>=', $request->qty_from);
                })
                ->when($request->filled('qty_to'), function ($q) use ($request) {
                    $q->having('total_remaining', '<=', $request->qty_to);
                })
                ->when($request->filled('search'), function ($q) use ($request) {
                    $q->where('fabrics.name', 'LIKE', '%' . $request->search . '%');
                })
                ->orderBy('fabrics.name')
                ->orderBy('fabrics.id'); // same-name fabrics keep one order, so pages never repeat or skip a fabric

            $totalsQuery = clone $query;
            $totals = \DB::query()->fromSub($totalsQuery, 'sub')->selectRaw('
                SUM(total_received) as sum_received,
                SUM(total_issued) as sum_issued,
                SUM(total_remaining) as sum_remaining
            ')->first();

            if ($request->has('is_export')) {
                return ['level' => 'fabrics', 'data' => $query->get(), 'totals' => $totals];
            }
            return [
                'level' => 'fabrics', 
                'data' => $query->paginate(20)->withQueryString(),
                'totals' => $totals
            ];
        }

        if ($level === 'warehouses') {
            // Level 2: Warehouses for a specific Fabric
            $fabricId = (int) $request->fabric_id; // a number only: it is used inside raw SQL below
            $fabric = Fabric::find($fabricId);

            // Received = metres from suppliers booked at the warehouse. Moves between warehouses are their own
            // columns (each move is in at one row and out at another), so the row totals equal the fabric's own figures.
            $receivedSql = "COALESCE((SELECT SUM(frd.meter) FROM fabric_receipt_details frd JOIN fabric_receipts fr ON frd.fabric_receipt_id = fr.id WHERE frd.fabric_id = {$fabricId} AND fr.master_fabric_warehouse_id = master_fabric_warehouse.id), 0)";
            $movedInSql = "COALESCE((SELECT SUM(fti.meter) FROM fabric_transfer_items fti JOIN fabric_transfers ft ON fti.fabric_transfer_id = ft.id WHERE fti.fabric_id = {$fabricId} AND ft.to_warehouse_id = master_fabric_warehouse.id), 0)";
            $movedOutSql = "COALESCE((SELECT SUM(fti.meter) FROM fabric_transfer_items fti JOIN fabric_transfers ft ON fti.fabric_transfer_id = ft.id WHERE fti.fabric_id = {$fabricId} AND ft.from_warehouse_id = master_fabric_warehouse.id), 0)";
            $remainingSql = "(SELECT COALESCE(SUM(frd.remaining_quantity), 0) FROM fabric_receipt_details frd WHERE frd.fabric_id = {$fabricId} AND frd.master_fabric_warehouse_id = master_fabric_warehouse.id)";

            $query = \App\Models\MasterFabricWarehouse::query()
                ->select([
                    'master_fabric_warehouse.id as master_fabric_warehouse_id',
                    'master_fabric_warehouse.cutting_master_name',
                    \DB::raw("{$receivedSql} as total_received"),
                    \DB::raw("{$movedInSql} as total_moved_in"),
                    \DB::raw("{$movedOutSql} as total_moved_out"),
                    \DB::raw("{$remainingSql} as total_remaining"),
                    \DB::raw("({$receivedSql} + {$movedInSql} - {$movedOutSql} - {$remainingSql}) as total_issued"),
                ])
                ->where('master_fabric_warehouse.status', 1)
                ->havingRaw('(total_received + total_moved_in) > 0') // the fabric came into this warehouse (same rows as before)
                ->when($request->filled('qty_from'), function ($q) use ($request) {
                    $q->having('total_remaining', '>=', $request->qty_from);
                })
                ->when($request->filled('qty_to'), function ($q) use ($request) {
                    $q->having('total_remaining', '<=', $request->qty_to);
                });

            $data = $query->get();
            $data->each(function($item) {
                $item->master_fabric_warehouse = (object)['cutting_master_name' => $item->cutting_master_name];
            });
            $totals = (object) [
                'sum_received' => $data->sum('total_received'),
                'sum_moved_in' => $data->sum('total_moved_in'),
                'sum_moved_out' => $data->sum('total_moved_out'),
                'sum_issued' => $data->sum('total_issued'),
                'sum_remaining' => $data->sum('total_remaining'),
            ];

            return [
                'level' => 'warehouses',
                'fabric' => $fabric,
                'data' => $data,
                'totals' => $totals
            ];
        }

        if ($level === 'receipts') {
            $fabricId = (int) $request->fabric_id; // a number only: it is used inside raw SQL below
            $warehouseId = $request->warehouse_id;

            $query = FabricReceiptDetail::with(['fabric_receipt.vendor', 'fabric_receipt.cutting_master', 'purchase_order', 'master_fabric_warehouse', 'returns'])
                ->where('fabric_id', $fabricId);

            if ($warehouseId) {
                $whIds = (array) $warehouseId;
                $query->where(function ($q) use ($whIds) {
                    $q->whereHas('fabric_receipt', function ($fq) use ($whIds) {
                        $fq->whereIn('master_fabric_warehouse_id', $whIds);
                    })->orWhereIn('master_fabric_warehouse_id', $whIds);
                });
            }

            $query->when($request->filled('qty_from'), function ($q) use ($request) {
                    $q->where('remaining_quantity', '>=', $request->qty_from);
                })
                ->when($request->filled('qty_to'), function ($q) use ($request) {
                    $q->where('remaining_quantity', '<=', $request->qty_to);
                })
                ->orderBy('created_at', 'desc');

            if ($warehouseId) {
                $totals = $this->stockTotalsAt($fabricId, (array) $warehouseId);
            } else {
                $totalsQuery = clone $query;
                $totals = (object) [
                    'sum_received' => $totalsQuery->sum('meter'),
                    'sum_remaining' => $totalsQuery->sum('remaining_quantity'),
                    'sum_issued' => $totalsQuery->sum(\DB::raw('meter - remaining_quantity'))
                ];
            }

            // value of the listed rolls and metres sent back to the supplier, over all rows of the list (every page)
            $rowsQuery = (clone $query)->toBase()->reorder();
            $totals->sum_amount = (float) (clone $rowsQuery)->sum(\DB::raw('price_per_meter * meter'));
            $totals->sum_returned = (float) \DB::table('fabric_return_details')
                ->whereIn('fabric_receipt_detail_id', (clone $rowsQuery)->select('fabric_receipt_details.id'))
                ->sum('return_meter');

            if ($request->has('is_export')) {
                return [
                    'level' => 'receipts',
                    'fabric' => Fabric::find($fabricId),
                    'data' => $query->get(),
                    'totals' => $totals
                ];
            }
            return [
                'level' => 'receipts',
                'fabric' => Fabric::find($fabricId),
                'data' => $query->paginate(20)->withQueryString(),
                'totals' => $totals
            ];
        }

        if ($level === 'usages') {
            $fabricId = (int) $request->fabric_id; // a number only: it is used inside raw SQL below
            $warehouseId = $request->warehouse_id;

            $unifiedUsages = collect();

            // 1. Production Cutting Usages
            $internalUsagesQuery = \App\Models\FabricRollAssigning::with(['orderProductSet.colors', 'stageMasterUnit', 'fabricReceiptDetail'])
                ->whereHas('fabricReceiptDetail', function ($fq) use ($fabricId, $warehouseId) {
                    $fq->where('fabric_id', $fabricId);
                    if ($warehouseId) {
                        $fq->whereIn('master_fabric_warehouse_id', (array) $warehouseId);
                    }
                });
            $internalUsages = $internalUsagesQuery->orderBy('created_at', 'desc')->get();

            foreach ($internalUsages as $u) {
                $unifiedUsages->push((object) [
                    'id' => 'cutting_' . $u->id,
                    'created_at' => $u->created_at,
                    'roll_no' => $u->roll_no,
                    'lot_no' => $u->lot_no,
                    'order_no' => $u->order_no,
                    'meter' => $u->meter,
                    'type_badge' => 'Cutting (Production)',
                    'orderProductSet' => $u->orderProductSet,
                    'stageMasterUnit' => $u->stageMasterUnit
                ]);
            }

            // 2. Inter-Warehouse Transfers Out (Stock moved out of this warehouse; a move to another chosen warehouse stays inside)
            if ($warehouseId) {
                $transfersOut = \DB::table('fabric_transfer_items')
                    ->join('fabric_transfers', 'fabric_transfer_items.fabric_transfer_id', '=', 'fabric_transfers.id')
                    ->leftJoin('master_fabric_warehouse as to_wh', 'fabric_transfers.to_warehouse_id', '=', 'to_wh.id')
                    ->leftJoin('fabric_receipt_details as frd', 'fabric_transfer_items.fabric_receipt_detail_id', '=', 'frd.id')
                    ->where('fabric_transfer_items.fabric_id', $fabricId)
                    ->whereIn('fabric_transfers.from_warehouse_id', (array) $warehouseId)
                    ->whereNotIn('fabric_transfers.to_warehouse_id', (array) $warehouseId)
                    ->select([
                        'fabric_transfer_items.*',
                        'fabric_transfers.transfer_no',
                        'fabric_transfers.created_at as transfer_date',
                        'to_wh.cutting_master_name as to_warehouse_name',
                        'frd.roll_number'
                    ])
                    ->get();

                foreach ($transfersOut as $t) {
                    $unifiedUsages->push((object) [
                        'id' => 'transfer_' . $t->id,
                        'created_at' => \Carbon\Carbon::parse($t->transfer_date ?? $t->created_at),
                        'roll_no' => $t->roll_number ?? '-',
                        'lot_no' => 'Transfer Out',
                        'order_no' => $t->transfer_no ?? '-',
                        'meter' => $t->meter,
                        'type_badge' => 'Transfer Out',
                        'orderProductSet' => (object) [
                            'design_number' => 'To: ' . ($t->to_warehouse_name ?? 'Warehouse'),
                            'colors' => (object) ['name' => '-']
                        ],
                        'stageMasterUnit' => (object) ['name' => 'Inter-Warehouse Transfer']
                    ]);
                }
            }

            // 3. Stock Disposals (Sample / Dead Stock / Loss)
            $disposalsQuery = \DB::table('stock_disposal_items')
                ->join('stock_disposal_mains', 'stock_disposal_items.stock_disposal_main_id', '=', 'stock_disposal_mains.id')
                ->join('fabric_receipt_details as frd', 'stock_disposal_items.item_id', '=', 'frd.id')
                // item_id is a roll only for fabric disposals; for 'domestic' disposals it points to domestic_inventories
                ->where('stock_disposal_mains.item_type', 'fabric')
                ->where('frd.fabric_id', $fabricId);

            if ($warehouseId) {
                $disposalsQuery->whereIn('frd.master_fabric_warehouse_id', (array) $warehouseId);
            }

            $disposals = $disposalsQuery->select([
                'stock_disposal_items.*',
                'stock_disposal_mains.disposal_no',
                'stock_disposal_mains.reason',
                'stock_disposal_mains.remarks',
                'frd.roll_number'
            ])->get();

            foreach ($disposals as $disp) {
                $unifiedUsages->push((object) [
                    'id' => 'disp_' . $disp->id,
                    'created_at' => \Carbon\Carbon::parse($disp->created_at),
                    'roll_no' => $disp->roll_number ?? '-',
                    'lot_no' => 'Disposal (' . ($disp->reason ?? 'Disposed') . ')',
                    'order_no' => $disp->disposal_no ?? '-',
                    'meter' => $disp->quantity,
                    'type_badge' => 'Stock Disposal',
                    'orderProductSet' => (object) [
                        'design_number' => 'Reason: ' . ($disp->reason ?? '-'),
                        'colors' => (object) ['name' => 'Remarks: ' . ($disp->remarks ?? '-')]
                    ],
                    'stageMasterUnit' => (object) ['name' => 'Disposal / Loss']
                ]);
            }

            // 4. Returns to Vendor
            $returnsQuery = \App\Models\FabricReturnDetail::with(['fabric_return.receipt.vendor', 'receipt_detail'])
                ->where('fabric_id', $fabricId);

            if ($warehouseId) {
                $returnsQuery->whereHas('receipt_detail', function ($rq) use ($warehouseId) {
                    $rq->whereIn('master_fabric_warehouse_id', (array) $warehouseId);
                });
            }
            $returns = $returnsQuery->get();

            foreach ($returns as $ret) {
                $vendorName = $ret->fabric_return?->receipt?->vendor?->name ?? 'Vendor';
                $unifiedUsages->push((object) [
                    'id' => 'return_' . $ret->id,
                    'created_at' => $ret->created_at,
                    'roll_no' => $ret->receipt_detail?->roll_number ?? '-',
                    'lot_no' => 'Vendor Return',
                    'order_no' => $ret->fabric_return?->return_number ?? '-',
                    'meter' => $ret->return_meter,
                    'type_badge' => 'Vendor Return',
                    'orderProductSet' => (object) [
                        'design_number' => 'Vendor: ' . $vendorName,
                        'colors' => (object) ['name' => 'Remarks: ' . ($ret->fabric_return?->remarks ?? '-')]
                    ],
                    'stageMasterUnit' => (object) ['name' => 'Return']
                ]);
            }

            // 5. Agent Orders (Direct Sales)
            // every agent fabric line: its metres leave the roll when the line is created (AgentOrderController), not at dispatch
            $agentUsagesQuery = \App\Models\AgentOrderFabricItem::with(['order.vendor', 'order.shop', 'roll'])
                ->where('fabric_id', $fabricId);

            if ($warehouseId) {
                $agentUsagesQuery->whereHas('roll', function ($q) use ($warehouseId) {
                    $q->whereIn('master_fabric_warehouse_id', (array) $warehouseId);
                });
            }

            $agentUsages = $agentUsagesQuery->orderBy('created_at', 'desc')->get();

            foreach ($agentUsages as $a) {
                $partyName = $a->order?->shop_name ?? ($a->order?->party?->name ?? 'Unknown');
                $unifiedUsages->push((object) [
                    'id' => 'agent_' . $a->id,
                    'created_at' => $a->created_at,
                    'roll_no' => $a->roll?->roll_number ?? '-',
                    'lot_no' => $a->agent_order_dispatch_id ? 'Agent Order' : 'Agent Order (not dispatched)',
                    'order_no' => $a->order?->sku ?? ('PO-' . $a->agent_order_id),
                    'meter' => $a->meter,
                    'type_badge' => 'Direct Sale',
                    'orderProductSet' => (object) [
                        'design_number' => 'Selling Price: ' . number_format($a->selling_price, 2),
                        'colors' => (object) ['name' => 'Party: ' . $partyName]
                    ],
                    'stageMasterUnit' => (object) ['name' => 'Direct Sale']
                ]);
            }

            // Sort by created_at desc
            $unifiedUsages = $unifiedUsages->sortByDesc('created_at')->values();

            if ($warehouseId) {
                $totals = $this->stockTotalsAt($fabricId, (array) $warehouseId);
            } else {
                $rollQuery = FabricReceiptDetail::where('fabric_id', $fabricId);
                $totals = (object) [
                    'sum_received' => $rollQuery->sum('meter'),
                    'sum_remaining' => $rollQuery->sum('remaining_quantity'),
                    'sum_issued' => $rollQuery->sum(\DB::raw('meter - remaining_quantity'))
                ];
            }

            if ($request->has('is_export')) {
                return [
                    'level' => 'usages',
                    'fabric' => Fabric::find($fabricId),
                    'data' => $unifiedUsages,
                    'totals' => $totals
                ];
            }

            // Paginate manually
            $perPage = 20;
            $currentPage = \Illuminate\Pagination\Paginator::resolveCurrentPage() ?: 1;
            $currentPageItems = $unifiedUsages->slice(($currentPage - 1) * $perPage, $perPage)->values();
            $paginatedData = new \Illuminate\Pagination\LengthAwarePaginator(
                $currentPageItems,
                $unifiedUsages->count(),
                $perPage,
                $currentPage,
                ['path' => \Illuminate\Pagination\Paginator::resolveCurrentPath()]
            );

            return [
                'level' => 'usages',
                'fabric' => Fabric::find($fabricId),
                'data' => $paginatedData->withQueryString(),
                'totals' => $totals
            ];
        }

        return ['level' => 'fabrics', 'data' => collect([])];
    }

    // Stock of one fabric at a set of warehouses. Received = receipts booked there + moves in from warehouses
    // outside the set; In stock = rolls lying there now; Issued = the rest. Moves inside the set count in neither.
    private function stockTotalsAt(int $fabricId, array $warehouseIds)
    {
        $whIdsString = implode(',', array_map('intval', $warehouseIds));
        $whStats = \DB::selectOne("
            SELECT
                (
                    COALESCE((SELECT SUM(frd.meter) FROM fabric_receipt_details frd JOIN fabric_receipts fr ON frd.fabric_receipt_id = fr.id WHERE frd.fabric_id = {$fabricId} AND fr.master_fabric_warehouse_id IN ({$whIdsString})), 0)
                    +
                    COALESCE((SELECT SUM(fti.meter) FROM fabric_transfer_items fti JOIN fabric_transfers ft ON fti.fabric_transfer_id = ft.id WHERE fti.fabric_id = {$fabricId} AND ft.to_warehouse_id IN ({$whIdsString}) AND ft.from_warehouse_id NOT IN ({$whIdsString})), 0)
                ) as total_received,
                COALESCE((SELECT SUM(frd.remaining_quantity) FROM fabric_receipt_details frd WHERE frd.fabric_id = {$fabricId} AND frd.master_fabric_warehouse_id IN ({$whIdsString})), 0) as total_remaining
        ");
        $sumReceived = (float) ($whStats->total_received ?? 0);
        $sumRemaining = (float) ($whStats->total_remaining ?? 0);

        return (object) [
            'sum_received' => $sumReceived,
            'sum_remaining' => $sumRemaining,
            'sum_issued' => $sumReceived - $sumRemaining
        ];
    }

    public function fabricReturn(Request $request)
    {
        $query = \App\Models\FabricReturn::with(['receipt.vendor'])
            ->orderBy('date', 'desc');

        if ($request->filled('vendor_id')) {
            $query->whereHas('receipt', function ($q) use ($request) {
                $q->where('vendor_id', $request->vendor_id);
            });
        }

        if ($request->filled('start_date')) {
            $query->whereDate('date', '>=', $request->start_date);
        }

        if ($request->filled('end_date')) {
            $query->whereDate('date', '<=', $request->end_date);
        }

        if ($request->filled('search')) {
            $query->whereHas('receipt', function ($q) use ($request) {
                $q->where('sku', 'LIKE', '%' . $request->search . '%');
            });
        }

        return $query->paginate(20)->withQueryString();
    }

    public function getFabricReturnDetails($id)
    {
        return \App\Models\FabricReturn::with(['receipt.vendor', 'details.fabric', 'details.receipt_detail'])
            ->findOrFail($id);
    }




    // public function fabricRollDetails($fabricSku, $warehouseId)
    // {
    //     return FabricReceiptDetail::where('fabric_sku', $fabricSku)
    //         ->where('master_fabric_warehouse_id', $warehouseId)
    //         ->where('remaining_quantity', '>', 0)
    //         ->orderBy('roll_number')
    //         ->get([
    //             'roll_number',
    //             'remaining_quantity',
    //             'qrcode_number',
    //             'barcode',      // accessor gives full image URL
    //             'qrcode'        // accessor gives full image URL
    //         ]);
    // }

    public function fabricRollDetails($fabricSku, $warehouseId)
    {
        return FabricReceiptDetail::with([
            'fabric_receipt.vendor',
            'purchase_order'
        ])
            ->where('fabric_sku', $fabricSku)
            ->where('master_fabric_warehouse_id', $warehouseId)
            // Removed remaining_quantity > 0 to show the full ledger of rolls received, consumed, etc
            ->orderBy('shipment_number')
            ->orderBy('roll_number')
            ->get()
            ->groupBy('shipment_number')
            ->map(function ($rows, $shipmentNo) {

                $first = $rows->first();

                return [
                    'shipment_number' => $shipmentNo,
                    'po_number' => $first->purchase_order?->sku ?? '-', // ✅ PO number
                    'batch_no' => $first->batch_no,
                    'supplier' => $first->fabric_receipt->vendor->name ?? '-',
                    'receipt_date' => optional($first->fabric_receipt)->created_at?->format('d M Y'),
                    'rolls' => $rows->map(function ($r) {
                        return [
                            'roll_number' => $r->roll_number,
                            'original_quantity' => $r->meter,
                            'issued_quantity' => $r->meter - $r->remaining_quantity,
                            'remaining_quantity' => $r->remaining_quantity,
                            'qrcode_number' => $r->qrcode_number,
                        ];
                    })->values()
                ];
            })->values();
    }


    public function fabricLedger($fabricId, $warehouseId = null)
    {
        $query = FabricReceiptDetail::with([
            'fabric_receipt.vendor',
            'purchase_order'
        ])->where('fabric_id', $fabricId);

        if (!empty($warehouseId)) {
            $query->whereIn('master_fabric_warehouse_id', (array) $warehouseId);
        }

        $receipts = $query->get();

        $rollIds = $receipts->pluck('id')->filter()->unique();

        if ($rollIds->isEmpty()) {
            return [];
        }

        $usages = \App\Models\FabricRollAssigning::with(['orderProductSet.colors', 'stageMasterUnit', 'fabricReceiptDetail'])
            ->whereIn('fabric_receipt_detail_id', $rollIds)
            ->get();

        $ledger = [];

        foreach ($receipts as $r) {
            $ledger[] = [
                'date' => optional($r->fabric_receipt)->created_at ? $r->fabric_receipt->created_at->format('Y-m-d H:i:s') : $r->created_at->format('Y-m-d H:i:s'),
                'sort_date' => optional($r->fabric_receipt)->created_at ? $r->fabric_receipt->created_at->timestamp : $r->created_at->timestamp,
                'type' => 'Receipt',
                'shipment_no' => $r->shipment_number ?? '-',
                'po_number' => $r->purchase_order?->sku ?? '-',
                'roll_number' => $r->roll_number,
                'reference' => 'Supplier: ' . ($r->fabric_receipt->vendor->name ?? '-'),
                'in' => $r->meter,
                'out' => 0,
            ];
        }

        foreach ($usages as $u) {
            $designNo = $u->orderProductSet?->design_number ?? '-';
            $colorName = $u->orderProductSet?->colors?->name ?? '-';

            $refList = [
                'Lot No: ' . $u->lot_no,
                'Order: ' . $u->order_no,
                'Design: ' . $designNo,
                'Color: ' . $colorName,
                'Stage Unit: ' . ($u->stageMasterUnit?->name ?? '-')
            ];

            $ledger[] = [
                'date' => $u->created_at->format('Y-m-d H:i:s'),
                'sort_date' => $u->created_at->timestamp,
                'type' => 'Usage',
                'shipment_no' => '-',
                'po_number' => '-',
                'roll_number' => $u->roll_no,
                'reference' => implode("\n", $refList),
                'in' => 0,
                'out' => $u->meter,
            ];
        }

        // all agent fabric lines (metres leave the roll when the line is created, dispatched or not)
        $agentUsagesQuery = \App\Models\AgentOrderFabricItem::with(['order.vendor', 'order.shop', 'roll'])
            ->where('fabric_id', $fabricId);

        if (!empty($warehouseId)) {
            $agentUsagesQuery->whereHas('roll', function ($q) use ($warehouseId) {
                $q->whereIn('master_fabric_warehouse_id', (array) $warehouseId);
            });
        }

        $agentUsages = $agentUsagesQuery->get();

        foreach ($agentUsages as $a) {
            $partyName = $a->order?->shop_name ?? '-';
            $refList = [
                'Agent Order ID: ' . $a->agent_order_id,
                'Party: ' . $partyName,
                'Selling Price: ' . number_format($a->selling_price, 2),
            ];

            $ledger[] = [
                'date' => $a->created_at->format('Y-m-d H:i:s'),
                'sort_date' => $a->created_at->timestamp,
                'type' => 'Usage (Agent Order)',
                'shipment_no' => '-',
                'po_number' => '-',
                'roll_number' => $a->roll?->roll_number ?? '-',
                'reference' => implode("\n", $refList),
                'in' => 0,
                'out' => $a->meter,
            ];
        }

        usort($ledger, function ($a, $b) {
            return $a['sort_date'] <=> $b['sort_date'];
        });

        $balance = 0;
        foreach ($ledger as &$trans) {
            $balance += $trans['in'];
            $balance -= $trans['out'];
            $trans['balance'] = $balance;
        }

        return array_reverse($ledger); // Most recent first, but balance calculated from chronological order
    }

    public function stockRollDetailsByFilter(Request $request)
    {
        $query = FabricReceiptDetail::query()
            ->where('remaining_quantity', '>', 0);

        if ($request->filled('warehouse_id')) {
            $query->whereIn('master_fabric_warehouse_id', (array) $request->warehouse_id);
        }

        if ($request->filled('fabric_id')) {
            $query->where('fabric_id', $request->fabric_id);
        }

        return $query
            ->orderBy('fabric_id')
            ->orderBy('roll_number')
            ->get()
            ->groupBy(
                fn($row) =>
                $row->fabric_id . '_' . $row->master_fabric_warehouse_id
            );
    }





    public function purchaseOrderFabricWise(Request $request)
    {
        $fabricId = $request->fabric_id;

        if ($fabricId) {
            // Case 2: History for a specific fabric
            return \App\Models\PurchaseOrderItem::with(['purchaseOrder.vendor', 'fabric'])
                ->where('fabric_id', $fabricId)
                ->whereHas('purchaseOrder', fn($po) => $po->where('status', '!=', 0)) // not deleted POs
                ->when($request->filled('start_date'), function ($q) use ($request) {
                    $q->whereHas('purchaseOrder', function ($po) use ($request) {
                        $po->whereDate('date', '>=', $request->start_date);
                    });
                })
                ->when($request->filled('end_date'), function ($q) use ($request) {
                    $q->whereHas('purchaseOrder', function ($po) use ($request) {
                        $po->whereDate('date', '<=', $request->end_date);
                    });
                })
                ->when($request->filled('vendor_id'), function ($q) use ($request) {
                    $q->whereHas('purchaseOrder', function ($po) use ($request) {
                        $po->where('vendor_id', $request->vendor_id);
                    });
                })
                ->orderBy('created_at', 'desc')
                ->get();
        }

        // Case 1: List of fabrics with purchase summary
        $query = \App\Models\Fabric::query()
            ->select([
                'fabrics.id',
                'fabrics.name',
                \DB::raw('COUNT(purchase_order_items.id) as total_purchase_orders'),
                \DB::raw('SUM(purchase_order_items.meter) as total_meters'),
                \DB::raw('AVG(purchase_order_items.price) as avg_rate')
            ])
            ->join('purchase_order_items', 'fabrics.id', '=', 'purchase_order_items.fabric_id')
            ->join('purchase_orders', 'purchase_orders.id', '=', 'purchase_order_items.purchase_order_id')
            ->where('purchase_orders.status', '!=', 0) // not deleted POs
            ->groupBy('fabrics.id', 'fabrics.name')
            ->when($request->filled('search'), function ($q) use ($request) {
                $q->where('fabrics.name', 'LIKE', '%' . $request->search . '%');
            })
            ->orderBy('fabrics.name');

        return $query->paginate(20)->withQueryString();
    }

    public function purchaseOrderFabricWiseShipments(Request $request)
    {
        $fabricId = $request->fabric_id;

        return \App\Models\FabricReceiptDetail::with(['purchase_order', 'master_fabric_warehouse', 'fabric', 'fabric_receipt.vendor'])
            ->where('fabric_id', $fabricId)
            ->where('status', '>', 0) // Arrived (1) or Received (2)
            ->when($request->filled('start_date'), function ($q) use ($request) {
                $q->whereDate('created_at', '>=', $request->start_date);
            })
            ->when($request->filled('end_date'), function ($q) use ($request) {
                $q->whereDate('created_at', '<=', $request->end_date);
            })
            ->when($request->filled('vendor_id'), function ($q) use ($request) {
                $q->whereHas('fabric_receipt', function ($r) use ($request) {
                    $r->where('vendor_id', $request->vendor_id);
                });
            })
            ->orderBy('created_at', 'desc')
            ->get();
    }

    public function warehouses()
    {
        $warehouses = MasterFabricWarehouse::orderBy('cutting_master_name')->get();
        return $warehouses;
    }
    public function fabrics()
    {
        $fabrics = Fabric::orderBy('name')->get();
        return $fabrics;
    }
    public function vendors()
    {
        return \App\Models\Vendor::orderBy('name')->get();
    }

    public function purchaseOrder(Request $request)
    {
        $query = PurchaseOrder::with([
            'vendor',
            'items.receipts'
        ])
            ->when($request->filled('sku'), function ($q) use ($request) {
                $q->where('sku', 'like', '%' . $request->sku . '%');
            })
            ->when($request->filled('vendor_id'), function ($q) use ($request) {
                $q->where('vendor_id', $request->vendor_id);
            })
            ->when($request->filled('start_date'), function ($q) use ($request) {
                $q->whereDate('date', '>=', $request->start_date);
            })
            ->when($request->filled('end_date'), function ($q) use ($request) {
                $q->whereDate('date', '<=', $request->end_date);
            })
            ->when($request->filled('status'), function ($q) use ($request) {
                $status = $request->status;
                $orderedSql = '(SELECT COALESCE(SUM(meter), 0) FROM purchase_order_items WHERE purchase_order_id = purchase_orders.id)';
                $receivedSql = '(SELECT COALESCE(SUM(fabric_receipt_details.meter), 0) FROM fabric_receipt_details INNER JOIN purchase_order_items ON purchase_order_items.id = fabric_receipt_details.purchase_order_item_id WHERE purchase_order_items.purchase_order_id = purchase_orders.id)';
                
                // same rule as the Closed badge: fully received or closed by hand
                if ($status === 'delayed') {
                    $q->whereDate('delivery_date', '<', now()->format('Y-m-d'))
                      ->where('is_closed', '!=', 1)
                      ->whereRaw("{$orderedSql} > {$receivedSql}");
                } elseif ($status === 'open') {
                    $q->where('is_closed', '!=', 1)->whereRaw("{$orderedSql} > {$receivedSql}");
                } elseif ($status === 'closed') {
                    $q->where(function ($qq) use ($orderedSql, $receivedSql) {
                        $qq->where('is_closed', 1)->orWhereRaw("{$orderedSql} <= {$receivedSql}");
                    });
                }
            })
            ->where('status', '!=', 0) // deleted POs
            ->orderBy('date', 'desc');

        if ($request->has('is_export')) {
            return $query->get();
        }

        return $query->paginate(20);
    }

    public function purchaseOrderItemReceipts($poItemId)
    {
        return FabricReceiptDetail::with('master_fabric_warehouse')
            ->where('purchase_order_item_id', $poItemId)
            ->where('status', '>', 0) // Arrived or Received
            ->orderBy('id', 'asc')
            ->get([
                'id',
                'roll_number',
                'meter',
                'barcode',
                'qrcode_number',
                'master_fabric_warehouse_id',
                'price_per_meter',
                'shipment_number',
                'created_at'
            ]);
    }

    public function orderTrackingSystem(Request $request)
    {
        // Built from the real lot records, like the Sales Order report.
        $orders = $this->reportOrders($request);
        $totals = $this->orderPieces($orders->pluck('id'));
        $lots = $this->reportLots($orders->pluck('id'), $request);
        $facts = $this->lotFacts($lots->flatten()->pluck('lot_no'));
        $now = Carbon::now()->toDateTimeString();
        $fmt = fn($d) => $d ? Carbon::parse($d)->format('d M Y h:i A') : '-';

        $result = [];
        foreach ($orders as $order) {
            $base = [
                'order_date' => $order->created_at,
                'customer' => $order->customer->name ?? '',
                'order_no' => $order->sku,
                'total_pcs_in_order' => (int) ($totals[$order->id] ?? 0),
                'expected_delivery_date' => $order->expected_delivery_date,
            ];
            $orderLots = $lots[$order->id] ?? collect();
            if ($request->filled('lot_no') && $orderLots->isEmpty()) {
                continue;
            }

            $rows = [];
            $cutPieces = 0;
            foreach ($orderLots as $lot) {
                $f = $facts[self::lotKey($lot->lot_no)];
                $cutPieces += $f['pieces'];
                if ($request->filled('delay_status') && $request->delay_status !== $f['is_delayed']) {
                    continue;
                }
                $rows[] = $base + [
                    'lot_no' => $lot->lot_no,
                    'pieces_in_lot' => $f['pieces'],
                    'stage_name' => $f['stage_name'],
                    'isDelayed' => $f['is_delayed'],
                    'allowed_till_datetime' => $f['allowed_till'],
                    'current_datetime' => $now,
                    'expected_time' => $fmt($f['expected_end']),
                ];
            }

            // pieces of the order not cut into any lot yet
            $notIssued = $base['total_pcs_in_order'] - $cutPieces;
            if ($notIssued > 0 && !$request->filled('lot_no') && $request->delay_status !== 'Yes') {
                $rows[] = $base + [
                    'lot_no' => 'XXX',
                    'pieces_in_lot' => $notIssued,
                    'stage_name' => 'Not Issued',
                    'isDelayed' => 'No',
                    'allowed_till_datetime' => null,
                    'current_datetime' => $now,
                    'expected_time' => '-',
                ];
            }
            array_push($result, ...$rows);
        }

        return collect($result)->groupBy('order_no');
    }

    private function getCurrentStageFromPlan($lotNo)
    {
        $row = OrderStageWiseTimeTracking::where('lot_no', $lotNo)->first();

        if (!$row)
            return null;

        for ($i = 12; $i >= 1; $i--) {
            $col = 'stage_id_' . $i;
            if (!empty($row->$col)) {
                $stage_name = MasterProductStage::where('id', $i)->value('name');
                return [
                    'stage_id' => $i,
                    'expected_time' => $row->$col,
                    'stage_name' => $stage_name
                ];
            }
        }

        return null;
    }
    private function calculateDelayFromPlan($lotNo)
    {
        $currentStage = $this->getCurrentStageFromPlan($lotNo);

        if (!$currentStage)
            return 'No';

        return Carbon::now()->greaterThan(
            Carbon::parse($currentStage['expected_time'])
        ) ? 'Yes' : 'No';
    }

    private function calculateExpectedDeliveryFromPlan($orderExpectedDate, $lotNo)
    {
        $row = OrderStageWiseTimeTracking::where('lot_no', $lotNo)->first();

        if (!$row || empty($row->stage_id_12)) {
            return $orderExpectedDate;
        }

        return Carbon::parse($row->stage_id_12)
            ->format('Y-m-d');
    }
    public function lotTrackingDetails(Request $request)
    {
        // The lot's stage plan (order_lot_stage_timings): started, planned end, finished
        $lotNo = (string) $request->lot_no;
        $fmt = fn($d) => $d ? Carbon::parse($d)->format('d M Y h:i A') : null;
        $order = [3, 2, 1, 13, 4, 5, 6, 7, 8, 9, 10, 11, 12];
        $names = MasterProductStage::pluck('name', 'id');

        $data = \App\Models\OrderLotStageTiming::where('lot_no', $lotNo)->get()
            ->sortBy(fn($t) => array_search((int) $t->master_stage_id, $order) === false ? 99 : array_search((int) $t->master_stage_id, $order))
            ->map(fn($t) => [
                'stage_id' => (int) $t->master_stage_id,
                'stage_name' => $names[$t->master_stage_id] ?? ('Stage ' . $t->master_stage_id),
                'start_time' => $fmt($t->start_date),
                'expected_time' => $fmt($t->end_date),
                'complete_time' => $fmt($t->complete_date),
            ])->values()->all();

        $facts = $lotNo !== '' ? $this->lotFacts([$lotNo]) : [];
        $f = $facts[self::lotKey($lotNo)] ?? null;

        return [
            'current_stage' => $f['stage_name'] ?? null,
            'data' => $data,
        ];
    }

    private function calculateFinalExpectedTimeFromPlan($lotNo)
    {
        $row = OrderStageWiseTimeTracking::where('lot_no', $lotNo)->first();

        if (!$row || empty($row->stage_id_12)) {
            return null;
        }

        $maxDelayDays = 0;
        $now = Carbon::now();

        for ($i = 1; $i <= 12; $i++) {

            $col = 'stage_id_' . $i;

            if (empty($row->$col)) {
                continue;
            }

            $plannedTime = Carbon::parse($row->$col);

            // Stage should already be completed by now
            if ($now->greaterThan($plannedTime)) {

                $delayDays = $plannedTime->diffInDays($now);

                $maxDelayDays = max($maxDelayDays, $delayDays);
            }
        }

        return Carbon::parse($row->stage_id_12)
            ->addDays($maxDelayDays)
            ->format('d M Y h:i A');
    }

    public function dispatchOrder1(Request $request)
    {
        $orders = OrderMain::with([
            'customer:id,name,address',
            'dispatchCartons.cartonsDetails:id,cartons_id,bar_code,set_quantity'
        ])
            ->when($request->filled('order_no'), function ($q) use ($request) {
                $q->where('sku', 'like', '%' . $request->order_no . '%');
            })
            ->when($request->filled('customer_id'), function ($q) use ($request) {
                $q->where('master_customer_id', $request->customer_id);
            })
            ->orderBy('id', 'desc')
            ->get();

        $data = [];

        foreach ($orders as $order) {

            $total_cartons = 0;
            $total_boxes = 0;
            $cartons_data = [];

            foreach ($order->dispatchCartons as $carton) {

                $total_cartons++;
                $cartons_data_details = []; // ✅ RESET HERE

                foreach ($carton->cartonsDetails as $box) {
                    $total_boxes += $box->set_quantity;

                    $cartons_data_details[] = [
                        'box_id' => $box->id,
                        'bar_code' => $box->bar_code,
                        'set_quantity' => $box->set_quantity,
                    ];
                }

                $cartons_data[] = [
                    'carton_id' => $carton->id,
                    'created_at' => $carton->created_at ? $carton->created_at->format('d-m-Y h:i A') : null,
                    'boxes' => $cartons_data_details
                ];
            }
            if (empty($cartons_data)) {
                continue; // Skip orders with no cartons
            }
            $data[] = [
                'order_main_id' => $order->id,
                'order_no' => $order->sku,

                'customer_id' => optional($order->customer)->id,
                'customer_name' => optional($order->customer)->name,
                'address' => optional($order->customer)->address,

                'total_cartons' => $total_cartons,
                'total_boxes' => $total_boxes,
                'cartons' => $cartons_data
            ];
            // dd($order);
        }

        // dd($data);
        return $data;
    }

    public function dispatchOrder(Request $request)
    {
        // Cartons are read from the packing tables the dispatch screen uses (packing_items), and
        // boxes bought from vendors (order_dispatch_purchases) are listed too, so pieces match the bill.
        $dispatches = OrderDispatch::with([
            'dispatchDetails:id,order_dispatch_id,carton_packing_id',
            'orderDispatchPurchases.product',
            'orderDispatchPurchases.color',
            'orderDispatchPurchases.sizeSet',
            'orderMain.customer',
        ])
            ->when($request->filled('order_no'), function ($q) use ($request) {
                $like = '%' . $request->order_no . '%';
                $q->where(function ($qq) use ($like) {
                    $qq->whereHas('orderMain', fn($o) => $o->where('sku', 'like', $like))
                        ->orWhere('sku', 'like', $like);
                });
            })
            ->when($request->filled('customer_id'), function ($q) use ($request) {
                $q->whereHas('orderMain', fn($o) => $o->where('master_customer_id', $request->customer_id));
            })
            ->orderBy('id', 'desc')
            ->get();

        $cartonIds = $dispatches->flatMap(fn($d) => $d->dispatchDetails->pluck('carton_packing_id'))->filter()->unique()->values();
        $cartons = PackingCarton::with([
            'items.detail.orderProductSet.colors',
            'items.detail.orderProductSet.size_measurement',
        ])->whereIn('id', $cartonIds)->get()->keyBy('id');

        $data = [];
        foreach ($dispatches as $dispatch) {
            $cartonsDetails = [];
            $totalPieces = 0;

            foreach ($dispatch->dispatchDetails as $detail) {
                $carton = $cartons[$detail->carton_packing_id] ?? null;
                if (!$carton) {
                    continue;
                }
                $rows = [];
                $cartonPieces = 0;
                foreach ($carton->items as $item) {
                    $set = $item->detail->orderProductSet ?? null;
                    $key = $item->detail->order_products_set_id ?? 0;
                    if (!isset($rows[$key])) {
                        $rows[$key] = [
                            'design_number' => $set->design_number ?? 'N/A',
                            'color' => $set->colors->name ?? 'N/A',
                            'size_set' => $set->size_measurement->name ?? 'N/A',
                            'sizes' => [],
                            'pieces' => 0,
                        ];
                    }
                    $rows[$key]['sizes'][] = ($item->detail->size ?? 'N/A') . ' (' . (int) $item->quantity . ')';
                    $rows[$key]['pieces'] += (int) $item->quantity;
                    $cartonPieces += (int) $item->quantity;
                }
                foreach ($rows as &$r) {
                    $r['sizes'] = implode(', ', $r['sizes']);
                }
                unset($r);

                $cartonsDetails[] = [
                    'id' => $carton->id,
                    'carton_no' => $carton->carton_no ?: $carton->id,
                    'total_pieces' => $cartonPieces,
                    'rows' => array_values($rows),
                ];
                $totalPieces += $cartonPieces;
            }

            foreach ($dispatch->orderDispatchPurchases as $odp) {
                $pieces = (int) $odp->total_pieces;
                $cartonsDetails[] = [
                    'id' => 'PO-' . $odp->id,
                    'carton_no' => 'Purchased boxes',
                    'total_pieces' => $pieces,
                    'rows' => [[
                        'design_number' => $odp->product ? ($odp->product->series_name ?? $odp->product->design_number ?? 'PO Product') : 'PO Product',
                        'color' => $odp->color->name ?? 'N/A',
                        'size_set' => $odp->sizeSet->name ?? 'N/A',
                        'sizes' => (int) $odp->boxes_count . ' boxes x ' . (int) $odp->pieces_per_box . ' pcs',
                        'pieces' => $pieces,
                    ]],
                ];
                $totalPieces += $pieces;
            }

            $data[] = [
                'order_dispatch_data' => [
                    'id' => $dispatch->id,
                    'order_dispatch_no' => $dispatch->sku,
                    'bill_number' => $dispatch->bill_number ?? '',
                    'order_no' => $dispatch->orderMain->sku ?? '',
                    'customer' => $dispatch->orderMain->customer->name ?? '',
                    'dispatch_date' => $dispatch->dispatch_date ? date('d-m-Y h:i A', strtotime($dispatch->dispatch_date)) : '',
                    'total_cartons' => count($cartonsDetails),
                    'total_pieces' => $totalPieces,
                ],
                'cartonsDetails' => $cartonsDetails,
            ];
        }

        return $data;
    }

    public function lots(Request $request)
    {
        $searchLot = $request->lot_no;
        $searchOrder = $request->order_id;

        $lots = \App\Models\FabricRollAssigning::query()

            ->selectRaw('
                lot_no,
                MIN(id) as id,
                MIN(order_products_set_id) as order_products_set_id
            ')

            ->withSum('fabricRollAssigningsDetail as lot_quantity', 'quantity')

            ->with([
                'orderProductSet.orderMain.customer'
            ])

            ->when($searchLot, function ($q) use ($searchLot) {
                if (is_array($searchLot)) {
                    $q->whereIn('lot_no', $searchLot);
                } else {
                    $q->where('lot_no', 'like', "%{$searchLot}%");
                }
            })

            ->when($searchOrder, function ($q) use ($searchOrder) {
                $q->whereHas('orderProductSet.orderMain', function ($qq) use ($searchOrder) {
                    $qq->where('id', 'like', "%{$searchOrder}%");
                });
            })

            ->groupBy('lot_no')
            ->orderBy('id', 'desc')

            ->paginate(10)
            ->withQueryString();
        // dd($lots);
        $result = $lots->through(function ($lot) {

            $orderMain = $lot->orderProductSet?->orderMain;

            return [
                'order_id' => $orderMain->id ?? null,
                'order_no' => $orderMain->sku ?? '',
                'customer_name' => $orderMain->customer->name ?? '',
                'lot_no' => $lot->lot_no,
                'lot_quantity' => $lot->lot_quantity ?? 0,
            ];
        });

        return $result;
    }

    public function orderLotsDetailed(Request $request)
    {
        $searchLot = $request->lot_no;
        $searchOrder = $request->order_id;
        $searchSeason = $request->product_season_id; // season of the lot's order set, 'none' = without season

        $query = \App\Models\OrderLot::with([
            'orderMain.customer',
            'orderProductSet.season'
        ])
            ->when($searchLot, function ($q) use ($searchLot) {
                if (is_array($searchLot)) {
                    $q->whereIn('lot_no', $searchLot);
                } else {
                    $q->where('lot_no', 'like', "%{$searchLot}%");
                }
            })
            ->when($searchOrder, function ($q) use ($searchOrder) {
                $q->where('order_main_id', $searchOrder);
            })
            ->tap(fn ($q) => filterLotsBySeason($q, $searchSeason))
            ->orderBy('id', 'desc');

        $lots = $query->paginate(15)->withQueryString();

        // Pieces cut and current stage of the page's lots in a few batched queries (lotFacts: "Dispatched" once
        // every cut piece has left packing) instead of ~7 queries per row with getLastCurrentStage().
        $facts = $this->lotFacts($lots->getCollection()->pluck('lot_no')->all());

        return $lots->through(function ($lot) use ($facts) {
            $f = $facts[self::lotKey($lot->lot_no)] ?? null;

            return [
                'id' => $lot->id,
                'order_id' => $lot->order_main_id,
                'order_no' => $lot->orderMain->sku ?? '',
                'customer_name' => $lot->orderMain->customer->name ?? '',
                'lot_no' => $lot->lot_no,
                'season' => $lot->orderProductSet->season->name ?? null,
                'lot_quantity' => $f['pieces'] ?? 0,
                'status' => $lot->status,
                'is_printing' => $lot->is_printing,
                'is_stitching' => $lot->is_stitching,
                'date' => $lot->created_at->format('d M, Y'),
                'last_current_stage' => $f['stage_name'] ?? 'Cutting',
                'packed' => $f['packed'] ?? 0,
                'dispatched' => $f['dispatched'] ?? 0,
                'in_stock' => $f['in_stock'] ?? 0,
                'is_delayed' => $f['is_delayed'] ?? 'No',
                'allowed_till' => $f['allowed_till'] ?? null,
            ];
        });
    }


    // public function lotDetails(Request $request){
    //     $lot_no = $request->lot_no;



    //     // $lots = FabricRollAssigning::with('fabricRollAssigningsDetail',
    //     //             'orderProductSet.orderMain.customer',
    //     //             'orderProductSet.size_measurement',
    //     //             'orderProductSet.colors',
    //     //             'orderProductSet.master_product_fitting',
    //     //             'orderProductSet.master_design_pattern',
    //     //             'orderProductSet.fabric'
    //     //         )   
    //     //             ->where('lot_no', $lot_no)
    //     //             ->select('id', 'lot_no', 'order_products_set_id')
    //     //             ->distinct()
    //     //             ->get();

    //     $lots_data = FabricRollAssigning::with('fabricRollAssigningsDetail',
    //                 'orderProductSet.orderMain.customer',
    //                 'orderProductSet.size_measurement',
    //                 'orderProductSet.colors',
    //                 'orderProductSet.master_product_fitting',
    //                 'orderProductSet.master_design_pattern',
    //                 'orderProductSet.fabric'
    //             )   
    //             ->where('lot_no', $lot_no)
    //             ->select( 'lot_no', 'order_products_set_id')
    //             ->distinct()
    //             ->get();
    //     $rolls = FabricRollAssigning::where('lot_no', $lot_no)
    //                 ->select('id', 'lot_no', 'roll_no', 'meter')
    //                 ->get();

    //     $rolls_data = [];
    //     if (!$rolls->isEmpty()) {
    //         foreach ($rolls as $roll) {
    //             $rolls_data[] = [
    //                 'roll_no' => $roll->roll_no,
    //                 'meter'   => $roll->meter,
    //             ];
    //         }
    //     }

    //     $data = [
    //         'lots_data' => $lots_data,
    //         'rolls_data' => $rolls_data,
    //     ];


    //     $order = $lots_data->first()->orderProductSet->orderMain;

    //     $allStages = \App\Models\MasterProductStage::where('status', 1)->get()
    //         ->sortBy(function ($stage) {
    //             $order = [3, 2, 1, 4, 5, 6, 7, 8, 9, 10, 11, 12];
    //             return array_search($stage->id, $order) ?? 999;
    //         });
    //     // $sizePcsMap = $lots_data->first()->orderProductSet->size_measurement->pluck('no_of_pcs', 'id')->toArray();
    //     $sizePcsMap = $lots_data->first()->orderProductSet->size_measurement->no_of_pcs;

    //     $order->orderProductSet->each(function ($set) use ($lots_data, $allStages, $sizePcsMap) {

    //         $lots = $lots_data;

    //         if ($lots->isEmpty()) {
    //             $set->lots = collect();
    //             return;
    //         }

    //         $lotNos = $lots->pluck('lot_no');

    //         $transactionsByLot = \App\Models\OrderStageTransaction::whereIn('lot_no', $lotNos)
    //             ->with(['from_stage', 'to_stage'])
    //             ->get()
    //             ->groupBy('lot_no');

    //         $partsByLot = \App\Models\ProductionSlipDigitizationParts::whereIn('lot_no', $lotNos)
    //             ->get()
    //             ->groupBy('lot_no');

    //         $lots->each(function ($lot) use (
    //             $allStages,
    //             $transactionsByLot,
    //             $partsByLot,
    //             $sizePcsMap
    //         ) {

    //             $transactions = $transactionsByLot[$lot->lot_no] ?? collect();
    //             $parts = $partsByLot[$lot->lot_no] ?? collect();

    //             $initialPcs = 0;
    //             foreach ($parts as $part) {
    //                 $pcsPerSet = $sizePcsMap ?? 0;
    //                 $initialPcs += ($part->set_quantity * $pcsPerSet);
    //             }

    //             $summary = [];

    //             foreach ($allStages as $stage) {

    //                 // IN flow
    //                 $inFlows = $transactions->where('to_stage_id', $stage->id)
    //                     ->groupBy('from_stage_id')
    //                     ->map(fn ($rows) => $rows->sum('quantity'));

    //                 $in = $inFlows->isEmpty() ? 0 : $inFlows->max();

    //                 // OUT flow
    //                 $outFlows = $transactions->where('from_stage_id', $stage->id)
    //                     ->groupBy('to_stage_id')
    //                     ->map(fn ($rows) => $rows->sum('quantity'));

    //                 $out = $outFlows->isEmpty() ? 0 : $outFlows->max();

    //                 // Cutting stage special case
    //                 if ($stage->id == 3 && $in == 0 && $initialPcs > 0) {
    //                     $in = $initialPcs;
    //                 }

    //                 $summary[] = [
    //                     'stage_id'   => $stage->id,
    //                     'stage_name' => $stage->name,
    //                     'in'         => $in,
    //                     'out'        => $out,
    //                     'balance'    => $in - $out,
    //                 ];
    //             }

    //             $lot->stage_summary = $summary;
    //             $lot->history = $transactions;
    //         });

    //         $set->lots = $lots;
    //     });

    //     dd($order);
    //     return $order;

    //     return $orderMain;
    // }

    public function lotDetails($lot_no)
    {

        if (!$lot_no) {
            return null;
        }

        /* ---------------- LOTS DATA ---------------- */
        $lots_data = FabricRollAssigning::with([
            'fabricRollAssigningsDetail',
            'orderProductSet.orderMain.customer',
            'orderProductSet.size_measurement',
            'orderProductSet.colors',
            'orderProductSet.master_product_fitting',
            'orderProductSet.master_design_pattern',
            'orderProductSet.fabric',
            'orderProductSet.season',
            'productionSlipDigitization.fromStage',
            'productionSlipDigitization.getUnitMaster',
        ])
            ->where('lot_no', $lot_no)
            ->select('lot_no', 'order_products_set_id', 'production_slip_digitization_id')
            ->distinct()
            ->get();

        if ($lots_data->isEmpty()) {
            $cuttingStage = \App\Models\OrderCuttingStage::with([
                'orderProductSet.orderMain.customer',
                'orderProductSet.size_measurement',
                'orderProductSet.colors',
                'orderProductSet.master_product_fitting',
                'orderProductSet.master_design_pattern',
                'orderProductSet.fabric',
                'orderProductSet.season',
                'cutting_master'
            ])->where('lot_no', $lot_no)->first();
            
            if ($cuttingStage && $cuttingStage->orderProductSet) {
                $lots_data = collect([
                    (object)[
                        'lot_no' => $lot_no,
                        'order_products_set_id' => $cuttingStage->set_product_id,
                        'production_slip_digitization_id' => null,
                        'productionSlipDigitization' => null,
                        'cutting_master' => $cuttingStage->cutting_master,
                        'orderProductSet' => $cuttingStage->orderProductSet
                    ]
                ]);
            } else {
                return null;
            }
        }

        /* ---------------- ROLLS DATA ---------------- */
        $rolls_data = FabricRollAssigning::with(['fabricRollAssigningsDetail', 'fabricReceiptDetail.fabric'])->where('lot_no', $lot_no)
            ->select('id', 'roll_no', 'meter', 'fabric_receipt_detail_id')
            ->get();

        /* ---------------- ALL SESSIONS DATA ---------------- */
        $lots = \App\Models\OrderLot::where('lot_no', $lot_no)
            ->with([
                'orderMain',
                'orderProductSet.fabric',
                'orderProductSet.colors',
                'orderProductSet.master_design_pattern',
                'orderProductSet.master_product_fitting',
            ])->get();

        $printings = \App\Models\OrderPrintingStageTransaction::where('lot_no', $lot_no)
            ->with([
                'from_stage',
                'to_stage',
                'getFromUnitMaster',
                'getToUnitMaster',
                'orderProduct.orderProductSet.fabric',
                'orderProduct.orderProductSet.colors',
                'orderProduct.orderProductSet.master_design_pattern',
                'orderProduct.orderProductSet.master_product_fitting',
                'orderProduct.orderProductSet.orderMain.customer',
                'details'
            ])->get();

        $stage_tx = \App\Models\OrderStageTransaction::where('lot_no', $lot_no)
            ->with([
                'from_stage',
                'to_stage',
                'getToUnitMaster',
                'getFromUnitMaster',
                'orderProduct.orderProductSet.fabric',
                'orderProduct.orderProductSet.colors',
                'orderProduct.orderProductSet.master_design_pattern',
                'orderProduct.orderProductSet.master_product_fitting',
                'orderProduct.orderProductSet.orderMain.customer',
                'details'
            ])->get();

        $printing_to_stitching_tx = \App\Models\OrderPrintingToStichingTransaction::where('lot_no', $lot_no)
            ->with([
                'from_stage',
                'to_stage',
                'getToUnitMaster',
                'getFromUnitMaster',
                'orderProduct.orderProductSet.fabric',
                'orderProduct.orderProductSet.colors',
                'orderProduct.orderProductSet.master_design_pattern',
                'orderProduct.orderProductSet.master_product_fitting',
                'orderProduct.orderProductSet.orderMain.customer',
                'details'
            ])->get();

        $godam_tx = \App\Models\OrderGodamStageTransaction::where('lot_no', $lot_no)
            ->with([
                'from_stage',
                'to_stage',
                'getToUnitMaster',
                'getFromUnitMaster',
                'orderProduct.orderProductSet.fabric',
                'orderProduct.orderProductSet.colors',
                'orderProduct.orderProductSet.master_design_pattern',
                'orderProduct.orderProductSet.master_product_fitting',
                'orderProduct.orderProductSet.orderMain.customer',
                'godamDetails'
            ])->get();

        $godam_tx->each(function($tx) {
            $tx->details = $tx->godamDetails;
        });

        $stage_transactions = $stage_tx->concat($printing_to_stitching_tx)->concat($godam_tx)
            ->sortBy(function($tx) {
                return $tx->production_datetime ?? $tx->created_at;
            })->values();
        
        $rolls = \App\Models\FabricRollAssigning::with(['fabricRollAssigningsDetail', 'stageMasterUnit.masterFabricWarehouse'])
            ->where('lot_no', $lot_no)
            ->get();

        /* ---------------- PACKING SESSIONS ---------------- */
        // one per packing slip that picked, packed or wrote off pieces of this lot (only this lot's pieces are counted)
        $packedItems = \App\Models\PackingItem::where('lot_no', $lot_no)->get(['packing_main_id', 'packing_carton_id', 'quantity']);
        $lotOutflows = \App\Models\ProductionOutflowInventory::where('lot_no', $lot_no)->get(['slip_id', 'type', 'quantity']);
        $packingMainIds = $packedItems->pluck('packing_main_id')
            ->merge(\App\Models\PackingSelectedLot::where('lot_no', $lot_no)->pluck('packing_main_id'))
            ->filter()->unique()->values();
        $packingMains = \App\Models\PackingMain::whereIn('id', $packingMainIds)
            ->orWhereIn('slip_id', $lotOutflows->pluck('slip_id')->filter()->unique()->values())
            ->orderBy('packing_date')->orderBy('id')
            ->get();
        $packingSlips = \App\Models\ProductionSlipDigitization::with('getUnitMaster')
            ->whereIn('id', $packingMains->pluck('slip_id')->filter()->unique()->values())
            ->get()->keyBy('id');

        $packings = $packingMains->map(function ($main) use ($packedItems, $lotOutflows, $packingSlips) {
            $items = $packedItems->where('packing_main_id', $main->id);
            return (object) [
                'id' => $main->id,
                'date' => $main->packing_date ?? $main->created_at,
                'unit_name' => $packingSlips->get($main->slip_id)?->getUnitMaster?->name ?? '-',
                'pieces' => (int) $items->sum('quantity'),
                'cartons' => $items->pluck('packing_carton_id')->filter()->unique()->count(),
                // dead / sampling / debit / rework pieces of this lot written off on this slip
                'outflows' => $main->slip_id ? $lotOutflows->where('slip_id', $main->slip_id)->groupBy('type')->map(fn($rows) => (int) $rows->sum('quantity')) : collect(),
            ];
        })->values();

        return [
            // 'order'      => $order,
            'lot_no' => $lot_no,
            'lots_data' => $lots_data,
            'rolls_data' => $rolls_data,
            'last_current_stage' => getLastCurrentStage($lot_no),
            'lots' => $lots,
            'printings' => $printings,
            'stage_transactions' => $stage_transactions,
            'rolls' => $rolls,
            'packings' => $packings
        ];
    }

    /**
     * Lot details page: for every production session of the lot (the array lotDetails() returns), the slip photo
     * its unit person sent from the worker app (Send Slip) and the admin who digitised it. Read only.
     * Returns [type][session id] => object(photo_url, sent_by, sent_at, admin, digitised_at); the types are the
     * delete-session ones (lot, printing, transfer, printing_stitching, godam) plus packing.
     * The admin comes from the roll rows (cutting), packing_mains.created_by (packing) or the move's processed_by.
     * Hand-slip moves saved before 27 Nov 2026 never stored it, so their admin is null ("Not recorded").
     */
    public function lotSessionSlips(array $data): array
    {
        $sessions = []; // each: [type, session id, slip id, admin id, digitised at, what the slip was for]
        $move = fn($tx) => ($tx->from_stage?->name ?? '-') . ' to ' . ($tx->to_stage?->name ?? '-');

        foreach ($data['lots'] ?? [] as $lot) {
            $roll = collect($data['rolls'] ?? [])->firstWhere('order_lot_id', $lot->id);
            $sessions[] = ['lot', $lot->id, $lot->production_slip_digitization_id, $roll->created_by ?? null, $lot->created_at, 'Cutting'];
        }
        foreach ($data['printings'] ?? [] as $tx) {
            $sessions[] = ['printing', $tx->id, $tx->production_slip_digitization_id, $tx->created_by ?: $tx->processed_by, $tx->created_at, $move($tx)];
        }
        foreach ($data['stage_transactions'] ?? [] as $tx) {
            $type = $tx instanceof \App\Models\OrderPrintingToStichingTransaction ? 'printing_stitching'
                : ($tx instanceof \App\Models\OrderGodamStageTransaction ? 'godam' : 'transfer');
            $sessions[] = [$type, $tx->id, $tx->production_slip_digitization_id, $tx->created_by ?: $tx->processed_by, $tx->created_at, $move($tx)];
        }
        $packingIds = collect($data['packings'] ?? [])->pluck('id')->filter()->values();
        if ($packingIds->isNotEmpty()) {
            foreach (\App\Models\PackingMain::whereIn('id', $packingIds->all())->get(['id', 'slip_id', 'created_by', 'created_at']) as $main) {
                $sessions[] = ['packing', $main->id, $main->slip_id, $main->created_by, $main->created_at, 'Packing'];
            }
        }

        $slipIds = collect($sessions)->pluck(2)->filter()->unique()->values();
        $slips = $slipIds->isEmpty() ? collect() : \App\Models\ProductionSlipDigitization::with('getUnitMaster')
            ->whereIn('id', $slipIds->all())->get()->keyBy('id');
        $adminIds = collect($sessions)->pluck(3)->map(fn($id) => (int) $id)->filter()->unique()->values();
        $admins = $adminIds->isEmpty() ? collect() : \App\Models\User::whereIn('id', $adminIds->all())->get()->keyBy('id');

        $out = [];
        foreach ($sessions as [$type, $id, $slipId, $adminId, $digitisedAt, $purpose]) {
            $slip = $slipId ? $slips->get($slipId) : null;
            $admin = (int) $adminId ? $admins->get((int) $adminId) : null;
            $unitName = trim((string) ($slip?->getUnitMaster?->name ?? ''));
            $out[$type][$id] = (object) [
                'photo_url' => ($slip && $slip->slip_file) ? asset('assets/production_slips/' . $slip->slip_file) : null,
                'sent_by' => ($unitName !== '' && strtoupper($unitName) !== 'NULL') ? $unitName : null,
                'sent_at' => $slip?->created_at,
                'admin' => $admin ? (trim($admin->name, ' .') ?: null) : null,
                'digitised_at' => $digitisedAt ? Carbon::parse($digitisedAt) : null,
                'slip_id' => $slip?->id,
                'slip_stage_id' => $slip?->from_stage_id, // the stage of the unit that sent the photo
                'purpose' => $purpose,
            ];
        }
        return $out;
    }

    /**
     * Lot details page: the slip photos the cutting master sent for this lot (the cutting slip and the slips
     * with which Cutting sent the lot on), one per slip, oldest first. Takes lotSessionSlips()'s result.
     */
    public function lotCuttingPhotos(array $sessionSlips): \Illuminate\Support\Collection
    {
        return collect($sessionSlips)->flatMap(fn($byId) => array_values($byId))
            ->filter(fn($s) => (int) $s->slip_stage_id === 3 && $s->photo_url) // 3 = Cutting stage
            ->unique('slip_id')
            ->sortBy(fn($s) => $s->sent_at ? $s->sent_at->timestamp : 0)
            ->values();
    }

    public function lot_numbers()
    {
        $lots = \App\Models\FabricRollAssigning::query()
            ->selectRaw('
                lot_no,
                MIN(order_products_set_id) as order_products_set_id
            ')
            ->with([
                'orderProductSet.orderMain'
            ])
            ->groupBy('lot_no')
            ->orderBy('lot_no', 'asc')
            ->get();

        $result = $lots->map(function ($lot) {

            $orderMain = $lot->orderProductSet?->orderMain;

            return [
                'order_id' => $orderMain->id ?? null,
                'order_no' => $orderMain->sku ?? '',
                'lot_no' => $lot->lot_no,
            ];
        });
        return $result;
    }

    public function customers()
    {
        $data = MasterCustomer::where('status', 1)->orderBy('name', 'asc')->get();
        return $data;
    }
    public function master_stages()
    {
        $data = MasterProductStage::where('status', 1)->whereNotIn('id', [3, 12])->orderBy('sequence', 'asc')->get();
        return $data;
    }

    public function stockPending(Request $request)
    {
        // Re-use the unit assignments logic but we can customize if needed later
        // The view will handle displaying only the required columns.
        return $this->unitAssignments($request);
    }

    public function unitAssignments(Request $request)
    {
        $assignments = [];
        $type = '';
        $productionStatus = $request->get('production_status');

        $unitIdsReq = $request->get('unit_id', []);
        if (!is_array($unitIdsReq) && $unitIdsReq) {
            $unitIdsReq = [$unitIdsReq];
        } elseif (!is_array($unitIdsReq)) {
            $unitIdsReq = [];
        }
        
        $lotNo = $request->get('lot_no');
        $orderNo = $request->get('order_no');
        $designNoReq = $request->get('design_no', []);
        if (!is_array($designNoReq) && $designNoReq) {
            $designNoReq = [$designNoReq];
        } elseif (!is_array($designNoReq)) {
            $designNoReq = [];
        }

        if ($productionStatus) {
            $type = 'other';
            $query = \App\Models\OrderLot::with(['orderMain.customer', 'orderProductSet.colors', 'orderProductSet.master_design_pattern', 'orderProductSet.order_cutting_stage.cutting_master', 'orderProductSet.size_measurement'])
                ->orderBy('id', 'asc');

            if ($productionStatus === 'not_printing') {
                $query->where('is_printing', 0);
            } elseif ($productionStatus === 'not_stitching') {
                $query->where('is_stitching', 0);
            } elseif ($productionStatus === 'not_both') {
                $query->where('is_printing', 0)->where('is_stitching', 0);
            } elseif ($productionStatus === 'printing_sent_stitching_pending') {
                $query->where('is_printing', 1)->where('is_stitching', 0);
            }

            if ($request->filled('lot_no')) {
                $query->where('lot_no', $request->lot_no);
            }
            if ($request->filled('start_date')) {
                $query->whereDate('created_at', '>=', $request->start_date);
            }
            if ($request->filled('end_date')) {
                $query->whereDate('created_at', '<=', $request->end_date);
            }
            
            if ($orderNo) {
                $query->whereHas('orderMain', function ($q) use ($orderNo) {
                    $q->where('sku', $orderNo);
                });
            }
            
            if (!empty($designNoReq)) {
                $query->whereHas('orderProductSet', function ($q) use ($designNoReq) {
                    $q->whereIn('design_number', $designNoReq);
                });
            }

            if (!empty($unitIdsReq)) {
                $query->whereHas('orderProductSet.order_cutting_stage', function ($q) use ($unitIdsReq) {
                    $q->whereIn('to_assign_id', $unitIdsReq);
                });
            }

            $records = $query->get();

            // pieces cut into each lot (roll sheets), one grouped query instead of one per lot
            $piecesByLot = [];
            foreach ($records->pluck('id')->chunk(500) as $idChunk) {
                \DB::table('production_fabric_roll_assigning as r')
                    ->join('production_fabric_roll_assigning_details as d', 'd.production_fabric_roll_assigning_id', '=', 'r.id')
                    ->whereIn('r.order_lot_id', $idChunk->all())
                    ->groupBy('r.order_lot_id')
                    ->selectRaw('r.order_lot_id, SUM(d.quantity) as pcs')
                    ->get()
                    ->each(function ($r) use (&$piecesByLot) { $piecesByLot[$r->order_lot_id] = (int) $r->pcs; });
            }

            foreach ($records as $item) {
                $item->transaction_type = 'cutting_lot';
                $item->design_number = $item->orderProductSet->design_number ?? '-';
                $item->size_set_name = $item->orderProductSet->size_set_name ?? '-';
                $item->stage_master_unit = $item->orderProductSet->order_cutting_stage->cutting_master ?? null;
                $item->order_type = ucfirst($item->orderMain->order_type ?? '-');

                $totalPieces = $piecesByLot[$item->id] ?? 0;

                $item->assigned_qty = $totalPieces;
                $item->pending_qty = $totalPieces;
                $item->receive_qty = 0;
                $item->received_qty = 0;
                $item->to_stage = (object) ['name' => 'Cutting'];
                $item->from_stage = (object) ['name' => 'Admin'];
                $item->status_text = ($item->is_printing && $item->is_stitching) ? 'Done' : 'Pending';
                $item->status_class = ($item->is_printing && $item->is_stitching) ? 'success' : 'warning';
                $item->production_date = $item->production_datetime ? \Carbon\Carbon::parse($item->production_datetime)->format('j M Y') : \Carbon\Carbon::parse($item->created_at)->format('j M Y');
                $item->created_at = \Carbon\Carbon::parse($item->created_at);

                $assignments[] = $item;
            }

            $assignments = $this->withSeasons($assignments, $request->get('product_season_id'));

            $minPendingQty = $request->has('min_pending_qty') ? $request->get('min_pending_qty') : 1;
            if ($minPendingQty !== null && $minPendingQty !== '') {
                $minPending = (float) $minPendingQty;
                $assignments = array_values(array_filter($assignments, function ($item) use ($minPending) {
                    $pQty = (float) ($item->pending_qty ?? $item->quantity ?? 0);
                    return $pQty >= $minPending;
                }));
            }

            if ($request->filled('max_pending_qty')) {
                $maxPending = (float) $request->max_pending_qty;
                $assignments = array_values(array_filter($assignments, function ($item) use ($maxPending) {
                    $pQty = (float) ($item->pending_qty ?? $item->quantity ?? 0);
                    return $pQty <= $maxPending;
                }));
            }

            $designs = \App\Models\OrderProductSet::whereNotNull('design_number')
                        ->where('design_number', '!=', '')
                        ->select('design_number')
                        ->distinct()
                        ->orderBy('design_number')
                        ->pluck('design_number');

            return [
                'assignments' => collect($assignments)->sortBy('id')->values(),
                'type' => $type,
                'view' => 'open',
                'canCloseTasks' => false,
                'stages' => \App\Models\MasterProductStage::where('status', 1)->orderBy('sequence', 'asc')->get(),
                'units' => \App\Models\StageMasterUnit::where('master_stage_id', 3)->where('status', 1)->get(),
                'designs' => $designs,
                'selectedStage' => '',
                'selectedUnit' => $unitIdsReq,
                'lotNo' => $request->get('lot_no'),
                'orderNo' => $request->get('order_no'),
                'productionStatus' => $productionStatus,
                'min_pending_qty' => $minPendingQty,
                'max_pending_qty' => $request->get('max_pending_qty')
            ];
        }

        $stageId = $request->get('stage_id');
        $view = $request->get('view', 'open');
        if (!in_array($view, ['open', 'closed', 'delayed', 'all'])) {
            $view = 'open';
        }

        $lotNo = $request->get('lot_no');

        $isCutting = $stageId == 3;
        $isPacking = $stageId == 11;
        $canCloseTasks = $isCutting || $isPacking;

        $unitIds = [];
        if (!empty($unitIdsReq)) {
            $selectedUnitsQuery = \App\Models\StageMasterUnit::whereIn('id', $unitIdsReq);
            if ($stageId) {
                $selectedUnitsQuery->where('master_stage_id', $stageId);
            }
            $selectedUnits = $selectedUnitsQuery->get();
            $unitIds = $selectedUnits->pluck('id')->toArray();
            foreach ($selectedUnits as $su) {
                $matching = \App\Models\StageMasterUnit::where('name', $su->name)
                    ->where('master_stage_id', $su->master_stage_id)
                    ->pluck('id')
                    ->toArray();
                $unitIds = array_merge($unitIds, $matching);
            }
            $unitIds = array_unique($unitIds);
            if ($stageId) {
                $unitIdsReq = $selectedUnits->pluck('id')->toArray();
            }
        }

        $hasFilters = $lotNo || $orderNo || !empty($designNoReq) || $request->filled('start_date') || $request->filled('end_date') || !empty($unitIdsReq);
        $type = 'other';

        if ($request->get('is_pagination') && \Illuminate\Support\Facades\Cache::has('stock_pending_data_' . md5(json_encode($request->except(['page', 'is_pagination', '_']))))) {
            $cached = \Illuminate\Support\Facades\Cache::get('stock_pending_data_' . md5(json_encode($request->except(['page', 'is_pagination', '_']))));
            $assignments = $cached['assignments'];
            $type = $cached['type'];
        } else {
            // When All Stages is selected, we exclude Cutting (stage 3), Printing (4), and Embroidery (5) etc.
            if ($stageId == 3) {
                $type = 'cutting';

            $query = \App\Models\OrderCuttingStage::with(['orderMain.customer', 'productSet.fabric', 'productSet.colors', 'productSet.master_design_pattern', 'productSet.size_measurement', 'cutting_master'])
                ->where('is_po', 0)
                ->where('to_assign_id', '>', 0)
                ->orderBy('id', 'asc');

            if ($request->filled('start_date')) {
                $query->whereDate('created_at', '>=', $request->start_date);
            }
            if ($request->filled('end_date')) {
                $query->whereDate('created_at', '<=', $request->end_date);
            }

            if (!empty($unitIds)) {
                $query->whereIn('to_assign_id', $unitIds);
            }

            if ($lotNo) {
                $query->where('lot_no', $lotNo);
            }

            if (!empty($designNoReq)) {
                $query->whereHas('productSet', function ($q) use ($designNoReq) {
                    $q->whereIn('design_number', $designNoReq);
                });
            }

            if ($orderNo) {
                $query->whereHas('orderMain', function ($q) use ($orderNo) {
                    $q->where('sku', $orderNo);
                });
            }

            $records = $query->get();

            foreach ($records as $item) {
                $eta = $item->end_date;
                $assignedQty = $item->quantity;
                $pendingQty = min((int) $item->remaining_quantity, (int) $item->quantity);
                $item->order_type = ucfirst($item->orderMain->order_type ?? '-');
                
                $isClosed = ($item->is_closed_for_unit == 1);
                // Cutting may cut fewer or more pieces than assigned; the cutting master finishes the task with
                // "Task Complete" in the worker app. A closed task is Done even when pieces were left uncut.
                $item->closed_short = $isClosed && $pendingQty > 0;

                // Status Logic
                if ($pendingQty <= 0 || $isClosed) {
                    $item->status_text = 'Done';
                    $item->status_class = 'success';
                    $endTime = $item->complete_date ?? $item->updated_at;
                    if ($eta && \Carbon\Carbon::parse($endTime)->gt($eta)) {
                        $item->status_text = 'Delayed Done';
                        $item->status_class = 'danger';
                    }
                } elseif ($eta && now()->gt($eta)) {
                    $item->status_text = 'Delayed';
                    $item->status_class = 'danger';
                } else {
                    $item->status_text = 'Pending';
                    $item->status_class = 'warning';
                }

                if ($view === 'closed' && !($item->status_text === 'Done' || $item->status_text === 'Delayed Done')) {
                    continue;
                }
                if ($view === 'open' && ($item->status_text === 'Done' || $item->status_text === 'Delayed Done')) {
                    continue;
                }
                if ($view === 'delayed' && $item->status_text !== 'Delayed') {
                    continue;
                }

                // Map for View
                $item->design_number = $item->productSet->design_number ?? '-';
                $item->size_set_name = $item->productSet->size_set_name ?? '-';
                $item->stage_master_unit = $item->cutting_master;
                $item->start_time = $item->start_date ? \Carbon\Carbon::parse($item->start_date) : $item->created_at;
                $item->assign_date = $item->start_time ? \Carbon\Carbon::parse($item->start_time) : null; // day the order was given to the cutting master
                $item->end_time = ($isClosed || $pendingQty <= 0)
                    ? ($item->complete_date ? \Carbon\Carbon::parse($item->complete_date) : $item->updated_at)
                    : null;
                $item->estimated_time = $eta ? \Carbon\Carbon::parse($eta) : null;
                $item->assigned_qty = $assignedQty;
                $item->pending_qty = $pendingQty;
                $item->receive_qty = max(0, (float) $assignedQty - (float) $pendingQty);
                $item->received_qty = $item->receive_qty;

                $assignments[] = $item;
            }
        } // Close if ($stageId == 3)

        if (!$stageId || $stageId != 3) {

            if ($stageId == 13) {
                $ass1Query = \App\Models\OrderGodamStageTransaction::with(['from_stage', 'to_stage', 'getFromUnitMaster', 'getToUnitMaster']);
            } else {
                $ass1Query = \App\Models\OrderStageTransaction::with(['from_stage', 'to_stage', 'getFromUnitMaster', 'getToUnitMaster']);
            }
            $ass2Query = \App\Models\OrderPrintingStageTransaction::with(['from_stage', 'to_stage', 'getFromUnitMaster', 'getToUnitMaster']);
            $ass3Query = \App\Models\OrderPrintingToStichingTransaction::with(['from_stage', 'to_stage', 'getFromUnitMaster', 'getToUnitMaster']);

            if ($stageId == 4) {
                $ass1Query->where(function ($q) {
                    $q->where('from_stage_id', '!=', 1)->orWhereNull('from_stage_id');
                });
                $ass2Query->where(function ($q) {
                    $q->where('from_stage_id', '!=', 1)->orWhereNull('from_stage_id');
                });
                $ass3Query->where(function ($q) {
                    $q->where('from_stage_id', '!=', 1)->orWhereNull('from_stage_id');
                });
            }

            $stageFilter = function ($q) use ($stageId) {
                if ($stageId) {
                    $q->where('to_stage_id', $stageId);
                } else {
                    $excludedStages = \App\Models\MasterProductStage::whereIn('name', ['Cutting', 'Printing', 'Embroidery', 'Printing & Embroidery'])->pluck('id')->toArray();
                    $q->whereNotIn('to_stage_id', $excludedStages);
                }
            };

            if (!empty($unitIds)) {
                $ass1Query->whereIn('sub_stage_id_to', $unitIds);
                $ass2Query->whereIn('sub_stage_id_to', $unitIds);
                $ass3Query->whereIn('sub_stage_id_to', $unitIds);
            } else {
                $ass1Query->where($stageFilter);
                $ass2Query->where($stageFilter);
                $ass3Query->where($stageFilter);
            }

            if ($lotNo) {
                $ass1Query->where('lot_no', $lotNo);
                $ass2Query->where('lot_no', $lotNo);
                $ass3Query->where('lot_no', $lotNo);
            }

            if ($orderNo) {
                $orderFilter = function ($q) use ($orderNo) {
                    $lotNos = \App\Models\OrderLot::whereHas('orderMain', function ($sq) use ($orderNo) {
                        $sq->where('sku', $orderNo);
                    })->pluck('lot_no')->toArray();
                    $q->whereIn('lot_no', $lotNos);
                };
                $ass1Query->where($orderFilter);
                $ass2Query->where($orderFilter);
                $ass3Query->where($orderFilter);
            }

            if (!empty($designNoReq)) {
                $designFilter = function ($q) use ($designNoReq) {
                    $lotNos = \App\Models\OrderLot::whereHas('orderProductSet', function ($sq) use ($designNoReq) {
                        $sq->whereIn('design_number', $designNoReq);
                    })->pluck('lot_no')->toArray();
                    $q->whereIn('lot_no', $lotNos);
                };
                $ass1Query->where($designFilter);
                $ass2Query->where($designFilter);
                $ass3Query->where($designFilter);
            }

            if ($request->filled('start_date')) {
                $ass1Query->whereDate('created_at', '>=', $request->start_date);
                $ass2Query->whereDate('created_at', '>=', $request->start_date);
                $ass3Query->whereDate('created_at', '>=', $request->start_date);
            }
            if ($request->filled('end_date')) {
                $ass1Query->whereDate('created_at', '<=', $request->end_date);
                $ass2Query->whereDate('created_at', '<=', $request->end_date);
                $ass3Query->whereDate('created_at', '<=', $request->end_date);
            }

            $results1 = $ass1Query->orderBy('id', 'asc')->get()->map(function ($item) {
                $item->transaction_type = 'stage';
                return $item;
            });
            $results2 = $ass2Query->orderBy('id', 'asc')->get()->map(function ($item) {
                $item->transaction_type = 'printing';
                return $item;
            });
            $results3 = $ass3Query->orderBy('id', 'asc')->get()->map(function ($item) {
                $item->transaction_type = 'printing_to_stitching';
                return $item;
            });

            // toBase(): these are rows of three different tables. Merging Eloquent collections keeps one row per
            // id, so a stage move was silently dropped whenever a printing move had the same id number.
            $allTransactions = $results1->toBase()->merge($results2)->merge($results3);

            $groupedAssignments = [];
            
            $lotNos = $allTransactions->pluck('lot_no')->unique()->toArray();
            
            // Fetch bulk sums for incoming
            $in1Sums = \App\Models\OrderStageTransaction::whereIn('lot_no', $lotNos)
                ->selectRaw('lot_no, to_stage_id, sub_stage_id_to, SUM(quantity) as sum_qty')->groupBy('lot_no', 'to_stage_id', 'sub_stage_id_to')
                ->get()->mapWithKeys(function ($i) { return [$i->lot_no . '_' . $i->sub_stage_id_to => $i->sum_qty]; })->toArray();
            $in1RemSums = \App\Models\OrderStageTransaction::whereIn('lot_no', $lotNos)
                ->selectRaw('lot_no, to_stage_id, sub_stage_id_to, SUM(remaining_quantity) as sum_rem_qty')->groupBy('lot_no', 'to_stage_id', 'sub_stage_id_to')
                ->get()->mapWithKeys(function ($i) { return [$i->lot_no . '_' . $i->sub_stage_id_to => $i->sum_rem_qty]; })->toArray();
            $in2Sums = \App\Models\OrderGodamStageTransaction::whereIn('lot_no', $lotNos)
                ->selectRaw('lot_no, to_stage_id, sub_stage_id_to, SUM(quantity) as sum_qty')->groupBy('lot_no', 'to_stage_id', 'sub_stage_id_to')
                ->get()->mapWithKeys(function ($i) { return [$i->lot_no . '_' . $i->sub_stage_id_to => $i->sum_qty]; })->toArray();
            $in3Sums = \App\Models\OrderPrintingStageTransaction::whereIn('lot_no', $lotNos)
                ->selectRaw('lot_no, to_stage_id, sub_stage_id_to, SUM(quantity) as sum_qty')->groupBy('lot_no', 'to_stage_id', 'sub_stage_id_to')
                ->get()->mapWithKeys(function ($i) { return [$i->lot_no . '_' . $i->sub_stage_id_to => $i->sum_qty]; })->toArray();
            $in4Sums = \App\Models\OrderPrintingToStichingTransaction::whereIn('lot_no', $lotNos)
                ->selectRaw('lot_no, to_stage_id, sub_stage_id_to, SUM(quantity) as sum_qty')->groupBy('lot_no', 'to_stage_id', 'sub_stage_id_to')
                ->get()->mapWithKeys(function ($i) { return [$i->lot_no . '_' . $i->sub_stage_id_to => $i->sum_qty]; })->toArray();

            // Fetch bulk sums for outflow
            $out1Sums = \App\Models\OrderStageTransaction::whereIn('lot_no', $lotNos)
                ->selectRaw('lot_no, from_stage_id, sub_stage_id, SUM(quantity) as sum_qty')->groupBy('lot_no', 'from_stage_id', 'sub_stage_id')
                ->get()->mapWithKeys(function ($i) { return [$i->lot_no . '_' . $i->sub_stage_id => $i->sum_qty]; })->toArray();
            $out2Sums = \App\Models\OrderGodamStageTransaction::whereIn('lot_no', $lotNos)
                ->selectRaw('lot_no, from_stage_id, sub_stage_id, SUM(quantity) as sum_qty')->groupBy('lot_no', 'from_stage_id', 'sub_stage_id')
                ->get()->mapWithKeys(function ($i) { return [$i->lot_no . '_' . $i->sub_stage_id => $i->sum_qty]; })->toArray();
            $out3Sums = \App\Models\OrderPrintingStageTransaction::whereIn('lot_no', $lotNos)
                ->selectRaw('lot_no, from_stage_id, sub_stage_id, SUM(quantity) as sum_qty')->groupBy('lot_no', 'from_stage_id', 'sub_stage_id')
                ->get()->mapWithKeys(function ($i) { return [$i->lot_no . '_' . $i->sub_stage_id => $i->sum_qty]; })->toArray();
            $out4Sums = \App\Models\OrderPrintingToStichingTransaction::whereIn('lot_no', $lotNos)
                ->selectRaw('lot_no, from_stage_id, sub_stage_id, SUM(quantity) as sum_qty')->groupBy('lot_no', 'from_stage_id', 'sub_stage_id')
                ->get()->mapWithKeys(function ($i) { return [$i->lot_no . '_' . $i->sub_stage_id => $i->sum_qty]; })->toArray();

            // Fetch bulk sums for packing (stage 11 completed work) grouped by lot and unit
            $packedSums = \App\Models\PackingItem::join('packing_mains', 'packing_items.packing_main_id', '=', 'packing_mains.id')
                ->join('production_slip_digitization', 'packing_mains.slip_id', '=', 'production_slip_digitization.id')
                ->whereIn('packing_items.lot_no', $lotNos)
                ->selectRaw('packing_items.lot_no, production_slip_digitization.stage_master_unit_id, SUM(packing_items.quantity) as sum_qty')
                ->groupBy('packing_items.lot_no', 'production_slip_digitization.stage_master_unit_id')
                ->get()
                ->mapWithKeys(function ($i) { return [$i->lot_no . '_' . $i->stage_master_unit_id => $i->sum_qty]; })
                ->toArray();

            // Fetch bulk sums for outflows (debit, dead, sampling, defect, packing_divert)
            $outflowInventorySums = \App\Models\ProductionOutflowInventory::join('production_slip_digitization', 'production_outflow_inventories.slip_id', '=', 'production_slip_digitization.id')
                ->whereIn('production_outflow_inventories.lot_no', $lotNos)
                ->selectRaw('production_outflow_inventories.lot_no, production_slip_digitization.stage_master_unit_id, SUM(production_outflow_inventories.quantity) as sum_qty')
                ->groupBy('production_outflow_inventories.lot_no', 'production_slip_digitization.stage_master_unit_id')
                ->get()
                ->mapWithKeys(function ($i) { return [$i->lot_no . '_' . $i->stage_master_unit_id => $i->sum_qty]; })
                ->toArray();

            $standaloneOutflows = \App\Models\ProductionOutflowInventory::whereNull('slip_id')
                ->whereIn('lot_no', $lotNos)
                ->whereNotNull('responsible_unit_id')
                ->selectRaw('lot_no, responsible_unit_id, SUM(quantity) as sum_qty')
                ->groupBy('lot_no', 'responsible_unit_id')
                ->get()
                ->mapWithKeys(function ($i) { return [$i->lot_no . '_' . $i->responsible_unit_id => $i->sum_qty]; })
                ->toArray();

            $orderLots = \App\Models\OrderLot::with(['orderProductSet.orderMain', 'orderProductSet.size_measurement'])
                ->whereIn('lot_no', $lotNos)->get()->keyBy('lot_no');
                
            $timings = \App\Models\OrderLotStageTiming::whereIn('lot_no', $lotNos)
                ->get()->groupBy('lot_no');
                
            $timeTrackings = \App\Models\OrderStageWiseTimeTracking::whereIn('lot_no', $lotNos)
                ->get()->keyBy('lot_no');
                
            $stageMasterUnits = \App\Models\StageMasterUnit::all()->keyBy('id');

            // name of the chosen stage, read once (was one query per transaction)
            $selectedStageName = $stageId ? optional(\App\Models\MasterProductStage::find($stageId))->name : null;

            foreach ($allTransactions as $item) {
                $item->to_stage_name = $item->to_stage->name ?? 'Unknown';
                if ($stageId && $item->to_stage_name != $selectedStageName) {
                    continue;
                }
                
                $t_stage_id = $item->to_stage_id;
                
                $item->stage_master_unit = $stageMasterUnits[$item->sub_stage_id_to] ?? null;

                $orderLot = $orderLots[$item->lot_no] ?? null;
                $item->design_number = $orderLot?->orderProductSet?->design_number ?? '-';
                $item->size_set_name = $orderLot?->orderProductSet?->size_set_name ?? '-';
                $item->sku = $orderLot?->orderProductSet?->orderMain?->sku ?? '-';
                $item->order_type = ucfirst($orderLot?->orderProductSet?->orderMain?->order_type ?? '-');

                // Fetch Unified Timing
                $lotTimings = $timings[$item->lot_no] ?? collect();
                $timing = $lotTimings->firstWhere('master_stage_id', $t_stage_id);

                $column_namevar = 'stage_id_' . $t_stage_id;
                $timeTracking = $timeTrackings[$item->lot_no] ?? null;
                $eta = $timing?->end_date ?? ($item->end_date ?? ($timeTracking && isset($timeTracking->$column_namevar) ? \Carbon\Carbon::parse($timeTracking->$column_namevar) : null));

                $assignedQty = $item->quantity;
                
                // Dynamic pending quantity calculation for the unit
                $inKey = $item->lot_no . '_' . $item->sub_stage_id_to;
                $outKey = $item->lot_no . '_' . $item->sub_stage_id_to;

                $in1 = $in1Sums[$inKey] ?? 0;
                $in2 = $in2Sums[$inKey] ?? 0;
                $in3 = $in3Sums[$inKey] ?? 0;
                
                // Exclude in4 from incoming to prevent double counting per user instructions
                $incomingAll = $in1 + $in2 + $in3;
                
                $out1 = $out1Sums[$outKey] ?? 0;
                $out2 = $out2Sums[$outKey] ?? 0;
                $out3 = $out3Sums[$outKey] ?? 0;
                $out4 = $out4Sums[$outKey] ?? 0;
                
                $outflowAll = $out1 + $out2 + $out3 + $out4;
                
                // Add packed items to outflow if stage is Packing (11)
                if ($t_stage_id == 11) {
                    $packedKey = $item->lot_no . '_' . $item->sub_stage_id_to;
                    $packedQty = $packedSums[$packedKey] ?? 0;
                    $outflowAll += $packedQty;
                }
                
                // Add debit, dead, sampling, defect, and packing divert outflows
                $outflowInvKey = $item->lot_no . '_' . $item->sub_stage_id_to;
                $outflowInvQty = ($outflowInventorySums[$outflowInvKey] ?? 0) + ($standaloneOutflows[$outflowInvKey] ?? 0);
                $outflowAll += $outflowInvQty;
                
                $pendingQty = max(0, $incomingAll - $outflowAll);
                if (isset($in1RemSums[$inKey])) {
                    $pendingQty = min($pendingQty, (float) $in1RemSums[$inKey]);
                }

                $isClosed = ($item->is_closed_for_unit == 1);

                // Status Logic
                if ($pendingQty <= 0) {
                    $item->status_text = 'Done';
                    $item->status_class = 'success';
                    $endTime = $timing?->complete_date ?? ($item->complete_date ?? $item->updated_at);
                    if ($eta && \Carbon\Carbon::parse($endTime)->gt($eta)) {
                        $item->status_text = 'Delayed Done';
                        $item->status_class = 'danger';
                    }
                } elseif ($eta && now()->gt($eta)) {
                    $item->status_text = 'Delayed';
                    $item->status_class = 'danger';
                } else {
                    $item->status_text = 'Pending';
                    $item->status_class = 'warning';
                }

                if ($view === 'closed' && !($item->status_text === 'Done' || $item->status_text === 'Delayed Done')) {
                    continue;
                }
                if ($view === 'open' && ($item->status_text === 'Done' || $item->status_text === 'Delayed Done')) {
                    continue;
                }
                if ($view === 'delayed' && $item->status_text !== 'Delayed') {
                    continue;
                }

                $item->start_time = $timing?->start_date ? \Carbon\Carbon::parse($timing->start_date) : ($item->start_date ? \Carbon\Carbon::parse($item->start_date) : $item->created_at);
                $item->end_time = ($isClosed || $pendingQty <= 0)
                    ? ($timing?->complete_date ? \Carbon\Carbon::parse($timing->complete_date) : ($item->complete_date ? \Carbon\Carbon::parse($item->complete_date) : $item->updated_at))
                    : null;
                $item->estimated_time = $eta ? \Carbon\Carbon::parse($eta) : null;

                $isItemRework = ($item->type === 'rework' || (string)$item->type === '0' || stripos($item->remarks ?? '', 'rework') !== false || stripos($item->remarks ?? '', 'rewash') !== false);
                $itemReworkQty = $isItemRework ? $assignedQty : 0;
                $itemRemQty = (float)($item->remaining_quantity ?? $assignedQty);
                $itemReworkPendingQty = $isItemRework ? min((float)$pendingQty, $itemRemQty) : 0;

                $groupKey = $item->lot_no . '_' . $t_stage_id . '_' . $item->sub_stage_id_to;
                // Assign date: the day the lot was given to this unit = the Production Date chosen while digitising
                // the slip that sent it. A lot given in several batches keeps the first of those dates.
                $assignedAt = \Carbon\Carbon::parse($item->production_datetime ?: ($item->start_date ?: $item->created_at));
                if (!isset($groupedAssignments[$groupKey])) {
                    $item->assign_date = $assignedAt;
                } elseif (empty($groupedAssignments[$groupKey]->assign_date) || $assignedAt->lt($groupedAssignments[$groupKey]->assign_date)) {
                    $groupedAssignments[$groupKey]->assign_date = $assignedAt;
                }
                if (!isset($groupedAssignments[$groupKey])) {
                    $item->assigned_qty = $assignedQty;
                    $item->pending_qty = $pendingQty;
                    $item->receive_qty = max(0, (float) $assignedQty - (float) $pendingQty);
                    $item->received_qty = $item->receive_qty;
                    $item->regular_qty = $isItemRework ? 0 : $assignedQty;
                    $item->rework_qty = $itemReworkQty;
                    $item->rework_pending_qty = $itemReworkPendingQty;
                    $item->has_rework = $isItemRework;
                    $item->rework_remarks = $isItemRework ? ($item->remarks ?? 'Defect return for rework') : null;
                    if ($isItemRework) {
                        $item->rework_start_time = $item->production_datetime ? \Carbon\Carbon::parse($item->production_datetime) : \Carbon\Carbon::parse($item->created_at);
                        $item->rework_from_stage = $item->from_stage->name ?? 'Packing';
                        $item->rework_from_unit = $item->getFromUnitMaster->name ?? null;
                    }
                    $groupedAssignments[$groupKey] = $item;
                } else {
                    $groupedAssignments[$groupKey]->assigned_qty += $assignedQty;
                    $groupedAssignments[$groupKey]->pending_qty = $pendingQty;
                    $groupedAssignments[$groupKey]->receive_qty = max(0, (float) $groupedAssignments[$groupKey]->assigned_qty - (float) $groupedAssignments[$groupKey]->pending_qty);
                    $groupedAssignments[$groupKey]->received_qty = $groupedAssignments[$groupKey]->receive_qty;
                    if ($isItemRework) {
                        $groupedAssignments[$groupKey]->rework_qty = ($groupedAssignments[$groupKey]->rework_qty ?? 0) + $assignedQty;
                        $groupedAssignments[$groupKey]->rework_pending_qty = ($groupedAssignments[$groupKey]->rework_pending_qty ?? 0) + $itemReworkPendingQty;
                        $groupedAssignments[$groupKey]->has_rework = true;
                        if (empty($groupedAssignments[$groupKey]->rework_remarks) && !empty($item->remarks)) {
                            $groupedAssignments[$groupKey]->rework_remarks = $item->remarks;
                        }
                        if (empty($groupedAssignments[$groupKey]->rework_start_time)) {
                            $groupedAssignments[$groupKey]->rework_start_time = $item->production_datetime ? \Carbon\Carbon::parse($item->production_datetime) : \Carbon\Carbon::parse($item->created_at);
                        }
                        if (empty($groupedAssignments[$groupKey]->rework_from_stage)) {
                            $groupedAssignments[$groupKey]->rework_from_stage = $item->from_stage->name ?? 'Packing';
                        }
                        if (empty($groupedAssignments[$groupKey]->rework_from_unit) && !empty($item->getFromUnitMaster->name)) {
                            $groupedAssignments[$groupKey]->rework_from_unit = $item->getFromUnitMaster->name;
                        }
                    } else {
                        $groupedAssignments[$groupKey]->regular_qty = ($groupedAssignments[$groupKey]->regular_qty ?? 0) + $assignedQty;
                    }
                }
            }

            foreach ($groupedAssignments as $gk => $gItem) {
                if (!empty($gItem->has_rework)) {
                    $gItem->rework_pending_qty = min((float)$gItem->pending_qty, (float)($gItem->rework_pending_qty ?? 0));
                    $gItem->regular_pending_qty = max(0, (float)$gItem->pending_qty - (float)$gItem->rework_pending_qty);
                    $gItem->regular_qty = max(0, (float)$gItem->assigned_qty - (float)$gItem->rework_qty);
                } else {
                    $gItem->rework_qty = 0;
                    $gItem->rework_pending_qty = 0;
                    $gItem->regular_pending_qty = (float)$gItem->pending_qty;
                    $gItem->regular_qty = (float)$gItem->assigned_qty;
                }
            }

            $assignmentsOther = collect(array_values($groupedAssignments))->sortBy('id')->values()->all();
            $assignments = array_merge($assignments, $assignmentsOther);
        } // Close if (!$stageId || $stageId != 3)
        
        if ($request->get('is_pagination') && !isset($cached)) {
            \Illuminate\Support\Facades\Cache::put('stock_pending_data_' . md5(json_encode($request->except(['page', 'is_pagination', '_']))), [
                'assignments' => $assignments,
                'type' => $type
            ], 300);
        }

        } // Close else {

        $assignments = $this->withSeasons($assignments, $request->get('product_season_id'));
        $assignments = $this->withProductFilters($assignments, $request);
        $assignments = $this->withAssignDateFilter($assignments, $request);

        $stages =\App\Models\MasterProductStage::where('status', 1)->orderBy('sequence', 'asc')->get();
        // Return only unit persons for the selected stage, or all if none
        $unitsQuery = \App\Models\StageMasterUnit::with('masterStage')->where('status', 1);
        if ($stageId) {
            $unitsQuery->where('master_stage_id', $stageId);
        }
        $units = $unitsQuery->whereNotNull('name')
            ->where('name', '!=', '')
            ->where('name', '!=', 'NULL')
            ->orderBy('name', 'asc')
            ->get();
        $allUnits = \App\Models\StageMasterUnit::with('masterStage')
            ->where('status', 1)
            ->whereNotNull('name')
            ->where('name', '!=', '')
            ->where('name', '!=', 'NULL')
            ->orderBy('name', 'asc')
            ->get();
        
        // The pending range (min defaults to 1) is for Pending / Delayed tasks only: Done tasks always have 0
        // pending and "All tasks" includes them, so applying it there emptied Done tasks and hid them from All.
        $usesPendingRange = in_array($view, ['open', 'delayed']);
        $minPendingQty = $usesPendingRange ? ($request->has('min_pending_qty') ? $request->get('min_pending_qty') : 1) : '';
        if ($minPendingQty !== null && $minPendingQty !== '') {
            $minPending = (float) $minPendingQty;
            $assignments = array_values(array_filter($assignments, function ($item) use ($minPending) {
                $pQty = (float) ($item->pending_qty ?? $item->quantity ?? 0);
                return $pQty >= $minPending;
            }));
        }

        if ($usesPendingRange && $request->filled('max_pending_qty')) {
            $maxPending = (float) $request->max_pending_qty;
            $assignments = array_values(array_filter($assignments, function ($item) use ($maxPending) {
                $pQty = (float) ($item->pending_qty ?? $item->quantity ?? 0);
                return $pQty <= $maxPending;
            }));
        }

        $totalPending = 0;
        foreach ($assignments as $item) {
            $qty = $item->pending_qty ?? $item->quantity ?? 0;
            $totalPending += $qty;
        }

        $assignmentsCollection = collect($assignments)->sortBy('id')->values();

        if ($request->get('is_pagination')) {
            $page = \Illuminate\Pagination\Paginator::resolveCurrentPage() ?: 1;
            $perPage = 20;
            $assignmentsCollection = new \Illuminate\Pagination\LengthAwarePaginator(
                $assignmentsCollection->forPage($page, $perPage),
                $assignmentsCollection->count(),
                $perPage,
                $page,
                ['path' => \Illuminate\Pagination\Paginator::resolveCurrentPath()]
            );
        }

        $designs = \App\Models\OrderProductSet::whereNotNull('design_number')
                    ->where('design_number', '!=', '')
                    ->select('design_number')
                    ->distinct()
                    ->orderBy('design_number')
                    ->pluck('design_number');

        return [
            'assignments' => $assignmentsCollection,
            'totalPending' => $totalPending,
            'type' => $type,
            'view' => $view,
            'canCloseTasks' => $canCloseTasks,
            'stages' => $stages,
            'units' => $units,
            'allUnits' => $allUnits,
            'designs' => $designs,
            'selectedStage' => $stageId,
            'selectedUnit' => $unitIdsReq,
            'lotNo' => $lotNo,
            'orderNo' => $orderNo,
            'productionStatus' => $productionStatus,
            'min_pending_qty' => $minPendingQty,
            'max_pending_qty' => $request->get('max_pending_qty')
        ];
    }

    /**
     * Season of each Unit Assignments task (->season_id, ->season_name), from its order set: a cutting task's own set,
     * a lot row's set, or for stage / printing / godam moves the set of their lot. Read in two queries.
     * With a season filter ('none' = without season) only the matching tasks are kept.
     */
    private function withSeasons(array $items, $seasonFilter): array
    {
        $setIdFor = $this->orderSetIdResolver($items);

        $setIds = collect($items)->map($setIdFor)->filter()->unique()->values();
        $seasonOfSet = $setIds->isEmpty() ? collect() : \DB::table('order_products_sets as s')
            ->leftJoin('product_seasons as p', 'p.id', '=', 's.product_season_id')
            ->whereIn('s.id', $setIds->all())->get(['s.id', 's.product_season_id', 'p.name'])->keyBy('id');

        foreach ($items as $item) {
            $setId = $setIdFor($item);
            $set = $setId ? $seasonOfSet->get($setId) : null;
            $item->season_id = $set->product_season_id ?? null;
            $item->season_name = $set->name ?? null;
        }

        if ($seasonFilter === null || $seasonFilter === '') {
            return $items;
        }
        return array_values(array_filter($items, fn($item) => $seasonFilter === 'none'
            ? $item->season_id === null
            : (int) $item->season_id === (int) $seasonFilter));
    }

    /**
     * Gives, for any Unit Assignments task, the id of its order set (order line): a cutting task's own set,
     * a lot row's set, or for stage / printing / godam moves the set of their lot. One query for all the lots.
     */
    private function orderSetIdResolver(array $items): \Closure
    {
        $setIdOf = function ($item) {
            if ($item instanceof \App\Models\OrderCuttingStage) return $item->set_product_id;
            if ($item instanceof \App\Models\OrderLot) return $item->order_products_set_id;
            return null;
        };
        $lotNos = collect($items)->filter(fn($i) => $setIdOf($i) === null && !empty($i->lot_no))->pluck('lot_no')->unique()->values();
        $setOfLot = $lotNos->isEmpty() ? collect() : \DB::table('order_lots')->whereIn('lot_no', $lotNos->all())
            ->whereNotNull('order_products_set_id')->orderBy('id')->pluck('order_products_set_id', 'lot_no');

        return fn($item) => $setIdOf($item) ?? (!empty($item->lot_no) ? $setOfLot->get($item->lot_no) : null);
    }

    // Fitting / pattern of an order line (s) with its product (g): the line's own, or the product's when the line has none
    private const LINE_FITTING_SQL = 'COALESCE(NULLIF(s.master_product_fitting_id, 0), g.master_product_fitting_id)';
    private const LINE_PATTERN_SQL = 'COALESCE(NULLIF(s.master_design_pattern_id, 0), g.master_pattern_id)';

    /**
     * Product filters of the Stock Pending report (brand_id, fitting_id, pattern_id, series_id, design_number,
     * size_set, product_nature_id, fabric_type_id). Only the tasks matching every chosen filter are kept;
     * with none chosen the list is returned untouched.
     * Design no and size set are matched on the text shown in the row (the order line's). Size set is matched
     * by name, not id: several size sets share one name. Fitting and pattern are the order line's own, or the
     * product's when the line has none. Brand, series, product nature and fabric type exist only on the product.
     */
    private function withProductFilters(array $items, Request $request): array
    {
        $textFields = ['design_number', 'size_set'];
        $chosen = [];
        foreach (['brand_id', 'fitting_id', 'pattern_id', 'series_id', 'design_number', 'size_set', 'product_nature_id', 'fabric_type_id'] as $field) {
            $value = $request->get($field);
            if (is_scalar($value) && trim((string) $value) !== '') {
                $chosen[$field] = trim((string) $value);
            }
        }
        if (empty($chosen) || empty($items)) {
            return $items;
        }

        $setIdFor = $this->orderSetIdResolver($items);
        $setIds = collect($items)->map($setIdFor)->filter()->unique()->values();
        $sets = collect();
        foreach ($setIds->chunk(1000) as $idChunk) {
            $sets = $sets->union(\DB::table('order_products_sets as s')
                ->leftJoin('production_goods as g', 'g.id', '=', 's.production_goods_id')
                ->leftJoin('master_size_measurements as m', 'm.id', '=', 's.set_size')
                ->whereIn('s.id', $idChunk->all())
                ->get([
                    's.id',
                    's.design_number',
                    'm.name as size_set',
                    'g.brand_id',
                    'g.master_series_id as series_id',
                    'g.product_nature_id',
                    'g.fabric_type_id',
                    \DB::raw(self::LINE_FITTING_SQL . ' as fitting_id'),
                    \DB::raw(self::LINE_PATTERN_SQL . ' as pattern_id'),
                ])->keyBy('id'));
        }

        return array_values(array_filter($items, function ($item) use ($setIdFor, $sets, $chosen, $textFields) {
            $setId = $setIdFor($item);
            $set = $setId ? $sets->get($setId) : null;
            if (!$set) {
                return false; // no order line found for the task, so it cannot match a product filter
            }
            foreach ($chosen as $field => $value) {
                $actual = $set->{$field};
                if (in_array($field, $textFields, true)) {
                    if (strcasecmp(trim((string) $actual), $value) !== 0) return false;
                } elseif ($actual === null || (string) (int) $actual !== $value) {
                    return false;
                }
            }
            return true;
        }));
    }

    /**
     * Stock Pending "Assign Date" range (assign_from / assign_to, Y-m-d, either one may be empty): keeps the
     * tasks whose assign date (->assign_date, set where the rows are built) falls inside the range.
     * With no date chosen the list is returned untouched; a task without an assign date never matches a range.
     */
    private function withAssignDateFilter(array $items, Request $request): array
    {
        $day = function ($value) {
            $value = is_scalar($value) ? trim((string) $value) : '';
            if ($value === '') return null;
            try {
                return \Carbon\Carbon::parse($value)->format('Y-m-d');
            } catch (\Throwable $e) {
                return null; // not a date: ignored
            }
        };
        // rows kept in the 5-minute Stock Pending cache from before this column existed: use the row's own date
        foreach ($items as $item) {
            if (empty($item->assign_date) && ($own = ($item->production_datetime ?? null) ?: ($item->start_date ?? null))) {
                $item->assign_date = \Carbon\Carbon::parse($own);
            }
        }

        $from = $day($request->get('assign_from'));
        $to = $day($request->get('assign_to'));
        if (!$from && !$to) {
            return $items;
        }

        return array_values(array_filter($items, function ($item) use ($from, $to) {
            if (empty($item->assign_date)) {
                return false;
            }
            $assigned = \Carbon\Carbon::parse($item->assign_date)->format('Y-m-d');
            return (!$from || $assigned >= $from) && (!$to || $assigned <= $to);
        }));
    }

    /**
     * Choices of the Stock Pending product filters, each a [value => text] list sorted by text.
     * Only values that order lines really have are listed (the series master has 650+ names, about 60 are on
     * orders), so every choice can match rows; a switched-off master still on an order line is listed too.
     */
    public function stockPendingFilterOptions(): array
    {
        $lines = fn() => \DB::table('order_products_sets as s')->leftJoin('production_goods as g', 'g.id', '=', 's.production_goods_id');
        $named = function (string $idSql, string $table) use ($lines) {
            $ids = $lines()->selectRaw($idSql . ' as v')->distinct()->pluck('v')->filter()->all();
            return \DB::table($table)->whereIn('id', $ids)->orderBy('name')->pluck('name', 'id');
        };
        $texts = fn($values) => $values->map(fn($v) => trim((string) $v))->filter(fn($v) => $v !== '')
            ->unique(fn($v) => strtolower($v))->sort(fn($a, $b) => strnatcasecmp($a, $b))->mapWithKeys(fn($v) => [$v => $v]);

        return [
            'brand_id' => $named('g.brand_id', 'brands'),
            'fitting_id' => $named(self::LINE_FITTING_SQL, 'master_product_fittings'),
            'pattern_id' => $named(self::LINE_PATTERN_SQL, 'master_design_patterns'),
            'series_id' => $named('g.master_series_id', 'master_series'),
            'design_number' => $texts($lines()->distinct()->pluck('s.design_number')),
            'size_set' => $texts($lines()->join('master_size_measurements as m', 'm.id', '=', 's.set_size')->distinct()->pluck('m.name')),
            'product_nature_id' => $named('g.product_nature_id', 'product_natures'),
            'fabric_type_id' => $named('g.fabric_type_id', 'fabric_types'),
        ];
    }

    public function closeUnitAssignment($type, $id)
    {
        $record = $this->findAssignmentRecordForAdmin($type, $id);
        if ($record) {
            $record->is_closed_for_unit = 1;
            $record->complete_date = now();
            $record->save();
            return true;
        }
        return false;
    }

    public function reopenUnitAssignment($type, $id)
    {
        $record = $this->findAssignmentRecordForAdmin($type, $id);
        if ($record) {
            $record->is_closed_for_unit = 0;
            $record->save();
            return true;
        }
        return false;
    }

    protected function findAssignmentRecordForAdmin(string $type, int $id)
    {
        switch ($type) {
            case 'cutting':
                return OrderProductSet::find($id);
            case 'stage':
                return \App\Models\OrderStageTransaction::find($id);
            case 'printing':
                return \App\Models\OrderPrintingStageTransaction::find($id);
            case 'printing_to_stitching':
                return \App\Models\OrderPrintingToStichingTransaction::find($id);
            default:
                return null;
        }
    }

    public function designWipApiCustomers(Request $request)
    {
        $season = $request->get('product_season_id');
        $query = \App\Models\MasterCustomer::whereHas('orders', function($q) use ($season) {
            $q->whereHas('OrderProductSets');
            filterOrdersBySeason($q, $season);
        });

        if ($request->filled('search')) {
            $query->where('name', 'like', '%' . $request->search . '%');
        }

        $customers = $query->orderBy('name')->paginate(20, ['id', 'name']);
        
        return [
            'status' => true, 
            'data' => $customers->items(), 
            'has_more' => $customers->hasMorePages()
        ];
    }

    public function designWipApiOrders(Request $request)
    {
        $query = \App\Models\OrderMain::whereHas('OrderProductSets');
        filterOrdersBySeason($query, $request->get('product_season_id'));

        if ($request->filled('customer_id')) {
            $query->where('master_customer_id', $request->customer_id);
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function($q) use ($search) {
                $q->where('sku', 'like', '%' . $search . '%')
                  ->orWhere('po_number', 'like', '%' . $search . '%');
            });
        }

        $orders = $query->orderBy('id', 'desc')->paginate(20, ['id', 'sku', 'po_number']);
        
        return [
            'status' => true, 
            'data' => $orders->items(), 
            'has_more' => $orders->hasMorePages()
        ];
    }

    public function designWipApiDesigns(Request $request)
    {
        $query = \App\Models\OrderProductSet::with('product.series', 'size_measurement', 'colors', 'season');

        // season of the set, 'none' = without season
        if ($request->get('product_season_id') === 'none') {
            $query->whereNull('product_season_id');
        } elseif ($request->filled('product_season_id')) {
            $query->where('product_season_id', (int) $request->product_season_id);
        }

        if ($request->filled('order_id')) {
            $query->where('order_main_id', $request->order_id);
        } elseif ($request->filled('customer_id')) {
            $query->whereHas('orderMain', function($q) use ($request) {
                $q->where('master_customer_id', $request->customer_id);
            });
        }

        if ($request->filled('design_no')) {
            $search = $request->design_no;
            $query->where(function($q) use ($search) {
                $q->where('design_number', 'like', '%' . $search . '%')
                  ->orWhereHas('product', function($q2) use ($search) {
                      $q2->where('name_of_garment', 'like', '%' . $search . '%')
                         ->orWhereHas('series', function($q3) use ($search) {
                             $q3->where('name', 'like', '%' . $search . '%');
                         });
                  });
            });
        }

        $paginator = $query->paginate(20);

        $result = [];
        foreach ($paginator as $set) {
            $productName = '';
            if ($set->product) {
                $series = $set->product->series->name ?? '';
                $garment = $set->product->name_of_garment ?? '';
                $productName = trim($series . ' ' . $garment);
            }

            // Calculate lot count and total actual pieces for this set
            $lots1 = \App\Models\OrderLot::where('order_products_set_id', $set->id)->whereNotNull('lot_no')->pluck('lot_no')->toArray();
            $allLots = array_unique($lots1);
            $unassigned = $set->remain_total_quantity;
            
            $actualTotalQty = $unassigned;
            foreach ($allLots as $lot) {
                $assignings = \App\Models\FabricRollAssigning::where('lot_no', $lot)->pluck('id');
                $q = \App\Models\FabricRollAssigningsDetail::whereIn('production_fabric_roll_assigning_id', $assignings)->sum('quantity');
                if ($q == 0) {
                    $q = \App\Models\OrderCuttingStage::where('lot_no', $lot)->sum('quantity');
                }
                $actualTotalQty += $q;
            }

            if ($unassigned > 0 || empty($allLots)) {
                $allLots[] = 'UNASSIGNED_' . $set->id;
            }
            $allLots = array_unique($allLots);
            $lotCount = count($allLots);

            $sizes = $set->size_set_name !== 'N/A' ? $set->size_set_name : '-';
            $colors = $set->color_name !== 'N/A' ? $set->color_name : '-';

            $result[] = [
                'set_id' => $set->id,
                'design_no' => $set->design_number,
                'product_name' => $productName,
                'lot_count' => $lotCount,
                'total_qty' => $actualTotalQty,
                'sizes' => $sizes,
                'colors' => $colors,
                'season' => $set->season->name ?? null,
            ];
        }

        return [
            'status' => true, 
            'data' => $result,
            'has_more' => $paginator->hasMorePages()
        ];
    }

    public function designWipApiLots(Request $request)
    {
        $setId = $request->set_id;
        $search = $request->filled('search') ? strtolower($request->search) : null;
        
        $allLots = [];
        $unassigned = 0;

        if ($setId) {
            $set = \App\Models\OrderProductSet::find($setId);
            if ($set) {
                // Lots from OrderLot for this specific set
                $lots1 = \App\Models\OrderLot::where('order_products_set_id', $setId)->whereNotNull('lot_no')->pluck('lot_no')->toArray();
                $allLots = array_unique($lots1);

                $unassigned = $set->remain_total_quantity;
                if ($unassigned > 0 || empty($allLots)) {
                    $allLots[] = 'UNASSIGNED_' . $setId;
                }
                
                if ($search) {
                    $allLots = array_filter($allLots, function($lot) use ($search) {
                        return str_contains(strtolower($lot), $search);
                    });
                }
            }
        } else {
            // Global lot search
            $lotQuery = \App\Models\OrderLot::whereNotNull('lot_no')
                                            ->where('lot_no', 'like', '%' . $request->search . '%');
            filterLotsBySeason($lotQuery, $request->get('product_season_id'));
            if ($request->filled('order_id')) {
                $lotQuery->where('order_main_id', $request->order_id);
            } elseif ($request->filled('customer_id')) {
                $lotQuery->whereHas('orderMain', function($q) use ($request) {
                    $q->where('master_customer_id', $request->customer_id);
                });
            }
            $allLots = $lotQuery->pluck('lot_no')->toArray();
        }

        $allLots = array_values(array_unique($allLots));
        
        $perPage = 20;
        $page = $request->input('page', 1);
        $total = count($allLots);
        $offset = ($page - 1) * $perPage;
        
        $pagedLots = array_slice($allLots, $offset, $perPage);
        $hasMore = ($offset + $perPage) < $total;
        
        $result = [];
        foreach ($pagedLots as $lot) {
            $qty = 0;
            if (str_starts_with($lot, 'UNASSIGNED_')) {
                $qty = $unassigned;
            } else {
                $assignings = \App\Models\FabricRollAssigning::where('lot_no', $lot)->pluck('id');
                $qty = \App\Models\FabricRollAssigningsDetail::whereIn('production_fabric_roll_assigning_id', $assignings)->sum('quantity');
                if ($qty == 0) {
                    $qty = \App\Models\OrderCuttingStage::where('lot_no', $lot)->sum('quantity');
                }
            }

            $cuttingMaster = '-';
            $assignDate = '-';
            if (!str_starts_with($lot, 'UNASSIGNED_')) {
                $fabricRollAssigning = \App\Models\FabricRollAssigning::with('productionSlipDigitization.getUnitMaster')->where('lot_no', $lot)->first();
                if ($fabricRollAssigning && $fabricRollAssigning->productionSlipDigitization && $fabricRollAssigning->productionSlipDigitization->getUnitMaster) {
                    $cuttingMaster = $fabricRollAssigning->productionSlipDigitization->getUnitMaster->name;
                    $assignDate = \Carbon\Carbon::parse($fabricRollAssigning->productionSlipDigitization->created_at)->format('d M y');
                } else {
                    $cuttingDetails = getLotDetails($lot, 3);
                    if ($cuttingDetails && !empty($cuttingDetails['unit_name'])) {
                        $cuttingMaster = $cuttingDetails['unit_name'];
                        if (!empty($cuttingDetails['start_date'])) {
                            $assignDate = \Carbon\Carbon::parse($cuttingDetails['start_date'])->format('d M y');
                        } elseif (!empty($cuttingDetails['time_allocation'])) {
                            $assignDate = \Carbon\Carbon::parse($cuttingDetails['time_allocation'])->format('d M y');
                        }
                    }
                }
            }

            $result[] = [
                'lot_no' => $lot,
                'qty' => $qty,
                'cutting_master' => $cuttingMaster,
                'assign_date' => $assignDate
            ];
        }

        return [
            'status' => true, 
            'data' => $result,
            'has_more' => $hasMore
        ];
    }

    public function designWipApiLotDetails(Request $request)
    {
        $lotNo = $request->lot_no;
        $designNo = $request->design_no;
        
        if (!$lotNo) return ['status' => false, 'message' => 'Lot No required'];

        $reportData = [];

        // 1. Pending Cutting
        if ($lotNo === $designNo) {
            $sets = \App\Models\OrderProductSet::with('stage_master_unit')->where('design_number', $designNo)->get();
            $unassigned = $sets->sum('remain_total_quantity');
            if ($unassigned > 0) {
                $groupedCutting = $sets->where('remain_total_quantity', '>', 0)->groupBy('stage_master_unit_id');
                foreach ($groupedCutting as $unitId => $unitSets) {
                    $qty = $unitSets->sum('remain_total_quantity');
                    $unitName = $unitSets->first()->stage_master_unit->name ?? 'Unknown Unit';
                    $reportData[] = [
                        'stage' => 'Pending Cutting Assignment',
                        'location' => $unitName,
                        'quantity' => $qty,
                        'color_class' => 'primary'
                    ];
                }
            }
        }

        // 2. Cutting Tasks
        $cuttingTasks = \App\Models\OrderCuttingStage::with(['cutting_master'])->where('lot_no', $lotNo)->where('remaining_quantity', '>', 0)->get();
        foreach ($cuttingTasks as $ct) {
            $reportData[] = [
                'stage' => 'Cutting',
                'location' => $ct->cutting_master->name ?? 'Unknown Unit',
                'quantity' => $ct->remaining_quantity,
                'color_class' => 'warning'
            ];
        }

        // 3. Stage Transactions
        $stageTransactions = \App\Models\OrderStageTransaction::with(['to_stage', 'getToUnitMaster'])
            ->where('lot_no', $lotNo)->where('remaining_quantity', '>', 0)->get();
        
        foreach ($stageTransactions as $st) {
            $stageName = $st->to_stage->name ?? 'Unknown Stage';
            $unitName = $st->getToUnitMaster->name ?? 'Unknown Unit';
            $reportData[] = [
                'stage' => $stageName,
                'location' => $unitName,
                'quantity' => $st->remaining_quantity,
                'color_class' => 'info'
            ];
        }

        // 4. Printing Transactions
        $printingTx = \App\Models\OrderPrintingStageTransaction::with(['to_stage', 'getToUnitMaster'])
            ->where('lot_no', $lotNo)->where('remaining_quantity', '>', 0)->get();
        foreach ($printingTx as $pt) {
            $stageName = $pt->to_stage->name ?? 'Unknown Stage';
            $unitName = $pt->getToUnitMaster->name ?? 'Unknown Unit';
            $reportData[] = [
                'stage' => $stageName,
                'location' => $unitName,
                'quantity' => $pt->remaining_quantity,
                'color_class' => 'secondary'
            ];
        }

        // 5. Print -> Stitch Transactions
        $psTx = \App\Models\OrderPrintingToStichingTransaction::with(['to_stage', 'getToUnitMaster'])
            ->where('lot_no', $lotNo)->where('remaining_quantity', '>', 0)->get();
        foreach ($psTx as $pst) {
            $stageName = $pst->to_stage->name ?? 'Unknown Stage';
            $unitName = $pst->getToUnitMaster->name ?? 'Unknown Unit';
            $reportData[] = [
                'stage' => $stageName,
                'location' => $unitName,
                'quantity' => $pst->remaining_quantity,
                'color_class' => 'dark'
            ];
        }
        
        // 6. Godam / Inventory
        $godamTx = \App\Models\OrderGodamStageTransaction::where('lot_no', $lotNo)->where('remaining_quantity', '>', 0)->get();
        foreach ($godamTx as $gt) {
            $reportData[] = [
                'stage' => 'Inventory',
                'location' => 'Main Warehouse',
                'quantity' => $gt->remaining_quantity,
                'color_class' => 'success'
            ];
        }

        // If filtering by stage in UI, we can do it in Javascript.

        return ['status' => true, 'data' => $reportData];
    }

    public function designWip(Request $request)

    {
        $designNo = $request->get('design_no');
        $colorId = $request->get('color_id');
        $patternId = $request->get('pattern_id');
        $fittingId = $request->get('fitting_id');

        $query = \App\Models\OrderProductSet::with(['colors', 'master_design_pattern', 'master_product_fitting', 'stage_master_unit']);

        if ($designNo) {
            $query->where('design_number', 'like', '%' . $designNo . '%');
        }
        if ($colorId) {
            $query->where('color_id', $colorId);
        }
        if ($patternId) {
            $query->where('master_design_pattern_id', $patternId);
        }
        if ($fittingId) {
            $query->where('master_product_fitting_id', $fittingId);
        }

        $perPage = 10;
        $page = \Illuminate\Pagination\Paginator::resolveCurrentPage() ?: 1;

        // Fetch just the distinct design numbers to paginate them, rather than fetching all product sets
        $baseQuery = clone $query;
        $filteredDesignNumbers = $baseQuery->select('design_number')->distinct()->pluck('design_number');

        $total = $filteredDesignNumbers->count();
        $paginatedDesignNumbers = $filteredDesignNumbers->slice(($page - 1) * $perPage, $perPage)->values();

        $setsQuery = clone $query;
        $sets = $setsQuery->whereIn('design_number', $paginatedDesignNumbers)->get()->groupBy('design_number');

        $reportData = [];

        foreach ($paginatedDesignNumbers as $designNumber) {
            if (!$sets->has($designNumber))
                continue;
            $designSets = $sets->get($designNumber);

            $firstSet = $designSets->first();
            $itemBase = [
                'design_no' => $designNumber,
                'color' => $firstSet->colors->name ?? '-',
                'pattern' => $firstSet->master_design_pattern->name ?? '-',
                'fitting' => $firstSet->master_product_fitting->name ?? '-',
            ];

            // 1. Cutting Tasks
            $cuttingPending = $designSets->sum('remain_total_quantity');
            if ($cuttingPending > 0) {
                // Group by unit person
                $groupedCutting = $designSets->where('remain_total_quantity', '>', 0)->groupBy('stage_master_unit_id');
                foreach ($groupedCutting as $unitId => $unitSets) {
                    $qty = $unitSets->sum('remain_total_quantity');
                    $unitName = $unitSets->first()->stage_master_unit->name ?? 'Unknown Unit';
                    $itemStage = 'Cutting';
                    if ($request->filled('stage') && $request->stage !== $itemStage) {
                        continue;
                    }

                    $reportData[] = array_merge($itemBase, [
                        'stage' => $itemStage,
                        'location' => $unitName,
                        'quantity' => $qty
                    ]);
                }
            }

            // 2. Other Stages
            $stageTransactions = \App\Models\OrderStageTransaction::with(['to_stage', 'getToUnitMaster'])
                ->where('lot_no', $designNumber)
                ->where('remaining_quantity', '>', 0)
                ->get();
            $printingTransactions = \App\Models\OrderPrintingStageTransaction::with(['to_stage', 'getToUnitMaster'])
                ->where('lot_no', $designNumber)
                ->where('remaining_quantity', '>', 0)
                ->get();
            $printToStitchTransactions = \App\Models\OrderPrintingToStichingTransaction::with(['to_stage', 'getToUnitMaster'])
                ->where('lot_no', $designNumber)
                ->where('remaining_quantity', '>', 0)
                ->get();

            $allTransactions = $stageTransactions->concat($printingTransactions)->concat($printToStitchTransactions);

            // Group by Stage AND Unit Person
            $groupedTransactions = $allTransactions->groupBy(function ($item) {
                return $item->to_stage_id . '_' . $item->sub_stage_id_to;
            });

            foreach ($groupedTransactions as $groupKey => $transGroup) {
                $firstTrans = $transGroup->first();
                $qty = $transGroup->sum('remaining_quantity');
                $stageName = $firstTrans->to_stage->name ?? 'Unknown Stage';
                $unitName = $firstTrans->getToUnitMaster->name ?? 'Unknown Unit';

                $itemStage = $stageName;
                if ($request->filled('stage') && $request->stage !== $itemStage) {
                    continue;
                }

                $reportData[] = array_merge($itemBase, [
                    'stage' => $itemStage,
                    'location' => $unitName,
                    'quantity' => $qty
                ]);
            }

            // 3. Domestic Inventory
            $inventoryQty = \App\Models\DomesticInventory::whereHas('product', function ($q) use ($designNumber) {
                $q->where('design_number', $designNumber);
            })->sum('quantity');

            if ($inventoryQty > 0) {
                $itemStage = 'Inventory';
                if ($request->filled('stage') && $request->stage !== $itemStage) {
                    continue;
                }

                $reportData[] = array_merge($itemBase, [
                    'stage' => $itemStage,
                    'location' => 'Main Warehouse',
                    'quantity' => $inventoryQty
                ]);
            }
        }

        $paginator = new \Illuminate\Pagination\LengthAwarePaginator(
            collect($reportData),
            $total,
            $perPage,
            $page,
            ['path' => \Illuminate\Pagination\Paginator::resolveCurrentPath()]
        );
        $paginator->appends($request->all());

        $colors = \App\Models\MasterColor::where('status', 1)->get();
        $patterns = \App\Models\MasterDesignPattern::where('status', 1)->get();
        $fittings = \App\Models\MasterProductFitting::where('status', 1)->get();

        // Dynamically get available stages for filter
        $stages = collect(['Cutting', 'Inventory']);
        $masterStages = \App\Models\MasterProductStage::where('status', 1)->pluck('name');
        $stages = $stages->concat($masterStages)->unique()->sort()->values();

        return [
            'reportData' => $paginator,
            'colors' => $colors,
            'patterns' => $patterns,
            'fittings' => $fittings,
            'stages' => $stages,
            'filters' => $request->all(),
        ];
    }

    public function outflowsReport(\Illuminate\Http\Request $request)
    {
        $query = \App\Models\ProductionOutflowInventory::with([
            'product', 'color', 'size', 'responsibleUnit', 'slip'
        ])
        ->where('type', '!=', 'packing_divert')
        ->where('status', 'active')
        ->orderBy('created_at', 'desc');

        if ($request->filled('type')) {
            $query->where('type', $request->type);
        }
        if ($request->filled('lot_no')) {
            $query->where('lot_no', 'LIKE', '%' . $request->lot_no . '%');
        }
        if ($request->filled('slip_id')) {
            $query->where('slip_id', $request->slip_id);
        }
        if ($request->filled('unit_id')) {
            $query->where('responsible_unit_id', $request->unit_id);
        }
        if ($request->filled('design_no')) {
            $query->whereHas('product', function($q) use ($request) {
                $q->where('design_number', 'LIKE', '%' . $request->design_no . '%');
            });
        }
        if ($request->filled('start_date')) {
            $query->whereDate('created_at', '>=', $request->start_date);
        }
        if ($request->filled('end_date')) {
            $query->whereDate('created_at', '<=', $request->end_date);
        }

        $totalQuantity = $query->sum('quantity');

        if ($request->get('is_pagination', true)) {
            $outflows = $query->paginate(25);
            $outflows->appends($request->all());
        } else {
            $outflows = $query->get();
        }

        $units = \App\Models\StageMasterUnit::whereNotNull('name')
            ->where('name', '!=', '')
            ->orderBy('name')
            ->get(['id', 'name']);
        
        $designs = \App\Models\ProductionGoods::where('status', 1)
            ->whereNotNull('design_number')
            ->orderBy('design_number')
            ->pluck('design_number')
            ->unique()
            ->values();
        $masters = \App\Models\AdjustmentMaster::where('status', 1)->get();

        return [
            'outflows' => $outflows,
            'totalQuantity' => $totalQuantity,
            'units' => $units,
            'designs' => $designs,
            'filters' => $request->all(),
            'masters' => $masters
        ];
    }

    public function outflowsDisposeHistoryReport(\Illuminate\Http\Request $request)
    {
        $query = \App\Models\ProductionOutflowInventory::with([
            'product', 'color', 'size', 'responsibleUnit', 'slip', 'disposeHistory.creator'
        ])
        ->where('type', '!=', 'packing_divert')
        ->where('status', 'disposed')
        ->orderBy('updated_at', 'desc');

        if ($request->filled('type')) {
            $query->where('type', $request->type);
        }
        if ($request->filled('lot_no')) {
            $query->where('lot_no', 'LIKE', '%' . $request->lot_no . '%');
        }
        if ($request->filled('slip_id')) {
            $query->where('slip_id', $request->slip_id);
        }
        if ($request->filled('unit_id')) {
            $query->where('responsible_unit_id', $request->unit_id);
        }
        if ($request->filled('design_no')) {
            $query->whereHas('product', function($q) use ($request) {
                $q->where('design_number', 'LIKE', '%' . $request->design_no . '%');
            });
        }
        if ($request->filled('start_date')) {
            $query->whereDate('updated_at', '>=', $request->start_date);
        }
        if ($request->filled('end_date')) {
            $query->whereDate('updated_at', '<=', $request->end_date);
        }

        $totalQuantity = $query->sum('quantity');

        if ($request->get('is_pagination', true)) {
            $outflows = $query->paginate(25);
            $outflows->appends($request->all());
        } else {
            $outflows = $query->get();
        }

        $units = \App\Models\StageMasterUnit::whereNotNull('name')
            ->where('name', '!=', '')
            ->orderBy('name')
            ->get(['id', 'name']);
        
        $designs = \App\Models\ProductionGoods::where('status', 1)
            ->whereNotNull('design_number')
            ->orderBy('design_number')
            ->distinct()
            ->pluck('design_number');

        return [
            'outflows' => $outflows,
            'totalQuantity' => $totalQuantity,
            'units' => $units,
            'designs' => $designs,
            'filters' => $request->all()
        ];
    }
}
