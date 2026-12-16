from __future__ import annotations

import re


_DECIMAL_AMOUNT = re.compile(r"^([+-]?)(\d+)(?:\.(\d{1,2}))?$")


def to_minor_units(value: str | int) -> int:
    """Convert a decimal amount to cents without using binary floating point."""
    match = _DECIMAL_AMOUNT.fullmatch(str(value).strip())
    if not match:
        raise ValueError("Money must have at most two fractional digits.")

    whole = int(match.group(2))
    fraction = int((match.group(3) or "").ljust(2, "0"))
    amount = whole * 100 + fraction
    return -amount if match.group(1) == "-" else amount


def from_minor_units(value: int) -> str:
    sign = "-" if value < 0 else ""
    whole, fraction = divmod(abs(value), 100)
    return f"{sign}{whole}.{fraction:02d}"
