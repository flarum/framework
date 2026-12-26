<?php

/*
 * This file is part of Flarum.
 *
 * For detailed copyright and license information, please view the
 * LICENSE file that was distributed with this source code.
 */

namespace Flarum\Gdpr\tests\integration\console;

use Carbon\Carbon;
use Flarum\Gdpr\Models\ErasureRequest;
use Flarum\Gdpr\Models\Export;
use Flarum\Testing\integration\ConsoleTestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\Test;

class ClearConfirmationIpsTest extends ConsoleTestCase
{
    public function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-gdpr');

        $this->prepareDatabase([
            User::class => [
                ['id' => 2, 'username' => 'user_old_ip', 'password' => '$2y$10$LO59tiT7uggl6Oe23o/O6.utnF6ipngYjvMvaxo1TciKqBttDNKim', 'email' => 'user_old_ip@machine.local', 'is_email_confirmed' => 1],
                ['id' => 3, 'username' => 'user_recent_ip', 'password' => '$2y$10$LO59tiT7uggl6Oe23o/O6.utnF6ipngYjvMvaxo1TciKqBttDNKim', 'email' => 'user_recent_ip@machine.local', 'is_email_confirmed' => 1],
                ['id' => 4, 'username' => 'user_no_ip', 'password' => '$2y$10$LO59tiT7uggl6Oe23o/O6.utnF6ipngYjvMvaxo1TciKqBttDNKim', 'email' => 'user_no_ip@machine.local', 'is_email_confirmed' => 1],
                ['id' => 5, 'username' => 'user_cancelled', 'password' => '$2y$10$LO59tiT7uggl6Oe23o/O6.utnF6ipngYjvMvaxo1TciKqBttDNKim', 'email' => 'user_cancelled@machine.local', 'is_email_confirmed' => 1],
                ['id' => 6, 'username' => 'user_erased_long_ago', 'password' => '$2y$10$LO59tiT7uggl6Oe23o/O6.utnF6ipngYjvMvaxo1TciKqBttDNKim', 'email' => 'user_erased_long_ago@machine.local', 'is_email_confirmed' => 1],
                ['id' => 7, 'username' => 'user_erased_recently', 'password' => '$2y$10$LO59tiT7uggl6Oe23o/O6.utnF6ipngYjvMvaxo1TciKqBttDNKim', 'email' => 'user_erased_recently@machine.local', 'is_email_confirmed' => 1],
                ['id' => 8, 'username' => 'user_waiting', 'password' => '$2y$10$LO59tiT7uggl6Oe23o/O6.utnF6ipngYjvMvaxo1TciKqBttDNKim', 'email' => 'user_waiting@machine.local', 'is_email_confirmed' => 1],
                ['id' => 9, 'username' => 'user_cancelled_long_ago', 'password' => '$2y$10$LO59tiT7uggl6Oe23o/O6.utnF6ipngYjvMvaxo1TciKqBttDNKim', 'email' => 'user_cancelled_long_ago@machine.local', 'is_email_confirmed' => 1],
                ['id' => 10, 'username' => 'user_never_confirmed', 'password' => '$2y$10$LO59tiT7uggl6Oe23o/O6.utnF6ipngYjvMvaxo1TciKqBttDNKim', 'email' => 'user_never_confirmed@machine.local', 'is_email_confirmed' => 1],
                ['id' => 11, 'username' => 'user_just_asked', 'password' => '$2y$10$LO59tiT7uggl6Oe23o/O6.utnF6ipngYjvMvaxo1TciKqBttDNKim', 'email' => 'user_just_asked@machine.local', 'is_email_confirmed' => 1],
            ],
            'gdpr_erasure' => [
                // Old confirmed request with IP — should be cleared (91 days ago)
                ['id' => 1, 'user_id' => 2, 'verification_token' => null, 'status' => 'user_confirmed', 'created_at' => Carbon::now()->subDays(91), 'user_confirmed_at' => Carbon::now()->subDays(91), 'confirmation_ip' => '1.2.3.4'],
                // Recent confirmed request with IP — should NOT be cleared (1 day ago)
                ['id' => 2, 'user_id' => 3, 'verification_token' => null, 'status' => 'user_confirmed', 'created_at' => Carbon::now()->subDays(1), 'user_confirmed_at' => Carbon::now()->subDays(1), 'confirmation_ip' => '5.6.7.8'],
                // Old confirmed request without IP — unaffected
                ['id' => 3, 'user_id' => 4, 'verification_token' => null, 'status' => 'user_confirmed', 'created_at' => Carbon::now()->subDays(91), 'user_confirmed_at' => Carbon::now()->subDays(91), 'confirmation_ip' => null],
                // Cancelled on 2.1.0 or older, which kept the IP
                ['id' => 4, 'user_id' => 5, 'verification_token' => null, 'status' => 'cancelled', 'reason' => 'Recently cancelled', 'created_at' => Carbon::now()->subDays(2), 'user_confirmed_at' => null, 'cancelled_at' => Carbon::now()->subDay(), 'confirmation_ip' => '9.9.9.9'],
                ['id' => 5, 'user_id' => 6, 'verification_token' => null, 'status' => 'processed', 'reason' => 'Old reason', 'created_at' => Carbon::now()->subDays(121), 'user_confirmed_at' => Carbon::now()->subDays(121), 'processed_at' => Carbon::now()->subDays(91)],
                ['id' => 6, 'user_id' => 7, 'verification_token' => null, 'status' => 'processed', 'reason' => 'Recent reason', 'created_at' => Carbon::now()->subDays(100), 'user_confirmed_at' => Carbon::now()->subDays(100), 'processed_at' => Carbon::now()->subDays(70)],
                ['id' => 7, 'user_id' => 8, 'verification_token' => null, 'status' => 'user_confirmed', 'reason' => 'Waiting reason', 'created_at' => Carbon::now()->subDays(200), 'user_confirmed_at' => Carbon::now()->subDays(200), 'processed_at' => null],
                ['id' => 8, 'user_id' => 9, 'verification_token' => null, 'status' => 'cancelled', 'reason' => 'Changed my mind', 'created_at' => Carbon::now()->subDays(100), 'cancelled_at' => Carbon::now()->subDays(91)],
                ['id' => 9, 'user_id' => 10, 'verification_token' => 'old-token', 'status' => 'awaiting_user_confirmation', 'reason' => 'Never confirmed', 'created_at' => Carbon::now()->subDays(91)],
                ['id' => 10, 'user_id' => 11, 'verification_token' => 'new-token', 'status' => 'awaiting_user_confirmation', 'reason' => 'Just asked', 'created_at' => Carbon::now()->subDay()],
                // The user was deleted without going through this extension
                ['id' => 11, 'user_id' => null, 'verification_token' => null, 'status' => 'user_confirmed', 'reason' => 'User is gone', 'created_at' => Carbon::now()->subDays(91), 'user_confirmed_at' => Carbon::now()->subDays(91)],
            ],
            'gdpr_exports' => [
                ['id' => 1, 'user_id' => 2, 'actor_id' => 2, 'file' => null, 'created_at' => Carbon::now()->subDays(92), 'destroys_at' => Carbon::now()->subDays(91), 'downloaded_at' => Carbon::now()->subDays(91), 'downloaded_ip' => '1.2.3.4', 'downloaded_user_agent' => 'Old browser'],
                ['id' => 2, 'user_id' => 3, 'actor_id' => 3, 'file' => null, 'created_at' => Carbon::now()->subDays(90), 'destroys_at' => Carbon::now()->subDays(89), 'downloaded_at' => Carbon::now()->subDays(89), 'downloaded_ip' => '5.6.7.8', 'downloaded_user_agent' => 'Recent browser'],
            ],
        ]);
    }

    #[Test]
    public function ips_older_than_90_days_are_cleared()
    {
        $this->runCommand(['command' => 'gdpr:clear-confirmation-ips']);

        $erasureRequest = ErasureRequest::query()->find(1);
        $this->assertNull($erasureRequest->confirmation_ip);
    }

    #[Test]
    public function recent_ips_are_not_cleared()
    {
        $this->runCommand(['command' => 'gdpr:clear-confirmation-ips']);

        $erasureRequest = ErasureRequest::query()->find(2);
        $this->assertEquals('5.6.7.8', $erasureRequest->confirmation_ip);
    }

    #[Test]
    public function records_without_ip_are_unaffected()
    {
        $this->runCommand(['command' => 'gdpr:clear-confirmation-ips']);

        $erasureRequest = ErasureRequest::query()->find(3);
        $this->assertNull($erasureRequest->confirmation_ip);
        // Status should be unchanged
        $this->assertEquals('user_confirmed', $erasureRequest->status);
    }

    #[Test]
    public function ips_left_on_cancelled_requests_are_cleared()
    {
        $this->runCommand(['command' => 'gdpr:clear-confirmation-ips']);

        $erasureRequest = ErasureRequest::query()->find(4);
        $this->assertNull($erasureRequest->confirmation_ip);
        $this->assertEquals('cancelled', $erasureRequest->status);
    }

    #[Test]
    public function reasons_are_cleared_90_days_after_the_erasure()
    {
        $this->runCommand(['command' => 'gdpr:clear-confirmation-ips']);

        $this->assertNull(ErasureRequest::query()->find(5)->reason);
        $this->assertEquals('Recent reason', ErasureRequest::query()->find(6)->reason);
        $this->assertEquals('Waiting reason', ErasureRequest::query()->find(7)->reason, 'Moderators still need the reason of a request nobody has processed.');
    }

    #[Test]
    public function reasons_nobody_will_act_on_are_cleared_after_90_days()
    {
        $this->runCommand(['command' => 'gdpr:clear-confirmation-ips']);

        $this->assertNull(ErasureRequest::query()->find(8)->reason);
        $this->assertNull(ErasureRequest::query()->find(9)->reason);
        $this->assertNull(ErasureRequest::query()->find(11)->reason);
        $this->assertEquals('Recently cancelled', ErasureRequest::query()->find(4)->reason);
        $this->assertEquals('Just asked', ErasureRequest::query()->find(10)->reason);
    }

    #[Test]
    public function export_download_details_are_cleared_after_90_days()
    {
        $this->runCommand(['command' => 'gdpr:clear-confirmation-ips']);

        $old = Export::query()->find(1);
        $this->assertNull($old->downloaded_ip);
        $this->assertNull($old->downloaded_user_agent);
        $this->assertNotNull($old->downloaded_at);

        $recent = Export::query()->find(2);
        $this->assertEquals('5.6.7.8', $recent->downloaded_ip);
        $this->assertEquals('Recent browser', $recent->downloaded_user_agent);
    }
}
