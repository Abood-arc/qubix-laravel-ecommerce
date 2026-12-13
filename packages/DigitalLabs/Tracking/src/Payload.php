<?php

namespace DigitalLabs\Tracking;

use DigitalLabs\Checkout\Contracts\Cart;
use DigitalLabs\Product\Contracts\Product;
use DigitalLabs\Sales\Contracts\Order;

/**
 * The data each shopping event sends, in one shape for Meta and Google alike (the runtime script
 * maps it to each one's names): the currency, the value, and the items by SKU, at the prices the
 * shopper is shown.
 *
 * @phpstan-type Item array{id: string, name: string, price: float, quantity: int}
 */
final class Payload
{
    /**
     * A product page: the product at the price it shows.
     */
    public static function product(Product $product): array
    {
        $price = round((float) $product->getTypeInstance()->getProductPrices()['final']['price'], 2);

        return [
            'currency' => core()->getCurrentCurrencyCode(),
            'value' => $price,
            'items' => [self::item($product->sku, $product->name, $price, 1)],
        ];
    }

    /**
     * Checkout opened: what is in the cart, before delivery.
     */
    public static function cart(Cart $cart): array
    {
        return [
            'currency' => $cart->cart_currency_code,
            'value' => round((float) $cart->sub_total, 2),
            'items' => $cart->items
                ->map(fn ($item) => self::item($item->sku, $item->name, (float) $item->price, (int) $item->quantity))
                ->values()
                ->all(),
        ];
    }

    /**
     * An order placed. Its number is the event id, so Meta and Google count it once.
     */
    public static function order(Order $order): array
    {
        return [
            'event_id' => 'order-'.$order->increment_id,
            'transaction_id' => (string) $order->increment_id,
            'currency' => $order->order_currency_code,
            'value' => round((float) $order->grand_total, 2),
            'shipping' => round((float) $order->shipping_amount, 2),
            'tax' => round((float) $order->tax_amount, 2),
            'items' => $order->items
                ->map(fn ($item) => self::item($item->sku, $item->name, (float) $item->price, (int) $item->qty_ordered))
                ->values()
                ->all(),
        ];
    }

    /**
     * @return Item
     */
    protected static function item(?string $sku, ?string $name, float $price, int $quantity): array
    {
        return [
            'id' => (string) $sku,
            'name' => (string) $name,
            'price' => round($price, 2),
            'quantity' => $quantity,
        ];
    }
}
