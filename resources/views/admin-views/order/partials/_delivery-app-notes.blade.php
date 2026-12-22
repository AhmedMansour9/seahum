@php
    $deliveryAppNotes = $order->activityLogs
        ->where('source', 'delivery_app')
        ->whereIn('field', ['delivery_man_note', 'customer_contact_note', 'cause'])
        ->filter(fn ($log) => filled($log->new_value));
@endphp

@if($deliveryAppNotes->isNotEmpty())
    <div class="bg-section fs-12 px-12 py-10 text-dark rounded" id="delivery-app-notes">
        <div class="fw-semibold mb-2">{{ translate('notes_from_the_delivery_app') }}</div>
        <div class="d-flex flex-column gap-2">
            @foreach($deliveryAppNotes as $deliveryAppNote)
                <div>
                    <div class="text-break">{{ translate('order_activity_field_'.$deliveryAppNote->field) }}: <span class="fw-semibold">{{ $deliveryAppNote->new_value }}</span></div>
                    <div class="text-muted">{{ $deliveryAppNote->actor_name }} · {{ $deliveryAppNote->created_at->format('d M, Y h:i A') }}</div>
                </div>
            @endforeach
        </div>
    </div>
@endif
