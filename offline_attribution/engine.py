from __future__ import annotations

import json
import re
from datetime import datetime, timezone
from typing import Any


class EventValidationError(ValueError):
    pass


_CURRENCY = re.compile(r"^[A-Z]{3}$")


def _timestamp(value: Any) -> str:
    if not isinstance(value, str) or not value.strip():
        raise EventValidationError("Events require an occurred_at timestamp.")
    normalized = value.strip().replace("Z", "+00:00")
    try:
        parsed = datetime.fromisoformat(normalized)
    except ValueError as error:
        raise EventValidationError("occurred_at must be an ISO-8601 timestamp.") from error
    if parsed.tzinfo is None:
        parsed = parsed.replace(tzinfo=timezone.utc)
    return parsed.astimezone(timezone.utc).isoformat(timespec="microseconds").replace("+00:00", "Z")


def _nonnegative_integer(value: Any, field: str) -> int:
    if isinstance(value, bool) or not isinstance(value, (int, str)):
        raise EventValidationError(f"{field} must be a non-negative integer.")
    try:
        result = int(value)
    except ValueError as error:
        raise EventValidationError(f"{field} must be a non-negative integer.") from error
    if result < 0 or str(result) != str(value).strip():
        raise EventValidationError(f"{field} must be a non-negative integer.")
    return result


def _attribution_values(value: Any) -> dict[str, str | int | None]:
    if value is None:
        value = {}
    if not isinstance(value, dict):
        raise EventValidationError("attribution must be an object.")
    result: dict[str, str | int | None] = {}
    for field in ("utm_source", "utm_medium", "utm_campaign", "utm_term", "utm_content"):
        text = str(value.get(field) or "").strip()
        result[field] = text or None
    affiliate_id = value.get("affiliate_id")
    result["affiliate_id"] = int(affiliate_id) if affiliate_id not in (None, "") else None
    return result


def normalize_event(event: dict[str, Any], event_id: int) -> dict[str, Any]:
    if not isinstance(event, dict):
        raise EventValidationError("Events must be JSON objects.")
    try:
        belongs_to = int(event.get("event_id", 0))
    except (TypeError, ValueError) as error:
        raise EventValidationError("event_id must be an integer.") from error
    if belongs_to != event_id:
        raise EventValidationError("All replay events must belong to the requested event.")

    event_key = str(event.get("event_key") or "").strip()
    event_type = str(event.get("type") or "").strip()
    if not event_key or event_type not in {"click", "order", "refund", "cancel", "reactivate"}:
        raise EventValidationError("A stable event_key and supported event type are required.")

    result: dict[str, Any] = {
        "event_key": event_key,
        "event_id": event_id,
        "type": event_type,
        "occurred_at": _timestamp(event.get("occurred_at")),
    }

    if event_type == "click":
        click_id = str(event.get("click_id") or "").strip()
        if not click_id:
            raise EventValidationError("Click events require a click_id.")
        visitor_id = str(event.get("visitor_id") or "").strip()
        result.update(
            click_id=click_id,
            visitor_id=visitor_id or None,
            attribution=_attribution_values(event.get("attribution")),
        )
        return result

    order_id = str(event.get("order_id") or "").strip()
    if not order_id:
        raise EventValidationError(f"{event_type} events require an order_id.")
    result["order_id"] = order_id

    if event_type == "order":
        currency = str(event.get("currency") or "AUD").upper()
        if not _CURRENCY.fullmatch(currency):
            raise EventValidationError("Money events require a three-letter currency code.")
        visitor_id = str(event.get("visitor_id") or "").strip()
        result.update(
            visitor_id=visitor_id or None,
            currency=currency,
            gross_minor=_nonnegative_integer(event.get("gross_minor"), "gross_minor"),
            before_additions_minor=_nonnegative_integer(event.get("before_additions_minor", 0), "before_additions_minor"),
            tax_minor=_nonnegative_integer(event.get("tax_minor", 0), "tax_minor"),
            fee_minor=_nonnegative_integer(event.get("fee_minor", 0), "fee_minor"),
            products_sold=_nonnegative_integer(event.get("products_sold", 1), "products_sold"),
            attendees_registered=_nonnegative_integer(event.get("attendees_registered", 1), "attendees_registered"),
            affiliate_id=int(event["affiliate_id"]) if event.get("affiliate_id") not in (None, "") else None,
            click_id=str(event["click_id"]).strip() if event.get("click_id") else None,
            attribution=_attribution_values(event.get("attribution")),
        )
    elif event_type == "refund":
        currency = str(event.get("currency") or "AUD").upper()
        if not _CURRENCY.fullmatch(currency):
            raise EventValidationError("Money events require a three-letter currency code.")
        amount = _nonnegative_integer(event.get("amount_minor"), "amount_minor")
        if amount <= 0:
            raise EventValidationError("Refund amount must be greater than zero.")
        result.update(currency=currency, amount_minor=amount)

    return result


def _apportion(amount: int, weights: dict[str, int]) -> dict[str, int]:
    """Hamilton apportionment with stable lexical tie-breaking and exact sum."""
    denominator = sum(weights.values())
    if amount < 0 or denominator <= 0:
        raise EventValidationError("Cannot apportion an amount over empty or invalid weights.")

    allocations: dict[str, int] = {}
    remainders: dict[str, int] = {}
    allocated = 0
    for key, weight in weights.items():
        if weight < 0:
            raise EventValidationError("Apportionment weights cannot be negative.")
        base, remainder = divmod(amount * weight, denominator)
        allocations[key] = base
        remainders[key] = remainder
        allocated += base

    leftover = amount - allocated
    priority = sorted(weights, key=lambda key: (-remainders[key], key))
    for key in priority[:leftover]:
        allocations[key] += 1
    return allocations


def _empty_totals() -> dict[str, int]:
    return {
        "clicks": 0,
        "products_sold": 0,
        "attendees_registered": 0,
        "sales_total_gross_minor": 0,
        "sales_total_before_additions_minor": 0,
        "total_tax_minor": 0,
        "total_fee_minor": 0,
        "total_refunded_minor": 0,
        "total_cancelled_minor": 0,
        "net_minor": 0,
        "orders_created": 0,
        "orders_cancelled": 0,
    }


def _attribute_key(attribution: dict[str, Any]) -> str:
    return json.dumps(
        [
            attribution["utm_source"],
            attribution["utm_medium"],
            attribution["utm_campaign"],
            attribution["utm_term"],
            attribution["utm_content"],
            attribution["affiliate_id"],
        ],
        ensure_ascii=False,
        separators=(",", ":"),
    )


def _group(snapshot: dict[str, Any], attribution: dict[str, Any]) -> dict[str, Any]:
    key = _attribute_key(attribution)
    if key not in snapshot["attribution"]:
        snapshot["attribution"][key] = {
            **attribution,
            "clicks": 0,
            "orders_count": 0,
            "gross_minor": 0,
            "refunded_minor": 0,
            "cancelled_minor": 0,
            "net_minor": 0,
        }
    return snapshot["attribution"][key]


def _order_touches(
    order: dict[str, Any],
    clicks: list[dict[str, Any]],
    clicks_by_id: dict[str, dict[str, Any]],
) -> list[tuple[str, dict[str, Any]]]:
    order_position = (order["occurred_at"], order["event_key"])
    if order["visitor_id"]:
        eligible = [
            click
            for click in clicks
            if click["visitor_id"] == order["visitor_id"]
            and (click["occurred_at"], click["event_key"]) < order_position
        ]
    elif order["click_id"] and order["click_id"] in clicks_by_id:
        click = clicks_by_id[order["click_id"]]
        eligible = [click] if (click["occurred_at"], click["event_key"]) < order_position else []
    else:
        eligible = []

    if eligible:
        return [(click["event_key"], click["attribution"]) for click in eligible]
    return [(f"direct:{order['order_id']}", order["attribution"])]


def replay(event_id: int, source_events: list[dict[str, Any]]) -> dict[str, Any]:
    by_key: dict[str, dict[str, Any]] = {}
    for source_event in source_events:
        event = normalize_event(source_event, event_id)
        key = event["event_key"]
        if key in by_key and by_key[key] != event:
            raise EventValidationError(f"Conflicting payloads use event key '{key}'.")
        by_key[key] = event

    events = sorted(by_key.values(), key=lambda event: (event["occurred_at"], event["event_key"]))
    clicks: list[dict[str, Any]] = []
    clicks_by_id: dict[str, dict[str, Any]] = {}
    orders: dict[str, dict[str, Any]] = {}
    refunds: dict[str, list[dict[str, Any]]] = {}
    status_events: dict[str, list[dict[str, Any]]] = {}

    for event in events:
        if event["type"] == "click":
            clicks.append(event)
            clicks_by_id.setdefault(event["click_id"], event)
        elif event["type"] == "order":
            order_id = event["order_id"]
            if order_id in orders and orders[order_id] != event:
                raise EventValidationError(f"Conflicting order events for order '{order_id}'.")
            orders[order_id] = event
        elif event["type"] == "refund":
            refunds.setdefault(event["order_id"], []).append(event)
        else:
            status_events.setdefault(event["order_id"], []).append(event)

    snapshot: dict[str, Any] = {
        "event_id": event_id,
        "currency": None,
        "totals": _empty_totals(),
        "daily": {},
        "attribution": {},
        "affiliates": {},
    }

    def daily(date: str) -> dict[str, Any]:
        if date not in snapshot["daily"]:
            snapshot["daily"][date] = {"date": date, **_empty_totals()}
        return snapshot["daily"][date]

    for click in clicks:
        date = click["occurred_at"][:10]
        daily(date)["clicks"] += 1
        snapshot["totals"]["clicks"] += 1
        _group(snapshot, click["attribution"])["clicks"] += 1

    for order_id, order in orders.items():
        currency = order["currency"]
        if snapshot["currency"] is not None and snapshot["currency"] != currency:
            raise EventValidationError("All money events for one event must use the same currency.")
        snapshot["currency"] = currency

        order_refunds = refunds.get(order_id, [])
        refunded_minor = sum(event["amount_minor"] for event in order_refunds)
        for refund in order_refunds:
            if refund["currency"] != currency:
                raise EventValidationError(f"Refund currency does not match order '{order_id}'.")
        if refunded_minor > order["gross_minor"]:
            raise EventValidationError(f"Refunds exceed the original amount for order '{order_id}'.")

        status = status_events.get(order_id, [])
        cancelled = bool(status and status[-1]["type"] == "cancel")
        touches = _order_touches(order, clicks, clicks_by_id)
        credit_weights = {key: 1 for key, _ in touches}
        credit_minor = _apportion(order["gross_minor"], credit_weights)
        refund_clawback = _apportion(refunded_minor, credit_minor) if refunded_minor else dict.fromkeys(credit_minor, 0)
        cancel_clawback = {
            key: credit_minor[key] - refund_clawback[key] if cancelled else 0
            for key in credit_minor
        }

        order_date = order["occurred_at"][:10]
        order_day = daily(order_date)
        order_day["orders_created"] += 1
        order_day["sales_total_gross_minor"] += order["gross_minor"]
        order_day["sales_total_before_additions_minor"] += order["before_additions_minor"]
        order_day["total_tax_minor"] += order["tax_minor"]
        order_day["total_fee_minor"] += order["fee_minor"]
        snapshot["totals"]["orders_created"] += 1
        snapshot["totals"]["sales_total_gross_minor"] += order["gross_minor"]
        snapshot["totals"]["sales_total_before_additions_minor"] += order["before_additions_minor"]
        snapshot["totals"]["total_tax_minor"] += order["tax_minor"]
        snapshot["totals"]["total_fee_minor"] += order["fee_minor"]
        snapshot["totals"]["total_refunded_minor"] += refunded_minor
        snapshot["totals"]["total_cancelled_minor"] += sum(cancel_clawback.values())

        if cancelled:
            snapshot["totals"]["orders_cancelled"] += 1
        else:
            order_day["products_sold"] += order["products_sold"]
            order_day["attendees_registered"] += order["attendees_registered"]
            snapshot["totals"]["products_sold"] += order["products_sold"]
            snapshot["totals"]["attendees_registered"] += order["attendees_registered"]

        group_credit: dict[str, dict[str, Any]] = {}
        for touch_key, attribution in touches:
            if credit_minor[touch_key] == 0:
                continue
            if attribution["affiliate_id"] is None and order["affiliate_id"] is not None:
                attribution = {**attribution, "affiliate_id": order["affiliate_id"]}
            key = _attribute_key(attribution)
            group_credit.setdefault(
                key,
                {
                    "attribution": attribution,
                    "gross_minor": 0,
                    "refunded_minor": 0,
                    "cancelled_minor": 0,
                },
            )
            group_credit[key]["gross_minor"] += credit_minor[touch_key]
            group_credit[key]["refunded_minor"] += refund_clawback[touch_key]
            group_credit[key]["cancelled_minor"] += cancel_clawback[touch_key]

        for credit in group_credit.values():
            attribution = credit["attribution"]
            group = _group(snapshot, attribution)
            group["orders_count"] += 1
            group["gross_minor"] += credit["gross_minor"]
            group["refunded_minor"] += credit["refunded_minor"]
            group["cancelled_minor"] += credit["cancelled_minor"]
            group["net_minor"] += (
                credit["gross_minor"] - credit["refunded_minor"] - credit["cancelled_minor"]
            )

            affiliate_id = attribution["affiliate_id"]
            if affiliate_id is not None:
                affiliate = snapshot["affiliates"].setdefault(
                    str(affiliate_id),
                    {
                        "orders_count": 0,
                        "gross_minor": 0,
                        "refunded_minor": 0,
                        "cancelled_minor": 0,
                        "net_minor": 0,
                    },
                )
                affiliate["orders_count"] += 1
                affiliate["gross_minor"] += credit["gross_minor"]
                affiliate["refunded_minor"] += credit["refunded_minor"]
                affiliate["cancelled_minor"] += credit["cancelled_minor"]
                affiliate["net_minor"] += (
                    credit["gross_minor"] - credit["refunded_minor"] - credit["cancelled_minor"]
                )

        for refund in order_refunds:
            daily(refund["occurred_at"][:10])["total_refunded_minor"] += refund["amount_minor"]
        if cancelled and status:
            daily(status[-1]["occurred_at"][:10])["orders_cancelled"] += 1
            daily(status[-1]["occurred_at"][:10])["total_cancelled_minor"] += sum(cancel_clawback.values())

    snapshot["totals"]["net_minor"] = (
        snapshot["totals"]["sales_total_gross_minor"]
        - snapshot["totals"]["total_refunded_minor"]
        - snapshot["totals"]["total_cancelled_minor"]
    )
    if snapshot["currency"] is None:
        snapshot["currency"] = "AUD"

    for day in snapshot["daily"].values():
        day["net_minor"] = (
            day["sales_total_gross_minor"]
            - day["total_refunded_minor"]
            - day["total_cancelled_minor"]
        )

    snapshot["daily"] = dict(sorted(snapshot["daily"].items()))
    snapshot["attribution"] = dict(sorted(snapshot["attribution"].items()))
    snapshot["affiliates"] = dict(sorted(snapshot["affiliates"].items()))
    return snapshot


def canonical_json(snapshot: dict[str, Any]) -> str:
    return json.dumps(snapshot, ensure_ascii=False, sort_keys=True, separators=(",", ":"))
