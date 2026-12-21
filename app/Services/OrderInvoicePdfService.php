<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Seller;
use App\Traits\PdfGenerator;
use Illuminate\Support\Facades\View;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;

/**
 * The order invoice PDF the admin panel downloads, also served to the delivery app so staff can send it on.
 */
class OrderInvoicePdfService
{
    use PdfGenerator;

    /**
     * @return array<string, mixed>
     */
    public function getInvoiceViewData(Order $order): array
    {
        $order->loadMissing(['seller', 'shipping', 'details.invoiceProductNameTranslation', 'luckyWheelGifts']);
        $sellerId = $order['details']->first()?->seller_id;

        return [
            'order' => $order,
            'vendor' => $sellerId ? Seller::find($sellerId) : null,
            'companyPhone' => getWebConfig(name: 'company_phone'),
            'companyEmail' => getWebConfig(name: 'company_email'),
            'companyName' => getWebConfig(name: 'company_name'),
            'companyWebLogo' => getWebConfig(name: 'company_web_logo'),
            'invoiceSettings' => getWebConfig(name: 'invoice_settings'),
        ];
    }

    /**
     * Same page settings and footer as the admin download (PdfGenerator::generatePdf), returned as bytes.
     */
    public function renderInvoicePdf(Order $order): string
    {
        $mpdf = $this->makeInvoiceMpdf();
        $mpdf->WriteHTML(View::make('admin-views.order.invoice', $this->getInvoiceViewData(order: $order))->render());

        return $mpdf->Output('', Destination::STRING_RETURN);
    }

    /**
     * One combined PDF: each order's invoice starts on its own page.
     *
     * @param iterable<Order> $orders
     */
    public function renderInvoicesPdf(iterable $orders): string
    {
        $mpdf = $this->makeInvoiceMpdf();
        $isFirst = true;
        foreach ($orders as $order) {
            if (!$isFirst) {
                $mpdf->AddPage();
            }
            $mpdf->WriteHTML(View::make('admin-views.order.invoice', $this->getInvoiceViewData(order: $order))->render());
            $isFirst = false;
        }

        return $mpdf->Output('', Destination::STRING_RETURN);
    }

    private function makeInvoiceMpdf(): Mpdf
    {
        $mpdf = new Mpdf(['default_font' => 'FreeSerif', 'mode' => 'utf-8', 'format' => [190, 250], 'autoLangToFont' => true, 'tempDir' => storage_path('app/mpdf')]);
        $mpdf->autoScriptToLang = true;
        $mpdf->autoLangToFont = true;
        $mpdf->SetHTMLFooter(self::footerHtml(requestFrom: 'admin'));

        return $mpdf;
    }

    public function getInvoiceFileName(Order $order): string
    {
        return 'order_invoice_' . $order['id'] . '.pdf';
    }
}
