# Changelog

All notable changes to `trading-analytics-for-laravel` are documented in this file. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses
[Semantic Versioning](https://semver.org/).

## Unreleased

## 2.0.1 - 2026-12-16

### Fixed

- A currency symbol that reads as an integer (`0`, `1`) no longer stops the win ratio with a `TypeError`.
- The risk-reward ratio reads 0 instead of failing the whole run with a division by zero when every loss is below one unit of the run scale.
- The max-drawdown percentage divides at the peak's own scale when it is finer than 20 decimals, so a peak below 1e-20 no longer fails the run with a division by zero.

## 2.0.0 - 2026-11-07

### Changed

- **Breaking:** requires Laravel 13; Laravel 12 is no longer supported. Upgrade the application to Laravel 13 before updating.
- Requires the 2.x releases of the Roundly packages it builds on (their Laravel 13 releases).
- Maintenance: tested on PHP 8.4, 8.5 and 8.6; the test suite runs on Pest 5.

### Fixed

- On PHP 8.5 and later, a `NAN` or infinite float throws `InvalidNumericOperationException` again,
  without a PHP warning first.

## 1.1.1 - 2026-10-11

### Changed

- Maintenance: requires the latest roundly packages — package-toolkit `^1.3.0`, enums `^1.1.0`; dev:
  testing `^1.2.1`.

## 1.1.0 - 2026-10-06

### Added

- `Trade::roi()` takes an optional `scale` argument: the scale the ROI is divided at (never below
  the trade's own amount scale).
- `InvalidTradeException::nonPositiveSize()`, `nonPositiveOpenPrice()` and `negativeClosePrice()`
  for a trade built with a size or open price at or below 0, or a negative close price.

### Changed

- Documentation: the README hero image uses an absolute URL, so it renders on Packagist and other
  sites.
- Maintenance: `composer.json` `homepage` and `support.docs` link to the package documentation.

### Fixed

- `Trade::make()` (and `fromArray()` / `fromRow()`) keeps every amount exactly — at its own
  decimal places, at least 10 — instead of cutting it to 10 decimals. `Trade::profitAndLoss()` is
  now exact, and `Trade::roi()` divides the exact P&L by the exact value at entry (new optional
  `scale` argument), so a tiny position (e.g. 0.000001 PEPE at 0.00001) no longer throws
  `DivisionByZeroException`, and a run at `->scale(18)` reports a 14-decimal size, its value and
  its P&L in full. A value at entry of 0 reads an ROI of 0. Behaviour change: figures for amounts
  past the 10th decimal now carry those digits (`profitAndLoss()` widens past 10 decimals only
  when the exact result needs it).
- The average cumulative return (`cumulativeReturn->gross` / `->net` `average`) no longer flips
  the sign when the growth product is negative (a trade lost more than 100 %, e.g. a short whose
  price more than doubled): it is now `(−root − 1) × 100`. One sell from 100 to 250 averages
  −150.00 (it read +50.00). An even trade count has no real root, so the same signed root stands
  in for it. Behaviour change: such averages now read below −100 %.
- The average cumulative return no longer collapses to −100 % over a long losing streak: the
  running product of growth factors behind it is kept as a mantissa and a power of ten instead of
  a 10-decimal number that truncated to 0 (500 trades at −5 % average −5.00, not −100.00; at 400
  trades it read −5.43). The total, highest and lowest are unchanged. Behaviour change: such
  averages now report the true geometric mean.
- `BcMath::nthRoot()` and `BcMath::sqrt()` root a value below 10^-scale instead of returning 0
  (`nthRoot('0.000000000000000000000001', 2)` is `0.00000000000100000000`), and `nthRoot()`
  reaches a root far below 1 (`nthRoot(0.5^1000, 1000)` is `0.5`) instead of stopping short.
- The profit factor is divided at a fixed work scale and truncated only into its 2-decimal
  result, so it no longer depends on the run's `->scale()`: +5 / −3 reads 1.66 at `->scale(0)`
  (it read 1.00) and at `->scale(1)` (it read 1.60).
- The win rate by period (and `Period::bucketFor()`) buckets every trade's open time in the app
  timezone (`date_default_timezone_get()`, which Laravel sets from `app.timezone`) for daily,
  weekly and monthly periods. The same instant written with two offsets (`+00:00` and `-05:00`)
  used to land in two buckets. Behaviour change: trades carrying a non-app offset may move to
  another bucket.
- `Trade` now refuses a size or open price at or below 0 and a negative close price with
  `InvalidTradeException` (`nonPositiveSize`, `nonPositiveOpenPrice`, `negativeClosePrice`).
  A zero size used to abort the whole report with a `DivisionByZeroException` naming no row, and
  a negative size flipped the P&L against the ROI. Behaviour change: such rows now throw when
  the trade is built. A close price of 0 (a total loss) stays valid.

## 1.0.0 - 2026-10-03

Initial public release.

### Added

- A trading-performance engine: feed `Analytics::make($trades)->calculate()` a collection of
  `Trade` objects and get the full metric matrix.
- Arbitrary-precision `bcmath` arithmetic with a configurable scale; every figure is a
  `NumericValueAsString` value object, so there is no floating-point drift.
- Metrics including counts, win ratios, volume, value, commission, realized and unrealized P&L,
  profit factor, cumulative return, frequency, duration, streaks, expectancy and risk/reward.
- Maximum drawdown, Sharpe and Sortino ratios, and win rate by day, week or month.
- Every metric broken down globally and per trading pair, base currency and quote currency,
  each split into total, buy and sell.
- `Trade::make()` and array ingestion with validation, plus `Trade::collect()` to stream trades
  lazily from the database.
- `only()` / `except()` to run just the metrics you need, with dependencies resolved automatically.
- JSON-ready results (`Arrayable`, `Jsonable`, `JsonSerializable`) for API responses.
- Extension points: custom calculators and per-trade / after-trades hooks.
- The `TradingAnalytics` facade over an injectable `TradingAnalyticsManager`:
  `for($trades)` and `calculate($trades, only: [...])` accept `Trade` objects, rows or a mix;
  `trades($rows)`, `metrics()`, and `using(MyAnalytics::class)` / `engine()` to build every engine
  from your `Analytics` subclass (`InvalidEngineException` otherwise).
- `Direction` / `Period` enums with select and validation helpers.
- Query sources: `TradingAnalytics::for()` / `calculate()` / `trades()` accept a query builder, an
  Eloquent builder or a relation and stream it with `lazy($chunk)` (new `chunk` argument, default
  1000). A query without an `orderBy` throws `UnorderedTradeSourceException` (the metrics are
  order-sensitive, so no order is guessed); a chunk below 1 throws `InvalidChunkSizeException`.
- `Trade::fromRow()` reads arrays, query-builder `stdClass` rows, Eloquent models (through their
  casts and accessors), `Arrayable`s and plain objects; `Trade::collect()` and the facade use it.
  `Trade::make()` takes any `DateTimeInterface` and any string-backed enum direction.

### Changed

- Sharpe and Sortino are computed from running sums in constant memory. `RiskAdjustedReturns`
  (the result) no longer has a `$returns` list: it exposes `$sampleSize`, `$sumOfReturns`,
  `$sumOfSquaredReturns` and `$sumOfSquaredShortfalls`, and `recordReturn()` folds a return in
  instead of storing it. Every reported figure is unchanged.
- A null required field or a field of the wrong type throws `InvalidTradeException` (was a
  `TypeError`).
- The facade resolves `TradingAnalyticsManager` (was the `'trading-analytics'` container key
  bound to `AnalyticsFactory`, which is gone); its `make()` is dropped in favour of `for()`.

### Fixed

- The README's `Trade::collect(DB::table('trades')->lazy())` example crashed twice over: rows are
  `stdClass`, which only arrays were accepted as, and `lazy()` refuses an unordered query.
- The average cumulative return no longer stalls short of its root: `BcMath::nthRoot()` seeded
  Newton's method at 1, so a large growth factor (e.g. 1,000× over 1,000 trades) came back far too
  high. Its intermediates also grew with the trade count (a 50,000-trade root took ~17 s); they now
  stay at a fixed scale.
- `only([...])` / `calculate(only: [...])` crashed for 11 of the 20 calculators (`Attempt to read
  property "global" on null`): every calculator on the directional-aggregates base divides by the
  counts without declaring `Counts` as a dependency, and dependencies were resolved one level deep
  only. Dependencies are now declared and resolved transitively, and `except()` keeps a
  dependency a remaining calculator still needs.
- Exponent notation and floats no longer crash inside bcmath (`ValueError: bcadd(): Argument #1
  is not well-formed`): `NumericValueAsString::of('1e-5')`, `Trade::make(size: 0.00001)` and
  padded strings like `' 12.5 '` are expanded exactly into plain decimals. `INF` / `NAN` and an
  exponent above 1000 throw `InvalidNumericOperationException`.
- Realized and unrealized profits and losses no longer leak into each other: the profit/loss
  split ran for every trade, so each realized trade also landed in the unrealized
  `grossProfits` / `grossLosses` / `netProfits` / `netLosses` and each open one in the realized.
  A break-even trade now lands in neither.
- The profit factor is realized gross profit over realized gross loss (it read the unrealized
  aggregates), and a loss-only pair or currency reads `0.00` instead of going missing.
- Averages divide by the trades that fed them: realized P&L and trade duration over the closed
  trades, unrealized P&L over the open ones (all three divided by every trade). Each
  `NumericAggregates` now carries that `count`, so the aggregate calculators no longer depend on
  `Counts`.
- A zero is a value, not an "unset" marker: a break-even trade, a same-second trade or a trade
  without a commission no longer resets the highest / lowest, the cumulative return can report a
  highest below 0, a −100 % trade is no longer restarted by the next one, and a pair whose P&L
  nets to exactly 0 still appears in `toArray()`.
- A trade without a commission counts as a zero commission (as the net P&L already read it), so
  it shows in the commission extremes and breakdowns as well as the per-trade average.
- `wins` and the win ratio count closed trades only (open trades counted as wins and in the
  denominator), so the win ratio agrees with `expectancy->winRate`; `Wins` no longer depends on
  `Counts`. The ratio is listed for every key with a closed trade, a `0.00` included.
- A break-even trade is neither a win nor a loss: it no longer dilutes the average loss of the
  risk/reward ratio and the expectancy (new `Expectancy::$breakEvenTrades`), and it ends both
  the winning and the losing streak instead of extending a losing one.
- Expectancy is (realized gross profit − gross loss) / closed trades at full precision (it was
  built from win / loss rates truncated to 4 decimals: 26.664 instead of 26.6666666666).
- Trading frequency no longer divides by zero (trades opened in the same second, or date-only
  open times on one day, crashed every default run) and no longer reads `0.0 per hour` for
  unsorted input: it is measured over the span of open times, in any order. No measurable gap
  leaves it at 0 with no unit, like a single trade.
- A currency that is the base of one pair and the quote of another (BTC in BTC/USDT and ETH/BTC)
  no longer shares one frequency and one running streak between its two breakdowns.
- The risk/reward ratio, Sharpe, Sortino and the drawdown percentage divide at full precision
  and truncate only the result. Their operands were truncated to 4 decimals first, so an
  average loss, deviation or peak below 0.0001 (P&L quoted in BTC, returns of a few basis
  points) threw `DivisionByZeroException` and aborted the whole run, and every other value was
  skewed (e.g. a 122.2222 % drawdown read 122.2200 %).
- The maximum drawdown, streaks and running cumulative return no longer silently follow
  whatever order the trades arrive in: while any of them runs (new
  `SequentialAnalyticsInterface` marker), a realized trade that closed before the one read ahead
  of it throws `UnorderedTradeSourceException`. Open trades and equal close times may come in
  any order, and a run without those calculators accepts any order.
- The risk/reward ratio's `averageWin` / `averageLoss` follow the run's scale like every other
  amount (they were fixed at 10 decimal places).
- README: the `NumericValueAsString` examples show what they return (the scale truncates at
  construction; operations mutate unless `immutable: true`), the `withPrefix()` example reads a
  real path (`->global->total->total`), the `onEachTrade()` / `afterTrades()` closures are
  documented as replacing a calculator's hook, `winRateByPeriod->rates` holds value objects, and a
  new Precision table lists which figures follow `->scale()` and which have a fixed scale.
