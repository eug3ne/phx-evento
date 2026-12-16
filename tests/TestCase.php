<?php

declare(strict_types=1);

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Storage;

abstract class TestCase extends BaseTestCase
{
    use CreatesApplication;

    protected function setUp(): void
    {
        foreach ([
            'APP_KEY' => 'base64:'.base64_encode(random_bytes(32)),
            'APP_SALT' => bin2hex(random_bytes(32)),
            'EVENTO_DOOR_CHECKIN_KEY' => bin2hex(random_bytes(32)),
        ] as $name => $default) {
            if (getenv($name)) {
                continue;
            }

            putenv("{$name}={$default}");
            $_ENV[$name] = $default;
            $_SERVER[$name] = $default;
        }

        parent::setUp();
        Storage::fake('local');
    }
}
