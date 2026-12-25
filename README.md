# wp-woo-seating

Booth and seat maps for WooCommerce: customers pick a place on the plan of an event and pay for it like any other
product. No place is sold twice. Free, without a paid tier, adverts or notices.

## What it does

- **A plan for each event**: booths, seats or tables on a picture of your hall, or on an empty page.
- **An editor** that adds whole rows at once, moves places with the mouse or the arrow keys, and changes many together.
- **Prices from your products**: each place is sold as a WooCommerce product or variation. Change the product's price and
  the plan changes with it.
- **Every state looks different**: available, your choice, in your cart, in another cart, sold.
- **For everybody**: each place is a real checkbox, so the plan works with a keyboard and a screen reader, and without
  JavaScript.
- **A list of buyers** for each event, with a link to the order.
- **A limit** for the places in one cart, if you want one.
- **Last time's buyers first**, if you want that: they can take their old places before everybody else.

## No place is sold twice

A place is in one cart at a time, for 15 minutes. After that somebody else may take it; if nobody does, it stays with
whoever had it. When the order is placed, it is held for another hour until it is paid, and then it is sold for good. An
order that waits for a bank transfer has its places too, until you cancel it.

The database itself allows only one owner for a place, so this holds for two people who click at the same moment, for both
checkouts of WooCommerce and for a shop that runs on several servers.

- Orders nobody paid within the hour are cancelled, and their places are for sale again.
- So are the places of orders you cancel or refund, also when you refund only some lines.
- If a payment arrives after its place went to somebody else, the order gets a note and you get an email.

## How to use it

1. Make a product for each kind of place, such as "Booth 3 × 3 m".
2. Go to *Seat maps → Add an event*. Choose a picture of the hall if you have one.
3. Add places: a first name such as A1, the number of rows and how many are in each. Choose them, pick their product, and
   move them where they belong. A place without a product, such as a stage, is only drawn.
4. Put the shortcode shown above the plan on a page: `[seatmap id=12]`.

A product that is on a plan can't be bought without a place any more. Places that are sold can't be removed from the plan.

If a page cache keeps the page with the plan, visitors may see a place as available that is gone. They hear so when they
choose it. Leave that page out of the cache to spare them that.

## Last time's buyers first

1. Open last time's event and press *Make the next event from this one*. The new event has the same places.
2. Set *On sale from*, and choose the page with the plan. Save.
3. Send each buyer in the list *Links for the buyers of the event before* their own link.

Until the sale starts, the plan shows everybody when it does, and only somebody with a link can buy: the places they had,
and no others. After that, whatever they didn't take is for sale like the rest. A place you refunded at the event before
isn't offered again. The plugin doesn't send the links itself, and whoever has a link can use it.

*On sale from* also works alone: then nobody can buy until that moment.

The links stop working when the secret keys (salts) in `wp-config.php` change; the list then shows new ones.

## For developers

- `seatmap_cart_seconds` (900): how long a place stays in a cart.
- `seatmap_order_seconds` (3600): how long an order can take to be paid.
- The colours are CSS variables on `.seatmap`, such as `--seatmap-free`.

## Requirements

WordPress 7.0, WooCommerce and PHP 8.3 or newer.

## Licence

AGPL-3.0-or-later
