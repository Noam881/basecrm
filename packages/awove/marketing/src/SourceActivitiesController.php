<?php

namespace Awove\Marketing;

use Awove\Marketing\Imports\SourceActivities;
use Illuminate\Http\Request;

class SourceActivitiesController
{
    public function index(Request $request, int $company, SourceActivities $activities)
    {
        $data = $request->validate(['before' => 'nullable|integer|min:1']);

        return response()->json($activities->page($request->user(), $company, isset($data['before']) ? (int) $data['before'] : null))
            ->header('Cache-Control', 'private, no-store');
    }

    public function download(Request $request, int $company, int $entry, SourceActivities $activities)
    {
        return $activities->download($request->user(), $company, $entry);
    }
}
