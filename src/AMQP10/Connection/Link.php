<?php

declare(strict_types=1);

namespace AMQP10\Connection;

/**
 * What Session needs from a link to route frames to it.
 */
interface Link
{
    public function name(): string;

    /** Our (local) handle for this link. */
    public function handle(): int;

    /** Whether our end of the link is attached (we have not sent DETACH). */
    public function isAttached(): bool;

    /**
     * The broker detached its end of the link.
     *
     * @param  mixed  $error  decoded AMQP error (described type 0x1d), or null
     */
    public function onRemoteDetach(mixed $error): void;
}
