<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // 再試行の待ち時間を本当に待たない
        Sleep::fake();
        // Http::fake() を忘れたテストが、外のサイトに本当にアクセスしないようにする
        Http::preventStrayRequests();
    }
}
