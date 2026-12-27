<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Tests\integration\api\resource_schemas;

/**
 * Keeps the descriptors the JS tests use, `js/tests/fixtures/descriptors/*.json`, equal to what an admin gets.
 */
trait PinsDescriptorFixture
{
    private function descriptorBody(string $type, int $actorId): string
    {
        $response = $this->send(
            $this->request('GET', "/api/resource-schemas/$type", ['authenticatedAs' => $actorId])
        );

        $body = (string) $response->getBody();

        $this->assertEquals(200, $response->getStatusCode(), $body);

        return $body;
    }

    protected function describe(string $type, int $actorId): array
    {
        $descriptor = json_decode($this->descriptorBody($type, $actorId), true)['data']['attributes'];

        return ['fields' => array_column($descriptor['fields'], null, 'name')] + $descriptor;
    }

    protected function assertDescriptorFixture(string $type): void
    {
        $path = dirname(__DIR__, 4)."/js/tests/fixtures/descriptors/$type.json";
        $json = json_encode(
            json_decode($this->descriptorBody($type, 1))->data->attributes,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        )."\n";

        if (getenv('FLARUM_WRITE_DESCRIPTOR_FIXTURES') === '1') {
            file_put_contents($path, $json);
        }

        $this->assertJsonStringEqualsJsonFile($path, $json, 'If the change is intended, run this test with FLARUM_WRITE_DESCRIPTOR_FIXTURES=1, then the JS tests.');
    }
}
