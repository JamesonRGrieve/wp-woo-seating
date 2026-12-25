# SPDX-License-Identifier: AGPL-3.0-or-later
# Copyright (C) 2026 Jameson Grieve
"""Many visitors who want the same booth at the same moment, on a real WordPress, WooCommerce and MariaDB.

python3 checks.py <site url> <admin user>, with WP set to the wp command.
"""

import json
import os
import re
import shlex
import subprocess
import sys
import urllib.error
import urllib.parse
import urllib.request
from collections.abc import Callable
from concurrent.futures import ThreadPoolExecutor
from threading import Barrier

VISITORS = 12
CART = "/?rest_route=/wc/store/v1/cart"
CHECKOUT = "/?rest_route=/wc/store/v1/checkout"
ADDRESS = {
    "first_name": "Alex",
    "last_name": "Demo",
    "address_1": "12 Sample Street",
    "city": "Regina",
    "state": "SK",
    "postcode": "S4P 3Y2",
    "country": "CA",
}
SETUP = r"""
$product = new WC_Product_Simple();
$product->set_name('Booth');
$product->set_regular_price('120');
$product->set_virtual(true);
$booth = $product->save();
$place = ['x' => 10, 'y' => 10, 'width' => 5, 'height' => 5, 'product' => $booth];
$places = array_map(static fn(int $at): array => ['id' => "b{$at}", 'name' => "B{$at}"] + $place, range(1, 9));
$event = SeatMap\Wp\Events::save(0, 'Fair', ['word' => 'Booth', 'plan' => ['places' => $places]]);
update_option('woocommerce_coming_soon', 'no');
update_option('woocommerce_default_country', 'CA:SK');
update_option('woocommerce_bacs_settings', ['enabled' => 'yes', 'title' => 'Bank transfer']);
wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_name' => 'fair', 'post_title' => 'Fair',
    'post_content' => "[seatmap id={$event}]"]);
echo $event;
"""


class Visitor:
    """One person's browser, with its own cookies and so its own cart."""

    def __init__(self, site: str, event: str) -> None:
        """Start with an empty cart."""
        self.site = site
        self.event = event
        self.opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor())

    def ask(self, path: str, data: bytes | None = None, headers: dict[str, str] | None = None) -> tuple[int, str, str]:
        """GET an address or POST to it: the status, the page, and the token WooCommerce wants with the next POST."""
        request = urllib.request.Request(self.site + path, data, headers or {})
        try:
            with self.opener.open(request, timeout=120) as answer:
                return answer.status, answer.read().decode(), answer.headers.get("Nonce") or ""
        except urllib.error.HTTPError as answer:
            return answer.code, answer.read().decode(), ""

    def choose(self, place: str, code: str = "") -> None:
        """Send the plan with one place ticked, and the code of a private link if there is one."""
        form = {"seatmap_event": self.event, "seatmap_places[]": place, "seatmap_code": code}
        self.ask("/", urllib.parse.urlencode(form).encode())

    def places(self) -> list[str]:
        """Read which places the cart holds."""
        return re.findall(r'"value":"(B\d)"', self.ask(CART)[1])

    def nonce(self) -> str:
        """Get the token for a checkout; a real page has it long before the button is pressed."""
        return self.ask(CART)[2]

    def pay(self, nonce: str) -> tuple[int, str]:
        """Send the block checkout, to be paid by bank transfer."""
        order = {"billing_address": ADDRESS | {"email": "alex@example.com"}, "payment_method": "bacs"}
        headers = {"Content-Type": "application/json", "Nonce": nonce}
        status, text, _ = self.ask(CHECKOUT, json.dumps(order).encode(), headers)
        return status, text


def together[T](jobs: list[Callable[[], T]]) -> list[T]:
    """Do everything at the same moment."""
    start = Barrier(len(jobs))

    def run(job: Callable[[], T]) -> T:
        start.wait()
        return job()

    with ThreadPoolExecutor(len(jobs)) as pool:
        return list(pool.map(run, jobs))


class Checks:
    """The site and what went wrong so far."""

    def __init__(self, site: str) -> None:
        """Make the shop."""
        self.failed = 0
        self.site = site
        self.event = self.wp("eval", SETUP)

    def wp(self, *args: str) -> str:
        """Run a wp command."""
        done = subprocess.run([*shlex.split(os.environ["WP"]), *args], capture_output=True, text=True, check=False)
        if done.returncode:
            sys.exit(f"wp {args[0]}: {done.stderr}")
        return done.stdout.strip()

    def check(self, what: str, *, passed: bool, found: object = "") -> None:
        """Report one check."""
        self.failed += not passed
        print(f"ok    {what}" if passed else f"FAIL  {what}\n      found: {str(found)[:600]}")

    def visitors(self) -> list[Visitor]:
        """Let new people in."""
        return [Visitor(self.site, self.event) for _ in range(VISITORS)]

    def owner(self, place: str) -> str:
        """Read who has a place, from the table itself."""
        return self.wp("eval", f"echo wp_json_encode(SeatMap\\Wp\\Claims::of({self.event})['{place}'] ?? null);")

    def run_out(self) -> None:
        """Let the time of every cart pass."""
        self.wp("db", "query", "UPDATE wp_seatmap_claims SET until = '2020-01-01 00:00:00' WHERE cart <> ''")

    def one_cart(self) -> None:
        """Everybody clicks the same free booth."""
        people = self.visitors()
        together([lambda who=who: who.choose("b1") for who in people])
        carts = [who.places() for who in people]
        self.check("one of twelve gets the booth", passed=sorted(carts) == [[]] * 11 + [["B1"]], found=carts)

    def one_order(self, place: str) -> None:
        """Everybody has the booth in an old cart and presses the button at the same moment."""
        people = self.visitors()
        nonces: list[str] = []
        carts: list[list[str]] = []
        for who in people:
            who.choose(place)
            carts.append(who.places())
            nonces.append(who.nonce())
            self.run_out()
        self.check(f"all twelve have {place} in a cart", passed=carts == [[place.upper()]] * VISITORS, found=carts)
        jobs = [lambda who=who, nonce=nonce: who.pay(nonce) for who, nonce in zip(people, nonces, strict=True)]
        answers = together(jobs)
        sold = [text for status, text in answers if status == 200]
        self.check(f"one of twelve buys {place}", passed=len(sold) == 1, found=answers)
        refused = {(status, str(json.loads(text).get("message"))) for status, text in answers if status != 200}
        told = bool(refused) and all(status == 409 and place.upper() in why for status, why in refused)
        self.check("the others are told which booth is gone", passed=told, found=refused)
        number = re.search(r'"order_id":(\d+)', sold[0]) if sold else None
        owner = self.owner(place)
        belongs = number is not None and owner == f'{{"cart":"","until":"9999-12-31 00:00:00","order":{number[1]}}}'
        self.check("the booth belongs to the order that went through", passed=belongs, found=(owner, sold))

    def plan(self) -> None:
        """Read the page as somebody new."""
        page = self.visitors()[0].ask("/?pagename=fair")[1]
        self.check("the plan shows what is sold", passed="B2, Booth, $120.00, Sold" in page, found=page[-3000:])
        self.check("and what is free", passed="B9, Booth, $120.00, Available" in page, found=page[-3000:])

    def rebook(self) -> None:
        """Offer the booth that was sold to its buyer first, at an event made from this one."""
        made = self.wp(
            "eval",
            f"$old = SeatMap\\Wp\\Events::find({self.event});"
            "$next = SeatMap\\Wp\\Events::save(0, 'Next Fair', ['opens' => '2999-01-01 00:00:00', 'before' => $old->id,"
            " 'plan' => $old->plan->stored()]);"
            "wp_insert_post(['post_type' => 'page', 'post_status' => 'publish', 'post_name' => 'next',"
            " 'post_title' => 'Next', 'post_content' => \"[seatmap id={$next}]\"]);"
            "$order = SeatMap\\Wp\\Claims::sold($old->id)['b2']->order;"
            "echo $next, ' ', SeatMap\\Wp\\Rebooking::code($next, $order);",
        )
        event, code = made.split()
        stranger, buyer = Visitor(self.site, event), Visitor(self.site, event)
        stranger.choose("b2")
        got = stranger.places()
        self.check("nobody else gets the booth before the sale", passed=got == [], found=got)
        page = buyer.ask(f"/?pagename=next&seatmap_code={code}")[1]
        kept = "B2, Booth, $120.00, Available" in page and "B3, Booth, $120.00, Not on sale yet" in page
        self.check("the link shows the old booth as theirs", passed=kept, found=page[-3000:])
        buyer.choose("b2", code)
        buyer.choose("b3", code)
        self.check("and sells that one only", passed=buyer.places() == ["B2"], found=buyer.places())
        status, text = buyer.pay(buyer.nonce())
        self.check("the order goes through", passed=status == 200, found=text)

    def log(self) -> None:
        """Look for our plugin in the error log."""
        read = "$log = WP_CONTENT_DIR . '/debug.log'; echo is_file($log) ? file_get_contents($log) : '';"
        text = self.wp("eval", read)
        ours = [line for line in text.splitlines() if "seatmap" in line.lower() or "wp-woo-seating" in line]
        self.check("nothing of ours in the error log", passed=not ours, found=ours)


def main() -> int:
    """Run every check; 1 when one failed."""
    checks = Checks(sys.argv[1])
    checks.one_cart()
    for place in ("b2", "b3", "b4"):
        checks.one_order(place)
    checks.plan()
    checks.rebook()
    checks.log()
    print(f"{checks.failed} failed")
    return 1 if checks.failed else 0


if __name__ == "__main__":
    sys.exit(main())
