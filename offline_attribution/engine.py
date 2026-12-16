from __future__ import annotations

import json
from datetime import datetime, timezone
from typing import Any


class EventValidationError(ValueError):
    pass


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
    if int(event.get("event_id", 0)) != event_id:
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
        result["click_id"] = click_id
        result["attribution"] = _attribution_values(event.get("attribution"))
        return result

    order_id = str(event.get("order_id") or "").strip()
    if not order_id:
        raise EventValidationError(f"{event_type} events require an order_id.")
    result["order_id"] = order_id

    if event_type == "order":
        currency = str(event.get("currency") or "AUD").upper()
        if len(currency) != 3 or not currency.isalpha():
            raise EventValidationError("Money events require a three-letter currency code.")
        attribution = _attribution_values(event.get("attribution"))
        affiliate_id = event.get("affiliate_id")
        result.update(
            currency=currency,
            gross_minor=_nonnegative_integer(event.get("gross_minor"), "gross_minor"),
            before_additions_minor=_nonnegative_integer(event.get("before_additions_minor", 0), "before_additions_minor"),
            tax_minor=_nonnegative_integer(event.get("tax_minor", 0), "tax_minor"),
            fee_minor=_nonnegative_integer(event.get("fee_minor", 0), "fee_minor"),
            products_sold=_nonnegative_integer(event.get("products_sold", 1), "products_sold"),
            attendees_registered=_nonnegative_integer(event.get("attendees_registered", 1), "attendees_registered"),
            affiliate_id=int(affiliate_id) if affiliate_id not in (None, "") else None,
            click_id=str(event["click_id"]).strip() if event.get("click_id") else None,
            attribution=attribution,
        )
    elif event_type == "refund":
        currency = str(event.get("currency") or "AUD").upper()
        if len(currency) != 3 or not currency.isalpha():
            raise EventValidationError("Money events require a three-letter currency code.")
        amount = _nonnegative_integer(event.get("amount_minor"), "amount_minor")
        if amount <= 0:
            raise EventValidationError("Refund amount must be greater than zero.")
        result.update(currency=currency, amount_minor=amount)

    return result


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
        }
    return snapshot["attribution"][key]


def replay(event_id: int, source_events: list[dict[str, Any]]) -> dict[str, Any]:
    by_key: dict[str, dict[str, Any]] = {}
    for source_event in source_events:
        event = normalize_event(source_event, event_id)
        key = event["event_key"]
        if key in by_key and by_key[key] != event:
            raise EventValidationError(f"Conflicting payloads use event key '{key}'.")
        by_key[key] = event

    events = sorted(by_key.values(), key=lambda event: (event["occurred_at"], event["event_key"]))
    clicks: dict[str, dict[str, Any]] = {}
    orders: dict[str, dict[str, Any]] = {}
    refunds: dict[str, list[dict[str, Any]]] = {}
    status_events: dict[str, list[dict[str, Any]]] = {}

    for event in events:
        if event["type"] == "click":
            clicks.setdefault(event["click_id"], event)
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

    for event in events:
        if event["type"] != "click":
            continue
        date = event["occurred_at"][:10]
        daily(date)["clicks"] += 1
        snapshot["totals"]["clicks"] += 1
        _group(snapshot, event["attribution"])["clicks"] += 1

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

        cancelled = False
        for event in status_events.get(order_id, []):
            cancelled = event["type"] == "cancel"

        order_date = order["occurred_at"][:10]
        day = daily(order_date)
        day["orders_created"] += 1
        snapshot["totals"]["orders_created"] += 1

        if cancelled:
            day["orders_cancelled"] += 1
            snapshot["totals"]["orders_cancelled"] += 1
        else:
            for field in ("products_sold", "attendees_registered"):
                day[field] += order[field]
                snapshot["totals"][field] += order[field]
            for field in (
                "gross_minor",
                "before_additions_minor",
                "tax_minor",
                "fee_minor",
            ):
                total_field = {
                    "gross_minor": "sales_total_gross_minor",
                    "before_additions_minor": "sales_total_before_additions_minor",
                    "tax_minor": "total_tax_minor",
                    "fee_minor": "total_fee_minor",
                }[field]
                day[total_field] += order[field]
                snapshot["totals"][total_field] += order[field]

            attribution = order["attribution"]
            if order["click_id"] and order["click_id"] in clicks:
                click_attribution = clicks[order["click_id"]]["attribution"]
                attribution = {
                    key: value if value is not None else click_attribution[key]
                    for key, value in attribution.items()
                }
            if attribution["affiliate_id"] is None:
                attribution["affiliate_id"] = order["affiliate_id"]

            group = _group(snapshot, attribution)
            group["orders_count"] += 1
            group["gross_minor"] += order["gross_minor"]
            group["refunded_minor"] += refunded_minor

            affiliate_id = attribution["affiliate_id"]
            if affiliate_id is not None:
                affiliate = snapshot["affiliates"].setdefault(
                    str(affiliate_id), {"orders_count": 0, "gross_minor": 0}
                )
                affiliate["orders_count"] += 1
                affiliate["gross_minor"] += order["gross_minor"]

        snapshot["totals"]["total_refunded_minor"] += refunded_minor
        for refund in order_refunds:
            daily(refund["occurred_at"][:10])["total_refunded_minor"] += refund["amount_minor"]

    snapshot["currency"] = snapshot["currency"] or "AUD"
    snapshot["daily"] = dict(sorted(snapshot["daily"].items()))
    snapshot["attribution"] = dict(sorted(snapshot["attribution"].items()))
    snapshot["affiliates"] = dict(sorted(snapshot["affiliates"].items()))
    return snapshot


def canonical_json(snapshot: dict[str, Any]) -> str:
    return json.dumps(snapshot, ensure_ascii=False, sort_keys=True, separators=(",", ":"))
