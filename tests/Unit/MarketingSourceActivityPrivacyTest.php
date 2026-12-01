<?php

use Awove\Marketing\Models\History;

it('omits new Marketing activity envelopes from generic model JSON without changing older kinds', function () {
    $details = ['schema' => 1, 'envelope' => ['data_encoding' => 'base64', 'data' => base64_encode("fictional opaque\0original")]];
    $activity = new History(['kind' => 'source-activity', 'record_id' => 1, 'details' => $details]);
    $old = new History(['kind' => 'source-company', 'record_id' => 1, 'details' => $details]);
    expect($activity->attributesToArray())->not->toHaveKey('details')
        ->and(json_encode($activity))->not->toContain('envelope', $details['envelope']['data'])
        ->and($old->attributesToArray()['details'])->toBe($details)
        ->and($activity->getAttributes())->toHaveKey('details');
});
