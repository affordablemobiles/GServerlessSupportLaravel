<?php

declare(strict_types=1);

namespace Lcobucci\JWT {
    require_once __DIR__.'/../vendor/autoload.php';

    if (!interface_exists(Signer::class)) {
        interface Signer {}
    }
}

namespace Lcobucci\JWT\Signer {
    if (!interface_exists(Key::class)) {
        interface Key
        {
            public function contents(): string;
        }
    }
}
