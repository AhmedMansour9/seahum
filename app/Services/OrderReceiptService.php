<?php

namespace App\Services;

use App\Models\Order;
use App\Utils\OrderManager;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\View;

/**
 * The 80mm thermal receipt: printed from the admin panel, and from the delivery app through the printer's computer.
 */
class OrderReceiptService
{
    private const RELATIONS = ['deliveryMan', 'customer', 'details.invoiceProductNameTranslation', 'luckyWheelGifts'];

    public function __construct(private readonly AppPromoService $appPromoService)
    {
    }

    /**
     * @param Collection<int, Order> $orders
     * @return array<string, mixed>
     */
    public function getReceiptsViewData(Collection $orders): array
    {
        $orders->loadMissing(self::RELATIONS);

        return [
            'receipts' => $orders->map(fn (Order $order) => [
                'order' => $order,
                'priceSummary' => OrderManager::getOrderTotalPriceSummary(order: $order),
            ])->all(),
            'companyName' => getWebConfig(name: 'company_name'),
            'companyPhone' => getWebConfig(name: 'company_phone'),
            'appPromotion' => $this->appPromoService->getReceiptPromotion(),
            'appCode' => file_get_contents(public_path('assets/back-end/img/seahum-app-qr.svg')),
        ];
    }

    /**
     * The receipt as a page in the receipt language, whatever language the request came in.
     */
    public function renderReceipt(Order $order): string
    {
        config(['app.rendering_language' => config('receipt_printing.receipt_language')]);
        Session::put('direction', 'rtl');

        try {
            return View::make('admin-views.order.print-receipt', [
                ...$this->getReceiptsViewData(orders: new Collection([$order])),
                'printsOnOpen' => false,
            ])->render();
        } finally {
            config(['app.rendering_language' => null]);
        }
    }
}
