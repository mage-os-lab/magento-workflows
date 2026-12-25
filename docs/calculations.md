# Workflow calculations

The expression engine supports prices, percentages, dates and short decisions. These examples describe the calculation rules used by workflow steps. The engine can also check an expression before any record is available.

| What you need | Expression | Result |
|---|---|---|
| Total for three items | `19.99 * 3` | `59.97` |
| Ten percent off a subtotal | `100 - 10%` | `90` |
| Ten percent of a subtotal after a discount | `(39 - 5) * 10%` | `3.4` |
| Round a share to two decimal places | `round(10 / 3, 2)` | `3.33` |
| Choose a label | `if(650 > 500, "Review", "Standard")` | `Review` |
| Days between two dates | `days_between("2026-12-01", "2026-12-24")` | `23` |
| Three days later | `add_days("2026-12-30", 3)` | `2027-01-02` |

Use a decimal point in a calculation. Display formatting can then use the store’s currency and locale. Keep identifiers with leading zeros in quotes.

## Comparisons and functions

Combine comparisons with `and` or `or`. Put parentheses around the part that should be evaluated first. Only the chosen branch of `if` is evaluated, so `if(0 = 0, 0, 1 / 0)` returns zero.

The available numeric functions are `round`, `floor`, `ceil`, `abs`, `min`, `max` and `mod`. Calendar functions include `today`, `now`, `add_days` and `days_between`. A calendar day follows the shop’s time zone, including changes to daylight saving time.

## Limits

The parser accepts a fixed vocabulary and does not execute scripts. Calculations are limited to 5,000 bytes and 40 levels of nesting. A missing value, an unknown function or division by zero needs correction before the calculation can return a result.
