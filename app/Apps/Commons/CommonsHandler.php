<?php

namespace App\Apps\Commons;

use RuntimeException;

/**
 * Gives one data app one kind of Commons service: its own resource and its own login, delivered
 * to its own Secret and proven before the install goes on. One handler per kind, so a new kind
 * of Commons service is one class, with no change to the allocator or the renderer.
 */
interface CommonsHandler
{
    /**
     * Create (or find) the app's resource and login, and return its binding: what the renderer
     * fills `${requires.<key>.*}` with. Safe to run any number of times.
     *
     * @return array<string, mixed>
     *
     * @throws RuntimeException when the resource or its login can't be made to work
     */
    public function allocate(CommonsRequest $request): array;
}
