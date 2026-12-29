# wp-woo-seating — Agent Operating Guide

AGPL-3.0-or-later WordPress plugin that sells places on a plan through WooCommerce. PHP rules: SOP *Stack Standards → PHP*.

## Layout

- `src/` outside `Wp/` — logic without WordPress. `src/Wp/` — asks WordPress and WooCommerce.
- `Plan` and `Place` are where things are, `Event` what is sold there, `Claim` who has a place, `State` what a visitor sees.
- `src/Wp/Claims` is the one table that decides. Its key is event and place, and every change says in one statement when it
  may happen. Never look first and write afterwards.
- `src/Wp/Cart` puts places in the cart and checks them again before the cart is shown and ordered. Its token is in the
  session, because WooCommerce's own number for a visitor changes when they sign in.
- `src/Wp/Orders` holds places before the payment and sells them after it. Both checkouts go through `take()`.
- `src/Wp/Rebooking` knows who may buy before the sale starts: last time's buyers, their old places, with a signed link.
- `src/Wp/Map` prints the plan for visitors, without any script. `src/Wp/EventsPage` is where the owner draws it.
- `src/admin/editor.ts` draws; `src/plan/plan.ts` is what it does to a plan, without the page. `assets/js` is built and
  committed.
- `tests/bootstrap.php` starts a real WordPress with a real WooCommerce on a temporary SQLite database. The gate runs the tests a second time on MariaDB (`TEST_DB_HOST`).
- `tools/ci.sh` — the gate, on a build runner lane or GitHub Actions, never on the desktop. `tools/ratchet.py` and
  `tools/test_ratchet.py` are shared, byte-identical; change them in opnsense-alloy first.

## Rules

- What the plan shows can be a moment old. Only `Claims` knows.
- A sold place has no cart (`cart` is empty), so an empty token must never match anything.
- The price is always the product's; the plan stores none. `Cart::check()` takes out a line whose product is no longer the
  one on the plan.
- The id of a place never changes and is never used again at its event: orders point at it. An event made from another
  keeps the ids, because that is how a buyer's old place is found on the new plan.
- Version stays 0.0.1 until a public release.
