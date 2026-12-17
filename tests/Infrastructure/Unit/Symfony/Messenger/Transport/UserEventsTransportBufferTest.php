<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Unit\Symfony\Messenger\Transport;

use App\Infrastructure\Symfony\Messenger\Transport\BoundedSqsTransportFactory;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Symfony\Component\Yaml\Yaml;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Le transport `user_events` ne reçoit qu'un message à la fois.
 *
 * `ResetServicesListener` réinitialise le transport après chaque message traité, et ce `reset()` rend
 * visibles tous les messages reçus d'avance. Avec le lot par défaut du bridge (9), une rafale les
 * faisait recevoir de nouveau à chaque message traité, jusqu'au `maxReceiveCount` de la file (5) :
 * ils partaient en DLQ sans avoir atteint un handler. Relevé par `R4-burst-delivered` du check
 * d'autonomie, le 2026-12-17 : 12 faits sur 30.
 *
 * Le test lit les options de `config/packages/messenger.yaml` — en `test`, le transport est
 * `in-memory://`, et aucun test sur le conteneur ne verrait l'option disparaître.
 */
final class UserEventsTransportBufferTest extends TestCase
{
    private const string DSN = 'sqs://aws-local:4566/shop-user-events?sslmode=disable&auto_setup=false&region=eu-west-3&access_key=k&secret_key=s';

    public function testAResetReleasesNoMessageReceivedAhead(): void
    {
        $actions = [];
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$actions): MockResponse {
            $action = substr($options['normalized_headers']['x-amz-target'][0] ?? '', strlen('x-amz-target: AmazonSQS.'));
            $actions[] = $action;

            return new MockResponse(match ($action) {
                'GetQueueUrl' => '{"QueueUrl":"http://aws-local:4566/000000000000/shop-user-events"}',
                // SQS rend au plus ce qu'on lui demande : ici, une file pleine.
                'ReceiveMessage' => self::messages(json_decode($options['body'], true)['MaxNumberOfMessages']),
                default => '{}',
            }, ['response_headers' => ['content-type: application/x-amz-json-1.0']]);
        });
        $serializer = $this->createStub(SerializerInterface::class);
        $serializer->method('decode')->willReturn(new Envelope(new \stdClass()));

        $transport = (new BoundedSqsTransportFactory($client, new NullLogger()))
            ->createTransport(self::DSN, $this->userEventsOptions(), $serializer);
        iterator_to_array($transport->get());
        self::assertInstanceOf(ResetInterface::class, $transport);
        $transport->reset();

        self::assertNotContains('ChangeMessageVisibility', $actions, 'Un reset a relâché des messages reçus d\'avance.');
    }

    /**
     * @return array<string, mixed>
     */
    private function userEventsOptions(): array
    {
        $config = Yaml::parseFile(\dirname(__DIR__, 6) . '/config/packages/messenger.yaml');

        return $config['framework']['messenger']['transports']['user_events']['options'] ?? [];
    }

    private static function messages(int $count): string
    {
        $messages = [];
        for ($i = 1; $i <= $count; ++$i) {
            $messages[] = ['MessageId' => "m$i", 'ReceiptHandle' => "r$i", 'Body' => '{}'];
        }

        return json_encode(['Messages' => $messages], \JSON_THROW_ON_ERROR);
    }
}
