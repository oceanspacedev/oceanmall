<?php

declare(strict_types=1);

namespace Tests\Unit\Komerce\Services;

use App\Integrations\Komerce\Services\KomerceDeliveryFulfillment;
use App\Integrations\Komerce\Services\ShippingDeliveryClient;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Date;
use ReflectionMethod;
use Tests\TestCase;

final class KomerceDeliveryPickupDateTest extends TestCase
{
    private function invokePickupDate(string $pickupTime): string
    {
        $fulfillment = new KomerceDeliveryFulfillment(new ShippingDeliveryClient);
        $method = new ReflectionMethod($fulfillment, 'pickupDate');

        return (string) $method->invoke($fulfillment, $pickupTime);
    }

    public function test_near_midnight_with_default_immutable_date_schedules_next_day(): void
    {
        Date::setTestNow(CarbonImmutable::parse('2026-12-10 23:00:00', 'Asia/Jakarta'));

        try {
            $this->assertInstanceOf(CarbonImmutable::class, now('Asia/Jakarta'));
            $this->assertSame('2026-12-11', $this->invokePickupDate('10:00'));
        } finally {
            Date::setTestNow();
        }
    }

    public function test_near_midnight_with_mutable_carbon_does_not_jump_two_days(): void
    {
        Date::use(Carbon::class);
        Date::setTestNow(Carbon::parse('2026-12-10 23:00:00', 'Asia/Jakarta'));

        try {
            // At 23:00 WIB, adding 90 minutes crosses midnight to 2026-12-11 00:30.
            // A mutable Carbon instance mutated in-place by addMinutes(90) followed
            // by addDay() erroneously jumps two days to 2026-12-12 instead of 2026-12-11.
            $this->assertSame('2026-12-11', $this->invokePickupDate('10:00'));
        } finally {
            Date::setTestNow();
            Date::use(CarbonImmutable::class);
        }
    }

    public function test_ninety_minute_cutoff_boundary_on_same_day(): void
    {
        Date::setTestNow(CarbonImmutable::parse('2026-12-10 08:30:00', 'Asia/Jakarta'));

        try {
            $this->assertSame('2026-12-10', $this->invokePickupDate('10:00'));

            Date::setTestNow(CarbonImmutable::parse('2026-12-10 08:31:00', 'Asia/Jakarta'));
            $this->assertSame('2026-12-11', $this->invokePickupDate('10:00'));
        } finally {
            Date::setTestNow();
        }
    }

    public function test_early_pickup_still_needs_ninety_minutes_across_midnight(): void
    {
        Date::setTestNow(CarbonImmutable::parse('2026-12-10 23:50:00', 'Asia/Jakarta'));

        try {
            $this->assertSame('2026-12-12', $this->invokePickupDate('00:10'));
            $this->assertSame('2026-12-12', $this->invokePickupDate('01:19'));
            $this->assertSame('2026-12-11', $this->invokePickupDate('01:20'));
        } finally {
            Date::setTestNow();
        }
    }
}
