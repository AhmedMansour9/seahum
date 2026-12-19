<div class="mb-3 mb-sm-20 d-flex flex-wrap justify-content-between align-items-center gap-3">
    <h2 class="h1 mb-0 text-capitalize d-flex align-items-center gap-2">{{ translate('warehouse') }}</h2>
    @if($pendingReturnsCount > 0 && !Request::is('admin/warehouse/returns') && \App\Utils\Helpers::module_permission_check('warehouse'))
        <a href="{{ route('admin.warehouse.returns') }}" class="btn btn-sm btn-outline-danger">
            {{ translate('returns_to_confirm') }}
            <span class="badge badge-danger text-bg-danger rounded-pill ms-1">{{ $pendingReturnsCount }}</span>
        </a>
    @endif
</div>
