from __future__ import annotations

import argparse
import json
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
from urllib.parse import parse_qs, urlparse

from .engine import EventValidationError
from .store import AttributionStore, EventKeyConflict


DEMO_EVENTS = [
    {
        "event_key": "demo:refund:refund-1",
        "event_id": 7,
        "type": "refund",
        "occurred_at": "2026-03-04T10:00:00Z",
        "order_id": "demo-order-1",
        "currency": "AUD",
        "amount_minor": 333,
    },
    {
        "event_key": "demo:order:order-1",
        "event_id": 7,
        "type": "order",
        "occurred_at": "2026-03-02T10:00:00Z",
        "order_id": "demo-order-1",
        "visitor_id": "visitor-1",
        "currency": "AUD",
        "gross_minor": 1001,
        "before_additions_minor": 900,
        "tax_minor": 51,
        "fee_minor": 50,
        "products_sold": 2,
        "attendees_registered": 2,
    },
    {
        "event_key": "demo:click:old",
        "event_id": 7,
        "type": "click",
        "occurred_at": "2026-02-28T10:00:00Z",
        "click_id": "click-old",
        "visitor_id": "visitor-1",
        "attribution": {
            "utm_source": "organic",
        },
    },
    {
        "event_key": "demo:click:late",
        "event_id": 7,
        "type": "click",
        "occurred_at": "2026-03-01T10:00:00Z",
        "click_id": "click-late",
        "visitor_id": "visitor-1",
        "attribution": {
            "utm_source": "newsletter",
            "utm_medium": "email",
            "utm_campaign": "march",
        },
    },
    {
        "event_key": "demo:order:order-2",
        "event_id": 7,
        "type": "order",
        "occurred_at": "2026-03-05T10:00:00Z",
        "order_id": "demo-order-2",
        "visitor_id": "visitor-2",
        "currency": "AUD",
        "gross_minor": 2000,
        "products_sold": 1,
        "attendees_registered": 1,
    },
    {
        "event_key": "demo:click:search",
        "event_id": 7,
        "type": "click",
        "occurred_at": "2026-03-04T10:00:00Z",
        "click_id": "click-search",
        "visitor_id": "visitor-2",
        "attribution": {"utm_source": "search", "utm_medium": "cpc"},
    },
    {
        "event_key": "demo:cancel:order-2",
        "event_id": 7,
        "type": "cancel",
        "occurred_at": "2026-03-06T10:00:00Z",
        "order_id": "demo-order-2",
    },
    {
        "event_key": "demo:click:late",
        "event_id": 7,
        "type": "click",
        "occurred_at": "2026-03-01T10:00:00Z",
        "click_id": "click-late",
        "visitor_id": "visitor-1",
        "attribution": {
            "utm_source": "newsletter",
            "utm_medium": "email",
            "utm_campaign": "march",
        },
    },
]


def create_handler(store: AttributionStore) -> type[BaseHTTPRequestHandler]:
    class Handler(BaseHTTPRequestHandler):
        server_version = "EventoOffline/1.0"

        def do_GET(self) -> None:
            request = urlparse(self.path)
            if request.path == "/":
                self._send_html((Path(__file__).with_name("index.html")).read_bytes())
                return
            query = parse_qs(request.query)
            try:
                event_id = int(query.get("event_id", ["7"])[0])
            except ValueError:
                self._send_json({"error": "event_id must be an integer."}, 400)
                return

            if request.path == "/api/events":
                self._send_json({"events": store.events(event_id)})
            elif request.path == "/api/stats":
                snapshot = store.snapshot(event_id)
                self._send_json({"snapshot": snapshot, "canonical_json": json.dumps(
                    snapshot, ensure_ascii=False, sort_keys=True, separators=(",", ":")
                )})
            else:
                self._send_json({"error": "Not found."}, 404)

        def do_POST(self) -> None:
            try:
                body = self._read_json()
                if self.path == "/api/events":
                    result = store.append(body)
                    self._send_json(result, 202 if result["inserted"] else 200)
                elif self.path == "/api/demo":
                    result = None
                    inserted_any = False
                    for event in DEMO_EVENTS:
                        result = store.append(event)
                        inserted_any = inserted_any or result["inserted"]
                    result = result or {"snapshot": {}, "canonical_json": "{}"}
                    result["inserted"] = inserted_any
                    self._send_json(result, 200)
                elif self.path == "/api/rebuild":
                    event_id = int(body.get("event_id", 7))
                    self._send_json(store.rebuild(event_id))
                else:
                    self._send_json({"error": "Not found."}, 404)
            except EventKeyConflict as error:
                self._send_json({"error": str(error)}, 409)
            except (EventValidationError, ValueError, json.JSONDecodeError) as error:
                self._send_json({"error": str(error)}, 422)

        def _read_json(self) -> dict:
            length = int(self.headers.get("Content-Length", "0"))
            if length <= 0 or length > 65536:
                raise ValueError("Request body must be between 1 and 65,536 bytes.")
            value = json.loads(self.rfile.read(length))
            if not isinstance(value, dict):
                raise ValueError("Request body must be a JSON object.")
            return value

        def _send_json(self, value: dict, status: int = 200) -> None:
            encoded = json.dumps(value, ensure_ascii=False, sort_keys=True, separators=(",", ":")).encode()
            self.send_response(status)
            self.send_header("Content-Type", "application/json; charset=utf-8")
            self.send_header("Content-Length", str(len(encoded)))
            self.send_header("Cache-Control", "no-store")
            self.end_headers()
            self.wfile.write(encoded)

        def _send_html(self, value: bytes) -> None:
            self.send_response(200)
            self.send_header("Content-Type", "text/html; charset=utf-8")
            self.send_header("Content-Length", str(len(value)))
            self.send_header("Cache-Control", "no-store")
            self.end_headers()
            self.wfile.write(value)

        def log_message(self, format_string: str, *args) -> None:
            print(f"[http] {self.address_string()} {format_string % args}")

    return Handler


def main() -> None:
    parser = argparse.ArgumentParser(description="Run the local attribution replay demo.")
    parser.add_argument("--host", default="127.0.0.1")
    parser.add_argument("--port", type=int, default=8000)
    parser.add_argument(
        "--db",
        default=str(Path(__file__).with_name("data") / "events.sqlite3"),
        help="Local SQLite event-log path.",
    )
    args = parser.parse_args()

    store = AttributionStore(args.db)
    server = ThreadingHTTPServer((args.host, args.port), create_handler(store))
    print(f"Offline attribution demo: http://{args.host}:{args.port}")
    print(f"SQLite event log: {Path(args.db).resolve()}")
    try:
        server.serve_forever()
    except KeyboardInterrupt:
        print("\nStopping local demo.")
    finally:
        server.server_close()
        store.close()


if __name__ == "__main__":
    main()
