<?php

declare(strict_types=1);

use App\Tests\E2E\E2ETestCase;

/*
 * web/e2e/transfers.spec.ts and original README "Moving items between lists":
 * the user edits the text and moves the item in one step, both lists move to
 * a new revision, and Undo puts the item back into the source list.
 */
describe('moving items', function () {
    it('moves an item to another list with a new text and undoes the move', function () {
        $food = E2ETestCase::list('food');
        $clothes = E2ETestCase::list('clothes');
        $item = E2ETestCase::addItem('Milk', $food, ['author' => 'Alex']);
        $id = E2ETestCase::intVal($item['id']);
        $headers = E2ETestCase::h($food) + E2ETestCase::target($clothes);
        $operation = bin2hex(random_bytes(16));

        $moved = E2ETestCase::request('POST', "/items/{$id}/transfer", [
            'json' => ['operation_id' => $operation, 'expected' => $item, 'text' => 'Shirt'],
            'headers' => $headers,
        ]);
        E2ETestCase::assertStatusCode($moved, 200);

        $movedItem = E2ETestCase::row($moved->json['item']);

        expect($moved->json['operation_id'])->toBe($operation);
        expect($movedItem)->toHaveKeys(['id', 'text', 'emoji', 'author', 'done', 'rev']);
        expect($movedItem['id'])->toBe($id);
        expect($movedItem['text'])->toBe('Shirt');

        $target = E2ETestCase::request('GET', '/list', ['headers' => E2ETestCase::h($clothes)]);
        $source = E2ETestCase::request('GET', '/list', ['headers' => E2ETestCase::h($food)]);

        E2ETestCase::assertStatusCode($target, 200);

        expect(array_map(static fn (array $targetItem): array => [$targetItem['text'], $targetItem['author']], E2ETestCase::items($target)))->toBe([['Shirt', 'Alex']]);
        expect(E2ETestCase::revision($target))->toBe(E2ETestCase::intVal($moved->json['target_revision']));
        E2ETestCase::assertStatusCode($source, 200);

        expect(E2ETestCase::items($source))->toBe([]);
        expect(E2ETestCase::revision($source))->toBe(E2ETestCase::revision($moved));

        // Undo puts the item back into the source list with its original text.
        $undone = E2ETestCase::request('POST', "/items/{$id}/transfer/undo", ['json' => ['operation_id' => $operation], 'headers' => $headers]);

        E2ETestCase::assertStatusCode($undone, 200);
        expect($undone->json)->toBe(['ok' => true]);

        $target = E2ETestCase::request('GET', '/list', ['headers' => E2ETestCase::h($clothes)]);
        $source = E2ETestCase::request('GET', '/list', ['headers' => E2ETestCase::h($food)]);

        E2ETestCase::assertStatusCode($source, 200);

        expect(E2ETestCase::texts($source))->toBe(['Milk']);
        E2ETestCase::assertStatusCode($target, 200);

        expect(E2ETestCase::items($target))->toBe([]);

        // Undo is idempotent.
        $again = E2ETestCase::request('POST', "/items/{$id}/transfer/undo", ['json' => ['operation_id' => $operation], 'headers' => $headers]);

        E2ETestCase::assertStatusCode($again, 200);
    });

    it('refuses a move when the item changed in the meantime', function () {
        $food = E2ETestCase::list('food');
        $clothes = E2ETestCase::list('clothes');
        $item = E2ETestCase::addItem('Milk', $food);
        $id = E2ETestCase::intVal($item['id']);

        // Another device edits the item before the user moves it.
        E2ETestCase::assertStatusCode(E2ETestCase::request('PATCH', "/items/{$id}", ['json' => ['text' => 'Water'], 'headers' => E2ETestCase::h($food)]), 200);

        $stale = E2ETestCase::request('POST', "/items/{$id}/transfer", [
            'json' => ['operation_id' => bin2hex(random_bytes(16)), 'expected' => $item],
            'headers' => E2ETestCase::h($food) + E2ETestCase::target($clothes),
        ]);

        E2ETestCase::assertStatusCode($stale, 409);
        E2ETestCase::assertDetail($stale, 'transfer_changed');

        $source = E2ETestCase::request('GET', '/list', ['headers' => E2ETestCase::h($food)]);

        E2ETestCase::assertStatusCode($source, 200);

        expect(E2ETestCase::texts($source))->toBe(['Water']);
    });

    it('refuses a move into the same list', function () {
        $food = E2ETestCase::list('food');
        $item = E2ETestCase::addItem('Milk', $food);

        $same = E2ETestCase::request('POST', '/items/'.E2ETestCase::intVal($item['id']).'/transfer', [
            'json' => ['operation_id' => bin2hex(random_bytes(16)), 'expected' => $item],
            'headers' => E2ETestCase::h($food) + E2ETestCase::target($food),
        ]);

        E2ETestCase::assertStatusCode($same, 400);
        E2ETestCase::assertDetail($same, 'transfer_same_list');
    });
});
