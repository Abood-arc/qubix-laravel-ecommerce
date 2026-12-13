@include('tracking::event', ['event' => 'purchase', 'payload' => \DigitalLabs\Tracking\Payload::order($order)])
