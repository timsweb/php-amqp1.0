<?php

declare(strict_types=1);

namespace AMQP10\Exception;

/**
 * The broker refused to attach a link, e.g. because the target queue or exchange does not exist.
 * Retrying on the same address will not help, so reconnect logic does not retry this.
 *
 * Some brokers (IBM MQ) accept the ATTACH and detach at once instead, which surfaces as the parent
 * LinkDetachedException: catch that to handle both.
 */
class LinkRefusedException extends LinkDetachedException {}
