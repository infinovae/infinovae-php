<?php

declare(strict_types=1);

namespace Infinovae;

/**
 * The items of a paged list, page after page, fetched as you iterate:
 *
 *     foreach ($client->invoice->listAll(['status' => 'draft']) as $invoice) { … }
 *
 * Each `foreach` starts again from the first page.
 *
 * @template T
 * @implements \IteratorAggregate<int, T>
 */
final class Pager implements \IteratorAggregate
{
    /**
     * @param \Closure(): \Generator<int, T> $walk
     *
     * @internal Made by the client.
     */
    public function __construct(private readonly \Closure $walk)
    {
    }

    /** @return \Generator<int, T> */
    public function getIterator(): \Generator
    {
        return ($this->walk)();
    }

    /**
     * Every item in an array. Mind long lists: prefer `foreach`.
     *
     * @return list<T>
     */
    public function toArray(): array
    {
        return iterator_to_array($this->getIterator(), false);
    }
}
