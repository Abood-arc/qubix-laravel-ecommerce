<?php

namespace DigitalLabs\Tracking\Providers;

use DigitalLabs\Theme\ViewRenderEventManager;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * Shopping events (product viewed, search, add to cart, checkout, payment method, order placed) for
 * the Meta pixel and Google tag the admin adds under Custom Scripts. See tracking::runtime.
 */
class TrackingServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $this->loadViewsFrom(dirname(__DIR__).'/Resources/views', 'tracking');

        $hooks = [
            'qubix.shop.layout.body.after' => 'tracking::runtime',
            'qubix.shop.products.view.after' => 'tracking::events.product',
            'qubix.shop.checkout.onepage.header.before' => 'tracking::events.checkout',
            'qubix.shop.checkout.success.continue-shopping.after' => 'tracking::events.purchase',
        ];

        foreach ($hooks as $hook => $template) {
            Event::listen($hook, static function (ViewRenderEventManager $viewRenderEventManager) use ($template) {
                $viewRenderEventManager->addTemplate($template);
            });
        }
    }
}
