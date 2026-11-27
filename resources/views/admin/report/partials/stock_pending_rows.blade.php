@foreach($assignments as $item)
    @php 
        $qty = $item->pending_qty ?? $item->quantity ?? 0;
        $stageName = $item->to_stage->name ?? $item->from_stage->name ?? 'Cutting';
        $lotNo = $item->lot_no ?? ($item->productSet->lot_no ?? '-');
        if($type == 'cutting') {
            $stageName = 'Cutting';
            $lotNo = $item->lot_no ?? '-';
        }
        $unitPersonName = $item->getToUnitMaster->name ?? $item->stage_master_unit->name ?? '-';
    @endphp
    <tr>
        <td>{{ $item->order_type ?? '-' }}</td>
        <td>{{ $stageName }}</td>
        <td>{{ $unitPersonName }}</td>
        <td>
            {{ $lotNo }}
        </td>
        <td>{{ $item->design_number ?? '-' }}</td>
        <td>{{ $item->size_set_name ?? '-' }}</td>
        <td class="text-center">{!! seasonBadges(array_filter([$item->season_name ?? null])) !!}</td>
        {{-- day the lot was given to this unit (Production Date chosen while digitising the slip that sent it) --}}
        <td class="text-nowrap">{{ !empty($item->assign_date) ? \Carbon\Carbon::parse($item->assign_date)->format('d M Y') : '-' }}</td>
        <td class="text-right font-weight-bold">{{ number_format($qty) }} Pcs</td>
    </tr>
@endforeach
