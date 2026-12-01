<?php

namespace Awove\Vault\Http;

use Awove\Vault\Imports\Board\Assets;
use Awove\Vault\Imports\Board\Importer;
use Awove\Vault\Imports\Board\Reviews;
use Illuminate\Http\Request;

final class BoardController
{
    public function status(Request $request, Importer $import)
    {
        abort_unless($request->query() === [], 422);

        return response()->json($import->status($request));
    }

    public function thread(Request $request, Importer $import)
    {
        return response()->json($import->nextThread($request));
    }

    public function asset(Request $request, Importer $import)
    {
        return response()->json($import->nextAsset($request));
    }

    public function listing(Request $request, Reviews $reviews)
    {
        abort_unless($request->query() === [], 422);

        return response()->json($reviews->listing($request));
    }

    public function entry(Request $request, Reviews $reviews, int $mapping)
    {
        $this->empty($request);

        return response()->json($reviews->entry($request, $mapping));
    }

    public function export(Request $request, Reviews $reviews, int $mapping)
    {
        $this->empty($request);

        return $reviews->export($request, $mapping);
    }

    public function download(Request $request, Reviews $reviews, int $mapping, string $transfer)
    {
        $this->empty($request);

        return $reviews->download($request, $mapping, $transfer);
    }

    public function reconcile(Request $request, Assets $assets, string $transfer)
    {
        return response()->json($assets->reconcile($request, $transfer));
    }

    private function empty(Request $request): void
    {
        abort_unless($request->except('_token') === [], 422);
    }
}
