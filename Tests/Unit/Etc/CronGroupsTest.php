<?php

namespace Tests\Unit\Etc;

use MercadoPago\AdbPayment\Cron\AbstractFetchOrderStatus;
use PHPUnit\Framework\TestCase;

/**
 * The cron group must not mark PSE and Webpay missed after a run of the 9:00 jobs within their time budget; a job
 * picked up more than schedule_lifetime minutes after its own time is still marked missed.
 */
class CronGroupsTest extends TestCase
{
    public function testTheScheduleLifetimeCoversALongRunOfTheJobsBefore()
    {
        $root = dirname(__DIR__, 3);
        $groups = simplexml_load_file($root.'/etc/cron_groups.xml');
        $group = $groups->xpath('//group[@id="mercadopago_adbpayment"]')[0];
        $lifetime = (int) $group->schedule_lifetime;

        $crontab = simplexml_load_file($root.'/etc/crontab.xml');
        $minutes = [];
        foreach ($crontab->xpath('//group[@id="mercadopago_adbpayment"]/job') as $job) {
            $parts = explode(' ', (string) $job->schedule);
            if ($parts[1] === '9') {
                $minutes[(string) $job['name']] = (int) $parts[0];
            }
        }

        // With cron:run serialized, a job scheduled after 9:00 is picked up only when the jobs of 9:00 end.
        // Each one stops starting fetches after TIME_BUDGET_SECONDS; the last fetch can take the 45 s of the
        // checkout timeout. The lateness is measured when the cron:run that picks the job up starts.
        $runMinutes = (int) ceil((AbstractFetchOrderStatus::TIME_BUDGET_SECONDS + 45) / 60);
        $jobsAtNine = count(array_filter($minutes, function ($minute) {
            return $minute === 0;
        }));

        $this->assertSame(60, $lifetime);
        $this->assertSame(3, $jobsAtNine);
        foreach ($minutes as $name => $minute) {
            if ($minute > 0) {
                $this->assertGreaterThan($jobsAtNine * $runMinutes - $minute, $lifetime, $name);
            }
        }
    }

    /**
     * Review #48 (klucena_meli): Magento creates only the rows of the next schedule_ahead_for minutes when a cron:run
     * starts. The cron:run of 9:00 must already create the rows of PSE and Webpay, or a long run of the 9:00 jobs
     * with cron:run serialized skips them for the day. With cron:run every 15 minutes, consecutive windows must
     * overlap, so no schedule falls between them.
     */
    public function testTheSchedulesAheadCoverTheJobsAfterNineAndAQuarterOfAnHourBetweenRuns()
    {
        $root = dirname(__DIR__, 3);
        $groups = simplexml_load_file($root.'/etc/cron_groups.xml');
        $group = $groups->xpath('//group[@id="mercadopago_adbpayment"]')[0];
        $ahead = (int) $group->schedule_ahead_for;

        $crontab = simplexml_load_file($root.'/etc/crontab.xml');
        $latest = 0;
        foreach ($crontab->xpath('//group[@id="mercadopago_adbpayment"]/job') as $job) {
            $parts = explode(' ', (string) $job->schedule);
            if ($parts[1] === '9') {
                $latest = max($latest, (int) $parts[0]);
            }
        }

        $this->assertSame(20, $ahead);
        // Generated at 9:00 for [9:00, 9:00 + ahead): the last job after 9:00 must be inside.
        $this->assertGreaterThan($latest, $ahead);
        // cron:run 15 minutes apart: consecutive windows must not leave a gap.
        $this->assertGreaterThanOrEqual(15, $ahead);
    }
}
