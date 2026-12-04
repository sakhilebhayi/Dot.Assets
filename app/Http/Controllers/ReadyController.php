<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use Illuminate\Database\Migrations\Migrator;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * /ready answers whether the app can do work, which is more than /up (is PHP alive and the database reachable): the database answers, and every migration that ships
 * with this release has been run. A deploy smoke test and an uptime monitor can tell "up but not migrated" from "ready". No detail is printed.
 */
class ReadyController extends Controller
{
    public function __invoke(Migrator $migrator): JsonResponse
    {
        try {
            DB::select('select 1');

            $ran = $migrator->getRepository()->getRan();
            $pending = array_diff(array_keys($migrator->getMigrationFiles(array_merge($migrator->paths(), [database_path('migrations')]))), $ran);

            if ($pending !== []) {
                return response()->json(['status' => 'migrations_pending'], 503, ['Cache-Control' => 'no-store']);
            }
        } catch (Throwable) {
            return response()->json(['status' => 'unavailable'], 503, ['Cache-Control' => 'no-store']);
        }

        return response()->json(['status' => 'ready'], 200, ['Cache-Control' => 'no-store']);
    }
}
