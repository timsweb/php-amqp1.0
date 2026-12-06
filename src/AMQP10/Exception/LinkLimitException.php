<?php

declare(strict_types=1);

namespace AMQP10\Exception;

/**
 * Every link handle the session allows is in use. Close publishers/consumers you no longer need.
 */
class LinkLimitException extends MessagingException {}
