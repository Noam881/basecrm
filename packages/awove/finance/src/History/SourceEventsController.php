<?php

namespace Awove\Finance\History;

use Illuminate\Http\Request;

/** Explicit protected export, separate from generic Finance record/history readers. */
final class SourceEventsController
{
    public function export(Request $request, int $record, SourceEvents $events)
    {
        return $events->export($request->user(), $record);
    }
}
