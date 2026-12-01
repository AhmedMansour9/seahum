@if($freeGifts->isNotEmpty())
    <div class="p-12 p-sm-20 bg-section rounded mt-3" id="order-free-gifts">
        <h4 class="mb-1">{{ translate('free_gifts') }}</h4>
        <p class="fs-12 mb-3">{{ translate('pack_these_free_gifts_with_the_order_they_are_not_charged') }}</p>
        <div class="d-flex flex-column gap-2">
            @foreach($freeGifts as $freeGift)
                <div class="d-flex align-items-center gap-3">
                    <div class="flex-grow-1 min-w-0">
                        <div class="fw-semibold text-dark text-truncate">{{ $freeGift->name }}</div>
                        <div class="fs-12 text-muted">{{ translate('order_free_gift_source_'.$freeGift->source) }}</div>
                    </div>
                    <span class="badge badge-success text-bg-success">{{ translate('free_gift') }}</span>
                </div>
            @endforeach
        </div>
    </div>
@endif
