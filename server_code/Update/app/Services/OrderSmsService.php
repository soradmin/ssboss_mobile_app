<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OrderedProduct;
use App\Models\Setting;
use App\Models\Store;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;

/**
 * SMS-уведомления по заказам через OsonSMS:
 * - покупателю, продавцу и операторам при оформлении;
 * - покупателю и продавцу при отмене;
 * - покупателю при смене статуса в админке.
 */
class OrderSmsService
{
    private const EXTRA_OPS_PHONES = [
        '992884189999',
    ];

    private const SITE = 'https://ssboss.shop';

    public function __construct(private readonly OsonSmsService $sms)
    {
    }

    public function notifyOrderPlaced(Order $order): void
    {
        try {
            $order->loadMissing(['user', 'address', 'guest_user']);

            $lines = OrderedProduct::with(['product_with_admin.admin'])
                ->where('order_id', $order->id)
                ->get();

            if ($lines->isEmpty()) {
                Log::warning('OrderSmsService.notifyOrderPlaced: нет позиций', [
                    'order_id' => $order->id,
                ]);
                return;
            }

            $lockKey = 'order_sms_placed_' . $order->id;
            if (!Cache::add($lockKey, 1, now()->addDay())) {
                Log::info('OrderSmsService.notifyOrderPlaced: уже отправлено', [
                    'order_id' => $order->id,
                ]);
                return;
            }

            $currency = $this->currencyLabel();
            $total = $this->formatAmount((float) ($order->total_amount ?? $this->sumLines($lines)));
            $tracking = (string) $order->order;
            $buyerPart = $this->buyerPart(
                $this->customerName($order),
                $this->customerPhoneDisplay($order)
            );
            $itemsText = $this->formatItems($lines);
            $delivery = $this->deliveryLabel($lines);
            $payment = $this->paymentLabel($order);
            $buyerLink = $this->buyerOrderUrl((int) $order->id);
            $adminLink = $this->adminOrderUrl((int) $order->id);

            $buyerPhone = $this->resolveCustomerPhone($order);
            if ($buyerPhone) {
                $msg = "SSBOSS: заказ #{$tracking} на {$total} {$currency} принят. "
                    . "Товары: {$itemsText}. Доставка: {$delivery}. Оплата: {$payment}. "
                    . "Открыть: {$buyerLink}";
                $this->safeSend($buyerPhone, $this->clip($msg, 500), 'order_placed_customer', $order->id);
            } else {
                Log::warning('OrderSmsService: нет телефона покупателя', [
                    'order_id' => $order->id,
                ]);
            }

            $opsPhones = $this->opsPhones();
            $opsMsg = "SSBOSS: новый заказ #{$tracking}. Клиент: {$buyerPart}. "
                . "Товары: {$itemsText}. Доставка: {$delivery}. Оплата: {$payment}. "
                . "Сумма: {$total} {$currency}. {$adminLink}";
            foreach ($opsPhones as $opsPhone) {
                $this->safeSend($opsPhone, $this->clip($opsMsg, 500), 'order_placed_ops', $order->id);
            }

            $byAdmin = [];
            foreach ($lines as $line) {
                $adminId = (int) ($line->product_with_admin->admin_id ?? 0);
                if ($adminId <= 0) {
                    continue;
                }
                $byAdmin[$adminId][] = $line;
            }

            foreach ($byAdmin as $adminId => $adminLines) {
                $sellerPhone = $this->resolveSellerPhone((int) $adminId);
                if (!$sellerPhone) {
                    Log::warning('OrderSmsService: нет телефона продавца (заполните WhatsApp магазина)', [
                        'order_id' => $order->id,
                        'admin_id' => $adminId,
                    ]);
                    continue;
                }

                if (in_array($sellerPhone, $opsPhones, true)) {
                    continue;
                }

                $sellerItems = $this->formatItems($adminLines);
                $sellerTotal = $this->formatAmount($this->sumLines(collect($adminLines)));
                $msg = "SSBOSS: новый заказ #{$tracking}. Клиент: {$buyerPart}. "
                    . "Товары: {$sellerItems}. Доставка: {$delivery}. Оплата: {$payment}. "
                    . "Сумма: {$sellerTotal} {$currency}. {$adminLink}";
                $this->safeSend($sellerPhone, $this->clip($msg, 500), 'order_placed_seller', $order->id);
            }
        } catch (\Throwable $e) {
            Log::error('OrderSmsService.notifyOrderPlaced failed', [
                'order_id' => $order->id ?? null,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * После отмены заказа покупателем — SMS покупателю и продавцам/операторам.
     */
    public function notifyOrderCancelled(Order $order, ?string $reason = null): void
    {
        try {
            $order->loadMissing(['user', 'address', 'guest_user']);

            $lines = OrderedProduct::with(['product_with_admin.admin'])
                ->where('order_id', $order->id)
                ->get();

            $lockKey = 'order_sms_cancelled_' . $order->id;
            if (!Cache::add($lockKey, 1, now()->addDay())) {
                Log::info('OrderSmsService.notifyOrderCancelled: уже отправлено', [
                    'order_id' => $order->id,
                ]);
                return;
            }

            $tracking = (string) $order->order;
            $buyerPart = $this->buyerPart(
                $this->customerName($order),
                $this->customerPhoneDisplay($order)
            );
            $reasonText = trim((string) $reason);
            $reasonPart = $reasonText !== '' ? " Причина: {$reasonText}." : '';
            $buyerLink = $this->buyerOrderUrl((int) $order->id);
            $adminLink = $this->adminOrderUrl((int) $order->id);

            $buyerPhone = $this->resolveCustomerPhone($order);
            if ($buyerPhone) {
                $msg = "SSBOSS: заказ #{$tracking} отменён.{$reasonPart} Подробнее: {$buyerLink}";
                $this->safeSend($buyerPhone, $this->clip($msg, 500), 'order_cancelled_customer', $order->id);
            }

            $opsPhones = $this->opsPhones();
            $opsMsg = "SSBOSS: заказ #{$tracking} отменён. Клиент: {$buyerPart}.{$reasonPart} {$adminLink}";
            foreach ($opsPhones as $opsPhone) {
                $this->safeSend($opsPhone, $this->clip($opsMsg, 500), 'order_cancelled_ops', $order->id);
            }

            if ($lines->isEmpty()) {
                return;
            }

            $byAdmin = [];
            foreach ($lines as $line) {
                $adminId = (int) ($line->product_with_admin->admin_id ?? 0);
                if ($adminId <= 0) {
                    continue;
                }
                $byAdmin[$adminId][] = $line;
            }

            foreach ($byAdmin as $adminId => $adminLines) {
                $sellerPhone = $this->resolveSellerPhone((int) $adminId);
                if (!$sellerPhone || in_array($sellerPhone, $opsPhones, true)) {
                    continue;
                }

                $msg = "SSBOSS: заказ #{$tracking} отменён клиентом. Клиент: {$buyerPart}.{$reasonPart} {$adminLink}";
                $this->safeSend($sellerPhone, $this->clip($msg, 500), 'order_cancelled_seller', $order->id);
            }
        } catch (\Throwable $e) {
            Log::error('OrderSmsService.notifyOrderCancelled failed', [
                'order_id' => $order->id ?? null,
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function notifyOrderStatusChanged(Order $order, int $statusId): void
    {
        try {
            $order->loadMissing(['user', 'address', 'guest_user']);

            $phone = $this->resolveCustomerPhone($order);
            if (!$phone) {
                Log::warning('OrderSmsService.notifyOrderStatusChanged: нет телефона покупателя', [
                    'order_id' => $order->id,
                ]);
                return;
            }

            $statusText = $this->statusLabel($statusId);
            $tracking = (string) $order->order;
            $buyerLink = $this->buyerOrderUrl((int) $order->id);
            $msg = "SSBOSS: заказ #{$tracking} — статус: {$statusText}. {$buyerLink}";

            $this->safeSend($phone, $this->clip($msg, 500), 'order_status_customer', $order->id);
        } catch (\Throwable $e) {
            Log::error('OrderSmsService.notifyOrderStatusChanged failed', [
                'order_id' => $order->id ?? null,
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function resolveCustomerPhone(Order $order): ?string
    {
        $candidates = [
            $order->user->phone ?? null,
            $order->address->phone ?? null,
        ];

        foreach ($candidates as $raw) {
            $normalized = OsonSmsService::normalizePhone($raw);
            if ($normalized) {
                return $normalized;
            }
        }

        return null;
    }

    public function resolveSellerPhone(int $adminId): ?string
    {
        $storePhone = Store::where('admin_id', $adminId)->value('whatsapp_number');
        $normalized = OsonSmsService::normalizePhone($storePhone ? (string) $storePhone : null);
        if ($normalized) {
            return $normalized;
        }

        $sitePhone = Setting::query()->value('phone');
        return OsonSmsService::normalizePhone($sitePhone ? (string) $sitePhone : null);
    }

    public function opsPhones(): array
    {
        $phones = [];

        $sitePhone = Setting::query()->value('phone');
        $normalizedSite = OsonSmsService::normalizePhone($sitePhone ? (string) $sitePhone : null);
        if ($normalizedSite) {
            $phones[] = $normalizedSite;
        }

        foreach (self::EXTRA_OPS_PHONES as $raw) {
            $normalized = OsonSmsService::normalizePhone($raw);
            if ($normalized && !in_array($normalized, $phones, true)) {
                $phones[] = $normalized;
            }
        }

        return $phones;
    }

    public function statusLabel(int $statusId): string
    {
        $map = [
            (int) Config::get('constants.orderStatus.PENDING') => 'Ожидает обработки',
            (int) Config::get('constants.orderStatus.CONFIRMED') => 'Подтверждён',
            (int) Config::get('constants.orderStatus.PICKED_UP') => 'Собран',
            (int) Config::get('constants.orderStatus.ON_THE_WAY') => 'В пути',
            (int) Config::get('constants.orderStatus.DELIVERED') => 'Доставлен',
        ];

        return $map[$statusId] ?? 'Обновлён';
    }

    private function deliveryLabel($lines): string
    {
        $pickup = (int) Config::get('constants.shippingTypeIn.PICKUP');
        foreach ($lines as $line) {
            if ((int) ($line->shipping_type ?? 0) === $pickup) {
                return 'ПВЗ (пункт выдачи)';
            }
        }
        return 'Доставка по адресу';
    }

    private function paymentLabel(Order $order): string
    {
        $paid = (int) ($order->payment_done ?? 0) === (int) Config::get('constants.status.PUBLIC');
        if ($paid) {
            return 'Оплачен';
        }

        $cod = (int) Config::get('constants.paymentMethod.CASH_ON_DELIVERY');
        if ((int) ($order->order_method ?? 0) === $cod) {
            return 'Неоплачен (при получении)';
        }

        return 'Неоплачен';
    }

    private function adminOrderUrl(int $orderId): string
    {
        return self::SITE . '/admin/orders/' . $orderId;
    }

    private function buyerOrderUrl(int $orderId): string
    {
        return self::SITE . '/user/order/' . $orderId;
    }

    private function buyerPart(string $name, string $phoneDisplay): string
    {
        $part = trim($name . ($phoneDisplay !== '' ? ", {$phoneDisplay}" : ''));
        return $part !== '' ? $part : 'клиент';
    }

    private function customerName(Order $order): string
    {
        $name = trim((string) ($order->user->name ?? ''));
        if ($name !== '') {
            return $name;
        }

        $name = trim((string) ($order->address->name ?? ''));
        if ($name !== '') {
            return $name;
        }

        return trim((string) ($order->guest_user->name ?? ''));
    }

    private function customerPhoneDisplay(Order $order): string
    {
        $phone = $this->resolveCustomerPhone($order);
        return $phone ? OsonSmsService::formatForDisplay($phone) : '';
    }

    private function formatItems($lines): string
    {
        $parts = [];
        foreach ($lines as $line) {
            $title = trim((string) ($line->product_with_admin->title ?? 'Товар'));
            $title = mb_substr($title, 0, 40);
            $qty = (int) ($line->quantity ?? 1);
            $parts[] = "{$title} x{$qty}";
        }

        return implode('; ', $parts);
    }

    private function sumLines($lines): float
    {
        $sum = 0.0;
        foreach ($lines as $line) {
            $qty = max(1, (int) ($line->quantity ?? 1));
            $sum += ((float) $line->selling * $qty)
                + (float) $line->shipping_price
                + ((float) $line->tax_price * $qty);
        }
        return $sum;
    }

    private function formatAmount(float $amount): string
    {
        if (abs($amount - round($amount)) < 0.001) {
            return (string) (int) round($amount);
        }
        return number_format($amount, 2, '.', '');
    }

    private function currencyLabel(): string
    {
        $icon = Setting::query()->value('currency_icon');
        if (is_string($icon) && trim($icon) !== '') {
            return trim($icon);
        }
        return 'с.';
    }

    private function clip(string $text, int $max): string
    {
        if (mb_strlen($text) <= $max) {
            return $text;
        }
        return mb_substr($text, 0, $max - 1) . '…';
    }

    private function safeSend(string $phone992, string $message, string $kind, int $orderId): void
    {
        $result = $this->sms->send($phone992, $message);
        if (!($result['ok'] ?? false)) {
            Log::warning('OrderSmsService SMS failed', [
                'kind' => $kind,
                'order_id' => $orderId,
                'phone' => $phone992,
                'error' => $result['error'] ?? null,
            ]);
            return;
        }

        Log::info('OrderSmsService SMS sent', [
            'kind' => $kind,
            'order_id' => $orderId,
            'phone' => $phone992,
            'msg_id' => $result['msg_id'] ?? null,
        ]);
    }
}
