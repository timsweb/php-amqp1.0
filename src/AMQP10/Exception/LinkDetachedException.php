<?php

declare(strict_types=1);

namespace AMQP10\Exception;

/**
 * The broker detached an established link, e.g. because its queue was deleted or a limit was
 * exceeded. The message carries the broker's error.
 */
class LinkDetachedException extends MessagingException {}
