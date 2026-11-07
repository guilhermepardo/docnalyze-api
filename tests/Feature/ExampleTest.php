<?php

namespace Tests\Feature;

use Tests\TestCase;

class ExampleTest extends TestCase
{
    public function test_the_api_returns_a_successful_response(): void
    {
        $this->getJson('/api')->assertOk()->assertJson(['status' => 'ok']);
    }
}
