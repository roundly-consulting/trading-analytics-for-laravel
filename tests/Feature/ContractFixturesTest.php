<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Support\LazyCollection;
use RoundlyConsulting\PackageToolkit\Exceptions\InvalidConfigurationException;
use RoundlyConsulting\PackageToolkit\Support\Config;
use RoundlyConsulting\TradingAnalytics\Analytics;
use RoundlyConsulting\TradingAnalytics\Analytics\TradingFrequency;
use RoundlyConsulting\TradingAnalytics\DataTransferObjects\NumericValueAsString;
use RoundlyConsulting\TradingAnalytics\DataTransferObjects\Trade;
use RoundlyConsulting\TradingAnalytics\Enums\Period;
use RoundlyConsulting\TradingAnalytics\Exceptions\TradingAnalyticsException;
use RoundlyConsulting\TradingAnalytics\Support\BcMath;
use RoundlyConsulting\TradingAnalytics\Tests\Support\RiskFreeRateAnalytics;
use RoundlyConsulting\TradingAnalytics\Tests\Support\TradeDatasets;

/*
 * The numeric, trade and report contracts the Rust twin (trading-analytics-for-rust-laravel)
 * copies byte-identical into its tests/goldens/contract/ (./parity.sh --rust --sync
 * trading-analytics). Each fixture is computed here from the real implementation and must equal
 * the committed file; run with TRADING_ANALYTICS_WRITE_CONTRACTS=1 to regenerate after a
 * deliberate change.
 *
 * Floats travel as the hex of their IEEE-754 bits (`bits`), so no JSON float parser can move
 * them by an ulp.
 */

const TRADING_ANALYTICS_CONTRACT_DIR = __DIR__.'/../Fixtures/contract';

/** @param array<array-key, mixed> $data */
function tradingAnalyticsContract(string $name, array $data): void
{
    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
    $path = TRADING_ANALYTICS_CONTRACT_DIR.'/'.$name.'.json';

    if (getenv('TRADING_ANALYTICS_WRITE_CONTRACTS') === '1') {
        if (! is_dir(TRADING_ANALYTICS_CONTRACT_DIR)) {
            mkdir(TRADING_ANALYTICS_CONTRACT_DIR, 0755, true);
        }

        file_put_contents($path, $json);
    }

    expect(file_exists($path))->toBeTrue("missing contract fixture {$name}.json")
        ->and((string) file_get_contents($path))->toBe($json, "contract fixture {$name}.json drifted");
}

/**
 * The outcome of a computation: its value, or the short class name (and, for the package's own
 * exceptions, the message) of what it threw.
 *
 * @return array{value: mixed}|array{error: string, message?: string}
 */
function tradingAnalyticsOutcome(Closure $compute): array
{
    try {
        return ['value' => $compute()];
    } catch (TradingAnalyticsException|InvalidConfigurationException $exception) {
        return ['error' => class_basename($exception), 'message' => $exception->getMessage()];
    } catch (Throwable $exception) {
        // A PHP or Carbon error's wording moves between releases; only the package's is a contract.
        return ['error' => class_basename($exception)];
    }
}

/** A float as the hex of its big-endian IEEE-754 bits. */
function tradingAnalyticsBits(float $value): string
{
    return bin2hex(pack('E', $value));
}

/** A deterministic draw in [0, $range) from SHA-256, stable on every platform. */
function tradingAnalyticsDraw(string $label, int $index, int $range): int
{
    return (int) hexdec(substr(hash('sha256', "contract:{$label}:{$index}"), 0, 12)) % $range;
}

/** A deterministic decimal string with up to `$integers` integer and `$decimals` fraction digits. */
function tradingAnalyticsDecimal(string $label, int $index, int $integers, int $decimals): string
{
    $integer = '';
    $fraction = '';

    for ($digit = 0; $digit < $integers; $digit++) {
        $integer .= (string) tradingAnalyticsDraw("{$label}:i{$digit}", $index, 10);
    }

    for ($digit = 0; $digit < $decimals; $digit++) {
        $fraction .= (string) tradingAnalyticsDraw("{$label}:f{$digit}", $index, 10);
    }

    $integer = ltrim($integer, '0');

    return ($integer === '' ? '0' : $integer).($fraction === '' ? '' : '.'.$fraction);
}

/** @return list<float> */
function tradingAnalyticsFloats(): array
{
    $floats = [
        0.0, -0.0, 0.1, 0.1 + 0.2, 1 / 3, 2 / 3, 1e25, 1.5e-7, 2 ** -21, 2 ** -20, 123456789012345.6,
        99999999999999.99, 1e14, 1e15, 1e16, 0.0001, 0.00001, 0.00012345, -2.5, 1e-11, 1e-10, 9.87654321e-5,
        1.7976931348623157e308, 5e-324, 2.2250738585072014e-308, 3600.5, 31536000.123456, 0.5, 1.5, 2.5,
        -1.5, 12345678.9, 1234567890123.4, 12345678901234.5, 0.000123456789012345678, 7.0, 100.0,
    ];

    for ($index = 0; $index < 120; $index++) {
        $bits = hash('sha256', "contract:float:{$index}");
        $float = unpack('E', (string) hex2bin(substr($bits, 0, 16)))[1];

        if (is_finite($float)) {
            $floats[] = $float;
        }
    }

    for ($index = 0; $index < 60; $index++) {
        $floats[] = tradingAnalyticsDraw('float-scaled', $index, 10_000_000) / 10 ** tradingAnalyticsDraw('float-scale', $index, 9);
    }

    return $floats;
}

/** @param array<string, mixed> $row */
function tradingAnalyticsTradeOutcome(array $row): array
{
    return tradingAnalyticsOutcome(static fn (): string => Trade::fromArray($row)->toJson());
}

it('pins NumericValueAsString', function (): void {
    $inputs = [
        '0', '-0', '1', '-1', '+5', '007', '5.', '.5', '-.5', '  42  ', "\t3.14\n", "\v7\f", '1e3', '1E-3', '-2.5e+2',
        '.5e3', '5.e3', '1e-15', '1e-11', '1.5e-14', '9.99999999999e-11', '-1e-9', '1e1000', '1e1001', '1e-1001',
        '123456789012345678901234567890.123456789012345678901234567890', '0.00000000001', '-0.00000000009',
        '-0.000', '0.10', '1.0E+25', '99999999999999999999e-20', '+.5E+1', 'abc', '', '1e', '0x1A', '1_000', ' ',
        '--5', '1.2.3', 'INF', 'NAN', '1 2', '+-1', '1e+', '.', '-',
    ];

    $construct = [];

    foreach ($inputs as $input) {
        foreach ([0, 2, 10, 30] as $scale) {
            $construct[] = ['input' => $input, 'scale' => $scale, ...tradingAnalyticsOutcome(
                static fn (): string => NumericValueAsString::of($input, $scale)->toRawString(),
            )];
        }
    }

    $integers = [];

    foreach ([0, 1, -1, 42, -1000, PHP_INT_MAX, PHP_INT_MIN] as $integer) {
        foreach ([0, 10] as $scale) {
            $integers[] = ['input' => $integer, 'scale' => $scale, ...tradingAnalyticsOutcome(
                static fn (): string => NumericValueAsString::of($integer, $scale)->toRawString(),
            )];
        }
    }

    $floats = [];

    foreach ([...tradingAnalyticsFloats(), NAN, INF, -INF] as $float) {
        foreach ([2, 10] as $scale) {
            $floats[] = ['bits' => tradingAnalyticsBits($float), 'scale' => $scale, ...tradingAnalyticsOutcome(
                static fn (): string => NumericValueAsString::of($float, $scale)->toRawString(),
            )];
        }
    }

    $operands = ['0', '2', '-3', '0.5', '0.0000000001', '7', '1e-12', '-0.004', '123.456'];
    $bases = ['0', '1.5', '-2.25', '10', '0.0000000001', '-0.00000000015', '123456789.987654321', '3', '-7.777'];
    $arithmetic = [];

    foreach ($bases as $base) {
        foreach ($operands as $operand) {
            foreach ([0, 2, 10] as $scale) {
                $results = [];

                foreach (['add', 'subtract', 'multiply', 'divide'] as $operation) {
                    $results[$operation] = tradingAnalyticsOutcome(
                        static fn (): string => NumericValueAsString::of($base, $scale)->{$operation}($operand, immutable: true)->toRawString(),
                    );
                }

                $comparisons = [];

                foreach (['isGreaterThan', 'isLessThan', 'isGreaterThanOrEqualTo', 'isLessThanOrEqualTo', 'equals'] as $comparison) {
                    $comparisons[$comparison] = NumericValueAsString::of($base, $scale)->{$comparison}($operand);
                }

                $arithmetic[] = ['base' => $base, 'operand' => $operand, 'scale' => $scale, 'results' => $results, 'comparisons' => $comparisons];
            }
        }
    }

    $powers = [];

    foreach (['2', '-2', '1.5', '0', '10', '0.1', '-0.5', '1.0000000001'] as $base) {
        foreach (['0', '1', '2', '3', '-1', '-2', '2.5', '10', '0.0000001'] as $exponent) {
            foreach ([0, 4, 10] as $scale) {
                $powers[] = ['base' => $base, 'exponent' => $exponent, 'scale' => $scale, ...tradingAnalyticsOutcome(
                    static fn (): string => NumericValueAsString::of($base, $scale)->pow($exponent, immutable: true)->toRawString(),
                )];
            }
        }
    }

    $unary = [];

    foreach (['0', '1.25', '-1.25', '1.35', '-1.35', '0.005', '-0.005', '2.675', '999.9999999999', '-0.0000000001', '123.45678', '0.5', '-0.5'] as $value) {
        foreach ([2, 10] as $scale) {
            $number = NumericValueAsString::of($value, $scale);
            $rounded = [];

            foreach ([0, 1, 2, 3, 4, 12] as $places) {
                $rounded[(string) $places] = NumericValueAsString::of($value, $scale)->round($places)->toRawString();
            }

            $unary[] = [
                'value' => $value,
                'scale' => $scale,
                'abs' => $number->abs(immutable: true)->toRawString(),
                'round' => $rounded,
                'is_zero' => $number->isZero(),
                'is_non_zero' => $number->isNonZero(),
                'is_positive_non_zero' => $number->isPositiveNonZero(),
                'to_int' => $number->toInt(),
                'to_float' => tradingAnalyticsBits($number->toFloat()),
                'clone_with_scale' => [
                    '0' => $number->cloneWithScale(0)->toRawString(),
                    '1' => $number->cloneWithScale(1)->toRawString(),
                    '20' => $number->cloneWithScale(20)->toRawString(),
                ],
            ];
        }
    }

    $formatting = [];

    foreach ([['', ''], ['$', ''], ['', 'USD'], ['0', '0'], [' ', 'per hour'], ['€', '/s']] as [$prefix, $suffix]) {
        $number = NumericValueAsString::of('-12.5', 2, $prefix, $suffix);

        $formatting[] = [
            'prefix' => $prefix,
            'suffix' => $suffix,
            'string' => (string) $number,
            'array' => $number->toArray(),
            'json' => $number->toJson(),
            'with_prefix' => (string) $number->withPrefix('~'),
            'with_suffix' => (string) $number->withSuffix('x'),
        ];
    }

    $changed = NumericValueAsString::of('1');

    tradingAnalyticsContract('numeric', [
        'construct' => $construct,
        'integers' => $integers,
        'floats' => $floats,
        'arithmetic' => $arithmetic,
        'powers' => $powers,
        'unary' => $unary,
        'formatting' => $formatting,
        'was_changed' => [
            'new' => $changed->wasChanged(),
            'after_set' => $changed->set('2')->wasChanged(),
            'after_add' => $changed->add('1')->wasChanged(),
            'immutable_add' => NumericValueAsString::of('1')->add('1', immutable: true)->wasChanged(),
            'clone' => $changed->clone()->wasChanged(),
        ],
        'scale_errors' => [
            tradingAnalyticsOutcome(static fn (): string => NumericValueAsString::of('1', -1)->toRawString()),
        ],
    ]);
});

it('pins the bcmath helpers', function (): void {
    $roots = [];
    $values = [
        '0', '1', '2', '10', '0.5', '1000000', '0.000001', '8', '27', '0.00000000000000000001', '123456789.123456789',
        '9.99999999999', '0.0000000000000000000000000000001', '1.0000000000000000000000000000001', '1024', '99999999999999999999',
    ];

    foreach ($values as $value) {
        foreach ([1, 2, 3, 7, 100, 1001] as $n) {
            foreach ([0, 2, 20, 30] as $scale) {
                $roots[] = ['input' => $value, 'n' => $n, 'scale' => $scale, ...tradingAnalyticsOutcome(
                    static fn (): string => BcMath::nthRoot($value, $n, $scale),
                )];
            }
        }
    }

    for ($index = 0; $index < 150; $index++) {
        $value = tradingAnalyticsDecimal('root', $index, tradingAnalyticsDraw('root-integers', $index, 12), tradingAnalyticsDraw('root-decimals', $index, 40));
        $n = 1 + tradingAnalyticsDraw('root-n', $index, 3000);

        $roots[] = ['input' => $value, 'n' => $n, 'scale' => 20, ...tradingAnalyticsOutcome(
            static fn (): string => BcMath::nthRoot($value, $n, 20),
        )];
    }

    foreach ([['-1', 2, 20], ['4', 0, 20], ['4', -3, 20]] as [$value, $n, $scale]) {
        $roots[] = ['input' => $value, 'n' => $n, 'scale' => $scale, ...tradingAnalyticsOutcome(
            static fn (): string => BcMath::nthRoot($value, $n, $scale),
        )];
    }

    $roots[] = ['input' => '0.000000000000000000000000000000000000000000000000001', 'n' => 3, 'scale' => 20, ...tradingAnalyticsOutcome(
        static fn (): string => BcMath::nthRoot('0.000000000000000000000000000000000000000000000000001', 3, 20),
    )];

    $squares = [];
    $sqrtValues = [
        '0', '-1', '1', '2', '0.25', '0.0001', '12345678901234567890', '0.00000000000000000001', '99.99999999999999999999',
        '1.00000000000000000001', '0.99999999999999999999', '3', '1e0', '100', '0.1', '1.00', '0.010000', '4.000000000000000000000001',
    ];

    foreach ($sqrtValues as $value) {
        foreach ([0, 4, 20, 40] as $scale) {
            $squares[] = ['input' => $value, 'scale' => $scale, ...tradingAnalyticsOutcome(
                static fn (): string => BcMath::sqrt(NumericValueAsString::of($value, 40)->toRawString(), $scale),
            )];
        }
    }

    for ($index = 0; $index < 300; $index++) {
        $value = tradingAnalyticsDecimal('sqrt', $index, tradingAnalyticsDraw('sqrt-integers', $index, 25), tradingAnalyticsDraw('sqrt-decimals', $index, 45));
        $scale = tradingAnalyticsDraw('sqrt-scale', $index, 45);

        $squares[] = ['input' => $value, 'scale' => $scale, ...tradingAnalyticsOutcome(
            static fn (): string => BcMath::sqrt($value, $scale),
        )];
    }

    $exponents = [];

    foreach (['1', '0.001', '123.45', '-0.05', '0.1', '9', '10', '0.00000000000000000000123', '+7', '00012.5', '-999'] as $value) {
        $exponents[] = ['value' => $value, 'exponent' => BcMath::exponent($value)];
    }

    $shifts = [];

    foreach (['1', '0.001', '123.45', '-0.05', '-123.456', '0', '7.25'] as $value) {
        foreach ([-5, -2, -1, 0, 1, 2, 5] as $places) {
            $shifts[] = ['value' => $value, 'places' => $places, 'shifted' => BcMath::shift($value, $places)];
        }
    }

    tradingAnalyticsContract('bcmath', [
        'nth_root' => $roots,
        'sqrt' => $squares,
        'exponent' => $exponents,
        'shift' => $shifts,
    ]);
});

it('pins the float paths', function (): void {
    $strings = [];

    foreach (tradingAnalyticsFloats() as $float) {
        $strings[] = ['bits' => tradingAnalyticsBits($float), 'string' => (string) $float];
    }

    $rounded = [];
    $roundInputs = [
        ...tradingAnalyticsFloats(), 0.05, 0.15, 0.25, 0.35, 0.45, 1.45, 2.675, 1234.55, 0.285, -0.25, -1.45, 1e15 + 0.5,
        1e16, 4503599627370495.5, 1.0000000000000002, 0.9499999999999999, 7.05, 7.15, 1.005,
    ];

    foreach ($roundInputs as $float) {
        $result = round($float, 1);

        $rounded[] = ['bits' => tradingAnalyticsBits($float), 'rounded' => tradingAnalyticsBits($result), 'string' => (string) $result];
    }

    $frequency = new ReflectionMethod(TradingFrequency::class, 'calculateFrequency');
    $gaps = [1.0, 0.5, 3600.0, 3600.0001, 3601.0, 86400.0, 86401.0, 604800.0, 604801.0, 2678400.0, 2678401.0, 1e9, 7.0, 0.001, 1 / 3, 3600 / 7, 1e-6, 31536000.0, 1800.0, 900.0, 0.36];

    for ($index = 0; $index < 120; $index++) {
        $gaps[] = (1 + tradingAnalyticsDraw('gap-span', $index, 50_000_000)) / (1 + tradingAnalyticsDraw('gap-opens', $index, 5000));
    }

    $frequencies = [];

    foreach ($gaps as $gap) {
        /** @var NumericValueAsString $result */
        $result = $frequency->invoke(null, $gap);

        $frequencies[] = ['gap' => tradingAnalyticsBits($gap), 'frequency' => $result->toArray()];
    }

    $durations = [];
    $moments = [
        ['2024-01-01 10:00:00', '2024-01-01 11:00:00'],
        ['2024-01-01 10:00:00.250000', '2024-01-01 10:00:01.000001'],
        ['2024-01-01 10:00:00', '2024-01-01 10:00:00'],
        ['2023-01-01 00:00:00.123456', '2024-01-01 00:00:00'],
        ['1969-12-31 23:59:59.500000', '1970-01-01 00:00:00.250000'],
        ['2000-01-01 00:00:00', '2030-06-15 13:14:15.999999'],
        ['2024-03-31 01:59:59', '2024-03-31 03:00:00'],
    ];

    foreach ($moments as [$opened, $closed]) {
        $seconds = Carbon::parse($opened)->diffInSeconds(Carbon::parse($closed));

        $durations[] = [
            'open_time' => $opened,
            'close_time' => $closed,
            'seconds' => tradingAnalyticsBits($seconds),
            'value' => NumericValueAsString::of($seconds, 2)->toRawString(),
        ];
    }

    tradingAnalyticsContract('floats', [
        'to_string' => $strings,
        'round' => $rounded,
        'frequency' => $frequencies,
        'durations' => $durations,
    ]);
});

it('pins the win-rate buckets', function (): void {
    $moments = [
        '2024-01-16T04:30:00+00:00', '2024-01-15T23:30:00-05:00', '2020-12-31T23:59:59Z', '2021-01-01T00:00:00Z',
        '2021-01-03T23:00:00Z', '2021-01-04T00:00:00Z', '2026-12-28T12:00:00Z', '2027-01-01T00:30:00+01:00',
        '2024-02-29T22:30:00Z', '2024-03-31T01:30:00Z', '2015-12-31T23:00:00-08:00', '0999-06-15T12:00:00Z',
    ];

    $original = date_default_timezone_get();
    $buckets = [];

    try {
        foreach (['UTC', 'Europe/Bratislava', 'America/New_York', 'Asia/Kolkata', 'Pacific/Chatham'] as $timezone) {
            date_default_timezone_set($timezone);

            foreach ($moments as $moment) {
                $buckets[] = [
                    'moment' => $moment,
                    'timezone' => $timezone,
                    'daily' => Period::DAILY->bucketFor(Carbon::parse($moment)),
                    'weekly' => Period::WEEKLY->bucketFor(Carbon::parse($moment)),
                    'monthly' => Period::MONTHLY->bucketFor(Carbon::parse($moment)),
                ];
            }
        }
    } finally {
        date_default_timezone_set($original);
    }

    tradingAnalyticsContract('periods', ['buckets' => $buckets]);
});

it('pins trades', function (): void {
    $base = [
        'base_currency' => 'BTC',
        'quote_currency' => 'USD',
        'open_price' => '30000',
        'close_price' => '31000',
        'size' => '0.5',
        'direction' => 'buy',
        'open_time' => '2026-01-01 10:00:00',
        'commission' => '5',
        'close_time' => '2026-01-02 10:00:00',
    ];

    $variants = [
        'valid' => [],
        'sell' => ['direction' => 'sell'],
        'open' => ['close_time' => null],
        'no-commission' => ['commission' => null],
        'commission-absent' => ['commission' => '__unset'],
        'close-absent' => ['close_time' => '__unset'],
        'integers' => ['open_price' => 30000, 'close_price' => 31000, 'size' => 2, 'commission' => 0],
        'floats' => ['open_price' => 0.5, 'close_price' => 0.75, 'size' => 1000.25, 'commission' => 0.1],
        'exponents' => ['open_price' => '1.5e-14', 'close_price' => '2e-14', 'size' => '3E+5'],
        'huge' => ['open_price' => '1e300', 'close_price' => '2e300', 'size' => '1e-900'],
        'many-decimals' => ['open_price' => '0.00001', 'close_price' => '0.000011', 'size' => '0.000001'],
        'wide-scale' => ['size' => '0.12345678901234567890', 'open_price' => '1.1'],
        'zero-close' => ['close_price' => '0'],
        'negative-commission' => ['commission' => '-2.5'],
        'padded' => ['open_price' => ' 100 ', 'size' => "\t1\n"],
        'offset-times' => ['open_time' => '2026-01-01T10:00:00+02:00', 'close_time' => '2026-01-01T09:30:00Z'],
        'micro-times' => ['open_time' => '2026-01-01 10:00:00.123456', 'close_time' => '2026-01-01 10:00:01.5'],
        'date-only' => ['open_time' => '2026-01-01', 'close_time' => '2026-01-02'],
        'unix' => ['open_time' => '@1767261600', 'close_time' => '@1767348000'],
        't-separator' => ['open_time' => '2026-01-01T10:00', 'close_time' => '2026-01-01T10:00:59'],
        'missing-base' => ['base_currency' => '__unset'],
        'null-size' => ['size' => null],
        'missing-open-time' => ['open_time' => '__unset'],
        'blank-base' => ['base_currency' => "  \0"],
        'blank-quote' => ['quote_currency' => ''],
        'int-currency' => ['base_currency' => 5],
        'bool-price' => ['open_price' => true],
        'array-size' => ['size' => [1]],
        'object-commission' => ['commission' => ['amount' => 1]],
        'float-direction' => ['direction' => 1.5],
        'int-time' => ['open_time' => 1767261600],
        'bad-direction' => ['direction' => 'long'],
        'upper-direction' => ['direction' => 'BUY'],
        'close-before-open' => ['close_time' => '2025-12-31 10:00:00'],
        'zero-size' => ['size' => '0'],
        'negative-size' => ['size' => '-1'],
        'tiny-size' => ['size' => '1e-1001'],
        'zero-open' => ['open_price' => '0.0000000000'],
        'negative-close' => ['close_price' => '-0.01'],
        'garbage-price' => ['open_price' => 'abc'],
        'huge-exponent' => ['close_price' => '1e1001'],
        'bad-time' => ['open_time' => 'not a date'],
        'unicode' => ['base_currency' => 'ÉTH', 'quote_currency' => '€/'],
    ];

    $trades = [];

    foreach ($variants as $name => $changes) {
        $row = $base;

        foreach ($changes as $field => $value) {
            if ($value === '__unset') {
                unset($row[$field]);
            } else {
                $row[$field] = $value;
            }
        }

        $trades[] = ['name' => $name, 'row' => $row, ...tradingAnalyticsTradeOutcome($row)];
    }

    $returns = [];

    foreach (['valid', 'sell', 'many-decimals', 'zero-close', 'huge', 'negative-commission'] as $name) {
        $row = $base;

        foreach ($variants[$name] as $field => $value) {
            $row[$field] = $value;
        }

        $trade = Trade::fromArray($row);
        $results = [];

        foreach ([null, 0, 4, 20, 40] as $scale) {
            foreach ([false, true] as $net) {
                foreach ([false, true] as $percentage) {
                    $results[] = [
                        'scale' => $scale,
                        'net' => $net,
                        'percentage' => $percentage,
                        'roi' => $trade->roi(subtractCommissions: $net, asPercentage: $percentage, scale: $scale)->toRawString(),
                    ];
                }
            }
        }

        $returns[] = ['name' => $name, 'row' => $row, 'results' => $results];
    }

    tradingAnalyticsContract('trades', ['trades' => $trades, 'returns' => $returns]);
});

it('pins the analytics reports', function (): void {
    $row = static fn (string $base, string $quote, string $open, string $close, string $size, string $direction, string $openedAt, ?string $closedAt = null, ?string $commission = null): array => [
        'base_currency' => $base,
        'quote_currency' => $quote,
        'open_price' => $open,
        'close_price' => $close,
        'size' => $size,
        'direction' => $direction,
        'open_time' => $openedAt,
        'commission' => $commission,
        'close_time' => $closedAt,
    ];

    $losingStreak = [];

    for ($index = 0; $index < 500; $index++) {
        $day = Carbon::parse('2024-01-01 00:00:00')->addHours($index);
        $losingStreak[] = $row('BTC', 'USD', '100', '95', '1', 'buy', $day->toDateTimeString(), $day->copy()->addMinutes(30)->toDateTimeString());
    }

    $frequencyUnits = [];

    foreach ([['2024-01-01 00:00:00', 0], ['2024-01-01 00:20:00', 1], ['2024-01-01 10:00:00', 2], ['2024-01-03 00:00:00', 3], ['2024-01-20 00:00:00', 4], ['2024-06-01 00:00:00', 5]] as [$opened, $index]) {
        $frequencyUnits[] = $row(['BTC', 'ETH', 'SOL', 'XRP', 'ADA', 'DOT'][$index], 'USD', '10', '11', '1', 'buy', $opened);
    }

    $datasets = [];

    foreach (TradeDatasets::GOLDEN as $name) {
        $datasets[$name] = TradeDatasets::rows($name);
    }

    $datasets += [
        'empty' => [],
        'single-open' => [$row('BTC', 'USD', '100', '90', '1', 'sell', '2024-01-01 10:00:00', null, '1')],
        'single-closed' => [$row('BTC', 'USD', '100', '90', '1', 'sell', '2024-01-01 10:00:00', '2024-01-01 10:00:00', '1')],
        'edges' => [
            $row('BTC', 'USD', '100', '100', '1', 'buy', '2024-01-01 10:00:00', '2024-01-01 10:00:00'),
            $row('BTC', 'USD', '100', '0', '2', 'buy', '2024-01-01 11:00:00', '2024-01-01 12:00:00', '-0'),
            $row('ETH', 'BTC', '0.05', '0.05', '3', 'sell', '2024-01-01 11:30:00', '2024-01-01 12:00:00', '0.0001'),
            $row('BTC', 'ETH', '20', '21', '1', 'sell', '2024-01-01 11:45:00', '2024-01-01 12:00:01', '-1'),
            $row('ETH', 'USD', '10', '12', '1', 'buy', '2024-01-02 09:00:00'),
        ],
        'over-100-percent-loss-odd' => [
            $row('BTC', 'USD', '100', '350', '1', 'sell', '2024-01-01 10:00:00', '2024-01-01 11:00:00'),
        ],
        'over-100-percent-loss-even' => [
            $row('BTC', 'USD', '100', '110', '1', 'buy', '2024-01-01 10:00:00', '2024-01-01 11:00:00'),
            $row('BTC', 'USD', '100', '350', '1', 'sell', '2024-01-02 10:00:00', '2024-01-02 11:00:00', '2'),
        ],
        'losing-streak-500' => $losingStreak,
        'huge-and-tiny' => [
            $row('BTC', 'USD', '1e300', '1.5e300', '2', 'buy', '2024-01-01 10:00:00', '2024-01-01 11:00:00', '1e299'),
            $row('PEPE', 'USD', '0.0000000000001', '0.0000000000002', '1e-900', 'buy', '2024-01-01 12:00:00', '2024-01-01 13:00:00'),
            $row('BIG', 'USD', '1e1000', '9e999', '1', 'sell', '2024-01-01 14:00:00', '2024-01-01 15:00:00'),
            $row('BIG', 'USD', '1e1000', '1e1000', '1e-1000', 'buy', '2024-01-01 16:00:00'),
        ],
        'numeric-keys' => [
            $row('0', '1', '10', '11', '1', 'buy', '2024-01-01 10:00:00', '2024-01-01 11:00:00'),
            $row('1', '0', '10', '9', '1', 'buy', '2024-01-01 12:00:00', '2024-01-01 13:00:00'),
            $row('2', '0', '10', '12', '1', 'sell', '2024-01-01 14:00:00', '2024-01-01 15:00:00'),
        ],
        'escaping' => [
            $row('ÉTH', '€/', '10', '11', '1', 'buy', '2024-01-01 10:00:00', '2024-01-01 11:00:00'),
            $row('😀', 'a"b\\c', '10', '9', '1', 'buy', '2024-01-01 12:00:00', '2024-01-01 13:00:00', '0.1'),
        ],
        'offsets-and-micros' => [
            $row('BTC', 'USD', '100', '101', '1', 'buy', '2024-01-01T10:00:00.123456+02:00', '2024-01-01T09:00:00.5Z'),
            $row('BTC', 'USD', '100', '99', '1', 'sell', '2024-01-07T23:30:00-05:00', '2024-01-08T05:00:00.000001Z'),
            $row('ETH', 'USD', '10', '11', '1', 'buy', '2024-01-31T23:59:59.999999Z', '2024-02-01 01:30:00'),
        ],
        'zone-less-close' => [
            $row('ETH', 'USD', '10', '11', '1', 'buy', '2024-01-31T23:59:59.999999Z', '2024-02-01 00:00:00'),
        ],
        'frequency-units' => $frequencyUnits,
        'sub-unit-losses' => [
            $row('BTC', 'USD', '100', '110', '1', 'buy', '2024-01-01 10:00:00', '2024-01-01 11:00:00'),
            $row('BTC', 'USD', '100', '99.999', '1', 'buy', '2024-01-02 10:00:00', '2024-01-02 11:00:00'),
        ],
        // Zone-less times on DST changes: each row is a gap or a fold in one of the case zones.
        'dst-changes' => [
            $row('XRP', 'USD', '10', '11', '1', 'buy', '2024-03-10 01:30:00', '2024-03-10 02:30:00'),
            $row('ADA', 'USD', '10', '11', '1', 'buy', '2024-03-31 01:30:00', '2024-03-31 02:30:00'),
            $row('BTC', 'USD', '10', '11', '1', 'buy', '2024-04-07 01:30:00', '2024-04-07 02:30:00'),
            $row('ETH', 'USD', '10', '9', '1', 'buy', '2024-10-27 01:30:00', '2024-10-27 02:30:00'),
            $row('SOL', 'USD', '10', '11', '1', 'sell', '2024-11-03 00:30:00', '2024-11-03 01:30:00'),
        ],
    ];

    $cases = [];
    $case = static function (string $name, string $dataset, array $options = []) use (&$cases): void {
        $cases[] = ['name' => $name, 'dataset' => $dataset, 'options' => (object) $options];
    };

    foreach (array_keys($datasets) as $name) {
        $case($name, $name);
    }

    foreach (['mixed-signs', 'zero-variance-loss', 'random-2500'] as $name) {
        $case("{$name}@risk-free-rate", $name, ['risk_free_rate' => '0.0005']);
    }

    $case('mixed-signs@scale-0', 'mixed-signs', ['scale' => 0]);
    $case('mixed-signs@scale-30', 'mixed-signs', ['scale' => 30]);
    $case('huge-and-tiny@scale-2', 'huge-and-tiny', ['scale' => 2]);
    $case('tiny@weekly', 'tiny', ['period' => 'weekly']);
    $case('random-2500@monthly', 'random-2500', ['period' => 'monthly']);
    $case('offsets-and-micros@bratislava-weekly', 'offsets-and-micros', ['period' => 'weekly', 'timezone' => 'Europe/Bratislava']);
    $case('mixed-signs@new-york', 'mixed-signs', ['timezone' => 'America/New_York']);
    $case('zone-less-close@bratislava', 'zone-less-close', ['timezone' => 'Europe/Bratislava']);
    $case('sub-unit-losses@scale-2', 'sub-unit-losses', ['scale' => 2]);
    $case('dst-changes@bratislava', 'dst-changes', ['timezone' => 'Europe/Bratislava']);
    $case('dst-changes@new-york', 'dst-changes', ['timezone' => 'America/New_York']);
    $case('dst-changes@sydney', 'dst-changes', ['timezone' => 'Australia/Sydney']);
    $case('mixed-signs@only-profit-factor', 'mixed-signs', ['only' => ['ProfitFactor']]);
    $case('mixed-signs@only-wins-streaks', 'mixed-signs', ['only' => ['Wins', 'Streaks']]);
    $case('mixed-signs@only-frequency', 'mixed-signs', ['only' => ['TradingFrequency']]);
    $case('mixed-signs@only-unrealized-net', 'mixed-signs', ['only' => ['UnrealizedNetProfitAndLoss']]);
    $case('mixed-signs@only-net-cumulative', 'mixed-signs', ['only' => ['NetCumulativeReturn']]);
    $case('mixed-signs@except', 'mixed-signs', ['except' => ['RealizedGrossProfitAndLoss', 'MaxDrawdown', 'Counts']]);
    $case('empty@only-wins', 'empty', ['only' => ['Wins']]);
    $case('empty@except-everything', 'empty', ['except' => array_map(class_basename(...), Analytics::for(LazyCollection::empty())->metrics())]);

    $datasets['out-of-order'] = [
        $row('BTC', 'USD', '100', '110', '1', 'buy', '2024-01-01 10:00:00', '2024-01-02 10:00:00'),
        $row('BTC', 'USD', '100', '120', '1', 'buy', '2024-01-01 09:00:00'),
        $row('ETH', 'USD', '100', '90', '1', 'buy', '2024-01-01 08:00:00', '2024-01-01 12:00:00'),
    ];
    $datasets['invalid-row'] = [
        $row('BTC', 'USD', '100', '110', '1', 'buy', '2024-01-01 10:00:00', '2024-01-01 11:00:00'),
        [...$row('BTC', 'USD', '100', '110', '1', 'buy', '2024-01-01 10:00:00'), 'size' => null],
    ];

    $case('out-of-order', 'out-of-order');
    $case('out-of-order@order-free', 'out-of-order', ['except' => ['MaxDrawdown', 'Streaks', 'GrossCumulativeReturn', 'NetCumulativeReturn']]);
    $case('invalid-row', 'invalid-row');

    $original = date_default_timezone_get();

    try {
        foreach ($cases as $index => $entry) {
            $options = (array) $entry['options'];

            date_default_timezone_set($options['timezone'] ?? 'UTC');

            $cases[$index] += tradingAnalyticsOutcome(static function () use ($datasets, $entry, $options): string {
                $engine = isset($options['risk_free_rate']) ? RiskFreeRateAnalytics::class : Analytics::class;
                $analytics = $engine::for(Trade::collect($datasets[$entry['dataset']]));
                $calculator = static fn (string $name): string => 'RoundlyConsulting\\TradingAnalytics\\Analytics\\'.$name;

                if (isset($options['scale'])) {
                    $analytics->scale($options['scale']);
                }

                if (isset($options['period'])) {
                    $analytics->usingWinRatePeriod(Period::from($options['period']));
                }

                if (isset($options['only'])) {
                    $analytics->only(array_map($calculator, $options['only']));
                }

                if (isset($options['except'])) {
                    $analytics->except(array_map($calculator, $options['except']));
                }

                return $analytics->calculate()->toJson();
            });
        }
    } finally {
        date_default_timezone_set($original);
    }

    tradingAnalyticsContract('analytics', [
        'risk_free_rate' => (new RiskFreeRateAnalytics(LazyCollection::empty()))->scale(10)->calculate()->riskAdjustedReturns?->riskFreeRate->toRawString(),
        'metrics' => array_map(class_basename(...), Analytics::for(LazyCollection::empty())->metrics()),
        'datasets' => $datasets,
        'cases' => $cases,
    ]);
});

it('pins the strict config readers', function (): void {
    $values = [null, '', '   ', '8', ' 8 ', '08', '+8', '0', '-1', 'ten', '10.5', '1e1', 8, 0, -3, 10.0, true];
    $scales = [];

    foreach ($values as $value) {
        $scales[] = ['input' => $value, ...tradingAnalyticsOutcome(
            static fn (): int => Config::for(['trading-analytics.scale' => $value])->integer('trading-analytics.scale', 10, min: 0),
        )];
    }

    $periods = [];

    foreach ([null, '', ' ', 'daily', 'weekly', 'monthly', 'Weekly', ' weekly', 'yearly', 'DAILY'] as $value) {
        $periods[] = ['input' => $value, ...tradingAnalyticsOutcome(
            static fn (): string => Config::for(['trading-analytics.win_rate_period' => $value])->enum('trading-analytics.win_rate_period', Period::class, Period::DAILY)->value,
        )];
    }

    tradingAnalyticsContract('config', ['scale' => $scales, 'win_rate_period' => $periods]);
});
