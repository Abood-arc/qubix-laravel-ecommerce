@if ($cart = \DigitalLabs\Checkout\Facades\Cart::getCart())
    @include('tracking::event', ['event' => 'begin_checkout', 'payload' => \DigitalLabs\Tracking\Payload::cart($cart)])
@endif
