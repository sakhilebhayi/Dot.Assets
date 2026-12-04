<?php

declare(strict_types=1);

namespace App\Http\Controllers\Register;

use App\Http\Controllers\Controller;
use App\Models\ImportBatch;
use App\Services\Quality\DataQuality;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class DataQualityController extends Controller
{
    public function index(DataQuality $quality): View
    {
        Gate::authorize('viewQuality', ImportBatch::class);

        return view('register.quality.index', ['report' => $quality->run()]);
    }
}
