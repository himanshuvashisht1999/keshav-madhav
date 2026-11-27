<?php

namespace App\Services\Admin\Report;

use App\Models\ProductionSlipDigitization;
use App\Models\MasterProductStage;
use App\Models\StageMasterUnit;
use App\Models\OrderLot;
use App\Models\FabricRollAssigning;
use App\Models\OrderStageTransaction;
use App\Models\OrderPrintingStageTransaction;
use App\Models\OrderPrintingToStichingTransaction;
use App\Models\OrderGodamStageTransaction;
use App\Models\PackingMain;
use App\Models\GeneralSettings;
use Illuminate\Http\Request;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Alignment;

class SlipReportService
{
    /** OrderLot rows by normalised lot no, loaded in bulk (design / customer fallback) */
    protected $lotCache = [];

    /**
     * Get paginated slip-wise report with metrics and filters
     */
    public function getSlipWiseReport(Request $request)
    {
        $query = $this->slipQuery($request);

        // KPI boxes: only quantities and lot numbers are needed, so load just those relations
        $allMatchingSlips = (clone $query)->setEagerLoads([])->with([
            'orderLots',
            'fabricRollAssignings.fabricRollAssigningsDetail',
            'fabricRollAssignings.orderProductSet',
            'orderPrintingStageTransaction.orderProduct.orderProductSet',
            'orderStageTransaction.orderProduct.orderProductSet',
            'orderPrintingToStichingTransaction.orderProduct.orderProductSet',
            'orderGodamStageTransaction.orderProduct.orderProductSet',
            'packingMain.cartons.items.detail.orderProductSet',
            'parts',
            'orderProductSet'
        ])->get();

        $totalSlips = $allMatchingSlips->count();
        $digitizedSlips = $allMatchingSlips->where('status', 1)->count();
        $pendingSlips = $allMatchingSlips->where('status', 0)->count();
        $skippedSlips = $allMatchingSlips->where('status', 2)->count();

        $designFilter = $request->filled('design_no') ? trim($request->design_no) : null;
        $lotFilter = $request->filled('lot_no') ? trim($request->lot_no) : null;

        $lotToDesignMap = [];
        if ($designFilter) {
            $allLotNos = [];
            foreach ($allMatchingSlips as $s) {
                if ($s->lot_no) $allLotNos[$s->lot_no] = true;
                foreach ($s->orderLots ?? [] as $ol) { if ($ol->lot_no) $allLotNos[$ol->lot_no] = true; }
                foreach ($s->fabricRollAssignings ?? [] as $r) { if ($r->lot_no) $allLotNos[$r->lot_no] = true; }
                foreach (['orderPrintingStageTransaction', 'orderStageTransaction', 'orderPrintingToStichingTransaction', 'orderGodamStageTransaction'] as $rel) {
                    foreach ($s->{$rel} ?? [] as $tx) { if ($tx->lot_no) $allLotNos[$tx->lot_no] = true; }
                }
                if ($s->packingMain) {
                    foreach ($s->packingMain->cartons ?? [] as $c) {
                        foreach ($c->items ?? [] as $it) { if (!empty($it->lot_no)) $allLotNos[$it->lot_no] = true; }
                    }
                }
                foreach ($s->parts ?? [] as $p) { if ($p->lot_no) $allLotNos[$p->lot_no] = true; }
            }
            if (!empty($allLotNos)) {
                foreach (array_chunk(array_keys($allLotNos), 1000) as $chunk) {
                    $mapped = OrderLot::whereIn('lot_no', $chunk)
                        ->with('orderProductSet:id,design_number')
                        ->get();
                    foreach ($mapped as $ol) {
                        if ($ol->orderProductSet && $ol->orderProductSet->design_number) {
                            $lotToDesignMap[$ol->lot_no] = (string) $ol->orderProductSet->design_number;
                        }
                    }
                }
            }
        }

        $allUniqueLots = collect();
        $totalProcessedPieces = 0;

        foreach ($allMatchingSlips as $s) {
            $sData = $this->aggregateSlipTotals($s, $designFilter, $lotFilter, $lotToDesignMap);
            $totalProcessedPieces += $sData['total_quantity'];
            $allUniqueLots = $allUniqueLots->merge($sData['lots']);
        }

        $kpis = [
            'total_slips' => $totalSlips,
            'digitized_slips' => $digitizedSlips,
            'pending_slips' => $pendingSlips,
            'skipped_slips' => $skippedSlips,
            'total_pieces' => $totalProcessedPieces,
            'total_unique_lots' => $allUniqueLots->map(fn($l) => (string) $l)->unique(null, true)->filter()->count(),
            'filter_design_no' => $designFilter,
            'filter_lot_no' => $lotFilter,
        ];

        // Paginate results
        $perPage = $request->get('per_page', 20);
        $slips = $query->paginate($perPage)->withQueryString();

        // Attach computed summaries to each paginated slip
        $this->prefetchLots($slips->getCollection());
        $slips->getCollection()->transform(function ($slip) {
            $slip->computed_data = $this->aggregateSlipEntriesSummary($slip);
            $slip->production_dates = $this->slipProductionDates($slip); // null = no entry yet
            $slip->date_text = $this->slipDateText($slip);
            return $slip;
        });

        $stages = MasterProductStage::where('status', 1)->get();
        $units = StageMasterUnit::with('masterStage')->where('status', 1)->orderBy('name')->get();

        // Get distinct design numbers for dropdown filter
        $designs = \App\Models\OrderProductSet::whereNotNull('design_number')
            ->where('design_number', '!=', '')
            ->pluck('design_number')
            ->merge(
                \App\Models\ProductionGoods::whereNotNull('design_number')
                    ->where('design_number', '!=', '')
                    ->pluck('design_number')
            )
            ->merge(
                \App\Models\ProductionSlipDigitizationParts::whereNotNull('design_number')
                    ->where('design_number', '!=', '')
                    ->pluck('design_number')
            )
            ->unique()
            ->filter()
            ->sort()
            ->values();

        return compact('slips', 'kpis', 'stages', 'units', 'designs');
    }

    /**
     * A slip's entries (lots cut, moves, packing) and the column holding the "Production Date & Time" the admin
     * chose while digitising each of them. The date filter and the Date column use these, not the upload time.
     */
    protected const ENTRY_DATE_COLUMNS = [
        'orderLots' => 'production_datetime',
        'orderStageTransaction' => 'production_datetime',
        'orderPrintingStageTransaction' => 'production_datetime',
        'orderPrintingToStichingTransaction' => 'production_datetime',
        'orderGodamStageTransaction' => 'production_datetime',
        'packingMain' => 'packing_date',
    ];

    /**
     * First and last production date chosen while digitising the slip's entries, as [Carbon, Carbon] (the same
     * day for most slips), or null when the slip has no entry. Reads the relations slipQuery() already loads.
     */
    public function slipProductionDates(ProductionSlipDigitization $slip): ?array
    {
        $dates = [];
        foreach (self::ENTRY_DATE_COLUMNS as $relation => $column) {
            $rows = $slip->{$relation};
            $rows = $rows instanceof \Illuminate\Support\Collection ? $rows->all() : ($rows ? [$rows] : []);
            foreach ($rows as $row) {
                if (!empty($row->{$column})) {
                    $dates[] = \Carbon\Carbon::parse($row->{$column});
                }
            }
        }
        if (empty($dates)) {
            return null;
        }
        usort($dates, fn($a, $b) => $a->timestamp <=> $b->timestamp);
        return [$dates[0], $dates[count($dates) - 1]];
    }

    /**
     * Text of the Date column: the chosen production day ("first to last" when the entries were dated on
     * different days), or the upload day for a slip without entries.
     */
    public function slipDateText(ProductionSlipDigitization $slip, string $format = 'd M Y'): string
    {
        $dates = $this->slipProductionDates($slip);
        if (!$dates) {
            return $slip->created_at->format($format);
        }
        return $dates[0]->isSameDay($dates[1]) ? $dates[0]->format($format) : $dates[0]->format($format) . ' to ' . $dates[1]->format($format);
    }

    /**
     * Slips matching the report filters (with everything the report rows display)
     */
    protected function slipQuery(Request $request)
    {
        $query = ProductionSlipDigitization::with([
            'fromStage',
            'toStage',
            'getUnitMaster',
            'orderProductSet',
            'orderLots.orderProductSet.orderMain.customer',
            'orderStageTransaction.to_stage',
            'orderStageTransaction.getToUnitMaster',
            'orderStageTransaction.orderProduct.orderProductSet.orderMain.customer',
            'orderPrintingStageTransaction.to_stage',
            'orderPrintingStageTransaction.getToUnitMaster',
            'orderPrintingStageTransaction.orderProduct.orderProductSet.orderMain.customer',
            'orderPrintingToStichingTransaction.to_stage',
            'orderPrintingToStichingTransaction.getToUnitMaster',
            'orderPrintingToStichingTransaction.orderProduct.orderProductSet.orderMain.customer',
            'orderGodamStageTransaction.to_stage',
            'orderGodamStageTransaction.getToUnitMaster',
            'orderGodamStageTransaction.orderProduct.orderProductSet.orderMain.customer',
            'packingMain.cartons.items.detail.orderProductSet',
            'fabricRollAssignings.fabricRollAssigningsDetail',
            'fabricRollAssignings.orderProductSet',
            'parts'
        ])
        ->where('status', '!=', 3)
        ->orderBy('id', 'desc');

        // Filter: Date Range / Single Date - on the "Production Date & Time" chosen while digitising:
        // a slip matches when any of its entries is dated in the range. A slip that has no entry
        // (pending, or its entries were removed) has no chosen date, so its upload date is used.
        [$from, $to] = [null, null];
        if ($request->filled('start_date') && $request->filled('end_date')) {
            [$from, $to] = [$request->start_date . ' 00:00:00', $request->end_date . ' 23:59:59'];
        } elseif ($request->filled('date')) {
            [$from, $to] = [$request->date . ' 00:00:00', $request->date . ' 23:59:59'];
        } elseif ($request->filled('start_date')) {
            $from = $request->start_date . ' 00:00:00';
        } elseif ($request->filled('end_date')) {
            $to = $request->end_date . ' 23:59:59';
        }
        if ($from || $to) {
            $inRange = function ($q, $column) use ($from, $to) {
                if ($from) $q->where($column, '>=', $from);
                if ($to) $q->where($column, '<=', $to);
            };
            $query->where(function ($q) use ($inRange) {
                foreach (self::ENTRY_DATE_COLUMNS as $relation => $column) {
                    $q->orWhereHas($relation, fn($entry) => $inRange($entry, $column));
                }
                $q->orWhere(function ($noEntry) use ($inRange) {
                    foreach (array_keys(self::ENTRY_DATE_COLUMNS) as $relation) {
                        $noEntry->whereDoesntHave($relation);
                    }
                    $inRange($noEntry, 'created_at');
                });
            });
        }

        // Filter: From Stage
        if ($request->filled('from_stage_id')) {
            $query->where('from_stage_id', $request->from_stage_id);
        }

        // Filter: From Unit
        if ($request->filled('from_unit_id') || $request->filled('stage_master_unit_id')) {
            $from_unit_id = $request->get('from_unit_id', $request->get('stage_master_unit_id'));
            $query->where(function($q) use ($from_unit_id) {
                $q->where('stage_master_unit_id', $from_unit_id)
                  ->orWhereHas('orderPrintingStageTransaction', fn($pq) => $pq->where('sub_stage_id', $from_unit_id))
                  ->orWhereHas('orderStageTransaction', fn($sq) => $sq->where('sub_stage_id', $from_unit_id))
                  ->orWhereHas('orderPrintingToStichingTransaction', fn($tq) => $tq->where('sub_stage_id', $from_unit_id))
                  ->orWhereHas('orderGodamStageTransaction', fn($gq) => $gq->where('sub_stage_id', $from_unit_id))
                  ->orWhereHas('fabricRollAssignings', fn($fq) => $fq->where('stage_master_unit_id', $from_unit_id));
            });
        }

        // Filter: To Unit
        if ($request->filled('to_unit_id')) {
            $to_unit_id = $request->to_unit_id;
            $query->where(function($q) use ($to_unit_id) {
                $q->whereHas('orderPrintingStageTransaction', fn($pq) => $pq->where('sub_stage_id_to', $to_unit_id))
                  ->orWhereHas('orderStageTransaction', fn($sq) => $sq->where('sub_stage_id_to', $to_unit_id))
                  ->orWhereHas('orderPrintingToStichingTransaction', fn($tq) => $tq->where('sub_stage_id_to', $to_unit_id))
                  ->orWhereHas('orderGodamStageTransaction', fn($gq) => $gq->where('sub_stage_id_to', $to_unit_id));
            });
        }

        // Filter: Status
        if ($request->has('status') && $request->status !== '' && $request->status !== 'all') {
            $query->where('status', $request->status);
        }

        // Filter: Bill Number / Slip Number
        if ($request->filled('bill_number')) {
            $query->where(function($q) use ($request) {
                $q->where('bill_number', 'like', '%' . $request->bill_number . '%')
                  ->orWhere('id', $request->bill_number);
            });
        }

        // Filter: Lot Number
        if ($request->filled('lot_no')) {
            $lot_no = $request->lot_no;
            $query->where(function ($q) use ($lot_no) {
                $q->where('lot_no', 'like', '%' . $lot_no . '%')
                    ->orWhereHas('orderLots', function ($sq) use ($lot_no) {
                        $sq->where('lot_no', 'like', '%' . $lot_no . '%');
                    })
                    ->orWhereHas('orderPrintingStageTransaction', function ($pq) use ($lot_no) {
                        $pq->where('lot_no', 'like', '%' . $lot_no . '%');
                    })
                    ->orWhereHas('orderStageTransaction', function ($tq) use ($lot_no) {
                        $tq->where('lot_no', 'like', '%' . $lot_no . '%');
                    })
                    ->orWhereHas('orderPrintingToStichingTransaction', function ($stq) use ($lot_no) {
                        $stq->where('lot_no', 'like', '%' . $lot_no . '%');
                    })
                    ->orWhereHas('orderGodamStageTransaction', function ($gtq) use ($lot_no) {
                        $gtq->where('lot_no', 'like', '%' . $lot_no . '%');
                    })
                    ->orWhereHas('fabricRollAssignings', function ($frq) use ($lot_no) {
                        $frq->where('lot_no', 'like', '%' . $lot_no . '%');
                    })
                    ->orWhereHas('parts', function ($prtq) use ($lot_no) {
                        $prtq->where('lot_no', 'like', '%' . $lot_no . '%');
                    });
            });
        }

        // Filter: Design Number
        if ($request->filled('design_no')) {
            $design_no = trim($request->design_no);
            $query->where(function ($q) use ($design_no) {
                $q->whereHas('orderProductSet', function ($opsq) use ($design_no) {
                    $opsq->where('design_number', 'like', '%' . $design_no . '%');
                })
                ->orWhereHas('orderLots.orderProductSet', function ($lq) use ($design_no) {
                    $lq->where('design_number', 'like', '%' . $design_no . '%');
                })
                ->orWhereHas('orderStageTransaction', function ($stq) use ($design_no) {
                    $stq->whereHas('orderProduct.orderProductSet', function ($opsq) use ($design_no) {
                        $opsq->where('design_number', 'like', '%' . $design_no . '%');
                    })->orWhereIn('lot_no', function ($lsq) use ($design_no) {
                        $lsq->select('lot_no')->from('order_lots')
                            ->join('order_products_sets', 'order_products_sets.id', '=', 'order_lots.order_products_set_id')
                            ->where('order_products_sets.design_number', 'like', '%' . $design_no . '%');
                    });
                })
                ->orWhereHas('orderPrintingStageTransaction', function ($pq) use ($design_no) {
                    $pq->whereHas('orderProduct.orderProductSet', function ($opsq) use ($design_no) {
                        $opsq->where('design_number', 'like', '%' . $design_no . '%');
                    })->orWhereIn('lot_no', function ($lsq) use ($design_no) {
                        $lsq->select('lot_no')->from('order_lots')
                            ->join('order_products_sets', 'order_products_sets.id', '=', 'order_lots.order_products_set_id')
                            ->where('order_products_sets.design_number', 'like', '%' . $design_no . '%');
                    });
                })
                ->orWhereHas('orderPrintingToStichingTransaction', function ($ptq) use ($design_no) {
                    $ptq->whereHas('orderProduct.orderProductSet', function ($opsq) use ($design_no) {
                        $opsq->where('design_number', 'like', '%' . $design_no . '%');
                    })->orWhereIn('lot_no', function ($lsq) use ($design_no) {
                        $lsq->select('lot_no')->from('order_lots')
                            ->join('order_products_sets', 'order_products_sets.id', '=', 'order_lots.order_products_set_id')
                            ->where('order_products_sets.design_number', 'like', '%' . $design_no . '%');
                    });
                })
                ->orWhereHas('orderGodamStageTransaction', function ($gq) use ($design_no) {
                    $gq->whereHas('orderProduct.orderProductSet', function ($opsq) use ($design_no) {
                        $opsq->where('design_number', 'like', '%' . $design_no . '%');
                    })->orWhereIn('lot_no', function ($lsq) use ($design_no) {
                        $lsq->select('lot_no')->from('order_lots')
                            ->join('order_products_sets', 'order_products_sets.id', '=', 'order_lots.order_products_set_id')
                            ->where('order_products_sets.design_number', 'like', '%' . $design_no . '%');
                    });
                })
                ->orWhereHas('fabricRollAssignings.orderProductSet', function ($fq) use ($design_no) {
                    $fq->where('design_number', 'like', '%' . $design_no . '%');
                })
                ->orWhereHas('parts', function ($prtq) use ($design_no) {
                    $prtq->where('design_number', 'like', '%' . $design_no . '%');
                })
                ->orWhereHas('packingMain.cartons.items.detail.orderProductSet', function ($pkq) use ($design_no) {
                    $pkq->where('design_number', 'like', '%' . $design_no . '%');
                });
            });
        }

        // Filter: To Stage
        if ($request->filled('to_stage_id')) {
            $to_stage_id = $request->to_stage_id;
            $query->where(function ($q) use ($to_stage_id) {
                $q->where('to_stage_id', $to_stage_id)
                    ->orWhereHas('orderStageTransaction', function ($sq) use ($to_stage_id) {
                        $sq->where('to_stage_id', $to_stage_id);
                    })
                    ->orWhereHas('orderPrintingStageTransaction', function ($pq) use ($to_stage_id) {
                        $pq->where('to_stage_id', $to_stage_id);
                    })
                    ->orWhereHas('orderPrintingToStichingTransaction', function ($tq) use ($to_stage_id) {
                        $tq->where('to_stage_id', $to_stage_id);
                    })
                    ->orWhereHas('orderGodamStageTransaction', function ($gq) use ($to_stage_id) {
                        $gq->where('to_stage_id', $to_stage_id);
                    });
            });
        }

        return $query;
    }

    /**
     * Pieces and lot numbers of one slip - exactly the totals of aggregateSlipEntriesSummary(),
     * without the design / customer details (used for the KPI boxes over all matching slips)
     */
    protected function aggregateSlipTotals(ProductionSlipDigitization $slip, $designFilter = null, $lotFilter = null, array $lotToDesignMap = [])
    {
        $lots = [];
        $totalQty = 0;
        $add = function ($lotNo, $qty, $itemDesign = null) use (&$lots, &$totalQty, $designFilter, $lotFilter, $lotToDesignMap, $slip) {
            if ($lotFilter !== null && $lotFilter !== '') {
                if ($lotNo === null || stripos((string)$lotNo, (string)$lotFilter) === false) {
                    return;
                }
            }
            if ($designFilter !== null && $designFilter !== '') {
                $design = $itemDesign 
                    ?? ($lotToDesignMap[$lotNo] ?? ($slip->orderProductSet->design_number ?? null));
                if ($design === null || stripos((string)$design, (string)$designFilter) === false) {
                    return;
                }
            }
            $lots[$lotNo] = true;
            $totalQty += $qty;
        };

        foreach ($slip->orderLots ?? [] as $lot) {
            if ($lotFilter !== null && $lotFilter !== '') {
                if ($lot->lot_no && stripos((string)$lot->lot_no, (string)$lotFilter) !== false) {
                    $lots[$lot->lot_no] = true;
                }
            } else {
                $lots[$lot->lot_no] = true;
            }
        }
        foreach ($slip->fabricRollAssignings ?? [] as $roll) {
            $add(
                $roll->lot_no, 
                $roll->fabricRollAssigningsDetail ? $roll->fabricRollAssigningsDetail->sum('quantity') : 0,
                $roll->orderProductSet->design_number ?? null
            );
        }
        foreach (['orderPrintingStageTransaction', 'orderStageTransaction', 'orderPrintingToStichingTransaction', 'orderGodamStageTransaction'] as $rel) {
            foreach ($slip->{$rel} ?? [] as $tx) {
                $add(
                    $tx->lot_no, 
                    $tx->quantity,
                    $tx->orderProduct->orderProductSet->design_number ?? null
                );
            }
        }
        if ($slip->packingMain) {
            foreach ($slip->packingMain->cartons ?? [] as $c) {
                foreach ($c->items ?? [] as $it) {
                    $add(
                        $it->lot_no ?? 'Packing', 
                        $it->quantity,
                        $it->detail->orderProductSet->design_number ?? null
                    );
                }
            }
        }
        foreach ($slip->parts ?? [] as $part) {
            if ($part->lot_no) {
                $add(
                    $part->lot_no, 
                    $part->set_quantity ?? $part->single_quantity ?? 0,
                    $part->design_number ?? null
                );
            }
        }
        if (empty($lots) && $slip->lot_no) {
            if ($lotFilter !== null && $lotFilter !== '') {
                if (stripos((string)$slip->lot_no, (string)$lotFilter) !== false) {
                    $lots[$slip->lot_no] = true;
                }
            } else {
                $lots[$slip->lot_no] = true;
            }
        }

        return ['lots' => array_keys($lots), 'total_quantity' => $totalQty];
    }

    protected function lotKey($lotNo)
    {
        return mb_strtolower(rtrim((string) $lotNo));
    }

    /**
     * Load the OrderLot rows for every lot on these slips in a few queries (instead of one query per slip)
     */
    protected function prefetchLots($slips)
    {
        $lotNos = collect();
        foreach ($slips as $s) {
            foreach (['orderLots', 'fabricRollAssignings', 'orderPrintingStageTransaction', 'orderStageTransaction', 'orderPrintingToStichingTransaction', 'orderGodamStageTransaction', 'parts'] as $rel) {
                if ($s->relationLoaded($rel)) {
                    $lotNos = $lotNos->merge($s->{$rel}->pluck('lot_no'));
                }
            }
            if ($s->relationLoaded('packingMain') && $s->packingMain) {
                foreach ($s->packingMain->cartons ?? [] as $c) {
                    $lotNos = $lotNos->merge(collect($c->items ?? [])->pluck('lot_no'));
                }
            }
        }
        $lotNos = $lotNos->filter(fn($l) => $l !== null && $l !== '')
            ->map(fn($l) => (string) $l)->unique()
            ->reject(fn($l) => array_key_exists($this->lotKey($l), $this->lotCache))
            ->values();

        foreach ($lotNos->chunk(1000) as $chunk) {
            foreach ($chunk as $l) {
                $this->lotCache[$this->lotKey($l)] = [];
            }
            OrderLot::whereIn('lot_no', $chunk->values()->all())
                ->with(['orderProductSet.orderMain.customer'])
                ->get()
                ->each(function ($ol) {
                    $this->lotCache[$this->lotKey($ol->lot_no)][] = $ol;
                });
        }
    }

    /**
     * OrderLot rows for these lot numbers (same rows, same order as OrderLot::whereIn('lot_no', ...)->get())
     */
    protected function orderLotsFor(array $lotNos)
    {
        $missing = array_values(array_filter($lotNos, fn($l) => !array_key_exists($this->lotKey($l), $this->lotCache)));
        if (!empty($missing)) {
            foreach ($missing as $l) {
                $this->lotCache[$this->lotKey($l)] = [];
            }
            OrderLot::whereIn('lot_no', $missing)->with(['orderProductSet.orderMain.customer'])->get()
                ->each(function ($ol) {
                    $this->lotCache[$this->lotKey($ol->lot_no)][] = $ol;
                });
        }
        $rows = collect();
        $seen = [];
        foreach ($lotNos as $l) {
            foreach ($this->lotCache[$this->lotKey($l)] ?? [] as $ol) {
                if (!isset($seen[$ol->id])) {
                    $seen[$ol->id] = true;
                    $rows->push($ol);
                }
            }
        }
        return $rows->sortBy('id')->values();
    }

    /**
     * Aggregates entry counts, distinct lots, and quantities for a single slip
     */
    public function aggregateSlipEntriesSummary(ProductionSlipDigitization $slip)
    {
        $lotsWithQty = [];
        $totalQty = 0;
        $entriesCount = 0;
        $destinationStages = collect();
        $destinationUnits = collect();
        $customers = collect();
        $designNumbers = collect();
        $lotToDesignMap = [];

        // Direct Order Product Set on Slip
        if ($slip->orderProductSet && $slip->orderProductSet->design_number) {
            $designNumbers->push($slip->orderProductSet->design_number);
        }
        if ($slip->orderProductSet && $slip->orderProductSet->orderMain && $slip->orderProductSet->orderMain->customer) {
            $customers->push($slip->orderProductSet->orderMain->customer->name);
        }

        // 1. Lots from Cutting
        if ($slip->orderLots && $slip->orderLots->isNotEmpty()) {
            foreach ($slip->orderLots as $lot) {
                $entriesCount++;
                $lotNo = $lot->lot_no;
                if (!isset($lotsWithQty[$lotNo])) $lotsWithQty[$lotNo] = 0;
                
                if ($lot->orderProductSet) {
                    if ($lot->orderProductSet->design_number) {
                        $designNumbers->push($lot->orderProductSet->design_number);
                        $lotToDesignMap[$lotNo] = $lot->orderProductSet->design_number;
                    }
                    if ($lot->orderProductSet->orderMain && $lot->orderProductSet->orderMain->customer) {
                        $customers->push($lot->orderProductSet->orderMain->customer->name);
                    }
                }
            }
        }

        // Rolls quantity (for cutting slips)
        if ($slip->fabricRollAssignings && $slip->fabricRollAssignings->isNotEmpty()) {
            foreach ($slip->fabricRollAssignings as $roll) {
                $lotNo = $roll->lot_no;
                $rollQty = $roll->fabricRollAssigningsDetail ? $roll->fabricRollAssigningsDetail->sum('quantity') : 0;
                if (!isset($lotsWithQty[$lotNo])) $lotsWithQty[$lotNo] = 0;
                $lotsWithQty[$lotNo] += $rollQty;
                $totalQty += $rollQty;

                if ($roll->orderProductSet && $roll->orderProductSet->design_number) {
                    $designNumbers->push($roll->orderProductSet->design_number);
                    $lotToDesignMap[$lotNo] = $roll->orderProductSet->design_number;
                }
            }
        }

        // 2. Printing Transactions
        if ($slip->orderPrintingStageTransaction && $slip->orderPrintingStageTransaction->isNotEmpty()) {
            foreach ($slip->orderPrintingStageTransaction as $pt) {
                $entriesCount++;
                $lotNo = $pt->lot_no;
                if (!isset($lotsWithQty[$lotNo])) $lotsWithQty[$lotNo] = 0;
                $lotsWithQty[$lotNo] += $pt->quantity;
                $totalQty += $pt->quantity;

                if ($pt->to_stage) $destinationStages->push($pt->to_stage->name);
                if ($pt->getToUnitMaster) $destinationUnits->push($pt->getToUnitMaster->name);
                if ($pt->orderProduct && $pt->orderProduct->orderProductSet) {
                    if ($pt->orderProduct->orderProductSet->design_number) {
                        $designNumbers->push($pt->orderProduct->orderProductSet->design_number);
                        $lotToDesignMap[$lotNo] = $pt->orderProduct->orderProductSet->design_number;
                    }
                    if ($pt->orderProduct->orderProductSet->orderMain && $pt->orderProduct->orderProductSet->orderMain->customer) {
                        $customers->push($pt->orderProduct->orderProductSet->orderMain->customer->name);
                    }
                }
            }
        }

        // 3. Stage Transactions (Stitching, Washing, Finishing, etc.)
        if ($slip->orderStageTransaction && $slip->orderStageTransaction->isNotEmpty()) {
            foreach ($slip->orderStageTransaction as $st) {
                $entriesCount++;
                $lotNo = $st->lot_no;
                if (!isset($lotsWithQty[$lotNo])) $lotsWithQty[$lotNo] = 0;
                $lotsWithQty[$lotNo] += $st->quantity;
                $totalQty += $st->quantity;

                if ($st->to_stage) $destinationStages->push($st->to_stage->name);
                if ($st->getToUnitMaster) $destinationUnits->push($st->getToUnitMaster->name);
                if ($st->orderProduct && $st->orderProduct->orderProductSet) {
                    if ($st->orderProduct->orderProductSet->design_number) {
                        $designNumbers->push($st->orderProduct->orderProductSet->design_number);
                        $lotToDesignMap[$lotNo] = $st->orderProduct->orderProductSet->design_number;
                    }
                    if ($st->orderProduct->orderProductSet->orderMain && $st->orderProduct->orderProductSet->orderMain->customer) {
                        $customers->push($st->orderProduct->orderProductSet->orderMain->customer->name);
                    }
                }
            }
        }

        // 4. Printing To Stitching Transactions
        if ($slip->orderPrintingToStichingTransaction && $slip->orderPrintingToStichingTransaction->isNotEmpty()) {
            foreach ($slip->orderPrintingToStichingTransaction as $pst) {
                $entriesCount++;
                $lotNo = $pst->lot_no;
                if (!isset($lotsWithQty[$lotNo])) $lotsWithQty[$lotNo] = 0;
                $lotsWithQty[$lotNo] += $pst->quantity;
                $totalQty += $pst->quantity;

                if ($pst->to_stage) $destinationStages->push($pst->to_stage->name);
                if ($pst->getToUnitMaster) $destinationUnits->push($pst->getToUnitMaster->name);
                if ($pst->orderProduct && $pst->orderProduct->orderProductSet) {
                    if ($pst->orderProduct->orderProductSet->design_number) {
                        $designNumbers->push($pst->orderProduct->orderProductSet->design_number);
                        $lotToDesignMap[$lotNo] = $pst->orderProduct->orderProductSet->design_number;
                    }
                    if ($pst->orderProduct->orderProductSet->orderMain && $pst->orderProduct->orderProductSet->orderMain->customer) {
                        $customers->push($pst->orderProduct->orderProductSet->orderMain->customer->name);
                    }
                }
            }
        }

        // 5. Godam Stage Transactions
        if ($slip->orderGodamStageTransaction && $slip->orderGodamStageTransaction->isNotEmpty()) {
            foreach ($slip->orderGodamStageTransaction as $gt) {
                $entriesCount++;
                $lotNo = $gt->lot_no;
                if (!isset($lotsWithQty[$lotNo])) $lotsWithQty[$lotNo] = 0;
                $lotsWithQty[$lotNo] += $gt->quantity;
                $totalQty += $gt->quantity;

                if ($gt->to_stage) $destinationStages->push($gt->to_stage->name);
                if ($gt->getToUnitMaster) $destinationUnits->push($gt->getToUnitMaster->name);
                if ($gt->orderProduct && $gt->orderProduct->orderProductSet) {
                    if ($gt->orderProduct->orderProductSet->design_number) {
                        $designNumbers->push($gt->orderProduct->orderProductSet->design_number);
                        $lotToDesignMap[$lotNo] = $gt->orderProduct->orderProductSet->design_number;
                    }
                    if ($gt->orderProduct->orderProductSet->orderMain && $gt->orderProduct->orderProductSet->orderMain->customer) {
                        $customers->push($gt->orderProduct->orderProductSet->orderMain->customer->name);
                    }
                }
            }
        }

        // 6. Packing Main & Items
        if ($slip->packingMain) {
            $pm = $slip->packingMain;
            $entriesCount++;
            if ($pm->cartons) {
                foreach ($pm->cartons as $c) {
                    if ($c->items) {
                        foreach ($c->items as $it) {
                            $lotNo = $it->lot_no ?? 'Packing';
                            if (!isset($lotsWithQty[$lotNo])) $lotsWithQty[$lotNo] = 0;
                            $lotsWithQty[$lotNo] += $it->quantity;
                            $totalQty += $it->quantity;

                            if ($it->detail && $it->detail->orderProductSet && $it->detail->orderProductSet->design_number) {
                                $designNumbers->push($it->detail->orderProductSet->design_number);
                                $lotToDesignMap[$lotNo] = $it->detail->orderProductSet->design_number;
                            }
                        }
                    }
                }
            }
        }

        // 7. Parts
        if ($slip->parts && $slip->parts->isNotEmpty()) {
            foreach ($slip->parts as $part) {
                $lotNo = $part->lot_no;
                $qty = $part->set_quantity ?? $part->single_quantity ?? 0;
                if ($part->design_number) {
                    $designNumbers->push($part->design_number);
                    if ($lotNo) $lotToDesignMap[$lotNo] = $part->design_number;
                }
                if ($lotNo) {
                    if (!isset($lotsWithQty[$lotNo])) $lotsWithQty[$lotNo] = 0;
                    $lotsWithQty[$lotNo] += $qty;
                    $totalQty += $qty;
                }
            }
        }

        // Fallback: If any lots did not resolve designs/customers from direct transaction relations, resolve via OrderLot table
        $missingLots = array_filter(array_keys($lotsWithQty), function($l) use ($lotToDesignMap) {
            return !isset($lotToDesignMap[$l]);
        });
        if (!empty($missingLots)) {
            $orderLotsLookup = $this->orderLotsFor(array_map('strval', $missingLots));
            foreach ($orderLotsLookup as $ol) {
                if ($ol->orderProductSet) {
                    if ($ol->orderProductSet->design_number) {
                        $designNumbers->push($ol->orderProductSet->design_number);
                        $lotToDesignMap[$ol->lot_no] = $ol->orderProductSet->design_number;
                    }
                    if ($ol->orderProductSet->orderMain && $ol->orderProductSet->orderMain->customer) {
                        $customers->push($ol->orderProductSet->orderMain->customer->name);
                    }
                }
            }
        }

        // Build design-wise quantities
        $designsWithQty = [];
        foreach ($lotsWithQty as $lotNo => $lQty) {
            $dsn = $lotToDesignMap[$lotNo] ?? ($slip->orderProductSet->design_number ?? null);
            if ($dsn) {
                if (!isset($designsWithQty[$dsn])) {
                    $designsWithQty[$dsn] = 0;
                }
                $designsWithQty[$dsn] += $lQty;
            }
        }

        // Include any remaining unique designs
        foreach ($designNumbers->unique(null, true)->filter() as $dsn) {
            if (!isset($designsWithQty[$dsn])) {
                $designsWithQty[$dsn] = 0;
            }
        }

        // Fallback for single lot slip if transactions not loaded
        if (empty($lotsWithQty) && $slip->lot_no) {
            $lotsWithQty[$slip->lot_no] = 0;
        }

        if ($slip->toStage) {
            $destinationStages->push($slip->toStage->name);
        }

        return [
            'entries_count' => max(1, $entriesCount),
            'lots' => array_keys($lotsWithQty),
            'lots_with_qty' => $lotsWithQty,
            'designs' => $designNumbers->unique(null, true)->filter()->values()->toArray(),
            'designs_with_qty' => $designsWithQty,
            'total_quantity' => $totalQty,
            'destinations' => $destinationStages->unique(null, true)->filter()->values()->toArray(),
            'destination_units' => $destinationUnits->unique(null, true)->filter()->values()->toArray(),
            'customers' => $customers->unique(null, true)->filter()->values()->toArray()
        ];
    }

    /**
     * Get deep multi-entry detailed report for a specific slip
     */
    public function getSlipDetailedReport($slipId)
    {
        $general_setting = GeneralSettings::where('status', 1)->first();
        
        $slip = ProductionSlipDigitization::with([
            'fromStage',
            'toStage',
            'getUnitMaster.masterFabricWarehouse',
            'orderProductSet.orderMain.customer',
            'orderProductSet.fabric',
            'orderProductSet.colors',
            'orderProductSet.master_design_pattern',
            'orderProductSet.master_product_fitting'
        ])->findOrFail($slipId);

        // Fetch Cutting / Rolls Sessions
        $lots = OrderLot::where('production_slip_digitization_id', $slip->id)
            ->with([
                'orderMain.customer',
                'orderProductSet.fabric',
                'orderProductSet.colors',
                'orderProductSet.size_measurement',
                'orderProductSet.master_design_pattern',
                'orderProductSet.master_product_fitting',
            ])->get();

        $rolls = collect();
        if ($lots->isNotEmpty()) {
            $rolls = FabricRollAssigning::where('production_slip_digitization_id', $slip->id)
                ->with(['fabricRollAssigningsDetail', 'stageMasterUnit.masterFabricWarehouse'])
                ->get();
        }

        // Fetch Printing Transactions
        $printings = OrderPrintingStageTransaction::where('production_slip_digitization_id', $slip->id)
            ->with([
                'from_stage',
                'to_stage',
                'getToUnitMaster',
                'getFromUnitMaster',
                'orderProduct.orderProductSet.fabric',
                'orderProduct.orderProductSet.colors',
                'orderProduct.orderProductSet.size_measurement',
                'orderProduct.orderProductSet.master_design_pattern',
                'orderProduct.orderProductSet.master_product_fitting',
                'orderProduct.orderProductSet.orderMain.customer',
                'details'
            ])->get();

        // Fetch Intermediate Stage Transactions
        $stage_tx = OrderStageTransaction::where('production_slip_digitization_id', $slip->id)
            ->with([
                'from_stage',
                'to_stage',
                'getToUnitMaster',
                'getFromUnitMaster',
                'orderProduct.orderProductSet.fabric',
                'orderProduct.orderProductSet.colors',
                'orderProduct.orderProductSet.size_measurement',
                'orderProduct.orderProductSet.master_design_pattern',
                'orderProduct.orderProductSet.master_product_fitting',
                'orderProduct.orderProductSet.orderMain.customer',
                'details'
            ])->get();

        $printing_to_stitching_tx = OrderPrintingToStichingTransaction::where('production_slip_digitization_id', $slip->id)
            ->with([
                'from_stage',
                'to_stage',
                'getToUnitMaster',
                'getFromUnitMaster',
                'orderProduct.orderProductSet.fabric',
                'orderProduct.orderProductSet.colors',
                'orderProduct.orderProductSet.size_measurement',
                'orderProduct.orderProductSet.master_design_pattern',
                'orderProduct.orderProductSet.master_product_fitting',
                'orderProduct.orderProductSet.orderMain.customer',
                'details'
            ])->get();

        $godam_tx = OrderGodamStageTransaction::where('production_slip_digitization_id', $slip->id)
            ->with([
                'from_stage',
                'to_stage',
                'getToUnitMaster',
                'getFromUnitMaster',
                'orderProduct.orderProductSet.fabric',
                'orderProduct.orderProductSet.colors',
                'orderProduct.orderProductSet.size_measurement',
                'orderProduct.orderProductSet.master_design_pattern',
                'orderProduct.orderProductSet.master_product_fitting',
                'orderProduct.orderProductSet.orderMain.customer',
                'godamDetails'
            ])->get();

        $godam_tx->each(function ($tx) {
            $tx->details = $tx->godamDetails;
        });

        $stage_transactions = $stage_tx->concat($printing_to_stitching_tx)->concat($godam_tx);

        // Preload OrderLot metadata for all lots in transactions to resolve design, customer, fabric, colors, etc.
        $allSlipLotNos = collect();
        if ($lots->isNotEmpty()) $allSlipLotNos = $allSlipLotNos->merge($lots->pluck('lot_no'));
        if ($rolls->isNotEmpty()) $allSlipLotNos = $allSlipLotNos->merge($rolls->pluck('lot_no'));
        if ($printings->isNotEmpty()) $allSlipLotNos = $allSlipLotNos->merge($printings->pluck('lot_no'));
        if ($stage_transactions->isNotEmpty()) $allSlipLotNos = $allSlipLotNos->merge($stage_transactions->pluck('lot_no'));

        $lotsMap = OrderLot::whereIn('lot_no', $allSlipLotNos->filter()->unique()->values())
            ->with([
                'orderMain.customer',
                'orderProductSet.fabric',
                'orderProductSet.colors',
                'orderProductSet.size_measurement',
                'orderProductSet.master_design_pattern',
                'orderProductSet.master_product_fitting',
                'orderProductSet.orderMain.customer',
            ])->get()->keyBy('lot_no');

        // Attach resolved set to printings
        foreach ($printings as $pt) {
            $pt->resolved_set = $pt->orderProduct?->orderProductSet 
                ?? ($pt->lot_no && isset($lotsMap[$pt->lot_no]) ? $lotsMap[$pt->lot_no]->orderProductSet : null)
                ?? $slip->orderProductSet;
            $pt->resolved_order_main = $pt->resolved_set?->orderMain 
                ?? ($pt->lot_no && isset($lotsMap[$pt->lot_no]) ? $lotsMap[$pt->lot_no]->orderMain : null);
        }

        // Attach resolved set to stage transactions
        foreach ($stage_transactions as $st) {
            $st->resolved_set = $st->orderProduct?->orderProductSet 
                ?? ($st->lot_no && isset($lotsMap[$st->lot_no]) ? $lotsMap[$st->lot_no]->orderProductSet : null)
                ?? $slip->orderProductSet;
            $st->resolved_order_main = $st->resolved_set?->orderMain 
                ?? ($st->lot_no && isset($lotsMap[$st->lot_no]) ? $lotsMap[$st->lot_no]->orderMain : null);
        }

        // Fetch Packing Sessions
        $packing_details = collect();
        if ($slip->from_stage_id == 11) {
            $packing_details = PackingMain::where('slip_id', $slip->id)
                ->with(['order.customer', 'cartons.items.detail.orderProductSet.size_measurement'])
                ->get();
        }

        // Summary Calculations
        $totalInputQty = 0;
        $totalRemainingQty = 0;
        $distinctLots = collect();

        foreach ($rolls as $r) {
            if ($r->fabricRollAssigningsDetail) {
                $totalInputQty += $r->fabricRollAssigningsDetail->sum('quantity');
            }
            if ($r->lot_no) $distinctLots->push($r->lot_no);
        }

        foreach ($lots as $l) {
            if ($l->lot_no) $distinctLots->push($l->lot_no);
        }

        foreach ($printings as $p) {
            $totalInputQty += $p->quantity;
            $totalRemainingQty += $p->remaining_quantity;
            if ($p->lot_no) $distinctLots->push($p->lot_no);
        }

        foreach ($stage_transactions as $st) {
            $totalInputQty += $st->quantity;
            $totalRemainingQty += $st->remaining_quantity;
            if ($st->lot_no) $distinctLots->push($st->lot_no);
        }

        if ($packing_details->isNotEmpty()) {
            foreach ($packing_details as $pm) {
                foreach ($pm->cartons as $c) {
                    foreach ($c->items as $it) {
                        $totalInputQty += $it->quantity;
                        if ($it->lot_no) $distinctLots->push($it->lot_no);
                    }
                }
            }
        }

        $totalMovedOutflow = max(0, $totalInputQty - $totalRemainingQty);

        $summary = [
            'total_lots' => $distinctLots->map(fn($l) => (string) $l)->unique(null, true)->filter()->count(),
            'total_sessions' => max(1, $lots->count() + $printings->count() + $stage_transactions->count() + $packing_details->count()),
            'total_pieces' => $totalInputQty,
            'total_moved_outflow' => $totalMovedOutflow,
            'total_remaining_balance' => $totalRemainingQty,
        ];

        return compact('slip', 'lots', 'rolls', 'printings', 'stage_transactions', 'packing_details', 'general_setting', 'summary');
    }

    /**
     * Generate Excel export of the slip-wise report
     */
    public function exportSlipWiseExcel(Request $request)
    {
        // Export every slip that matches the filters (not only the 20 shown on one page)
        $slips = $this->slipQuery($request)->get();
        $this->prefetchLots($slips);
        $slips->each(function ($slip) {
            $slip->computed_data = $this->aggregateSlipEntriesSummary($slip);
        });

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Slip-wise Report');

        // Header Styling
        $sheet->setCellValue('A1', 'KESHAV MADHAV - SLIP-WISE PRODUCTION REPORT');
        $sheet->mergeCells('A1:I1');
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(16);
        $sheet->getStyle('A1')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        $sheet->setCellValue('A2', 'Generated Date: ' . date('d M, Y H:i:s'));
        $sheet->mergeCells('A2:I2');
        $sheet->getStyle('A2')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

        // Table Columns
        $headers = [
            'A4' => 'Slip ID',
            'B4' => 'Bill No',
            'C4' => 'Date',
            'D4' => 'From Stage & Unit',
            'E4' => 'To Stage & Destination Unit',
            'F4' => 'Lots Involved (Pieces)',
            'G4' => 'Designs',
            'H4' => 'Total Entries',
            'I4' => 'Total Pieces',
            'J4' => 'Status'
        ];

        foreach ($headers as $cell => $text) {
            $sheet->setCellValue($cell, $text);
        }

        $headerStyle = [
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1E293B']],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN]]
        ];
        $sheet->getStyle('A4:J4')->applyFromArray($headerStyle);
        $sheet->getRowDimension('4')->setRowHeight(28);

        $row = 5;
        foreach ($slips as $slip) {
            $computed = $slip->computed_data;
            
            $fromStageText = ($slip->fromStage->name ?? '-') . ($slip->getUnitMaster ? ' (' . $slip->getUnitMaster->name . ')' : '');
            $toStageText = implode(', ', $computed['destinations']) ?: ($slip->toStage->name ?? '-');
            if (!empty($computed['destination_units'])) {
                $toStageText .= ' [' . implode(', ', $computed['destination_units']) . ']';
            }

            $lotsFormatted = [];
            foreach ($computed['lots_with_qty'] as $lot => $qty) {
                $lotsFormatted[] = '#' . $lot . ($qty > 0 ? " ({$qty})" : '');
            }
            $lotText = implode(', ', $lotsFormatted) ?: '-';

            $designsFormatted = [];
            if (!empty($computed['designs_with_qty'])) {
                foreach ($computed['designs_with_qty'] as $dsn => $qty) {
                    $designsFormatted[] = $dsn . ($qty > 0 ? " ({$qty})" : '');
                }
            }
            $designsText = !empty($designsFormatted) ? implode(', ', $designsFormatted) : (!empty($computed['designs']) ? implode(', ', $computed['designs']) : '-');

            $statusText = match($slip->status) {
                0 => 'Pending',
                1 => 'Digitized',
                2 => 'Skipped',
                default => 'Unknown'
            };

            $sheet->setCellValue('A' . $row, '#' . $slip->id);
            $sheet->setCellValue('B' . $row, $slip->bill_number ?? '-');
            $sheet->setCellValue('C' . $row, $this->slipDateText($slip, 'd M, Y')); // production date chosen while digitising
            $sheet->setCellValue('D' . $row, $fromStageText);
            $sheet->setCellValue('E' . $row, $toStageText);
            $sheet->setCellValue('F' . $row, $lotText);
            $sheet->setCellValue('G' . $row, $designsText);
            $sheet->setCellValue('H' . $row, $computed['entries_count']);
            $sheet->setCellValue('I' . $row, $computed['total_quantity']);
            $sheet->setCellValue('J' . $row, $statusText);

            $row++;
        }

        // same styles as before, set once for all data rows (styling row by row made big exports slow)
        if ($row > 5) {
            $last = $row - 1;
            $sheet->getStyle('A5:J' . $last)->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
            foreach (['A', 'C', 'G', 'H', 'J'] as $col) {
                $sheet->getStyle($col . '5:' . $col . $last)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            }
            $sheet->getStyle('I5:I' . $last)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
        }

        foreach (range('A', 'J') as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }

        $writer = new Xlsx($spreadsheet);
        $filename = 'Slip_Wise_Report_' . date('Y_m_d_His') . '.xlsx';
        $tempPath = storage_path('app/' . $filename);
        $writer->save($tempPath);

        return response()->download($tempPath, $filename)->deleteFileAfterSend(true);
    }
}
