<table>
    <thead>
        <tr>
            <th>Order Type</th>
            <th>Stage</th>
            <th>Unit Person Name</th>
            <th>Lot No</th>
            <th>Design No</th>
            <th>Size Set</th>
            <th>Season</th>
            <th>Assign Date</th>
            <th>Pending Quantity</th>
        </tr>
    </thead>
    <tbody>
        @php 
            $totalPending = 0;
        @endphp
        @foreach($assignments as $item)
            @php 
                $qty = $item->pending_qty ?? $item->quantity ?? 0;
                $totalPending += $qty;
                $stageName = $item->to_stage->name ?? $item->from_stage->name ?? 'Cutting';
                $lotNo = $item->lot_no ?? ($item->productSet->lot_no ?? '-');
                if(isset($type) && $type == 'cutting') {
                    $stageName = 'Cutting';
                    $lotNo = $item->lot_no ?? '-';
                }
                $unitPersonName = $item->getToUnitMaster->name ?? $item->stage_master_unit->name ?? '-';
            @endphp
            <tr>
                <td>{{ $item->order_type ?? '-' }}</td>
                <td>{{ $stageName }}</td>
                <td>{{ $unitPersonName }}</td>
                <td>{{ $lotNo }}</td>
                <td>{{ $item->design_number ?? '-' }}</td>
                <td>{{ $item->size_set_name ?? '-' }}</td>
                <td>{{ $item->season_name ?? '-' }}</td>
                <td>{{ !empty($item->assign_date) ? \Carbon\Carbon::parse($item->assign_date)->format('d M Y') : '-' }}</td>
                <td>{{ $qty }}</td>
            </tr>
        @endforeach
    </tbody>
    <tfoot>
        <tr>
            <td colspan="8">Grand Total:</td>
            <td>{{ $totalPending }}</td>
        </tr>
    </tfoot>
</table>
