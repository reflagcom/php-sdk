<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Reflag\Laravel\Facades\Reflag;

class DashboardController
{
    public function __invoke(Request $request)
    {
        // No context needed: the signed-in user (and config('reflag.context.company')) is used.
        if (!Reflag::enabled('new-dashboard')) {
            return view('dashboard.legacy');
        }

        Reflag::track($request->user()->id, 'dashboard-opened', ['surface' => 'nav']);

        return view('dashboard', [
            'chartLimit' => Reflag::getFlag('dashboard-chart-limit', 6),
            'layout' => Reflag::value('dashboard-layout', ['columns' => 2]),
        ]);
    }
}
