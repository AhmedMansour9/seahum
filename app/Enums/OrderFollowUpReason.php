<?php

namespace App\Enums;

/**
 * Why somebody should reach out to the customer of an order that is still waiting for confirmation.
 */
enum OrderFollowUpReason: string
{
    private const MISSED_CALLS_BEFORE_LAST_MESSAGE = 3;

    case FirstContact = 'first_contact';
    case SecondCall = 'second_call';
    case ThirdCall = 'third_call';
    case LastMessage = 'last_message';
    case NoReply = 'no_reply';
    case NoResult = 'no_result';
    case WrongNumber = 'wrong_number';

    /**
     * What the last contact asks for next; null when there is nothing left to do.
     */
    public static function afterContact(?string $lastResult, int $missedCalls): ?self
    {
        return match ($lastResult) {
            null => self::FirstContact,
            'no_answer' => match (true) {
                $missedCalls >= self::MISSED_CALLS_BEFORE_LAST_MESSAGE => self::LastMessage,
                $missedCalls === 2 => self::ThirdCall,
                default => self::SecondCall,
            },
            'whatsapp_sent' => self::isLastMessage(lastResult: $lastResult, missedCalls: $missedCalls) ? null : self::NoReply,
            'called' => self::NoResult,
            'wrong_number' => self::WrongNumber,
            default => null,
        };
    }

    public static function isLastMessage(?string $lastResult, int $missedCalls): bool
    {
        return $lastResult === 'whatsapp_sent' && $missedCalls >= self::MISSED_CALLS_BEFORE_LAST_MESSAGE;
    }

    public function getTitle(string $customerName, int $orderId): string
    {
        return match ($this) {
            self::FirstContact, self::NoReply => "📞 كلّم {$customerName}، أوردر #{$orderId}",
            self::SecondCall, self::ThirdCall => "📞 كلّم {$customerName} تاني، أوردر #{$orderId}",
            self::LastMessage => "💬 ابعت آخر رسالة لـ {$customerName}، أوردر #{$orderId}",
            self::NoResult => "✍️ سجّل نتيجة مكالمة {$customerName}، أوردر #{$orderId}",
            self::WrongNumber => "⚠️ رقم {$customerName} غلط، أوردر #{$orderId}",
        };
    }

    public function getDescription(string $waitingTime): string
    {
        return match ($this) {
            self::FirstContact => "لسه محدش كلمه، والأوردر من {$waitingTime}",
            self::SecondCall => "مردش مرة، آخر محاولة من {$waitingTime}",
            self::ThirdCall => "مردش مرتين، آخر محاولة من {$waitingTime}",
            self::LastMessage => 'مردش 3 مرات. ابعتله واتساب، ولو مردش الأوردر هيتقفل بعد يومين',
            self::NoReply => "اتبعتله واتساب من {$waitingTime} ومفيش رد متسجل",
            self::NoResult => "اتكلم من {$waitingTime} ومفيش نتيجة متسجلة",
            self::WrongNumber => 'محتاج قرار: شوف رقم تاني أو الغي الأوردر',
        };
    }
}
