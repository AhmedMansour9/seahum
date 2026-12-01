<?php

namespace Tests\Feature;

use App\Models\OfflinePaymentMethod;
use Tests\TestCase;

/**
 * Checkout's manual payment is shown as "Online payment"; InstaPay orders need the transfer screenshot,
 * which is kept with the order for admin to check.
 */
class OnlinePaymentInstaPayProofTest extends TestCase
{
    public function test_only_instapay_methods_require_the_screenshot(): void
    {
        foreach (['InstaPay', 'Insta Pay', 'instapay', 'انستا باي', 'إنستا باي'] as $methodName) {
            $this->assertTrue((new OfflinePaymentMethod(['method_name' => $methodName]))->requiresPaymentScreenshot(), $methodName);
        }
        foreach (['Vodafone Cash', 'Bank transfer', 'فودافون كاش'] as $methodName) {
            $this->assertFalse((new OfflinePaymentMethod(['method_name' => $methodName]))->requiresPaymentScreenshot(), $methodName);
        }
    }

    public function test_checkout_rejects_an_instapay_order_without_the_screenshot_before_creating_it(): void
    {
        $controller = file_get_contents(app_path('Http/Controllers/Web/WebController.php'));
        $start = strpos($controller, 'public function getOfflinePaymentCheckoutComplete');
        $handler = substr($controller, $start, strpos($controller, 'public function', $start + 10) - $start);

        $this->assertStringContainsString("'payment_proof' => [\$method?->requiresPaymentScreenshot() ? 'required' : 'nullable', 'image'", $handler);
        $this->assertLessThan(strpos($handler, 'OrderManager::generateOrder('), strpos($handler, '$this->orderPaymentProofService->uploadImage('), 'The screenshot is uploaded before the order exists.');
        $this->assertStringContainsString("uploadedByType: 'customer'", $handler);
    }

    public function test_checkout_shows_online_payment_with_the_new_popup(): void
    {
        $paymentMethods = file_get_contents(resource_path('themes/default/web-views/seafood/partials/_checkout-payment-methods.blade.php'));
        $popupFields = file_get_contents(resource_path('themes/default/web-views/seafood/partials/_offline-payment-method-fields.blade.php'));
        $scripts = file_get_contents(resource_path('themes/default/web-views/seafood/partials/_checkout-scripts.blade.php'));

        $this->assertStringContainsString("translate('pay_online')", $paymentMethods);
        $this->assertStringContainsString('enctype="multipart/form-data"', $paymentMethods, 'The screenshot is posted with the form.');
        $this->assertStringContainsString('class="sf-copy-btn" data-copy-text="{{ $methodField[\'input_data\'] }}"', $popupFields);
        $this->assertStringContainsString('name="payment_proof"', $popupFields);
        $this->assertStringContainsString('?view=seafood_checkout&method_id=', $scripts);
        $this->assertStringContainsString("proofInput.dataset.required === '1' && !proofInput.files.length", $scripts);

        foreach (['en', 'eg'] as $locale) {
            $messages = include base_path("resources/lang/{$locale}/new-messages.php");
            $this->assertArrayHasKey('pay_online', $messages);
            $this->assertArrayHasKey('amount_to_transfer', $messages);
        }
        $this->assertSame('الدفع الأونلاين', (include base_path('resources/lang/eg/new-messages.php'))['pay_online']);
    }
}
