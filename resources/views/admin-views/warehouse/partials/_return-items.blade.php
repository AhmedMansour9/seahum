@php
    use App\Enums\Warehouse\WarehouseUnit;
    use App\Models\WarehouseStock;
@endphp
<ul class="list-unstyled mb-0 d-flex flex-column gap-2">
    @foreach($items as $item)
        @php($itemQuantity = WarehouseStock::formatQuantity($item['quantity']))
        <li class="d-flex flex-wrap align-items-center gap-2">
            <span class="text-wrap" style="min-width: 8rem">{{ $item['product']?->localized_name ?? translate('deleted_product') }} — <span dir="ltr">{{ $itemQuantity }}</span> {{ WarehouseUnit::ofProduct($item['product'])->label() }}</span>
            <label class="d-inline-flex align-items-center gap-1 fs-12 text-body-light mb-0">
                {{ translate('came_back') }}
                <input type="number" form="{{ $formId }}" name="returned[{{ $item['product_id'] }}]"
                       class="form-control form-control-sm text-center" style="width: 5.5rem"
                       min="0" max="{{ $item['quantity'] }}" step="0.001" value="{{ $itemQuantity }}" required>
            </label>
        </li>
    @endforeach
</ul>
