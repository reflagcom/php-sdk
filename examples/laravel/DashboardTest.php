<?php

namespace Tests\Feature;

use App\Models\User;
use Reflag\Laravel\Facades\Reflag;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    public function test_new_dashboard(): void
    {
        $reflag = Reflag::fake(['new-dashboard' => true, 'dashboard-chart-limit' => 3]);

        $this->actingAs(User::factory()->create())->get('/dashboard')->assertOk();

        $reflag->assertFlagChecked('new-dashboard');
        $reflag->assertTracked('dashboard-opened', ['surface' => 'nav']);
    }

    public function test_legacy_dashboard(): void
    {
        $reflag = Reflag::fake(['new-dashboard' => false]);

        $this->actingAs(User::factory()->create())->get('/dashboard')->assertOk();

        $reflag->assertNotTracked('dashboard-opened');
    }
}
