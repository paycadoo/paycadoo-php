<?php

declare(strict_types=1);

namespace Paycadoo\Tests\Webhook;

use Paycadoo\Exception\ConfigException;
use Paycadoo\Webhook\Signature;
use PHPUnit\Framework\TestCase;

final class SignatureTest extends TestCase
{
    private const SECRET = 'project-secret';
    private const ORDER = [
        'id' => '3f2b8c1e-4d5a-4f8b-9c2d-1a2b3c4d5e6f',
        'status' => 'PAID',
        'price' => 12900,
        'currency' => 'PLN',
    ];

    /**
     * The signatures were computed by the JavaScript client, not by this package.
     *
     * @dataProvider knownSignatures
     * @param mixed $price
     */
    public function testComputesTheSignatureOfTheJavaScriptClient($price, string $signature): void
    {
        $order = ['price' => $price] + self::ORDER;

        self::assertSame($signature, Signature::compute(self::SECRET, 'order', $order));
        self::assertTrue(Signature::verify(self::SECRET, 'order', $order, $signature));
    }

    public function knownSignatures(): array
    {
        $usual = 'cbcc43b3c7dab6c46f9a7c17d6aaff35c2c623456d95b06682ef609b8fb2d5cc';

        return [
            'usual' => [12900, $usual],
            'sent as text' => ['12900', $usual],
            'decoded as a float' => [12900.0, $usual],
            'zero' => [0, '7b78f191495cdff29aa38628006eb72c9a89c0cddb2d7a14562fcd804a1281d6'],
            'large' => [9007199254740991, 'a10145232f7d969712c5214fe2469023a68ace54d428102200223b69f651fa80'],
            'fraction' => [129.5, '62fd3e50c6ccd72fa187a327c5e7dd14230d46d50dfa22575e568dee43b02c55'],
            'null' => [null, 'cc0a0a055d3df3a810fdaf30d771d8d5c66f9d53c51a8b71ce063e88f076bc0a'],
        ];
    }

    public function testRejectsASignatureOfOtherValues(): void
    {
        $signature = Signature::compute(self::SECRET, 'order', self::ORDER);

        self::assertFalse(Signature::verify(self::SECRET, 'order', ['status' => 'REFUNDED'] + self::ORDER, $signature));
        self::assertFalse(Signature::verify(self::SECRET, 'order', ['price' => 1] + self::ORDER, $signature));
        self::assertFalse(Signature::verify(self::SECRET, 'refund', self::ORDER, $signature));
        self::assertFalse(Signature::verify('other', 'order', self::ORDER, $signature));
    }

    /**
     * @dataProvider notSignatures
     * @param mixed $signature
     */
    public function testRejectsWhatIsNotASignature($signature): void
    {
        self::assertFalse(Signature::verify(self::SECRET, 'order', self::ORDER, $signature));
    }

    public function notSignatures(): array
    {
        return [['short'], [''], [null], [true], [0], [[]]];
    }

    public function testRejectsValuesThatCannotBeSigned(): void
    {
        self::assertFalse(Signature::verify(self::SECRET, 'order', ['price' => []] + self::ORDER, 'x'));

        $this->expectException(ConfigException::class);
        Signature::compute(self::SECRET, 'order', ['price' => []] + self::ORDER);
    }

    /**
     * @dataProvider emptySecrets
     * @param mixed $secret
     */
    public function testRefusesAnEmptySecret($secret): void
    {
        // Anyone can sign with an empty secret.
        $signature = hash_hmac('sha256', 'order|' . implode('|', self::ORDER), '');

        $this->expectException(ConfigException::class);
        Signature::verify($secret, 'order', self::ORDER, $signature);
    }

    public function emptySecrets(): array
    {
        return [[''], [' '], [null], [false]];
    }
}
