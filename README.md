# Ecom Manager for PHP and Laravel

Send your COD orders to Ecom Manager **from your own server**. You get the order book, the courier risk check, AI confirmation calls and SMS. Meta, TikTok and GA4 also get the customer's details from the server, so the match quality stays high even when ad blockers or iPhone privacy stop the browser pixel.

- No dependencies. PHP 7.4+.
- It never throws. A network problem never breaks your checkout.
- It works on plain PHP, Laravel, CodeIgniter, Symfony, Yii and custom code.

## 1. Get your key

Go to **Ecom Manager → Install → For developers — server API key**. Copy it into your server's `.env`:

```
ECOM_MANAGER_API_KEY=your-server-api-key
```

The key is **secret**. Keep it on the server only. Never put it in HTML or JavaScript.

## 2a. Laravel

```
composer require ecommanager/ecom-manager
```

That is all the setup. The package registers itself. Its middleware runs on every `web` route and:
- keeps the ad click ids on your own domain: `_fbc` from `fbclid`, `_fbp`, `ttclid`, `gclid`, a visitor id and UTMs;
- sends a page view **after** the page has been delivered, so pages are never slower.

Send the order where your checkout saves it:

```php
use EcomManager\Sdk\Laravel\EcomManager;

$res = EcomManager::order([
    'order_id' => $order->number,          // your order number: makes retries safe
    'name'     => $order->name,
    'phone'    => $order->phone,           // 01XXXXXXXXX (+880 also fine)
    'address'  => $order->address,
    'city'     => $order->city,
    'email'    => $order->email,           // optional
    'items'    => $order->items->map(fn ($i) => [
        'id' => $i->sku, 'name' => $i->name, 'qty' => $i->qty, 'price' => $i->price,
    ])->all(),
    'total'    => $order->total,           // including delivery charge
]);

if ($res->badPhone()) {
    return back()->withErrors(['phone' => 'সঠিক ১১ সংখ্যার মোবাইল নম্বর দিন']);
}
// $res->ok, $res->orderId(), $res->purchaseEventId()
```

Funnel events (sent from the server to the platforms you turned on in Ecom Manager):

```php
EcomManager::eventLater('view_content', ['value' => $product->price, 'product_id' => $product->sku, 'product' => $product->name]);
EcomManager::eventLater('add_to_cart',  ['value' => $line->total]);
EcomManager::eventLater('initiate_checkout', ['value' => $cart->total]);
EcomManager::eventLater('lead');                                       // a form was sent
EcomManager::custom('Contact', [], ['meta', 'ga4']);                   // your own event; no platforms = all
```

Event names: `view_content`, `search`, `add_to_cart`, `view_cart`, `initiate_checkout`, `add_payment_info`, `add_to_wishlist` and `lead`. The Meta, TikTok and GA4 names work too. Add `product_id` (the id in your product catalog) and `product` (its name) so catalog ads can match the product.

Do not send `purchase` as an event. The sale is counted from the order. A custom name starts with a letter and has at most 32 letters, numbers, spaces, `_` or `-`.

`eventLater()` sends after the response has gone out. `event()` sends right away and returns a `Result`.

Options (`php artisan vendor:publish --tag=ecommanager-config`, or `.env`):

| .env | Default | Meaning |
|---|---|---|
| `ECOM_MANAGER_API_KEY` | — | Your server API key |
| `ECOM_MANAGER_PAGE_VIEWS` | `true` | Send page views |
| `ECOM_MANAGER_COOKIE_DOMAIN` | this host | e.g. `.myshop.com` to share ids across sub-domains |
| `ECOM_MANAGER_TRUST_PROXY` | `true` | Read the visitor IP from Cloudflare / proxy headers |
| `ECOM_MANAGER_TEST_MODE` | `false` | Test mode (see below) |
| `ECOM_MANAGER_AUTO_MIDDLEWARE` | `true` | Set to `false` to add the `ecommanager` middleware alias yourself |

## 2b. Plain PHP (or any framework)

Use Composer (`composer require ecommanager/ecom-manager`), or copy the single file `src/EcomManager.php` into your project.

```php
require 'EcomManager.php';                      // not needed with Composer
$ecom = \EcomManager\Sdk\Client::fromEnv();      // reads ECOM_MANAGER_API_KEY
$ecom->start();                                 // top of EVERY page, before any output
```

On the product page:

```php
$ecom->eventLater('view_content', ['value' => 600]);
```

In the checkout, after you have saved the order:

```php
$res = $ecom->order([
    'order_id' => 'INV-1001',
    'name' => $_POST['name'], 'phone' => $_POST['phone'], 'address' => $_POST['address'],
    'items' => [['id' => 'SKU-1', 'name' => 'Shirt', 'qty' => 1, 'price' => 600]],
    'total' => 660,
]);
```

Other frameworks: call `$ecom->capture($server, $query, $cookies)` with the framework's request data. Then add `$ecom->cookiesToSet()` to your response with `$ecom->cookieOptions()`, and call `$ecom->flush()` after the response is sent.

## Test mode

While you build, set `ECOM_MANAGER_TEST_MODE=true` (or `new Client($key, ['test_mode' => true])`). Orders and events are then checked like real ones, but they are **never saved as real orders**: no AI call, SMS, courier booking, ad-platform event or report. Each one shows in **Ecom Manager → Integration → Test log**, with which details arrived and which are missing. `$res->isTest()` is true. Remove the setting to go live.

The same page has a **connection check** that shows what has really arrived from your site.

## The result

| | |
|---|---|
| `$res->ok` | saved |
| `$res->orderId()` | Ecom Manager's order number |
| `$res->existed()` | the same `order_id` was sent before (safe retry) |
| `$res->purchaseEventId()` | give this to your browser pixel as `eventID`, so the order is counted once |
| `$res->badPhone()` | wrong mobile number |
| `$res->error` | `bad_phone`, `rate_limited`, `network`, `unauthorized`, … |
| `$res->message` | readable text |

Always keep the order in your own database too. If `ok` is false because of `network`, send it again later with the same `order_id`.

## Turning on Meta / TikTok / GA4

In **Ecom Manager → Tracking**, paste your Pixel ID and Conversions API token (and/or TikTok, GA4). Choose when the Purchase goes out: when the order is placed, when it is confirmed, or when it is delivered. The log on that page shows every event and what the platform answered.

## Already using the browser pixel?

Keep it. Give the Purchase the same id so it is counted once:

```js
fbq('track', 'Purchase', {value: 660, currency: 'BDT'}, {eventID: '<?= $res->purchaseEventId() ?>'});
ttq.track('CompletePayment', {value: 660, currency: 'BDT'}, {event_id: '<?= $res->purchaseEventId() ?>'});
```
