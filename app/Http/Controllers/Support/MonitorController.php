<?php

declare(strict_types=1);

namespace App\Http\Controllers\Support;

use App\Http\Controllers\Controller;
use App\Services\Support\SupportMonitor;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Where the service levels stand right now and how often they were met (spec section 21). Real counts of real calls, nothing else. */
class MonitorController extends Controller
{
    public function __invoke(Request $request, SupportMonitor $monitor): View
    {
        $days = in_array((int) $request->query('days', 30), [7, 30, 90], true) ? (int) $request->query('days', 30) : 30;

        return view('support.monitor', ['s' => $monitor->summary($days)]);
    }
}
