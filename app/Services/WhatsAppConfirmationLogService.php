<?php

namespace App\Services;

use App\Enums\DeliveryManAppRole;
use App\Models\DeliveryMan;
use App\Models\Order;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Posts to the staff Telegram group every time someone opens WhatsApp with the order confirmation message,
 * so the admin can follow who confirmed which order and when.
 */
class WhatsAppConfirmationLogService
{
    private const TELEGRAM_TIMEOUT_SECONDS = 5;

    public function isConfigured(): bool
    {
        return filled(config('services.telegram.bot_token')) && filled(config('services.telegram.whatsapp_chat_id'));
    }

    public function buildMessage(Order $order, DeliveryMan $sender, Carbon $sentAt): string
    {
        $role = $sender['app_role'] ?? DeliveryManAppRole::DeliveryMan;
        $senderName = trim(($sender['f_name'] ?? '').' '.($sender['l_name'] ?? ''));
        $customerName = $this->getCustomerName(order: $order);

        return implode("\n", array_filter([
            '✅ تأكيد واتساب',
            'طلب #'.$order['id'].(filled($order['external_order_id']) ? ' ('.$order['external_order_id'].')' : ''),
            'بواسطة: '.($senderName !== '' ? $senderName : '#'.$sender['id']).' — '.$this->getRoleLabel(role: $role),
            filled($customerName) ? 'العميل: '.$customerName : null,
            'الوقت: '.$sentAt->copy()->timezone(config('order_regions.timezone'))->format('d/m h:i A'),
        ]));
    }

    /**
     * A failed Telegram post must never fail the app request, so errors are only logged.
     */
    public function send(string $message): void
    {
        if (! $this->isConfigured()) {
            return;
        }

        try {
            Http::timeout(self::TELEGRAM_TIMEOUT_SECONDS)
                ->asForm()
                ->post('https://api.telegram.org/bot'.config('services.telegram.bot_token').'/sendMessage', [
                    'chat_id' => config('services.telegram.whatsapp_chat_id'),
                    'text' => $message,
                    'disable_web_page_preview' => 'true',
                ])
                ->throw();
        } catch (Throwable $exception) {
            // The exception message can carry the request URL, which holds the bot token, so only its type is logged.
            Log::warning('WhatsApp confirmation Telegram post failed', ['error' => class_basename($exception)]);
        }
    }

    private function getCustomerName(Order $order): ?string
    {
        $shippingAddress = $order['shipping_address_data'];
        if (is_string($shippingAddress)) {
            $shippingAddress = json_decode($shippingAddress);
        }

        return $shippingAddress->contact_person_name ?? null;
    }

    private function getRoleLabel(DeliveryManAppRole $role): string
    {
        return match ($role) {
            DeliveryManAppRole::Admin => 'أدمن',
            DeliveryManAppRole::CustomerService => 'خدمة عملاء',
            DeliveryManAppRole::WarehouseSupervisor => 'مشرف مخزن',
            DeliveryManAppRole::DeliveryMan => 'مندوب',
        };
    }
}
