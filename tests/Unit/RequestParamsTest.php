<?php

declare(strict_types=1);

/**
 * The scalar request parameters follow pydantic's lax mode, measured against
 * FastAPI 0.165.2 (app/main.py declares `item_id: int`, `base: int | None`,
 * `done: bool` as path and query parameters).
 */

describe('request parameters', function (): void {
    it('int — Python int() syntax and a zero fraction are accepted', function (): void {
        expect(App\Http\RequestParams::integer('7', 'query.base'))->toBe(7)
            ->and(App\Http\RequestParams::integer(' 1 ', 'query.base'))->toBe(1)
            ->and(App\Http\RequestParams::integer('1_0', 'query.base'))->toBe(10)
            ->and(App\Http\RequestParams::integer('-3', 'path.item_id'))->toBe(-3)
            ->and(App\Http\RequestParams::integer('+1', 'query.base'))->toBe(1)
            ->and(App\Http\RequestParams::integer('1.0', 'query.base'))->toBe(1)
            ->and(App\Http\RequestParams::integer('1.000', 'query.base'))->toBe(1);
    });

    it('int — anything else is 422 with the pydantic message', function (): void {
        foreach (['abc', '', '1.5', '1e3', '1..2', '.5', '_1', '1_', '0x10'] as $input) {
            try {
                App\Http\RequestParams::integer($input, 'query.base');
                PHPUnit\Framework\Assert::fail("'$input' should not parse");
            } catch (App\Exception\ValidationFailed $e) {
                PHPUnit\Framework\Assert::assertSame(
                    'query.base: Input should be a valid integer, unable to parse string as an integer',
                    $e->detail,
                );
                PHPUnit\Framework\Assert::assertSame(422, $e->status);
            }
        }

        expect(true)->toBeTrue();
    });

    it('bool — pydantic lax words in any case, else "unable to interpret input"', function (): void {
        foreach (['true', '1', 't', 'y', 'yes', 'on', 'TRUE', 'Yes'] as $input) {
            expect(App\Http\RequestParams::boolean($input, 'query.done'))->toBeTrue();
        }
        foreach (['false', '0', 'f', 'n', 'no', 'off', 'FALSE', 'Off', 'N'] as $input) {
            expect(App\Http\RequestParams::boolean($input, 'query.done'))->toBeFalse();
        }

        foreach (['', 'maybe', '2', 'true ', ' y', '1.0'] as $input) {
            try {
                App\Http\RequestParams::boolean($input, 'query.done');
                PHPUnit\Framework\Assert::fail("'$input' should not parse");
            } catch (App\Exception\ValidationFailed $e) {
                PHPUnit\Framework\Assert::assertSame('query.done: Input should be a valid boolean, unable to interpret input', $e->detail);
            }
        }

        expect(true)->toBeTrue();
    });
});
