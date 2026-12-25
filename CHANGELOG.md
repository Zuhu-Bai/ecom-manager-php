# Changelog

## 1.1.0

- First public release.
- `search`, `view_cart`, `add_payment_info` and `add_to_wishlist` events.
- `custom()` for your own events. An unknown event name goes as a custom event, not as a page view.
- A `purchase` event is refused: the sale is counted from the order.
- The GA4 visitor and session, `gbraid` and `wbraid` go with every order and event.
