<?php

namespace Awove\Vault\Http;

use Awove\Vault\Imports\SourceEventReviews;
use Illuminate\Http\Request;

final class SourceEventReviewController
{
    public function index(Request $request, SourceEventReviews $reviews)
    {
        abort_unless(array_diff(array_keys($request->query()), ['cursor']) === [], 422);
        $input = $request->validate(['cursor' => ['sometimes', 'required', 'string', 'max:2048']]);

        return response()->json($reviews->listing($request, $input['cursor'] ?? null));
    }

    public function entry(Request $request, SourceEventReviews $reviews, int $mapping)
    {
        abort_unless($request->except('_token') === [], 422);

        return response()->json($reviews->entry($request, $mapping));
    }

    public function export(Request $request, SourceEventReviews $reviews, int $mapping)
    {
        abort_unless($request->except('_token') === [], 422);

        return $reviews->export($request, $mapping);
    }
}
