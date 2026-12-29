<?php

declare(strict_types=1);

namespace Paycadoo\Resource;

use Paycadoo\Internal\Transport;

final class Vouchers
{
    /** @var Transport */
    private $transport;

    /** @internal */
    public function __construct(Transport $transport)
    {
        $this->transport = $transport;
    }

    /**
     * Issues one voucher of `groupId` with `startBalance`. Never repeated on its own: each
     * call issues a balance worth real money.
     *
     * @return array the voucher with its `code`
     */
    public function generateOne(array $input, array $options = []): array
    {
        return $this->transport->request('POST', '/v2/vouchers', ['body' => $input], $options);
    }
}
