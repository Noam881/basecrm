<?php

namespace Awove\Vault\Http;

use Awove\Vault\Imports\MondayActivityImport;
use Illuminate\Http\Request;

final class MondayActivityController
{
    public function status(Request $request, MondayActivityImport $import)
    {
        return response()->json($import->status($request));
    }

    public function next(Request $request, MondayActivityImport $import)
    {
        return response()->json($import->next($request));
    }
}
