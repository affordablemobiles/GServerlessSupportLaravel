<?php

declare(strict_types=1);

namespace AffordableMobiles\GServerlessSupportLaravel\Tests\Fixtures\Http\Controllers;

final class ShowPaymentPageController
{
    public function __invoke(): string
    {
        return 'ok';
    }
}
