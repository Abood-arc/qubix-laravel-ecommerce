{{--
    Sends the shopping events (DigitalLabs\Tracking\Payload) to the store's Meta pixel and Google tag,
    whichever are on the page. Both come from the admin's Custom JavaScript (Configure > General >
    Content > Custom Scripts); with neither there, nothing is sent.

    - Page events (product page, checkout, order placed, search) are queued by tracking::event.
    - Add to Cart and the payment method are read off the store's own requests (window.axios), so every
      card style, the product page and Buy Now count without each of them telling us.

    A module script: it runs once the page is parsed, so after the Custom JavaScript at the end of the
    page has defined fbq and gtag.
--}}
@if (request()->routeIs('shop.search.index') && is_string($term = request('query')) && trim($term) !== '')
    @include('tracking::event', ['event' => 'search', 'payload' => ['search_term' => trim($term)]])
@endif

<script type="module">
    const config = {{ Js::from([
        'currency' => core()->getCurrentCurrencyCode(),
        'cartStore' => route('shop.api.checkout.cart.store'),
        'paymentStore' => route('shop.checkout.onepage.payment_methods.store'),
    ]) }};

    const META_NAMES = {
        view_item: 'ViewContent',
        search: 'Search',
        add_to_cart: 'AddToCart',
        begin_checkout: 'InitiateCheckout',
        add_payment_info: 'AddPaymentInfo',
        purchase: 'Purchase',
    };

    const round = amount => Math.round(Number(amount) * 100) / 100;

    const meta = (event, data) => {
        if (typeof window.fbq !== 'function') {
            return;
        }

        if (event === 'search') {
            window.fbq('track', 'Search', { search_string: data.search_term });

            return;
        }

        const params = {
            content_type: 'product',
            content_ids: data.items.map(item => item.id),
            contents: data.items.map(item => ({ id: item.id, quantity: item.quantity, item_price: item.price })),
            num_items: data.items.reduce((sum, item) => sum + item.quantity, 0),
            currency: data.currency,
            value: data.value,
        };

        if (data.event_id) {
            window.fbq('track', META_NAMES[event], params, { eventID: data.event_id });
        } else {
            window.fbq('track', META_NAMES[event], params);
        }
    };

    const google = (event, data) => {
        if (typeof window.gtag !== 'function') {
            return;
        }

        if (event === 'search') {
            window.gtag('event', 'search', { search_term: data.search_term });

            return;
        }

        const params = {
            currency: data.currency,
            value: data.value,
            items: data.items.map(item => ({
                item_id: item.id,
                item_name: item.name,
                price: item.price,
                quantity: item.quantity,
            })),
        };

        for (const key of ['transaction_id', 'shipping', 'tax', 'payment_type']) {
            if (data[key] !== undefined) {
                params[key] = data[key];
            }
        }

        window.gtag('event', event, params);
    };

    const track = (event, data) => {
        const full = { currency: config.currency, items: [], ...data };

        // An order is counted once, even if its thank-you page is somehow shown again.
        if (event === 'purchase') {
            const key = 'qubix-tracked-' + full.event_id;

            try {
                if (localStorage.getItem(key)) {
                    return;
                }

                localStorage.setItem(key, '1');
            } catch (error) {}
        }

        for (const send of [meta, google]) {
            try {
                send(event, full);
            } catch (error) {}
        }
    };

    const pathOf = url => {
        try {
            return new URL(url, window.location.href).pathname;
        } catch (error) {
            return '';
        }
    };

    const bodyOf = data => {
        if (data instanceof FormData) {
            return Object.fromEntries(data);
        }

        if (typeof data === 'string') {
            try {
                return JSON.parse(data);
            } catch (error) {
                return {};
            }
        }

        return data || {};
    };

    const cartItems = cart => (cart.items || []).map(item => ({
        id: item.sku,
        name: item.name,
        price: round(item.price),
        quantity: Number(item.quantity),
    }));

    // Sent once a page: a shopper trying both payment methods is one checkout, not two.
    let paymentSent = false;

    window.axios?.interceptors.response.use(response => {
        try {
            const request = response.config || {};

            if ((request.method || '').toLowerCase() !== 'post') {
                return response;
            }

            const path = pathOf(request.url);
            const body = bodyOf(request.data);

            if (path === pathOf(config.cartStore) && response.data?.data?.items) {
                const item = response.data.data.items.find(item => String(item.product_id) === String(body.product_id));

                if (item) {
                    const quantity = parseInt(body.quantity, 10) || 1;
                    const price = round(item.price);

                    track('add_to_cart', {
                        value: round(price * quantity),
                        items: [{ id: item.sku, name: item.name, price, quantity }],
                    });
                }
            }

            if (path === pathOf(config.paymentStore) && response.data?.cart && ! paymentSent) {
                paymentSent = true;

                track('add_payment_info', {
                    value: round(response.data.cart.grand_total),
                    payment_type: body.payment?.method,
                    items: cartItems(response.data.cart),
                });
            }
        } catch (error) {}

        return response;
    });

    // Send what the page queued, and from now on send at once.
    const queued = Array.isArray(window.qubixTrackQueue) ? window.qubixTrackQueue : [];

    window.qubixTrackQueue = { push: ([event, data]) => track(event, data) };

    queued.forEach(([event, data]) => track(event, data));
</script>
