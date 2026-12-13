<?php

use DigitalLabs\Sales\Models\Order;
use Webkul\Faker\Helpers\Product as ProductFaker;

use function Pest\Laravel\get;
use function Pest\Laravel\postJson;

/**
 * The shopping events a page queues for the Meta pixel and Google tag (DigitalLabs\Tracking):
 * [event, payload] pairs, in page order.
 */
function queuedEvents(string $html): array
{
    preg_match_all('/qubixTrackQueue \|\| \[\]\)\.push\(\[("[a-z_]+"), (\{.*?\})\]\);/', $html, $matches, PREG_SET_ORDER);

    return array_map(fn ($match) => [json_decode($match[1]), json_decode($match[2], true)], $matches);
}

function queuedEvent(string $html, string $event): ?array
{
    foreach (queuedEvents($html) as [$name, $payload]) {
        if ($name === $event) {
            return $payload;
        }
    }

    return null;
}

function trackedProduct(float $price = 349)
{
    return (new ProductFaker([
        'attributes' => [11 => 'price', 26 => 'guest_checkout'],
        'attribute_value' => [
            'price' => ['float_value' => $price],
            'guest_checkout' => ['boolean_value' => true],
        ],
    ]))->getSimpleProductFactory()->create();
}

it('sends the events script on every storefront page', function () {
    get('/')
        ->assertOk()
        ->assertSee('window.qubixTrackQueue = { push:', false)
        ->assertSee('window.axios?.interceptors.response.use(', false);
});

it('queues the product shown, by its sku at its price', function () {
    $product = trackedProduct(349);

    $payload = queuedEvent(get('/'.$product->url_key)->assertOk()->getContent(), 'view_item');

    expect($payload)->toEqual([
        'currency' => core()->getCurrentCurrencyCode(),
        'value' => 349.0,
        'items' => [['id' => $product->sku, 'name' => $product->name, 'price' => 349.0, 'quantity' => 1]],
    ]);
});

it('queues the search words on the search page only', function () {
    $html = get(route('shop.search.index', ['query' => '  jute bag ', 'suggest' => '0']))->assertOk()->getContent();

    expect(queuedEvent($html, 'search'))->toBe(['search_term' => 'jute bag'])
        ->and(queuedEvent(get('/')->getContent(), 'search'))->toBeNull();
});

it('queues the cart when checkout opens', function () {
    $cart = $this->createRazorpayCart();

    $item = $cart->items->first();

    $payload = queuedEvent(get(route('shop.checkout.onepage.index'))->assertOk()->getContent(), 'begin_checkout');

    expect($payload)->toEqual([
        'currency' => $cart->cart_currency_code,
        'value' => round((float) $cart->refresh()->sub_total, 2),
        'items' => [['id' => $item->sku, 'name' => $item->name, 'price' => round((float) $item->price, 2), 'quantity' => 1]],
    ]);
});

it('queues the order on its thank-you page, numbered so it counts once', function () {
    $cart = $this->createRazorpayCart();

    $cart->payment->forceFill(['method' => 'cashondelivery'])->save();

    cart()->setCart($cart->refresh());

    postJson(route('shop.checkout.onepage.orders.store'))->assertOk();

    $order = Order::where('cart_id', $cart->id)->firstOrFail();

    $item = $order->items->first();

    $payload = queuedEvent(get(route('shop.checkout.onepage.success'))->assertOk()->getContent(), 'purchase');

    expect($payload)->toEqual([
        'event_id' => 'order-'.$order->increment_id,
        'transaction_id' => (string) $order->increment_id,
        'currency' => $order->order_currency_code,
        'value' => round((float) $order->grand_total, 2),
        'shipping' => round((float) $order->shipping_amount, 2),
        'tax' => round((float) $order->tax_amount, 2),
        'items' => [['id' => $item->sku, 'name' => $item->name, 'price' => round((float) $item->price, 2), 'quantity' => 1]],
    ]);

    // The thank-you page shows once: a second visit goes to the cart, and sends nothing.
    get(route('shop.checkout.onepage.success'))->assertRedirect(route('shop.checkout.cart.index'));
});

it('answers an add to cart with the sku, which the Add to Cart event names the product by', function () {
    $product = trackedProduct();

    postJson(route('shop.api.checkout.cart.store'), ['product_id' => $product->id, 'quantity' => 2])
        ->assertOk()
        ->assertJsonPath('data.items.0.sku', $product->sku)
        ->assertJsonPath('data.items.0.product_id', $product->id);
});

it('keeps typed search words from breaking out of the script', function () {
    $html = get(route('shop.search.index', ['query' => '</script><script>alert(1)</script>', 'suggest' => '0']))
        ->assertOk()
        ->getContent();

    expect(queuedEvent($html, 'search'))->toBe(['search_term' => '</script><script>alert(1)</script>'])
        ->and($html)->not->toContain('qubixTrackQueue || []).push(["search", {"search_term":"</script>');
});
