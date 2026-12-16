from __future__ import annotations

import multiprocessing
import random
import sqlite3
import tempfile
import unittest
from pathlib import Path

from offline_attribution.engine import EventValidationError, canonical_json, replay
from offline_attribution.money import from_minor_units, to_minor_units
from offline_attribution.shards import ShardState
from offline_attribution.store import AttributionStore, merge_partitioned_logs


ORDER = {
    "event_key": "order:order-1:event-7",
    "event_id": 7,
    "type": "order",
    "occurred_at": "2026-03-02T10:00:00Z",
    "order_id": "order-1",
    "visitor_id": "visitor-1",
    "currency": "AUD",
    "gross_minor": 1001,
    "before_additions_minor": 900,
    "tax_minor": 51,
    "fee_minor": 50,
    "products_sold": 2,
    "attendees_registered": 2,
}

REFUND = {
    "event_key": "refund:refund-1:event-7",
    "event_id": 7,
    "type": "refund",
    "occurred_at": "2026-03-04T10:00:00Z",
    "order_id": "order-1",
    "currency": "AUD",
    "amount_minor": 333,
}

CLICK = {
    "event_key": "click:click-1:event-7",
    "event_id": 7,
    "type": "click",
    "occurred_at": "2026-03-01T10:00:00Z",
    "click_id": "click-1",
    "visitor_id": "visitor-1",
    "attribution": {
        "utm_source": "newsletter",
        "utm_medium": "email",
        "utm_campaign": "march",
    },
}

CLICK_OLD = {
    "event_key": "click:old:event-7",
    "event_id": 7,
    "type": "click",
    "occurred_at": "2026-02-28T10:00:00Z",
    "click_id": "click-old",
    "visitor_id": "visitor-1",
    "attribution": {"utm_source": "search"},
}

CLICK_LATE = {
    "event_key": "click:late:event-7",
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
}

ORDER_2 = {
    "event_key": "order:order-2:event-7",
    "event_id": 7,
    "type": "order",
    "occurred_at": "2026-03-05T10:00:00Z",
    "order_id": "order-2",
    "visitor_id": "visitor-2",
    "currency": "AUD",
    "gross_minor": 2000,
    "products_sold": 1,
    "attendees_registered": 1,
}

CLICK_2 = {
    "event_key": "click:click-2:event-7",
    "event_id": 7,
    "type": "click",
    "occurred_at": "2026-03-04T10:00:00Z",
    "click_id": "click-2",
    "visitor_id": "visitor-2",
    "attribution": {"utm_source": "paid-search"},
}

CANCEL_2 = {
    "event_key": "cancel:order-2:event-7",
    "event_id": 7,
    "type": "cancel",
    "occurred_at": "2026-03-06T10:00:00Z",
    "order_id": "order-2",
}


def _partition_writer(
    path: str,
    task_queue: multiprocessing.queues.Queue,
    result_queue: multiprocessing.queues.Queue,
) -> None:
    store = AttributionStore(path)
    try:
        while True:
            task = task_queue.get()
            if task is None:
                return
            batch_id, event = task
            try:
                result = store.append(event)
                result_queue.put(
                    {
                        "batch_id": batch_id,
                        "event": event,
                        "inserted": result["inserted"],
                    }
                )
            except Exception as error:
                result_queue.put({"batch_id": batch_id, "error": str(error)})
    finally:
        store.close()


class MoneyTests(unittest.TestCase):
    def test_minor_unit_conversion_is_exact(self) -> None:
        self.assertEqual(1001, to_minor_units("10.01"))
        self.assertEqual(-5, to_minor_units("-0.05"))
        self.assertEqual("10.01", from_minor_units(1001))
        with self.assertRaises(ValueError):
            to_minor_units("1.001")


class ReplayTests(unittest.TestCase):
    def test_late_click_refund_before_order_and_duplicate_delivery(self) -> None:
        arrivals = [REFUND, ORDER, CLICK, CLICK]
        log: list[dict] = []
        latest = None
        for event in arrivals:
            log.append(event)
            latest = replay(7, log)

        full = replay(7, [CLICK, ORDER, REFUND])
        self.assertEqual(canonical_json(full), canonical_json(latest))
        self.assertEqual(1001, full["totals"]["sales_total_gross_minor"])
        self.assertEqual(333, full["totals"]["total_refunded_minor"])
        self.assertEqual(1, full["totals"]["clicks"])
        group = next(iter(full["attribution"].values()))
        self.assertEqual("newsletter", group["utm_source"])
        self.assertEqual(1, group["orders_count"])

    def test_random_permutations_produce_byte_identical_snapshots(self) -> None:
        expected = canonical_json(replay(7, [ORDER, REFUND, CLICK]))
        randomizer = random.Random(20261216)
        for _ in range(500):
            events = [ORDER, REFUND, CLICK]
            randomizer.shuffle(events)
            self.assertEqual(expected, canonical_json(replay(7, events)))

    def test_over_refund_is_rejected(self) -> None:
        refund = {**REFUND, "amount_minor": 1002}
        with self.assertRaises(EventValidationError):
            replay(7, [ORDER, refund])

    def test_same_event_key_cannot_have_a_different_payload(self) -> None:
        other_click = {**CLICK, "click_id": "different-click"}
        with self.assertRaises(EventValidationError):
            replay(7, [CLICK, other_click])

    def test_late_click_steals_credit_refund_is_pro_rata_and_cancel_claws_back(self) -> None:
        before_late_click = replay(7, [ORDER, REFUND, CLICK_OLD])
        before_groups = list(before_late_click["attribution"].values())
        self.assertEqual(1001, before_groups[0]["gross_minor"])
        self.assertEqual("search", before_groups[0]["utm_source"])

        snapshot = replay(
            7,
            [REFUND, ORDER, CLICK_OLD, CLICK_LATE, ORDER_2, CLICK_2, CANCEL_2],
        )
        groups = {
            group["utm_source"]: group
            for group in snapshot["attribution"].values()
        }

        self.assertEqual(500, groups["search"]["gross_minor"])
        self.assertEqual(166, groups["search"]["refunded_minor"])
        self.assertEqual(334, groups["search"]["net_minor"])
        self.assertEqual(501, groups["newsletter"]["gross_minor"])
        self.assertEqual(167, groups["newsletter"]["refunded_minor"])
        self.assertEqual(334, groups["newsletter"]["net_minor"])
        self.assertEqual(2000, groups["paid-search"]["gross_minor"])
        self.assertEqual(2000, groups["paid-search"]["cancelled_minor"])
        self.assertEqual(0, groups["paid-search"]["net_minor"])
        self.assertEqual(668, snapshot["totals"]["net_minor"])
        self.assertEqual(2000, snapshot["totals"]["total_cancelled_minor"])
        self.assertEqual(1, snapshot["totals"]["orders_cancelled"])

    def test_shard_state_merge_is_commutative_associative_and_idempotent(self) -> None:
        left = ShardState.from_events(7, [ORDER, REFUND])
        middle = ShardState.from_events(7, [CLICK_OLD, CLICK_LATE])
        right = ShardState.from_events(7, [ORDER_2, CLICK_2, CANCEL_2])
        empty = ShardState.empty(7)

        self.assertEqual(left.merge(middle).canonical_bytes(), middle.merge(left).canonical_bytes())
        self.assertEqual(
            left.merge(middle).merge(right).canonical_bytes(),
            left.merge(middle.merge(right)).canonical_bytes(),
        )
        self.assertEqual(left.canonical_bytes(), left.merge(left).canonical_bytes())
        self.assertEqual(left.canonical_bytes(), left.merge(empty).canonical_bytes())


class AppendOnlyStoreTests(unittest.TestCase):
    def test_duplicate_append_is_idempotent_and_log_rejects_mutation(self) -> None:
        with tempfile.TemporaryDirectory() as directory:
            store = AttributionStore(Path(directory) / "events.sqlite3")
            first = store.append(ORDER)
            duplicate = store.append(ORDER)
            store.append(REFUND)
            store.append(CLICK)

            self.assertTrue(first["inserted"])
            self.assertFalse(duplicate["inserted"])
            self.assertEqual(3, len(store.events(7)))
            self.assertEqual(
                canonical_json(replay(7, [ORDER, REFUND, CLICK])),
                canonical_json(store.snapshot(7)),
            )
            with self.assertRaises(sqlite3.IntegrityError):
                store._connection.execute("DELETE FROM attribution_events")
            store.close()

    def test_parallel_partition_writers_match_incremental_and_full_replay(self) -> None:
        with tempfile.TemporaryDirectory() as directory:
            partition_paths = [
                Path(directory) / "writer-a.sqlite3",
                Path(directory) / "writer-b.sqlite3",
                Path(directory) / "writer-c.sqlite3",
            ]
            context = multiprocessing.get_context("spawn")
            task_queues = [context.Queue() for _ in partition_paths]
            result_queue = context.Queue()
            writers = [
                context.Process(
                    target=_partition_writer,
                    args=(str(path), task_queues[index], result_queue),
                )
                for index, path in enumerate(partition_paths)
            ]
            for writer in writers:
                writer.start()

            randomizer = random.Random(20261216)
            waves = []
            for events in (
                [REFUND, ORDER_2, CLICK_2],
                [ORDER, CLICK_OLD, CANCEL_2],
            ):
                shuffled_events = randomizer.sample(events, len(events))
                writer_indices = randomizer.sample(range(len(partition_paths)), len(events))
                waves.append(list(zip(writer_indices, shuffled_events)))

            duplicate_late_clicks = [CLICK_LATE, dict(CLICK_LATE)]
            randomizer.shuffle(duplicate_late_clicks)
            duplicate_writers = randomizer.sample([1, 2], 2)
            waves.append(list(zip(duplicate_writers, duplicate_late_clicks)))

            incremental_state = ShardState.empty(7)

            try:
                for batch_id, wave in enumerate(waves):
                    for writer_index, event in wave:
                        task_queues[writer_index].put((batch_id, event))

                    results = [result_queue.get(timeout=30) for _ in wave]
                    self.assertTrue(all(result.get("batch_id") == batch_id for result in results))
                    for result in results:
                        self.assertNotIn("error", result)
                        incremental_state = incremental_state.merge(
                            ShardState.from_events(7, [result["event"]])
                        )

                    incremental = canonical_json(replay(7, incremental_state.events()))
                    full = merge_partitioned_logs(7, partition_paths)
                    reverse = merge_partitioned_logs(7, list(reversed(partition_paths)))
                    self.assertEqual(incremental_state.canonical_bytes(), full["shard_state_bytes"])
                    self.assertEqual(full["shard_state_bytes"], reverse["shard_state_bytes"])
                    self.assertEqual(incremental, full["canonical_json"])

                merged = merge_partitioned_logs(7, partition_paths)
                self.assertEqual(3001, merged["snapshot"]["totals"]["sales_total_gross_minor"])
                self.assertEqual(333, merged["snapshot"]["totals"]["total_refunded_minor"])
                self.assertEqual(2000, merged["snapshot"]["totals"]["total_cancelled_minor"])
                self.assertEqual(668, merged["snapshot"]["totals"]["net_minor"])
                self.assertEqual(3, merged["snapshot"]["totals"]["clicks"])
                self.assertEqual(7, len(merged["shard_state"].entries))
            finally:
                for task_queue in task_queues:
                    task_queue.put(None)
                for writer in writers:
                    writer.join(timeout=30)
                    if writer.is_alive():
                        writer.terminate()
                        writer.join()

            for writer in writers:
                self.assertEqual(0, writer.exitcode)

            for task_queue in task_queues:
                task_queue.close()
            result_queue.close()


if __name__ == "__main__":
    unittest.main()
