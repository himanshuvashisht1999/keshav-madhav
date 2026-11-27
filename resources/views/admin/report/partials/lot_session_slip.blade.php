{{-- One session card of the lot details page: the slip photo its unit person sent (worker app > Send Slip)
     and the admin who digitised it. $slip comes from ReportService::lotSessionSlips(); nothing shows without it. --}}
@if(!empty($slip))
    <!-- session slip -->
    <div style="display: flex; align-items: center; gap: 10px; margin-top: 10px; padding-top: 10px; border-top: 1px dashed #d1d5db;">
        @if($slip->photo_url)
            <a href="{{ $slip->photo_url }}" target="_blank" title="View full photo"
                style="flex: 0 0 72px; width: 72px; height: 72px; display: flex; align-items: center; justify-content: center; text-align: center; background: #f8fafc; border: 1px solid #e5e7eb; border-radius: 6px; overflow: hidden; color: #9ca3af; font-size: 10px; line-height: 1.3;">
                <img src="{{ $slip->photo_url }}" alt="Slip photo" loading="lazy" style="width: 100%; height: 100%; object-fit: cover;"
                    onerror="this.onerror=null; var a=this.parentNode; a.removeAttribute('href'); a.removeAttribute('title'); a.innerHTML='Photo file<br>not found';">
            </a>
        @else
            <div style="flex: 0 0 72px; width: 72px; height: 72px; display: flex; align-items: center; justify-content: center; text-align: center; background: #f8fafc; border: 1px dashed #d1d5db; border-radius: 6px; color: #9ca3af; font-size: 10px; line-height: 1.3;">
                No photo
            </div>
        @endif
        <div style="min-width: 0; font-size: 11px; line-height: 1.45;" class="text-muted">
            <div>Photo by: <strong class="text-dark">{{ $slip->sent_by ?? '-' }}</strong></div>
            @if($slip->sent_at)
                <div style="font-size: 10px;">{{ $slip->sent_at->format('d M Y, h:i A') }}</div>
            @endif
            <div style="margin-top: 3px;">Digitised by:
                @if($slip->admin)
                    <strong class="text-dark">{{ $slip->admin }}</strong>
                @else
                    <span>Not recorded</span>
                @endif
            </div>
            @if($slip->digitised_at)
                <div style="font-size: 10px;">{{ $slip->digitised_at->format('d M Y, h:i A') }}</div>
            @endif
        </div>
    </div>
    <!-- /session slip -->
@endif
