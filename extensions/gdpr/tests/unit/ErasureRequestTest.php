<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Gdpr\tests\unit;

use Flarum\Gdpr\Models\ErasureRequest;
use Flarum\Testing\unit\TestCase;
use PHPUnit\Framework\Attributes\Test;

class ErasureRequestTest extends TestCase
{
    #[Test]
    public function failure_count_is_an_integer_even_when_read_as_a_string(): void
    {
        $request = new ErasureRequest();
        $request->setRawAttributes(['failure_count' => '2']);

        $this->assertSame(2, $request->failure_count);
    }

    #[Test]
    public function only_active_processed_or_manual_requests_can_run(): void
    {
        $request = new ErasureRequest();
        $request->setDateFormat('Y-m-d H:i:s');
        $request->status = ErasureRequest::STATUS_MANUAL;
        $this->assertFalse($request->isProcessing());

        $request->processed_at = '2026-01-01 00:00:00';
        $this->assertTrue($request->isProcessing());

        $request->status = ErasureRequest::STATUS_USER_CONFIRMED;
        $this->assertFalse($request->isProcessing());

        $request->status = ErasureRequest::STATUS_PROCESSED;
        $this->assertTrue($request->isProcessing());

        $request->cancelled_at = '2026-01-02 00:00:00';
        $this->assertFalse($request->isProcessing());
    }
}
