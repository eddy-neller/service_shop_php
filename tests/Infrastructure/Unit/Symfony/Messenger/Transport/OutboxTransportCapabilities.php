<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Unit\Symfony\Messenger\Transport;

use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;
use Symfony\Component\Messenger\Transport\Receiver\MessageCountAwareInterface;
use Symfony\Component\Messenger\Transport\TransportInterface;

/**
 * Les capacités de `MongoOutboxTransport`, réunies pour pouvoir les simuler.
 *
 * La classe est finale, et PHPUnit refuse l'intersection des trois interfaces : `TransportInterface`
 * et `ListableReceiverInterface` déclarent chacune `get()`, `ack()` et `reject()`. PHP, lui, accepte
 * qu'une interface les hérite des deux, puisqu'elles viennent du même `ReceiverInterface`.
 */
interface OutboxTransportCapabilities extends TransportInterface, MessageCountAwareInterface, ListableReceiverInterface
{
}
