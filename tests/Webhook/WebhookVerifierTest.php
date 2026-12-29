<?php

declare(strict_types=1);

namespace Paycadoo\Tests\Webhook;

use Paycadoo\Exception\ConfigException;
use Paycadoo\Webhook\WebhookVerifier;
use PHPUnit\Framework\TestCase;

final class WebhookVerifierTest extends TestCase
{
    private const SECRET = 'project-secret';
    private const ORDER_ID = '3f2b8c1e-4d5a-4f8b-9c2d-1a2b3c4d5e6f';

    /** Computed by the JavaScript client for the order of `event()`. */
    private const SIGNATURE = 'cbcc43b3c7dab6c46f9a7c17d6aaff35c2c623456d95b06682ef609b8fb2d5cc';

    private static function event(array $order = [], array $event = []): array
    {
        return $event + [
            'type' => 'order',
            'order' => $order + [
                'id' => self::ORDER_ID,
                'status' => 'PAID',
                'price' => 12900,
                'currency' => 'PLN',
                'projectId' => 'p1',
                'customerId' => 'c1',
                'payments' => [],
            ],
            'signature' => self::SIGNATURE,
        ];
    }

    public function testAcceptsASignedDelivery(): void
    {
        $verifier = new WebhookVerifier(self::SECRET);

        foreach ([self::event(), json_encode(self::event())] as $body) {
            $result = $verifier->parse($body);

            self::assertTrue($result->isOk());
            self::assertSame(self::event(), $result->getEvent());
            self::assertNull($result->getReason());
            self::assertNull($result->getMessage());
        }
    }

    public function testTakesADeliveryWithoutATypeForAnOrder(): void
    {
        $event = self::event();
        unset($event['type']);

        $result = (new WebhookVerifier(self::SECRET))->parse($event);

        self::assertSame('order', $result->getEvent()['type']);
    }

    /** @dataProvider forged */
    public function testRejectsAChangedDelivery(array $event): void
    {
        $result = (new WebhookVerifier(self::SECRET))->parse((string) json_encode($event));

        self::assertFalse($result->isOk());
        self::assertSame('bad_signature', $result->getReason());
        self::assertSame('Signature does not match', $result->getMessage());
        self::assertNull($result->getEvent());
    }

    public function forged(): array
    {
        return [
            'amount' => [self::event(['price' => 1])],
            'status' => [self::event(['status' => 'REFUNDED'])],
            'currency' => [self::event(['currency' => 'EUR'])],
            'type' => [self::event([], ['type' => 'refund'])],
            'last character of the signature' => [
                self::event([], ['signature' => substr(self::SIGNATURE, 0, -1) . 'd']),
            ],
            'short signature' => [self::event([], ['signature' => 'short'])],
            'amount of another type' => [self::event(['price' => ['a' => 1]])],
            'no amount' => [self::event(['price' => null])],
            'currency of another type' => [self::event(['currency' => ['PLN']])],
        ];
    }

    public function testRejectsADeliverySignedWithAnotherSecret(): void
    {
        self::assertFalse((new WebhookVerifier('wrong'))->parse(self::event())->isOk());
    }

    /**
     * @dataProvider unreadable
     * @param mixed $body
     */
    public function testExplainsWhatItCannotRead($body, string $reason): void
    {
        $result = (new WebhookVerifier(self::SECRET))->parse($body);

        self::assertFalse($result->isOk());
        self::assertSame($reason, $result->getReason());
        self::assertNotSame('', (string) $result->getMessage());
    }

    public function unreadable(): array
    {
        return [
            'html' => ['<html>502 Bad Gateway</html>', 'invalid_json'],
            'empty text' => ['', 'invalid_json'],
            'broken characters' => ["{\"a\":\"\xff\"}", 'invalid_json'],
            'too deep' => [str_repeat('[', 600) . str_repeat(']', 600), 'invalid_json'],
            'null' => [null, 'malformed'],
            'false' => [false, 'malformed'],
            'object' => [new \stdClass(), 'malformed'],
            'list' => ['[]', 'malformed'],
            'number' => ['1', 'malformed'],
            'no order' => [['signature' => 'abc'], 'malformed'],
            'order of another type' => [['order' => 'x', 'signature' => 'abc'], 'malformed'],
            'no signature' => [['order' => ['id' => self::ORDER_ID, 'status' => 'PAID']], 'malformed'],
            'signature of another type' => [self::event([], ['signature' => ['x']]), 'malformed'],
            'no id' => [['order' => ['status' => 'PAID'], 'signature' => 'abc'], 'malformed'],
            'id of another type' => [self::event(['id' => 1]), 'malformed'],
            'status of another type' => [self::event(['status' => []]), 'malformed'],
        ];
    }

    /**
     * @dataProvider emptySecrets
     * @param mixed $secret
     */
    public function testRefusesAnEmptySecret($secret): void
    {
        $this->expectException(ConfigException::class);

        new WebhookVerifier($secret);
    }

    public function emptySecrets(): array
    {
        return [[''], [' '], [null], [false]];
    }

    public function testDoesNotShowTheSecretInADump(): void
    {
        self::assertStringNotContainsString(self::SECRET, print_r(new WebhookVerifier(self::SECRET), true));
    }

    public function testGivesBothDeliveriesOfOneChangeTheSameKey(): void
    {
        self::assertSame(self::ORDER_ID . ':PAID', WebhookVerifier::eventKey(self::event()));
        self::assertSame(self::ORDER_ID . ':REFUNDED', WebhookVerifier::eventKey(self::event(['status' => 'REFUNDED'])));
    }

    public function testMakesNoKeyOfAnEventWithoutAnOrder(): void
    {
        $this->expectException(ConfigException::class);

        WebhookVerifier::eventKey(['order' => ['id' => self::ORDER_ID]]);
    }

    /** @param mixed $body */
    private static function failNotification($body): array
    {
        return ['webhook' => [
            'id' => 'wh-1',
            'status' => 'FAIL',
            'url' => 'https://merchant.test/hook',
            'tries' => 7,
            'timeoutStrategy' => 'NO_TIMEOUT',
            'body' => $body,
        ]];
    }

    public function testReadsTheOrderOfAFailNotification(): void
    {
        $hex = bin2hex((string) json_encode(self::event()));

        $result = WebhookVerifier::parseFailNotification((string) json_encode(self::failNotification($hex)));

        self::assertTrue($result->isOk());
        self::assertSame([
            'webhookId' => 'wh-1',
            'url' => 'https://merchant.test/hook',
            'status' => 'FAIL',
            'tries' => 7,
            'timeoutStrategy' => 'NO_TIMEOUT',
            'orderId' => self::ORDER_ID,
            'event' => self::event(),
        ], $result->getNotification());
    }

    /**
     * @dataProvider lostBodies
     * @param mixed $body
     */
    public function testReadsAFailNotificationWithoutItsOrder($body): void
    {
        $result = WebhookVerifier::parseFailNotification(self::failNotification($body));

        self::assertTrue($result->isOk());
        self::assertSame('wh-1', $result->getNotification()['webhookId']);
        self::assertNull($result->getNotification()['orderId']);
        self::assertNull($result->getNotification()['event']);
    }

    public function lostBodies(): array
    {
        return [
            'cut' => [substr(bin2hex((string) json_encode(self::event())), 0, 40)],
            'cut in the middle of a byte' => [substr(bin2hex((string) json_encode(self::event())), 0, 41)],
            'not hex' => ['not-hex-at-all'],
            'null' => [null],
            'another type' => [[1]],
        ];
    }

    public function testExplainsAFailNotificationItCannotRead(): void
    {
        self::assertSame('malformed', WebhookVerifier::parseFailNotification('{"nope":true}')->getReason());
        self::assertSame('malformed', WebhookVerifier::parseFailNotification(['webhook' => 1])->getReason());
        self::assertSame('malformed', WebhookVerifier::parseFailNotification(null)->getReason());
        $result = WebhookVerifier::parseFailNotification('nope');
        self::assertFalse($result->isOk());
        self::assertSame('invalid_json', $result->getReason());
        self::assertNull($result->getNotification());
    }
}
