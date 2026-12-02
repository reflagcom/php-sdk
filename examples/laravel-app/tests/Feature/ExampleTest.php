<?php

namespace Tests\Feature;

use Reflag\Laravel\Facades\Reflag;
use Reflag\ReflagContext;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    public function test_flags_endpoint_uses_the_query_context(): void
    {
        $reflag = Reflag::fake(fn (ReflagContext $context) => [
            'new-dashboard' => $context->companyId() === 'acme',
        ]);

        $this->get('/flags/new-dashboard?company[id]=acme')->assertJson(['enabled' => true]);
        $this->get('/flags/new-dashboard?company[id]=other')->assertJson(['enabled' => false]);

        $reflag->assertFlagChecked('new-dashboard', fn (array $check) => $check['evalContext']['user']['id'] === 'demo-user');
    }

    public function test_page_switches_on_flags(): void
    {
        Reflag::fake(['new-dashboard' => false, 'demo-flag' => true, 'theme' => 'dark']);

        $this->get('/')->assertOk()->assertSee('demo-flag</strong> is on', false)->assertSee('dark');
    }

    public function test_multivariate_config(): void
    {
        Reflag::fake(['model' => ['name' => 'small', 'temperature' => 0.2]]);

        $this->get('/config/model')->assertExactJson(['key' => 'model', 'value' => ['name' => 'small', 'temperature' => 0.2]]);
    }

    public function test_tracking(): void
    {
        $reflag = Reflag::fake();

        $this->postJson('/track/report-exported?user[id]=user-123', ['format' => 'csv'])->assertNoContent();

        $reflag->assertTracked('report-exported', ['format' => 'csv']);
    }
}
