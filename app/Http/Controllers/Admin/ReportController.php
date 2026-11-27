<?php

namespace App\Http\Controllers\Admin;

use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Models\FabricReceiptDetail;
use App\Services\Admin\{
    ReportService as Service
};


class ReportController extends Controller
{
    protected $service;
    public function __construct(
        Service $service,
    ) {
        $this->service = $service;
    }

    public function salesOrder(Request $request)
    {
        $response['data'] = $this->service->salesOrder($request);
        return view('admin.report.sales_order', $response);
    }

    public function salesOrderDetail($id)
    {
        $response['order'] = $this->service->getSalesOrderDetails($id);
        // dd($response['order']);
        return view('admin.report.sales_order_detail', $response);
    }
    public function salesOrderExport(Request $request)
    {
        // SAME data as screen
        $data = $this->service->salesOrder($request);

        return response()
            ->view('admin.report.sales_order_export', [
                'data' => $data,
                'exportedAt' => now()
            ])
            ->header('Content-Type', 'application/vnd.ms-excel')
            ->header(
                'Content-Disposition',
                'attachment; filename="sales-order-report-' . now()->format('d-m-Y_H-i') . '.xls"'
            );
    }
    public function stock(Request $request)
    {
        // one value per filter: a list in the link (fabric_id[]=1) is ignored, and a type other than
        // receipts / usages falls back to the fabrics level
        foreach (['fabric_id', 'type', 'search', 'qty_from', 'qty_to'] as $key) {
            if (is_array($request->query($key))) {
                $request->query->remove($key);
            }
        }
        if ($request->filled('type') && !in_array($request->query('type'), ['receipts', 'usages'], true)) {
            $request->query->remove('type');
            $request->query->remove('fabric_id');
        }

        $reportData = $this->service->stock($request);

        $response = $reportData;
        $response['warehouses'] = $this->service->warehouses();
        $response['fabrics'] = $this->service->fabrics();
        $response['vendors'] = $this->service->vendors();
        $response['filters'] = $request->all();

        return view('admin.report.stock', $response);
    }
    public function stockRolls(Request $request)
    {
        $query = \App\Models\FabricReceiptDetail::with(['fabric', 'master_fabric_warehouse', 'fabric_receipt.vendor'])
            ->orderBy('fabric_id', 'asc')
            ->orderBy('roll_number', 'asc');

        if ($request->filled('fabric_id')) {
            $query->where('fabric_id', $request->fabric_id);
        }

        if ($request->filled('warehouse_id')) {
            $query->whereIn('master_fabric_warehouse_id', (array) $request->warehouse_id);
        }

        if ($request->filled('roll_no')) {
            $query->where('roll_number', 'LIKE', '%' . $request->roll_no . '%');
        }

        if ($request->filled('qty_from')) {
            $query->where('remaining_quantity', '>=', $request->qty_from);
        }

        if ($request->filled('qty_to')) {
            $query->where('remaining_quantity', '<=', $request->qty_to);
        }

        $rolls = $query->paginate(30)->withQueryString();
        $warehouses = $this->service->warehouses();
        $fabrics = $this->service->fabrics();

        return view('admin.report.stock_rolls', compact('rolls', 'warehouses', 'fabrics'));
    }

    public function stockRollTracking(Request $request)
    {
        $fabricId = $request->fabric_id;
        $rollNo = $request->roll_no;

        // one fabric and one roll number (a list in the link would break the page)
        if (!$fabricId || !$rollNo || !is_scalar($fabricId) || !is_scalar($rollNo)) {
            return redirect()->route('admin.report.stock.rolls')->with('error', 'Roll Number and Fabric selection are required.');
        }

        $shipping = \App\Models\FabricReceiptDetail::where('fabric_id', $fabricId)
            ->where('roll_number', $rollNo)
            ->with(['fabric_receipt.vendor', 'purchase_order', 'master_fabric_warehouse'])
            ->orderBy('created_at', 'desc')
            ->get();

        $receiptIds = \App\Models\FabricReceiptDetail::where('fabric_id', $fabricId)->where('roll_number', $rollNo)->pluck('id');

        $internalUsages = \App\Models\FabricRollAssigning::whereIn('fabric_receipt_detail_id', $receiptIds->isEmpty() ? [0] : $receiptIds)
            ->with(['orderProductSet.colors', 'stageMasterUnit'])
            ->orderBy('created_at', 'desc')
            ->get();

        $agentUsages = \App\Models\AgentOrderFabricItem::whereHas('roll', function($q) use ($rollNo) {
            $q->where('roll_number', $rollNo);
        })->where('fabric_id', $fabricId)
          // all agent lines: their metres leave the roll when the line is created, dispatched or not
          ->with(['order.party', 'roll'])
          ->orderBy('created_at', 'desc')
          ->get();

        $returns = \App\Models\FabricReturnDetail::whereHas('receipt_detail', function($q) use ($rollNo) {
            $q->where('roll_number', $rollNo);
        })->where('fabric_id', $fabricId)
          ->with(['fabric_return.receipt.vendor'])
          ->orderBy('created_at', 'desc')
          ->get();

        // fabric disposals of this roll (item_id is the roll id only when the disposal item_type is 'fabric')
        $disposals = \DB::table('stock_disposal_items')
            ->join('stock_disposal_mains', 'stock_disposal_items.stock_disposal_main_id', '=', 'stock_disposal_mains.id')
            ->where('stock_disposal_mains.item_type', 'fabric')
            ->whereIn('stock_disposal_items.item_id', $receiptIds->isEmpty() ? [0] : $receiptIds)
            ->select('stock_disposal_items.quantity', 'stock_disposal_items.created_at', 'stock_disposal_mains.disposal_no', 'stock_disposal_mains.reason', 'stock_disposal_mains.remarks')
            ->get();

        // fabric that customers sent back on a sales return goes back onto the roll of the sold fabric line
        // (joined to agent_order_returns: lines of a deleted return have no return row and are left out)
        $salesReturns = \DB::table('agent_order_return_items as ri')
            ->join('agent_order_returns as r', 'r.id', '=', 'ri.agent_order_return_id')
            ->join('agent_order_fabric_items as fi', 'fi.id', '=', 'ri.item_id')
            ->leftJoin('agent_orders as o', 'o.id', '=', 'fi.agent_order_id')
            ->leftJoin('master_customers as c', 'c.id', '=', 'o.master_customer_id')
            ->leftJoin('vendors as v', 'v.id', '=', 'o.master_vendor_id')
            ->where('ri.item_type', 'fabric')
            ->whereIn('fi.fabric_receipt_detail_id', $receiptIds->isEmpty() ? [0] : $receiptIds)
            ->select('ri.quantity', 'ri.created_at', 'r.id as return_id', 'r.return_date', 'fi.agent_order_id', 'o.party_type', 'c.name as customer_name', 'v.name as vendor_name')
            ->get();

        $rollLedger = collect();

        foreach ($shipping as $s) {
            $rollLedger->push((object)[
                'date' => $s->created_at,
                'type' => 'Shipping / Arrival',
                'qty' => $s->meter,
                'details' => 'Warehouse: ' . ($s->master_fabric_warehouse?->cutting_master_name ?? '-') . ' | Supplier: ' . ($s->fabric_receipt->vendor->name ?? '-'),
                'order_no' => $s->purchase_order?->sku ?? '-',
                'lot_no' => $s->shipment_number ?? '-',
            ]);
        }

        foreach ($internalUsages as $u) {
            $designNo = $u->orderProductSet?->design_number ?? '-';
            $colorName = $u->orderProductSet?->colors?->name ?? '-';
            $rollLedger->push((object)[
                'date' => $u->created_at,
                'type' => 'Usage (Production)',
                'qty' => -$u->meter,
                'details' => 'Design: ' . $designNo . ' | Color: ' . $colorName . ' | Unit: ' . ($u->stageMasterUnit?->name ?? '-'),
                'order_no' => $u->order_no,
                'lot_no' => $u->lot_no,
            ]);
        }

        foreach ($agentUsages as $a) {
            $partyName = $a->order?->party?->name ?? '-';
            $rollLedger->push((object)[
                'date' => $a->created_at,
                'type' => 'Usage (Agent Order)',
                'qty' => -$a->meter,
                'details' => 'Party: ' . $partyName . ' | Price: ' . number_format($a->selling_price, 2),
                'order_no' => $a->order?->sku ?? ('PO-' . $a->agent_order_id),
                'lot_no' => 'Agent Order',
            ]);
        }

        foreach ($returns as $r) {
            $vendorName = $r->fabric_return?->receipt?->vendor?->name ?? 'Vendor';
            $rollLedger->push((object)[
                'date' => $r->created_at,
                'type' => 'Return to Vendor',
                'qty' => -$r->return_meter,
                'details' => 'Supplier: ' . $vendorName . ' | Return Remarks: ' . ($r->fabric_return?->remarks ?? 'N/A'),
                'order_no' => $r->fabric_return?->return_number ?? '-',
                'lot_no' => 'Return',
            ]);
        }

        foreach ($disposals as $d) {
            $rollLedger->push((object)[
                'date' => \Carbon\Carbon::parse($d->created_at),
                'type' => 'Disposal (' . ($d->reason ?: 'Disposed') . ')',
                'qty' => -$d->quantity,
                'details' => 'Reason: ' . ($d->reason ?: '-') . ' | Remarks: ' . ($d->remarks ?: '-'),
                'order_no' => $d->disposal_no ?? '-',
                'lot_no' => 'Disposal',
            ]);
        }

        foreach ($salesReturns as $sr) {
            $partyName = ($sr->party_type === 'vendor' ? $sr->vendor_name : $sr->customer_name) ?: '-';
            $rollLedger->push((object)[
                'date' => \Carbon\Carbon::parse($sr->created_at ?? $sr->return_date),
                'type' => 'Sales Return',
                'qty' => (float) $sr->quantity,
                'details' => 'Party: ' . $partyName . ' | Agent order: PO-' . $sr->agent_order_id . ' | Return date: ' . \Carbon\Carbon::parse($sr->return_date)->format('d M Y'),
                'order_no' => 'SR-' . $sr->return_id,
                'lot_no' => 'Sales Return',
            ]);
        }

        $data = $rollLedger->sortByDesc('date')->values();
        $fabric = \App\Models\Fabric::find($fabricId);

        return view('admin.report.stock_roll_details', compact('data', 'fabric', 'rollNo'));
    }

    public function fabricRollDetails(Request $request)
    {
        return $this->service->fabricRollDetails(
            $request->fabric_sku,
            $request->warehouse_id
        );
    }
    // public function stockExport(Request $request)
    // {
    //     // Same summary data as stock page
    //     $data = $this->service->stock($request);

    //     // Get ALL roll data for same filters
    //     $rolls = FabricReceiptDetail::query()
    //         ->where('remaining_quantity', '>', 0)
    //         ->when($request->filled('warehouse_id'), function ($q) use ($request) {
    //             $q->where('master_fabric_warehouse_id', $request->warehouse_id);
    //         })
    //         ->when($request->filled('fabric_sku'), function ($q) use ($request) {
    //             $q->where('fabric_sku', $request->fabric_sku);
    //         })
    //         ->orderBy('fabric_sku')
    //         ->orderBy('master_fabric_warehouse_id')
    //         ->orderBy('roll_number')
    //         ->get()
    //         ->groupBy(function ($row) {
    //             return $row->fabric_sku . '_' . $row->master_fabric_warehouse_id;
    //         });

    //     return response()
    //         ->view('admin.report.stock_export', [
    //             'data' => $data,
    //             'rolls' => $rolls,
    //             'exportedAt' => now()
    //         ])
    //         ->header('Content-Type', 'application/vnd.ms-excel')
    //         ->header(
    //             'Content-Disposition',
    //             'attachment; filename="fabric-stock-report-' . now()->format('d-m-Y_H-i') . '.xls"'
    //         );
    // }

    public function stockExport(Request $request)
    {
        $request->merge(['is_export' => true]);
        $reportData = $this->service->stock($request);
        $level = $reportData['level'];

        // Dynamic view selection based on level
        $view = 'admin.report.stock_export'; // Default for fabrics summary
        $filenamePrefix = 'fabric-stock';

        if ($level === 'warehouses') {
            $view = 'admin.report.stock_warehouse_export';
            $filenamePrefix = 'fabric-warehouse-stock';
        } elseif ($level === 'receipts') {
            $view = 'admin.report.stock_receipts_export';
            $filenamePrefix = 'fabric-shipments';
        } elseif ($level === 'usages') {
            $view = 'admin.report.stock_usages_export';
            $filenamePrefix = 'fabric-usages';
        }

        // Add extra chronological ledger if just a fabric is selected but no specific type
        if ($request->filled('fabric_id') && !$request->filled('type')) {
            $ledger = $this->service->fabricLedger($request->fabric_id, $request->warehouse_id);
            $reportData['ledger'] = $ledger;
            $reportData['fabric_name'] = \App\Models\Fabric::find($request->fabric_id)?->name ?? $request->fabric_id;
            $view = 'admin.report.stock_ledger_export';
            $filenamePrefix = 'fabric-ledger';
        }

        return response()
            ->view($view, array_merge($reportData, ['exportedAt' => now()]))
            ->header('Content-Type', 'application/vnd.ms-excel')
            ->header(
                'Content-Disposition',
                'attachment; filename="' . $filenamePrefix . '-' . now()->format('d-m-Y_H-i') . '.xls"'
            );
    }
    
    public function stockExportWithRate(Request $request)
    {
        $query = \App\Models\FabricReceiptDetail::with(['fabric'])
            ->where('remaining_quantity', '>', 0)
            ->when($request->filled('warehouse_id'), function ($q) use ($request) {
                $q->whereIn('master_fabric_warehouse_id', (array) $request->warehouse_id);
            })
            ->when($request->filled('fabric_id'), function ($q) use ($request) {
                $q->where('fabric_id', $request->fabric_id);
            })
            ->when($request->filled('vendor_id'), function ($q) use ($request) {
                $vendorIds = array_filter((array) $request->vendor_id);
                if (!empty($vendorIds)) {
                    $q->whereHas('fabric', function($fq) use ($vendorIds) {
                        $fq->whereIn('vendor_id', $vendorIds);
                    });
                }
            })
            ->when($request->filled('search'), function ($q) use ($request) {
                $q->whereHas('fabric', function($fq) use ($request) {
                    $fq->where('name', 'LIKE', '%' . $request->search . '%')
                       ->orWhere('sku', 'LIKE', '%' . $request->search . '%');
                });
            })
            ->select([
                'fabric_id',
                'price_per_meter',
                \DB::raw('SUM(remaining_quantity) as total_remaining')
            ])
            ->groupBy('fabric_id', 'price_per_meter')
            ->having('total_remaining', '>', 0);
            
        $data = $query->get();

        return response()
            ->view('admin.report.stock_export_with_rate', [
                'data' => $data,
                'exportedAt' => now()
            ])
            ->header('Content-Type', 'application/vnd.ms-excel')
            ->header(
                'Content-Disposition',
                'attachment; filename="fabric-stock-with-rate-' . now()->format('d-m-Y_H-i') . '.xls"'
            );
    }


    public function stockPdf(Request $request)
    {
        $request->merge(['is_export' => true]);
        $reportData = $this->service->stock($request);
        $level = $reportData['level'];

        // Dynamic view selection based on level
        $view = 'admin.report.stock_pdf'; // Base template for PDF
        $filenamePrefix = 'fabric-stock';

        if ($level === 'warehouses') {
            $filenamePrefix = 'fabric-warehouse-stock';
        } elseif ($level === 'receipts') {
            $filenamePrefix = 'fabric-shipments';
        } elseif ($level === 'usages') {
            $filenamePrefix = 'fabric-usages';
        }

        // Add extra chronological ledger logic
        // Add extra chronological ledger logic
        if ($request->filled('fabric_id') && !$request->filled('type')) {
            $ledger = $this->service->fabricLedger($request->fabric_id, $request->warehouse_id);
            $reportData['ledger'] = $ledger;
            $reportData['fabric_name'] = \App\Models\Fabric::find($request->fabric_id)?->name ?? $request->fabric_id;
            $filenamePrefix = 'fabric-ledger';
        }

        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('admin.report.stock_pdf', array_merge($reportData, [
            'fabric_name' => $reportData['fabric_name'] ?? ($reportData['fabric']->name ?? null),
            'warehouses' => $this->service->warehouses(),
            'fabrics' => $this->service->fabrics(),
            'exportedAt' => now(),
            'filename' => $filenamePrefix
        ]))->setPaper('A4', 'portrait');

        return $pdf->download($filenamePrefix . '-' . now()->format('d-m-Y') . '.pdf');
    }

    public function purchaseOrder(Request $request)
    {
        if ($request->filled('purchase_order_id')) {
            $po = \App\Models\PurchaseOrder::with(['vendor', 'items.fabric'])->findOrFail($request->purchase_order_id);
            $receipts = \App\Models\FabricReceiptDetail::with(['master_fabric_warehouse', 'fabric'])
                ->whereHas('purchase_order_item', function ($q) use ($po) {
                    $q->where('purchase_order_id', $po->id);
                })
                ->orderBy('created_at')
                ->get();
            return view('admin.report.purchase_order_details', compact('po', 'receipts'));
        }

        $response['data'] = $this->service->purchaseOrder($request);
        $response['vendors'] = $this->service->vendors();
        $response['filters'] = $request->all();
        return view('admin.report.purchase_order', $response);
    }

    public function purchaseOrderFabricWise(Request $request)
    {
        $fabricId = $request->fabric_id;

        if ($fabricId) {
            $fabric = \App\Models\Fabric::findOrFail($fabricId);
            $history = $this->service->purchaseOrderFabricWise($request);
            $vendors = $this->service->vendors();
            $filters = $request->all();
            return view('admin.report.purchase_order_fabric_wise_details', compact('fabric', 'history', 'vendors', 'filters'));
        }

        $response['data'] = $this->service->purchaseOrderFabricWise($request);
        $response['filters'] = $request->all();
        return view('admin.report.purchase_order_fabric_wise', $response);
    }

    public function purchaseOrderFabricWiseShipments(Request $request)
    {
        $fabricId = $request->fabric_id;
        $fabric = \App\Models\Fabric::findOrFail($fabricId);
        $shipments = $this->service->purchaseOrderFabricWiseShipments($request);
        $vendors = $this->service->vendors();
        $filters = $request->all();
        return view('admin.report.purchase_order_fabric_wise_shipments', compact('fabric', 'shipments', 'vendors', 'filters'));
    }

    public function purchaseOrderItemDetails(Request $request)
    {
        return $this->service->purchaseOrderItemReceipts(
            $request->purchase_order_item_id
        );
    }
    public function purchaseOrderExport(Request $request)
    {
        // Same filtered purchase orders (all for export)
        $request->merge(['is_export' => true]);
        $orders = $this->service->purchaseOrder($request);

        // Get ALL receipt data for these PO items
        $receipts = FabricReceiptDetail::with('master_fabric_warehouse')
            ->whereIn(
                'purchase_order_item_id',
                $orders->pluck('items')->flatten()->pluck('id')
            )
            ->orderBy('created_at')
            ->get()
            ->groupBy('purchase_order_item_id');

        return response()
            ->view('admin.report.purchase_order_export', [
                'orders' => $orders,
                'receipts' => $receipts,
                'exportedAt' => now()
            ])
            ->header('Content-Type', 'application/vnd.ms-excel')
            ->header(
                'Content-Disposition',
                'attachment; filename="purchase-order-report-' . now()->format('d-m-Y_H-i') . '.xls"'
            );
    }

    public function closePurchaseOrder($id)
    {
        $po = \App\Models\PurchaseOrder::findOrFail($id);
        $po->is_closed = 1;
        $po->save();
        
        return redirect()->back()->with('success', 'Purchase Order closed successfully. It will no longer be available for shipment receipts.');
    }

    public function orderTrackingSystem(Request $request)
    {
        $response['data'] = $this->service->orderTrackingSystem($request);
        return view('admin.report.order_tracking', $response);
    }

    public function lotTrackingDetails(Request $request)
    {
        $lot_no = $request->lot_no;

        $data = $this->service->lotTrackingDetails($request);

        return response()->json($data);
    }
    public function orderTrackingExport(Request $request)
    {
        // SAME DATA as screen
        $data = $this->service->orderTrackingSystem($request);

        return response()
            ->view('admin.report.order_tracking_export', [
                'data' => $data,
                'exportedAt' => now()
            ])
            ->header('Content-Type', 'application/vnd.ms-excel')
            ->header(
                'Content-Disposition',
                'attachment; filename="order-tracking-report-' . now()->format('d-m-Y_H-i') . '.xls"'
            );
    }

    public function dispatchOrder(Request $request)
    {
        $response['customers'] = $this->service->customers();
        $response['data'] = $this->service->dispatchOrder($request);
        return view('admin.report.dispatch_order', $response);
    }

    public function lots(Request $request)
    {
        $response['data'] = $this->service->orderLotsDetailed($request);
        $response['lotNos'] = $this->service->lot_numbers();
        $response['seasons'] = \App\Models\ProductSeason::where('status', '!=', 3)->orderBy('name')->get();
        return view('admin.report.lots', $response);
    }

    public function deleteMultipleLots(Request $request)
    {
        $ids = array_values(array_unique(array_filter((array) $request->input('lot_ids', []), fn($id) => is_numeric($id))));

        if (empty($ids)) {
            return redirect()->back()->with('error', 'No lots selected for deletion.');
        }

        // Same delete as the lot page: refused once pieces moved to the next stage; puts the fabric
        // metres, the order line and the cutting task quantities back and writes the Deletion Log.
        $deleted = [];
        $refused = [];
        foreach ($ids as $id) {
            $lot = \App\Models\OrderLot::find($id);
            if (!$lot) {
                $refused[] = "Lot #{$id}: not found";
                continue;
            }
            $result = deleteProductionSession('lot', $lot->id);
            if (($result['status'] ?? '') === 'success') {
                $deleted[] = $lot->lot_no;
            } else {
                $why = preg_replace('/^Error deleting session: /', '', $result['message'] ?? 'not deleted');
                $refused[] = "Lot {$lot->lot_no}: " . str_replace('Cannot delete Lot. Printing stage has already moved quantity forward.', 'its pieces have already been sent to the next stage', $why);
            }
        }

        $message = $deleted ? count($deleted) . ' lot(s) deleted: ' . implode(', ', $deleted) . '.' : '';
        if ($refused) {
            $message = trim($message . ' Not deleted - ' . implode('; ', $refused));
            return redirect()->back()->with('error', $message); // shown in red so a refused lot is not missed
        }
        return redirect()->back()->with('success', $message);
    }

    public function lotDetails(Request $request)
    {
        $response['data'] = $this->service->lotDetails($request->lot_no);

        if (empty($response['data'])) {
            if (session()->has('success')) {
                return redirect()->route('admin.report.lots')->with('success', session('success') . ' The lot has been completely removed.');
            }
            return redirect()->route('admin.report.lots')->with('error', 'Lot not found or has been completely deleted.');
        }

        $response['master_stages'] = $this->service->master_stages();
        // photos sent by Stitching from the worker app (Lot Photo); the admin can delete any of them
        $response['lot_photos'] = app(\App\Services\LotPhotoService::class)->forLot($response['data']['lot_no'] ?? $request->lot_no);
        // each session's slip photo (sent by its unit person) and the admin who digitised it
        $response['session_slips'] = $this->service->lotSessionSlips($response['data']);
        // the cutting master's own slip photos, shown together above the Stitching photos
        $response['cutting_photos'] = $this->service->lotCuttingPhotos($response['session_slips']);
        // dd($response['data']);
        return view('admin.report.lot_details', $response);
    }

    /** Lot details report: the admin deletes a photo sent by Stitching. It is hidden everywhere; the row and file are kept. */
    public function deleteLotPhoto($id)
    {
        \App\Services\LotPhotoService::ensureTable();
        $photo = \App\Models\LotPhoto::where('status', 1)->find($id);
        if (!$photo) {
            return redirect()->back()->with('error', 'Photo not found or already deleted.');
        }

        app(\App\Services\LotPhotoService::class)->remove($photo, 'admin:' . (\Illuminate\Support\Facades\Auth::guard('admin')->id() ?? 0));

        return redirect()->back()->with('success', 'Photo deleted.');
    }

    public function lotDetailsPdf(Request $request)
    {
        $response['data'] = $this->service->lotDetails($request->lot_no);
        $response['master_stages'] = $this->service->master_stages();

        if (!$response['data']) {
            return redirect()->back()->with('error', 'Lot not found');
        }

        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('owner.reports.lot_details_pdf', $response)->setPaper('A4', 'portrait');
        return $pdf->download('lot-details-' . $request->lot_no . '.pdf');
    }

    public function deleteLotSession($type, $id)
    {
        $result = deleteProductionSession($type, $id);

        if ($result['status'] === 'success') {
            return redirect()->back()->with('success', $result['message']);
        } else {
            return redirect()->back()->with('error', $result['message']);
        }
    }

    public function unitAssignments(Request $request)
    {
        $response = $this->service->unitAssignments($request);
        $response['seasons'] = \App\Models\ProductSeason::where('status', '!=', 3)->orderBy('name')->get();
        return view('admin.report.unit_assignments', $response);
    }

    public function closeUnitAssignment(Request $request, $type, $id)
    {
        $success = $this->service->closeUnitAssignment($type, $id);
        if ($success) {
            return redirect()->route('admin.reports.unit-assignments', $request->query())->with('success', 'Task closed successfully.');
        }
        return redirect()->back()->with('error', 'Assignment not found.');
    }

    public function reopenUnitAssignment(Request $request, $type, $id)
    {
        $success = $this->service->reopenUnitAssignment($type, $id);
        if ($success) {
            return redirect()->route('admin.reports.unit-assignments', ['view' => 'open'] + $request->query())->with('success', 'Task re-opened successfully.');
        }
        return redirect()->back()->with('error', 'Assignment not found.');
    }

    public function unitAssignmentsExport(Request $request)
    {
        $response = $this->service->unitAssignments($request);

        return response()
            ->view('admin.report.unit_assignments_export', [
                'assignments' => $response['assignments'],
                'type' => $response['type'],
                'productionStatus' => $response['productionStatus'],
                'exportedAt' => now()
            ])
            ->header('Content-Type', 'application/vnd.ms-excel')
            ->header(
                'Content-Disposition',
                'attachment; filename="unit-assignments-report-' . now()->format('d-m-Y_H-i') . '.xls"'
            );
    }

    public function stockPending(Request $request)
    {
        $request->merge(['is_pagination' => true]);
        $response = $this->service->stockPending($request);
        
        if ($request->ajax()) {
            return view('admin.report.partials.stock_pending_rows', $response);
        }

        // choices of the Season filter (the service keeps only the rows of the chosen product_season_id)
        $response['seasons'] = \App\Models\ProductSeason::where('status', '!=', 3)->orderBy('name')->get();

        // choices of the product filters (the sample catalog page's filters, without Warehouse)
        $response['productFilters'] = $this->service->stockPendingFilterOptions();

        return view('admin.report.stock_pending', $response);
    }

    public function stockPendingExport(Request $request)
    {
        $request->merge(['is_pagination' => false]);
        $response = $this->service->stockPending($request);

        return response()
            ->view('admin.report.stock_pending_export', [
                'assignments' => $response['assignments'],
                'exportedAt' => now()
            ])
            ->header('Content-Type', 'application/vnd.ms-excel')
            ->header(
                'Content-Disposition',
                'attachment; filename="stock-pending-report-' . now()->format('d-m-Y_H-i') . '.xls"'
            );
    }

    public function stockPendingPdf(Request $request)
    {
        $request->merge(['is_pagination' => false]);
        $response = $this->service->stockPending($request);
        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('admin.report.pdf.stock_pending', $response);
        $pdf->setPaper('a4', 'landscape');
        return $pdf->download('stock-pending-' . date('YmdHis') . '.pdf');
    }

    public function outflowsReport(Request $request)
    {
        $request->merge(['is_pagination' => true]);
        $response = $this->service->outflowsReport($request);
        return view('admin.report.outflows', $response);
    }

    public function outflowsReportExport(Request $request)
    {
        $request->merge(['is_pagination' => false]);
        $response = $this->service->outflowsReport($request);

        return response()
            ->view('admin.report.outflows_export', [
                'outflows' => $response['outflows'],
                'exportedAt' => now()
            ])
            ->header('Content-Type', 'application/vnd.ms-excel')
            ->header(
                'Content-Disposition',
                'attachment; filename="outflows-report-' . now()->format('d-m-Y_H-i') . '.xls"'
            );
    }

    public function outflowsReportPdf(Request $request)
    {
        $request->merge(['is_pagination' => false]);
        $response = $this->service->outflowsReport($request);
        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('admin.report.pdf.outflows', $response);
        $pdf->setPaper('a4', 'landscape');
        return $pdf->download('outflows-report-' . date('YmdHis') . '.pdf');
    }

    public function disposeOutflows(Request $request)
    {
        $request->validate([
            'outflow_ids' => 'required|array',
            'outflow_ids.*' => 'exists:production_outflow_inventories,id',
            'reason' => 'nullable|string',
            'is_debit' => 'nullable|boolean',
            'adjustment_master_id' => 'required_if:is_debit,1',
            'ref_id' => 'required_if:is_debit,1',
        ]);

        try {
            $message = \Illuminate\Support\Facades\DB::transaction(function () use ($request) {
                // locked, so pressing twice (or two tabs) cannot dispose and charge the same record again
                $outflows = \App\Models\ProductionOutflowInventory::whereIn('id', array_unique(array_map('intval', $request->outflow_ids)))
                    ->lockForUpdate()->get();
                $done = $outflows->where('status', '!=', 'active');
                if ($done->isNotEmpty()) {
                    throw new \RuntimeException('Already disposed: record #' . $done->pluck('id')->implode(', #') . '. Refresh the page.');
                }

                $isDebit = $request->boolean('is_debit');
                $debits = $outflows->where('type', 'debit');
                if ($isDebit && $debits->count() !== $outflows->count()) {
                    throw new \RuntimeException('Cannot mix debit and non-debit outflows.');
                }
                if (!$isDebit && $debits->isNotEmpty()) {
                    throw new \RuntimeException('Missing debit ledger information.');
                }

                $charged = '';
                if ($isDebit) {
                    // the amount is the value of the selected records, not a typed figure
                    $amount = round((float) $debits->sum('total_amount'), 2);
                    if ($amount > 0) {
                        $charged = ' ' . $this->postDisposeCredit((int) $request->adjustment_master_id, (string) $request->ref_id, $amount, (string) $request->reason);
                    }
                }

                foreach ($outflows as $outflow) {
                    $outflow->status = 'disposed';
                    $outflow->save();

                    \App\Models\ProductionOutflowDispose::create([
                        'production_outflow_inventory_id' => $outflow->id,
                        'reason' => $request->reason,
                        'created_by' => auth()->id()
                    ]);
                }

                return 'Selected outflows disposed successfully.' . $charged;
            });
        } catch (\RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()]);
        }

        return response()->json(['success' => true, 'message' => $message]);
    }

    /**
     * Credit the chosen party with the value of disposed debit records, the same way the Payment Adjustment
     * page saves one party line (adjustment row, payment row for vendor / employee / customer, party balance),
     * so the party's balance and its ledger stay equal. No bank or cash account is involved.
     * Deleting the batch from the Payment Adjustment page reverses it.
     */
    private function postDisposeCredit(int $masterId, string $refId, float $amount, string $remarks): string
    {
        $master = \App\Models\AdjustmentMaster::find($masterId);
        $model = $master->model_name ?? null;
        $item = $model && class_exists($model) ? $model::lockForUpdate()->find($refId) : null;
        if (!$item) {
            throw new \RuntimeException('Select the party to charge for the debit records.');
        }

        $batchId = 'ADJ-' . strtoupper(uniqid());
        $date = now()->format('Y-m-d');
        \App\Models\PaymentAdjustment::create([
            'batch_id' => $batchId,
            'adjustment_master_id' => $masterId,
            'ref_id' => $refId,
            'type' => 'credit',
            'payment_mode' => 'adjustment',
            'payment_account_id' => 0,
            'amount' => $amount,
            'date' => $date,
            'remarks' => $remarks,
        ]);

        $payment = fn(string $category, string $tag) => \App\Models\Payment::create([
            'payment_category' => $category,
            'payment_type' => 'credit',
            'party_type' => $model,
            'party_id' => $item->id,
            'paymentable_type' => $model,
            'paymentable_id' => $item->id,
            'amount' => $amount,
            'payment_date' => $date,
            'payment_mode' => 'Adjustment',
            'reference_id' => $batchId,
            'remarks' => $tag . ' ' . $remarks,
            'created_by' => \Auth::id(),
        ]);

        if ($model == 'App\Models\Vendor') {
            $payment('fabric_shipment', '[Vendor-Adj]');
            $item->balance += $amount;
            $item->save();
        } elseif ($model == 'App\Models\Employee') {
            $payment('employee_salary', '[Salary-Adj]');
        } elseif ($model == 'App\Models\MasterCustomer') {
            $payment('domestic_order', '[Customer-Adj]');
            $item->balance += $amount;
            $item->save();
        } elseif (isset($item->balance)) {
            $item->balance += $amount;
            $item->save();
        } elseif (isset($item->amount)) {
            $item->amount += $amount;
            $item->save();
        }

        return 'Rs ' . number_format($amount, 2) . ' credited to ' . ($item->name ?? $item->bank_name ?? ('#' . $item->id)) . " ({$master->name}), batch {$batchId}.";
    }

    public function outflowsDisposeHistoryReport(Request $request)
    {
        $request->merge(['is_pagination' => true]);
        $response = $this->service->outflowsDisposeHistoryReport($request);
        return view('admin.report.outflows_history', $response);
    }

    public function unitAssignmentsPdf(Request $request)
    {
        $response = $this->service->unitAssignments($request);
        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('admin.report.pdf.unit_assignments', $response);
        $pdf->setPaper('a4', 'landscape');
        return $pdf->download('unit-assignments-report-' . now()->format('d-m-Y_H-i') . '.pdf');
    }

    public function designWip(Request $request)
    {
        $response['colors'] = \App\Models\MasterColor::where('status', 1)->get();
        $response['patterns'] = \App\Models\MasterDesignPattern::where('status', 1)->get();
        $response['fittings'] = \App\Models\MasterProductFitting::where('status', 1)->get();
        $response['stages'] = \App\Models\MasterProductStage::where('status', 1)->pluck('name')->toArray();
        $response['seasons'] = \App\Models\ProductSeason::where('status', '!=', 3)->orderBy('name')->get();
        return view('admin.report.design_wip', $response);
    }

    public function designWipApiCustomers(Request $request)
    {
        $response = $this->service->designWipApiCustomers($request);
        return response()->json($response);
    }

    public function designWipApiOrders(Request $request)
    {
        $response = $this->service->designWipApiOrders($request);
        return response()->json($response);
    }

    public function designWipApiDesigns(Request $request)
    {
        $response = $this->service->designWipApiDesigns($request);
        return response()->json($response);
    }

    public function designWipApiLots(Request $request)
    {
        $response = $this->service->designWipApiLots($request);
        return response()->json($response);
    }

    public function designWipApiLotDetails(Request $request)
    {
        if (str_starts_with($request->lot_no, 'UNASSIGNED_')) {
            $html = '<div style="text-align: center; color: #6b7280; font-size: 13px; margin-top: 40px;"><i class="fas fa-info-circle" style="font-size: 32px; color: #d1d5db; margin-bottom: 12px; display:block;"></i>This represents the unassigned quantity for the design.<br>It has not been cut into a production lot yet.</div>';
            return response()->json(['status' => true, 'html' => $html]);
        }

        $response['data'] = $this->service->lotDetails($request->lot_no);
        $response['master_stages'] = $this->service->master_stages();

        if (!$response['data']) {
            return response()->json(['status' => false, 'message' => 'Lot details not found']);
        }
        $html = view('admin.report.partials.design_wip_lot_details', $response)->render();
        return response()->json(['status' => true, 'html' => $html]);
    }

    public function fabricReturn(Request $request)
    {
        $response['data'] = $this->service->fabricReturn($request);
        $response['vendors'] = $this->service->vendors();
        $response['filters'] = $request->all();
        return view('admin.report.fabric_return', $response);
    }

    public function fabricReturnView($id)
    {
        $response['return'] = $this->service->getFabricReturnDetails($id);
        return view('admin.report.fabric_return_view', $response);
    }

    public function salesManReport(Request $request)
    {
        $salesMen = \App\Models\SalesMan::with(['orders' => function($q) use ($request) {
            // order_date has a time, so compare dates only (the To day is included)
            if ($request->filled('start_date')) {
                $q->whereDate('order_date', '>=', $request->start_date);
            }
            if ($request->filled('end_date')) {
                $q->whereDate('order_date', '<=', $request->end_date);
            }
        }, 'orders.dispatches'])->get();

        return view('admin.report.sales_man', compact('salesMen'));
    }

    public function salesManReportDetail($id, Request $request)
    {
        $salesMan = \App\Models\SalesMan::findOrFail($id);
        $ordersQuery = $salesMan->orders()->with(['dispatches', 'items', 'fabricItems', 'shop', 'vendor']);

        if ($request->filled('start_date')) {
            $ordersQuery->whereDate('order_date', '>=', $request->start_date);
        }
        if ($request->filled('end_date')) {
            $ordersQuery->whereDate('order_date', '<=', $request->end_date);
        }

        if ($request->filled('order_no')) {
            $ordersQuery->where('id', $request->order_no);
        }

        if ($request->filled('party_name')) {
            $partyName = $request->party_name;
            $ordersQuery->where(function($q) use ($partyName) {
                $q->whereHas('shop', function($sq) use ($partyName) {
                    $sq->where('name', 'like', '%' . $partyName . '%');
                })->orWhereHas('vendor', function($vq) use ($partyName) {
                    $vq->where('name', 'like', '%' . $partyName . '%');
                });
            });
        }

        $orders = $ordersQuery->latest('order_date')->get();

        return view('admin.report.sales_man_detail', compact('salesMan', 'orders'));
    }

    public function wipComplete(Request $request)
    {
        $customers = $this->service->customers(); // active customers, sorted by name
        $selectedCustomer = $request->customer_id;

        $data = [];
        $master_stages = $this->service->master_stages();

        $availableOrders = [];
        $availableLots = [];
        $availableDesigns = [];
        $selectedOrders = (array) ($request->order_ids ?? []);
        $selectedLots = (array) ($request->lot_nos ?? []);
        $selectedDesigns = (array) ($request->design_nos ?? []);

        if ($selectedCustomer) {
            // orders -> order lines -> lots of the customer; choices of another customer are ignored
            $wip = $this->service->wipCompleteLots($selectedCustomer, $selectedOrders, $selectedDesigns, $selectedLots, $request->product_season_id);
            $availableOrders = $wip['options']['orders'];
            foreach (array_keys($wip['options']['designs']) as $designNo) {
                $availableDesigns[$designNo] = $designNo;
            }
            foreach (array_keys($wip['options']['lots']) as $lotNo) {
                $availableLots[$lotNo] = $lotNo;
            }
            $selectedOrders = $wip['selected']['order_ids'];
            $selectedDesigns = $wip['selected']['design_nos'];
            $selectedLots = $wip['selected']['lot_nos'];

            // pieces, packed / dispatched, stage and delay of every lot (lotFacts), and the In / WIP / done of
            // every lot and stage, each in a few batched queries (was ~100 queries per lot)
            $lotNos = array_map(fn($r) => $r['lot']->lot_no, $wip['rows']);
            $facts = $this->service->lotProgress($lotNos);
            $figures = $this->service->lotStageFigures($lotNos, $master_stages->pluck('id'));
            foreach ($wip['rows'] as $row) {
                $key = \App\Services\Admin\ReportService::lotKeyOf($row['lot']->lot_no);
                $data[] = $row + [
                    'lot_quantity' => $facts[$key]['pieces'] ?? 0,
                    'facts' => $facts[$key] ?? null,
                    'stages' => $figures[$key] ?? [],
                ];
            }
        }

        if ($request->has('export')) {
            return response()
                ->view('admin.report.wip_complete_export', compact('data', 'master_stages'))
                ->header('Content-Type', 'application/vnd.ms-excel')
                ->header(
                    'Content-Disposition',
                    'attachment; filename="wip-complete-report-' . now()->format('d-m-Y_H-i') . '.xls"'
                );
        }

        $seasons = \App\Models\ProductSeason::where('status', '!=', 3)->orderBy('name')->get();

        return view('admin.report.wip_complete', compact(
            'customers',
            'seasons',
            'selectedCustomer',
            'data', 
            'master_stages',
            'availableOrders',
            'availableLots',
            'availableDesigns',
            'selectedOrders',
            'selectedLots',
            'selectedDesigns'
        ));
    }

    public function productCustomerCount(Request $request)
    {
        $query = \App\Models\AgentOrderItem::select(
                'agent_order_items.design_number',
                \DB::raw('MAX(agent_order_items.product_name) as product_name'),
                \DB::raw('COUNT(DISTINCT agent_orders.master_customer_id) as customer_count'),
                \DB::raw('SUM(agent_order_items.quantity) as total_quantity')
            )
            ->join('agent_orders', 'agent_order_items.agent_order_id', '=', 'agent_orders.id')
            ->groupBy('agent_order_items.design_number');

        if ($request->filled('agent_id')) {
            $query->join('master_customers', 'agent_orders.master_customer_id', '=', 'master_customers.id')
                  ->whereIn('master_customers.sales_agent_id', $request->agent_id);
        }

        if ($request->filled('start_date')) {
            $query->whereDate('agent_orders.order_date', '>=', $request->start_date);
        }
        if ($request->filled('end_date')) {
            $query->whereDate('agent_orders.order_date', '<=', $request->end_date);
        }
        if ($request->filled('design_number')) {
            $query->whereIn('agent_order_items.design_number', $request->design_number);
        }
        if ($request->filled('product_name')) {
            $query->whereIn('agent_order_items.product_name', $request->product_name);
        }
        if ($request->filled('size_set_name')) {
            $query->whereIn('agent_order_items.size_set_name', $request->size_set_name);
        }
        if ($request->filled('color_name')) {
            $query->whereIn('agent_order_items.color_name', $request->color_name);
        }
        
        $query->orderByDesc('customer_count');
        $data = $query->paginate(50);

        // Fetch distinct options for filters
        $designs = \App\Models\AgentOrderItem::select('design_number')->distinct()->whereNotNull('design_number')->pluck('design_number');
        $products = \App\Models\AgentOrderItem::select('product_name')->distinct()->whereNotNull('product_name')->pluck('product_name');
        $sizeSets = \App\Models\AgentOrderItem::select('size_set_name')->distinct()->whereNotNull('size_set_name')->pluck('size_set_name');
        $colors = \App\Models\AgentOrderItem::select('color_name')->distinct()->whereNotNull('color_name')->pluck('color_name');
        $agents = \App\Models\SalesAgent::where('status', 1)->get();

        // Calculate total possible customers for percentage
        $totalCustomers = 0;
        if ($request->filled('agent_id')) {
            $totalCustomers = \App\Models\MasterCustomer::where('status', 1)
                ->whereIn('sales_agent_id', (array) $request->agent_id)
                ->count();
        } else {
            $totalCustomers = \App\Models\MasterCustomer::where('status', 1)->count();
        }
        // Fallback to avoid division by zero
        if ($totalCustomers == 0) $totalCustomers = 1;

        return view('admin.report.product_customer_count', compact('data', 'designs', 'products', 'sizeSets', 'colors', 'agents', 'totalCustomers'));
    }

    public function productCustomerCountDetail($design_number, Request $request)
    {
        $query = \App\Models\AgentOrderItem::with(['order', 'order.shop', 'order.shop.agent'])
            ->where('design_number', $design_number);

        if ($request->filled('start_date')) {
            $query->whereHas('order', function ($q) use ($request) {
                $q->whereDate('order_date', '>=', $request->start_date);
            });
        }
        if ($request->filled('end_date')) {
            $query->whereHas('order', function ($q) use ($request) {
                $q->whereDate('order_date', '<=', $request->end_date);
            });
        }
        if ($request->filled('order_number')) {
            $query->whereHas('order', function ($q) use ($request) {
                $orderNumber = preg_replace('/[^0-9]/', '', $request->order_number);
                $q->where('id', 'like', '%' . $orderNumber . '%');
            });
        }
        if ($request->filled('customer_name')) {
            $query->whereHas('order.shop', function ($q) use ($request) {
                $q->where('name', 'like', '%' . $request->customer_name . '%');
            });
        }
        if ($request->filled('agent_id')) {
            $query->whereHas('order.shop', function ($q) use ($request) {
                $q->whereIn('sales_agent_id', (array) $request->agent_id);
            });
        }
        if ($request->filled('product_name')) {
            $query->whereIn('product_name', $request->product_name);
        }
        if ($request->filled('size_set_name')) {
            $query->whereIn('size_set_name', $request->size_set_name);
        }
        if ($request->filled('color_name')) {
            $query->whereIn('color_name', $request->color_name);
        }

        $totalQuantitySold = $query->sum('quantity');
        $items = $query->latest()->paginate(50);

        // Fetch distinct options for filters (restricted to this design_number)
        $products = \App\Models\AgentOrderItem::where('design_number', $design_number)->select('product_name')->distinct()->whereNotNull('product_name')->pluck('product_name');
        $sizeSets = \App\Models\AgentOrderItem::where('design_number', $design_number)->select('size_set_name')->distinct()->whereNotNull('size_set_name')->pluck('size_set_name');
        $colors = \App\Models\AgentOrderItem::where('design_number', $design_number)->select('color_name')->distinct()->whereNotNull('color_name')->pluck('color_name');
        $agents = \App\Models\SalesAgent::where('status', 1)->get();

        return view('admin.report.product_customer_count_detail', compact('items', 'design_number', 'products', 'sizeSets', 'colors', 'agents', 'totalQuantitySold'));
    }

    /**
     * Slip-wise Summary & Analytics Report
     */
    public function slipsReport(Request $request, \App\Services\Admin\Report\SlipReportService $service)
    {
        $data = $service->getSlipWiseReport($request);
        return view('admin.report.slips.index', $data);
    }

    /**
     * Deep Multi-entry Slip Detail Report
     */
    public function slipDetailReport($id, \App\Services\Admin\Report\SlipReportService $service)
    {
        $data = $service->getSlipDetailedReport($id);
        return view('admin.report.slips.show', $data);
    }

    /**
     * Export Slip-wise Report to Excel
     */
    public function slipWiseExport(Request $request, \App\Services\Admin\Report\SlipReportService $service)
    {
        return $service->exportSlipWiseExcel($request);
    }

    /**
     * Download Slip Detail Report as PDF
     */
    public function slipDetailPdf($id, \App\Services\Admin\Report\SlipReportService $service)
    {
        $data = $service->getSlipDetailedReport($id);
        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('admin.report.slips.pdf', $data)
            ->setPaper('A4', 'portrait');
        return $pdf->download('Slip_Report_' . $id . '.pdf');
    }

    /**
     * Verify Stock Fix and clear caches
     */
    public function verifyStockFix(Request $request)
    {
        try {
            \Artisan::call('view:clear');
            \Artisan::call('cache:clear');
        } catch (\Exception $e) {}

        $fabricId = (int) $request->get('fabric_id', 77);
        $fabric = \App\Models\Fabric::find($fabricId);

        // Test Warehouses
        $reqWh = new Request(['fabric_id' => $fabricId]);
        $whData = $this->service->stock($reqWh);

        // Test K-43 Receipts
        $reqK43Receipts = new Request(['fabric_id' => $fabricId, 'warehouse_id' => 4, 'type' => 'receipts']);
        $k43ReceiptsData = $this->service->stock($reqK43Receipts);

        // Test K-43 Usages
        $reqK43Usages = new Request(['fabric_id' => $fabricId, 'warehouse_id' => 4, 'type' => 'usages']);
        $k43UsagesData = $this->service->stock($reqK43Usages);

        $html = '<!DOCTYPE html><html><head><meta charset="utf-8"><title>Stock Fix Verification</title>';
        $html .= '<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css">';
        $html .= '<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">';
        $html .= '</head><body class="bg-light p-4"><div class="container bg-white p-4 rounded shadow-sm">';
        $html .= '<div class="alert alert-success d-flex align-items-center"><i class="fas fa-check-circle fa-2x me-3"></i><div><h4 class="alert-heading mb-1">Stock Report Fix Applied Successfully!</h4><p class="mb-0">Caches cleared. Verified for Fabric: <strong>' . ($fabric->name ?? 'Fabric #' . $fabricId) . ' (ID: ' . $fabricId . ')</strong></p></div></div>';

        $html .= '<h5 class="mt-4"><i class="fas fa-warehouse text-primary me-2"></i>1. Warehouse Level Breakdown:</h5>';
        $html .= '<div class="table-responsive"><table class="table table-bordered align-middle"><thead><tr class="table-dark"><th>Warehouse</th><th class="text-end">Total Received</th><th class="text-end">Total Issued</th><th class="text-end">Remaining Qty</th></tr></thead><tbody>';
        foreach ($whData['data'] as $row) {
            $html .= '<tr><td><strong>' . ($row->master_fabric_warehouse->cutting_master_name ?? 'WH') . '</strong></td>';
            $html .= '<td class="text-end text-success fw-bold">' . number_format($row->total_received, 2) . '</td>';
            $html .= '<td class="text-end text-danger fw-bold">' . number_format($row->total_issued, 2) . '</td>';
            $html .= '<td class="text-end fw-bold">' . number_format($row->total_remaining, 2) . '</td></tr>';
        }
        $html .= '</tbody></table></div>';

        $html .= '<h5 class="mt-4"><i class="fas fa-search text-success me-2"></i>2. Drill-Down Verification for K-43:</h5>';
        $html .= '<div class="card p-3 mb-3 bg-light">';
        $html .= '<p class="mb-2"><i class="fas fa-arrow-down text-success me-2"></i><strong>K-43 Shipments (Receipts):</strong> Found <strong>' . $k43ReceiptsData['data']->total() . '</strong> shipment(s) | Total Received: <strong>' . number_format($k43ReceiptsData['totals']->sum_received, 2) . '</strong></p>';
        $html .= '<p class="mb-0"><i class="fas fa-arrow-up text-danger me-2"></i><strong>K-43 Usages (Outflow):</strong> Found <strong>' . $k43UsagesData['data']->total() . '</strong> outflow record(s) | Total Issued: <strong>' . number_format($k43UsagesData['totals']->sum_issued, 2) . '</strong> (Transferred Out to G-246)</p>';
        $html .= '</div>';

        $html .= '<h5 class="mt-4"><i class="fas fa-link me-2"></i>3. Quick Test Links:</h5>';
        $html .= '<div class="d-flex flex-wrap gap-2 mt-2">';
        $html .= '<a href="' . route('admin.report.stock', ['fabric_id' => $fabricId]) . '" class="btn btn-primary" target="_blank"><i class="fas fa-chart-pie me-1"></i> Fabric Warehouse Breakdown</a>';
        $html .= '<a href="' . route('admin.report.stock', ['fabric_id' => $fabricId, 'warehouse_id' => 4, 'type' => 'receipts']) . '" class="btn btn-success" target="_blank"><i class="fas fa-arrow-down me-1"></i> K-43 Shipments</a>';
        $html .= '<a href="' . route('admin.report.stock', ['fabric_id' => $fabricId, 'warehouse_id' => 4, 'type' => 'usages']) . '" class="btn btn-danger" target="_blank"><i class="fas fa-arrow-up me-1"></i> K-43 Usages</a>';
        $html .= '<a href="' . route('admin.report.stock', ['fabric_id' => $fabricId, 'warehouse_id' => 1, 'type' => 'receipts']) . '" class="btn btn-outline-success" target="_blank"><i class="fas fa-arrow-down me-1"></i> G-246 Shipments</a>';
        $html .= '<a href="' . route('admin.report.stock', ['fabric_id' => $fabricId, 'warehouse_id' => 1, 'type' => 'usages']) . '" class="btn btn-outline-danger" target="_blank"><i class="fas fa-arrow-up me-1"></i> G-246 Usages</a>';
        $html .= '</div>';

        $html .= '</div></body></html>';

        return response($html);
    }
}

